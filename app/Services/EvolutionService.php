<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Thin client of the central Evolution API server (v2). The administrative key never leaves the backend.
 */
class EvolutionService
{
    public function isConfigured(): bool
    {
        return DB::table('settings')->where('key', 'evolution_url')->exists() && DB::table('settings')->where('key', 'evolution_key')->exists();
    }

    private function base(): string
    {
        $url = DB::table('settings')->where('key', 'evolution_url')->value('value');
        if (! $url || ! DB::table('settings')->where('key', 'evolution_key')->exists()) {
            throw ValidationException::withMessages(['whatsapp' => 'Administrador precisa configurar o servidor Evolution.']);
        }

        return rtrim($url, '/');
    }

    private function client(): PendingRequest
    {
        $this->base();

        return Http::withHeaders(['apikey' => Crypt::decryptString(DB::table('settings')->where('key', 'evolution_key')->value('value'))])->timeout(15)->connectTimeout(5)->acceptJson();
    }

    /**
     * Creates the instance when it does not exist yet and returns the answer that carries a fresh QR code.
     *
     * @return array<string, mixed>
     */
    public function connect(object $connection): array
    {
        if ($connection->mode !== 'qr') {
            throw ValidationException::withMessages(['whatsapp' => 'WABA requer credenciais e onboarding Meta. Conexão registrada como pendente de homologação.']);
        }
        $url = $this->base();
        $client = $this->client();
        $state = $client->get($url.'/instance/connectionState/'.$connection->instance);
        if ($state->status() === 404) {
            $client->post($url.'/instance/create', ['instanceName' => $connection->instance, 'integration' => 'WHATSAPP-BAILEYS', 'qrcode' => true, 'number' => $connection->phone, 'webhook' => $this->webhook($connection)])->throw();
        } elseif (! $state->successful()) {
            $state->throw();
        } else {
            $this->setWebhook($connection);
        }
        $result = $client->get($url.'/instance/connect/'.$connection->instance)->throw()->json();

        return is_array($result) ? $result : [];
    }

    /**
     * Webhook definition sent to the server. The token header is how the platform recognizes the call as genuine.
     *
     * @return array<string, mixed>
     */
    private function webhook(object $connection): array
    {
        return ['url' => url('/webhooks/evolution/'.$connection->id), 'byEvents' => false, 'base64' => false, 'headers' => ['x-webhook-token' => Crypt::decryptString($connection->secret)], 'enabled' => true, 'events' => ['CONNECTION_UPDATE', 'QRCODE_UPDATED', 'MESSAGES_UPDATE', 'MESSAGES_UPSERT']];
    }

    /**
     * Makes sure an instance created earlier also reports message receipts. Failures here never block the caller.
     */
    public function setWebhook(object $connection): bool
    {
        try {
            return $this->client()->post($this->base().'/webhook/set/'.$connection->instance, ['webhook' => $this->webhook($connection)])->successful();
        } catch (ConnectionException) {
            return false;
        }
    }

    /**
     * Sends a text message and returns the id the server gave it, which later receipts refer to.
     */
    public function sendText(string $instance, string $phone, string $text): ?string
    {
        $json = $this->client()->post($this->base().'/message/sendText/'.$instance, ['number' => $phone, 'text' => $text])->throw()->json();
        $id = data_get($json, 'key.id') ?? data_get($json, 'data.key.id') ?? data_get($json, 'messageId');

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Current state of the instance: open, connecting or close. Null when the server does not know the instance.
     */
    public function state(string $instance): ?string
    {
        $response = $this->client()->get($this->base().'/instance/connectionState/'.$instance);
        if ($response->status() === 404) {
            return null;
        }
        $response->throw();
        $state = data_get($response->json(), 'instance.state') ?? data_get($response->json(), 'state');

        return is_string($state) ? $state : null;
    }

    /**
     * Phone (digits only) and profile name of the WhatsApp account that actually scanned the QR code.
     *
     * @return array{phone: string|null, name: string|null}
     */
    public function account(string $instance): array
    {
        $response = $this->client()->get($this->base().'/instance/fetchInstances', ['instanceName' => $instance])->throw()->json();
        $item = is_array($response) ? (array_is_list($response) ? ($response[0] ?? []) : $response) : [];
        $item = is_array($item) ? (isset($item['instance']) && is_array($item['instance']) ? $item['instance'] : $item) : [];
        $jid = $item['ownerJid'] ?? $item['owner'] ?? $item['number'] ?? null;
        $phone = is_string($jid) ? preg_replace('/\D+/', '', explode('@', explode(':', $jid)[0])[0]) : null;
        $name = $item['profileName'] ?? null;

        return ['phone' => $phone !== '' ? $phone : null, 'name' => is_string($name) ? $name : null];
    }

    /**
     * Ends the WhatsApp session of the instance. A session that is already closed is not an error.
     */
    public function logout(string $instance): void
    {
        $response = $this->client()->delete($this->base().'/instance/logout/'.$instance);
        if (! in_array($response->status(), [400, 404], true)) {
            $response->throw();
        }
    }

    /**
     * Confirms that the server answers and accepts the administrative key.
     */
    public function ping(): Response
    {
        return $this->client()->get($this->base().'/instance/fetchInstances');
    }
}
