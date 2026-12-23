<?php

namespace App\Http\Controllers;

use App\Services\CampaignDelivery;
use App\Services\EvolutionService;
use App\Services\WhatsappConnections;
use App\Services\WhatsappInbox;
use App\Services\WhatsappNotifications;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WhatsappController extends Controller
{
    public function __construct(private WhatsappConnections $connections) {}

    private function owned(Request $request, int $id): object
    {
        return $this->connections->find($request->user()->tenant_id, $id);
    }

    /**
     * Only a PNG data URI from the server is ever placed in the page.
     *
     * @param  array<string, mixed>  $result
     */
    private function validQr(array $result): ?string
    {
        $qr = $result['base64'] ?? $result['qrcode']['base64'] ?? null;

        return is_string($qr) && preg_match('/^data:image\/png;base64,[A-Za-z0-9+\/=]+$/', $qr) ? $qr : null;
    }

    private function freshQr(object $connection, EvolutionService $service): ?string
    {
        try {
            return $this->validQr($service->connect($connection));
        } catch (ConnectionException|RequestException|ValidationException) {
            return null;
        }
    }

    public function connect(Request $r, EvolutionService $service)
    {
        $d = $r->validate(['store_id' => 'required|integer', 'phone' => 'required|regex:/^[1-9][0-9]{9,14}$/', 'mode' => 'required|in:qr,waba']);
        $tenant = auth()->user()->tenant_id;
        $store = DB::table('stores')->where('tenant_id', $tenant)->where('id', $d['store_id'])->firstOrFail();
        $id = DB::transaction(function () use ($tenant, $store, $d) {
            DB::table('stores')->where('id', $store->id)->lockForUpdate()->first();
            $old = DB::table('whatsapp_connections')->where('store_id', $store->id)->lockForUpdate()->first();
            if ($old) {
                if ($old->phone !== $d['phone'] || $old->mode !== $d['mode']) {
                    abort_unless($old->mode === 'qr' && $d['mode'] === 'qr', 422, 'Para trocar o modo, encerre a conexão pelo suporte.');
                    abort_unless(in_array($old->status, ['pending', 'disconnected', 'number_mismatch'], true), 422, 'Desconecte a conexão atual antes de trocar o número.');
                    if ($old->status === 'number_mismatch') {
                        $this->connections->disconnect($old, auth()->id());
                    }
                    DB::table('whatsapp_connections')->where('id', $old->id)->update(['phone' => $d['phone'], 'status' => 'pending', 'connected_phone' => null, 'profile_name' => null, 'connected_at' => null, 'last_error' => null, 'updated_at' => now()]);
                }

                return $old->id;
            }

            return DB::table('whatsapp_connections')->insertGetId(['tenant_id' => $tenant, 'store_id' => $store->id, 'phone' => $d['phone'], 'mode' => $d['mode'], 'instance' => 'tenant-'.$tenant.'-'.Str::uuid(), 'secret' => Crypt::encryptString(Str::random(64)), 'created_at' => now(), 'updated_at' => now()]);
        });
        $c = DB::table('whatsapp_connections')->find($id);
        if ($c->mode === 'waba') {
            return back()->with('success', 'Solicitação WABA registrada. Ativação depende de onboarding Meta e homologação; não está conectada.');
        }
        if ($c->status === 'connected') {
            return redirect()->route('whatsapp.show', $c->id)->with('success', 'Esta loja já está conectada.');
        }
        try {
            $result = $service->connect($c);
        } catch (ConnectionException|RequestException $e) {
            return back()->withErrors(['whatsapp' => 'Evolution não respondeu de forma válida. Verifique o servidor no admin e tente novamente; nenhuma conexão foi confirmada.']);
        }
        if (! in_array($c->status, ['connected', 'number_mismatch'], true)) {
            DB::table('whatsapp_connections')->where('id', $c->id)->update(['status' => 'connecting', 'updated_at' => now()]);
            $c = DB::table('whatsapp_connections')->find($id);
        }

        return view('whatsapp', ['connection' => $c, 'qr' => $this->validQr($result), 'events' => $this->connections->events($c->id)]);
    }

    public function show(Request $request, int $id, EvolutionService $service): View
    {
        $connection = $this->connections->refresh($this->owned($request, $id));
        $qr = $connection->mode === 'qr' && in_array($connection->status, ['pending', 'connecting', 'disconnected'], true) ? $this->freshQr($connection, $service) : null;
        if ($qr && in_array($connection->status, ['pending', 'disconnected'], true)) {
            DB::table('whatsapp_connections')->where('id', $id)->update(['status' => 'connecting', 'updated_at' => now()]);
            $connection = DB::table('whatsapp_connections')->find($id);
        }

        return view('whatsapp', ['connection' => $connection, 'qr' => $qr, 'events' => $this->connections->events($id)]);
    }

    public function qr(Request $request, int $id, EvolutionService $service): JsonResponse
    {
        $connection = $this->owned($request, $id);
        abort_unless($connection->mode === 'qr', 404);
        $qr = in_array($connection->status, ['connected', 'number_mismatch'], true) ? null : $this->freshQr($connection, $service);

        return response()->json(['status' => $connection->status, 'qr' => $qr]);
    }

    public function refresh(Request $request, int $id): JsonResponse
    {
        $connection = $this->connections->refresh($this->owned($request, $id));

        return response()->json(['status' => $connection->status, 'label' => WhatsappConnections::label($connection->status), 'connected_phone' => $connection->connected_phone, 'error' => $connection->last_error]);
    }

    public function disconnect(Request $request, int $id): RedirectResponse
    {
        $request->validate(['confirmation' => 'accepted']);
        $this->connections->disconnect($this->owned($request, $id), $request->user()->id);

        return redirect('/dashboard#whatsapp')->with('success', 'WhatsApp desconectado. Para voltar a usar este número, conecte novamente e leia o QR Code.');
    }

    /**
     * Inbound messages arrive as one record or a list. Only text chats of the connected number are stored.
     */
    private function inbound(object $connection, mixed $data): void
    {
        $records = is_array($data) ? (array_is_list($data) ? $data : [$data]) : [];
        foreach ($records as $record) {
            if (is_array($record)) {
                app(WhatsappInbox::class)->ingest($connection, $record);
            }
        }
    }

    /**
     * Delivery receipts arrive as one record or a list, with the message id under different names by version.
     */
    private function receipts(int $connectionId, mixed $data): void
    {
        $records = is_array($data) ? (array_is_list($data) ? $data : [$data]) : [];
        foreach ($records as $record) {
            $externalId = data_get($record, 'keyId') ?? data_get($record, 'key.id') ?? data_get($record, 'messageId');
            $status = data_get($record, 'status');
            if (is_string($externalId) && $externalId !== '' && is_string($status)) {
                app(WhatsappNotifications::class)->receipt($connectionId, $externalId, $status);
                app(CampaignDelivery::class)->receipt($connectionId, $externalId, $status);
                app(WhatsappInbox::class)->receipt($connectionId, $externalId, $status);
            }
        }
    }

    public function webhook(Request $r, int $id)
    {
        $c = DB::table('whatsapp_connections')->find($id);
        abort_unless($c && is_string($r->header('x-webhook-token')) && hash_equals(Crypt::decryptString($c->secret), $r->header('x-webhook-token')), 403);
        abort_unless($r->input('instance') === $c->instance, 403);
        $event = strtolower(str_replace('_', '.', (string) $r->input('event')));
        $state = $r->input('data.state');
        if (in_array($state, ['open', 'close', 'connecting'], true) && ($event === '' || $event === 'connection.update')) {
            $this->connections->applyState($id, $state, 'webhook');
        } elseif ($event === 'messages.update') {
            $this->receipts($id, $r->input('data'));
        } elseif ($event === 'messages.upsert') {
            $this->inbound($c, $r->input('data'));
        } elseif ($event === 'qrcode.updated') {
            DB::table('whatsapp_connections')->where('id', $id)->update(['last_event_at' => now()] + (in_array($c->status, ['pending', 'disconnected'], true) ? ['status' => 'connecting'] : []));
        }

        return response()->json(['received' => true]);
    }
}
