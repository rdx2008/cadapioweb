<?php

namespace App\Services;

use App\Support\Audit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Order notices sent over a store WhatsApp number: consent, templates, a durable queue and delivery tracking.
 * A message is queued once per order and event, sent at most once, and never retried after an uncertain result.
 */
class WhatsappNotifications
{
    public const EVENTS = [
        'received' => 'Pedido recebido',
        'accepted' => 'Pedido aceito',
        'ready_pickup' => 'Pronto para retirada',
        'out_for_delivery' => 'Saiu para entrega',
        'cancelled' => 'Pedido cancelado',
    ];

    public const DEFAULTS = [
        'received' => 'Olá, {cliente}! Recebemos seu pedido {pedido} na {loja}. Acompanhe por aqui: {link}',
        'accepted' => 'Olá, {cliente}! Seu pedido {pedido} foi aceito pela {loja} e já está em preparo.',
        'ready_pickup' => 'Olá, {cliente}! Seu pedido {pedido} está pronto para retirada na {loja}.',
        'out_for_delivery' => 'Olá, {cliente}! Seu pedido {pedido} saiu para entrega. Acompanhe por aqui: {link}',
        'cancelled' => 'Olá, {cliente}. Seu pedido {pedido} na {loja} foi cancelado. Em caso de dúvida, fale com a loja.',
    ];

    public const VARIABLES = ['cliente' => 'Primeiro nome do cliente', 'loja' => 'Nome da loja', 'pedido' => 'Número do pedido', 'total' => 'Valor total', 'link' => 'Link de acompanhamento'];

    public const STALE_HOURS = 2;

    public const MAX_ATTEMPTS = 5;

    public const PER_MINUTE_PER_TENANT = 20;

    public const STATUS_LABELS = ['queued' => 'Na fila', 'sending' => 'Enviando', 'sent' => 'Enviada', 'delivered' => 'Entregue', 'read' => 'Lida', 'failed' => 'Falhou', 'skipped' => 'Descartada'];

    private const RANK = ['sent' => 1, 'delivered' => 2, 'read' => 3];

    public function __construct(private EvolutionService $evolution) {}

    /**
     * Brazilian numbers typed without the country code get it added. A number typed with a leading plus keeps its own country code.
     */
    public static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (! str_starts_with(trim((string) $phone), '+') && (strlen($digits) === 10 || strlen($digits) === 11)) {
            $digits = '55'.$digits;
        }

        return preg_match('/^[1-9]\d{9,14}$/', $digits) === 1 ? $digits : null;
    }

    /**
     * Replaces only the known variables. Unknown braces stay as typed.
     *
     * @param  array<string, string>  $values
     */
    public static function render(string $template, array $values): string
    {
        $pairs = [];
        foreach ($values as $key => $value) {
            $pairs['{'.$key.'}'] = $value;
        }

        return trim(strtr($template, $pairs));
    }

    /**
     * Templates of a store with the defaults filled in.
     *
     * @return Collection<string, array{enabled: bool, body: string}>
     */
    public function templates(int $storeId): Collection
    {
        $saved = DB::table('whatsapp_notification_templates')->where('store_id', $storeId)->get()->keyBy('event');

        return collect(self::EVENTS)->map(fn (string $label, string $event) => ['enabled' => $saved->has($event) ? (bool) $saved[$event]->enabled : true, 'body' => $saved->has($event) ? $saved[$event]->body : self::DEFAULTS[$event]]);
    }

    /**
     * True when a customer of this store can be asked for consent at checkout.
     */
    public function acceptsOptIn(int $storeId): bool
    {
        return DB::table('whatsapp_connections')->where('store_id', $storeId)->where('mode', 'qr')->where('notifications_enabled', true)->whereNotNull('connected_at')->exists();
    }

    /**
     * Queues the notice for an order event when the store, the consent and the template allow it. Never interrupts the caller.
     */
    public function notify(int $orderId, string $event, string $suffix = ''): ?int
    {
        try {
            return $this->enqueue($orderId, $event, $suffix);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function enqueue(int $orderId, string $event, string $suffix): ?int
    {
        $order = DB::table('orders')->find($orderId);
        if (! $order || ! $order->whatsapp_opt_in || ! isset(self::EVENTS[$event])) {
            return null;
        }
        if (($event === 'ready_pickup' && $order->mode !== 'pickup') || ($event === 'out_for_delivery' && $order->mode !== 'delivery') || $order->mode === 'dine_in') {
            return null;
        }
        $connection = DB::table('whatsapp_connections')->where('store_id', $order->store_id)->where('mode', 'qr')->where('notifications_enabled', true)->whereNotNull('connected_at')->first();
        $phone = self::normalizePhone($order->phone);
        $template = $this->templates($order->store_id)[$event];
        if (! $connection || ! $phone || ! $template['enabled'] || trim($template['body']) === '' || WhatsappInbox::isBlocked($order->tenant_id, $phone)) {
            return null;
        }
        $store = DB::table('stores')->where('id', $order->store_id)->first();
        $body = self::render($template['body'], ['cliente' => $this->firstName($order->customer_name), 'loja' => $store->name, 'pedido' => '#'.$order->id, 'total' => 'R$ '.number_format($order->total_cents / 100, 2, ',', '.'), 'link' => url('/pedido/'.$order->public_id)]);
        $key = $order->id.':'.$event.($suffix !== '' ? ':'.$suffix : '');
        $id = DB::table('whatsapp_messages')->insertOrIgnore(['tenant_id' => $order->tenant_id, 'store_id' => $order->store_id, 'connection_id' => $connection->id, 'order_id' => $order->id, 'event' => $event, 'dedupe_key' => $key, 'to_phone' => $phone, 'body' => $body, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);

        return $id ? (int) DB::table('whatsapp_messages')->where('dedupe_key', $key)->value('id') : null;
    }

    private function firstName(?string $name): string
    {
        $first = trim(explode(' ', trim((string) $name))[0]);

        return $first !== '' ? mb_convert_case($first, MB_CASE_TITLE) : 'cliente';
    }

    /**
     * Works the queue: due messages are claimed one by one, sent once, and tracked. Returns how many were attempted.
     */
    public function process(int $limit = 40): int
    {
        $this->recoverStuck();
        $ids = DB::table('whatsapp_messages')->where('status', 'queued')->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->orderBy('id')->limit($limit)->pluck('id');
        $attempted = 0;
        foreach ($ids as $id) {
            $attempted += $this->deliver($id) ? 1 : 0;
        }

        return $attempted;
    }

    /**
     * A message claimed long ago without an answer may or may not have been sent, so it is never sent again on its own.
     */
    private function recoverStuck(): void
    {
        DB::table('whatsapp_messages')->where('status', 'sending')->where('claimed_at', '<=', now()->subMinutes(5))->update(['status' => 'failed', 'error' => 'Resultado incerto: o envio foi iniciado e não houve confirmação. Confira com o cliente antes de reenviar.', 'updated_at' => now()]);
    }

    private function deliver(int $id): bool
    {
        $message = DB::table('whatsapp_messages')->find($id);
        if (! $message || $message->status !== 'queued') {
            return false;
        }
        if (now()->diffInHours($message->created_at, true) >= self::STALE_HOURS) {
            DB::table('whatsapp_messages')->where('id', $id)->where('status', 'queued')->update(['status' => 'skipped', 'error' => 'O aviso ficou velho demais para ser enviado.', 'updated_at' => now()]);

            return false;
        }
        $connection = DB::table('whatsapp_connections')->find($message->connection_id);
        if (! $connection || $connection->status !== 'connected' || ! $connection->notifications_enabled) {
            DB::table('whatsapp_messages')->where('id', $id)->where('status', 'queued')->update(['next_attempt_at' => now()->addMinute(), 'error' => 'Aguardando o WhatsApp da loja ficar conectado.', 'updated_at' => now()]);

            return false;
        }
        $limiter = 'whatsapp-send:'.$message->tenant_id;
        if (RateLimiter::tooManyAttempts($limiter, self::PER_MINUTE_PER_TENANT)) {
            return false;
        }
        $claimed = DB::table('whatsapp_messages')->where('id', $id)->where('status', 'queued')->update(['status' => 'sending', 'claimed_at' => now(), 'attempts' => $message->attempts + 1, 'updated_at' => now()]);
        if (! $claimed) {
            return false;
        }
        RateLimiter::hit($limiter, 60);
        try {
            $externalId = $this->evolution->sendText($connection->instance, $message->to_phone, $message->body);
            DB::table('whatsapp_messages')->where('id', $id)->update(['status' => 'sent', 'external_id' => $externalId, 'sent_at' => now(), 'error' => null, 'next_attempt_at' => null, 'updated_at' => now()]);
        } catch (RequestException $e) {
            $this->failed($message, $e->response->status());
        } catch (ConnectionException) {
            $this->failed($message, 0);
        } catch (Throwable $e) {
            report($e);
            $this->failed($message, 0);
        }

        return true;
    }

    /**
     * Client errors (a number that is not on WhatsApp, a rejected request) end the message. Server and network errors are retried.
     */
    private function failed(object $message, int $status): void
    {
        $attempts = $message->attempts + 1;
        if ($status >= 400 && $status < 500 && $status !== 429) {
            DB::table('whatsapp_messages')->where('id', $message->id)->update(['status' => 'failed', 'error' => $status === 400 || $status === 404 ? 'O WhatsApp recusou o envio. O número pode não ter WhatsApp.' : 'O servidor recusou o envio ('.$status.').', 'updated_at' => now()]);

            return;
        }
        if ($attempts >= self::MAX_ATTEMPTS) {
            DB::table('whatsapp_messages')->where('id', $message->id)->update(['status' => 'failed', 'error' => 'O servidor do WhatsApp não respondeu após '.self::MAX_ATTEMPTS.' tentativas.', 'updated_at' => now()]);

            return;
        }
        DB::table('whatsapp_messages')->where('id', $message->id)->update(['status' => 'queued', 'next_attempt_at' => now()->addSeconds(30 * (2 ** ($attempts - 1))), 'error' => 'Falha temporária no envio. Nova tentativa automática.', 'updated_at' => now()]);
    }

    /**
     * Applies a delivery receipt from the server. Receipts only move a message forward and unknown ids are ignored.
     */
    public function receipt(int $connectionId, string $externalId, string $serverStatus): void
    {
        $status = match (strtoupper($serverStatus)) {
            'DELIVERY_ACK', 'DELIVERED' => 'delivered',
            'READ', 'PLAYED' => 'read',
            'ERROR' => 'error',
            default => null,
        };
        if ($status === null) {
            return;
        }
        DB::transaction(function () use ($connectionId, $externalId, $status): void {
            $message = DB::table('whatsapp_messages')->where('connection_id', $connectionId)->where('external_id', $externalId)->lockForUpdate()->first();
            if (! $message) {
                return;
            }
            if ($status === 'error') {
                if ($message->status === 'sent') {
                    DB::table('whatsapp_messages')->where('id', $message->id)->update(['status' => 'failed', 'error' => 'O WhatsApp informou erro na entrega.', 'updated_at' => now()]);
                }

                return;
            }
            if (($message->status === 'sent' || isset(self::RANK[$message->status])) && self::RANK[$status] > self::RANK[$message->status]) {
                $update = ['status' => $status, 'updated_at' => now()];
                if ($status === 'read' && ! $message->delivered_at) {
                    $update['delivered_at'] = now();
                }
                $update[$status === 'read' ? 'read_at' : 'delivered_at'] = now();
                DB::table('whatsapp_messages')->where('id', $message->id)->update($update);
            }
        });
    }

    /**
     * Puts a failed message back in the queue by hand.
     */
    public function retry(int $tenantId, int $id, ?int $userId): void
    {
        $changed = DB::table('whatsapp_messages')->where('tenant_id', $tenantId)->where('id', $id)->where('status', 'failed')->update(['status' => 'queued', 'attempts' => 0, 'next_attempt_at' => null, 'error' => null, 'created_at' => now(), 'updated_at' => now()]);
        abort_unless($changed, 409, 'Somente mensagens que falharam podem ser reenviadas.');
        Audit::record('whatsapp.message_retry', ['message_id' => $id, 'by' => $userId], $tenantId);
    }
}
