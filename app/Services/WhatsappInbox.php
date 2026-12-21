<?php

namespace App\Services;

use App\Support\Audit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Conversations with customers on a store WhatsApp number: inbound messages, human replies,
 * assignment, transfer, resolution and the customer request to stop automatic notices.
 */
class WhatsappInbox
{
    public const STATUS_LABELS = ['new' => 'Nova', 'open' => 'Em atendimento', 'resolved' => 'Resolvida'];

    public const REPLIES_PER_MINUTE = 30;

    private const STOP_WORDS = ['parar', 'pare', 'stop', 'sair', 'descadastrar', 'cancelar avisos', 'nao quero receber', 'não quero receber'];

    private const START_WORDS = ['voltar', 'reativar'];

    private const PLACEHOLDERS = ['imageMessage' => '[Imagem]', 'audioMessage' => '[Áudio]', 'videoMessage' => '[Vídeo]', 'documentMessage' => '[Documento]', 'stickerMessage' => '[Figurinha]', 'locationMessage' => '[Localização]', 'contactMessage' => '[Contato]', 'contactsArrayMessage' => '[Contatos]'];

    public function __construct(private EvolutionService $evolution) {}

    public static function isBlocked(int $tenantId, string $phone): bool
    {
        return DB::table('whatsapp_blocked_numbers')->where('tenant_id', $tenantId)->where('phone', $phone)->exists();
    }

    private static function plain(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{N} ]+/u', '', mb_strtolower(trim($text))) ?? '');
    }

    /**
     * Reads one record of a messages.upsert webhook. Anything that is not a one-to-one chat message is ignored.
     *
     * @param  array<string, mixed>  $record
     */
    public function ingest(object $connection, array $record): void
    {
        $jid = (string) data_get($record, 'key.remoteJid', '');
        $externalId = data_get($record, 'key.id');
        if (! str_ends_with($jid, '@s.whatsapp.net') || ! is_string($externalId) || $externalId === '') {
            return;
        }
        $phone = preg_replace('/\D+/', '', explode('@', $jid)[0]);
        if (! preg_match('/^[1-9]\d{9,14}$/', $phone)) {
            return;
        }
        $fromMe = (bool) data_get($record, 'key.fromMe', false);
        $type = (string) ($record['messageType'] ?? array_key_first((array) data_get($record, 'message', [])) ?? 'conversation');
        $text = data_get($record, 'message.conversation') ?? data_get($record, 'message.extendedTextMessage.text') ?? data_get($record, 'message.imageMessage.caption') ?? data_get($record, 'message.videoMessage.caption');
        $body = is_string($text) && trim($text) !== '' ? $text : (self::PLACEHOLDERS[$type] ?? '[Mensagem não suportada]');
        $body = mb_substr($body, 0, 4000);
        $name = ! $fromMe && is_string($record['pushName'] ?? null) ? mb_substr(trim($record['pushName']), 0, 120) : null;
        $conversation = $this->record($connection, $phone, $externalId, $fromMe ? 'out' : 'in', $body, $type === 'conversation' || $type === 'extendedTextMessage' ? 'text' : 'media', $name);
        if ($conversation && ! $fromMe) {
            $this->handleKeywords($connection, $conversation, $body);
        }
    }

    /**
     * Stores a message of the conversation once. Returns the conversation, or null when the message was already known.
     */
    private function record(object $connection, string $phone, string $externalId, string $direction, string $body, string $type, ?string $name): ?object
    {
        return DB::transaction(function () use ($connection, $phone, $externalId, $direction, $body, $type, $name): ?object {
            if ($direction === 'out' && ! DB::table('whatsapp_conversations')->where('connection_id', $connection->id)->where('phone', $phone)->exists()) {
                return null;
            }
            DB::table('whatsapp_conversations')->insertOrIgnore(['tenant_id' => $connection->tenant_id, 'store_id' => $connection->store_id, 'connection_id' => $connection->id, 'phone' => $phone, 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
            $conversation = DB::table('whatsapp_conversations')->where('connection_id', $connection->id)->where('phone', $phone)->lockForUpdate()->firstOrFail();
            if (DB::table('whatsapp_conversation_messages')->where('conversation_id', $conversation->id)->where('external_id', $externalId)->exists()) {
                return null;
            }
            DB::table('whatsapp_conversation_messages')->insert(['conversation_id' => $conversation->id, 'direction' => $direction, 'body' => $body, 'message_type' => $type, 'external_id' => $externalId, 'status' => $direction === 'out' ? 'sent' : null, 'created_at' => now(), 'updated_at' => now()]);
            $update = ['last_preview' => mb_substr($body, 0, 160), 'last_message_at' => now(), 'updated_at' => now()];
            if ($direction === 'in') {
                $update['unread_count'] = $conversation->unread_count + 1;
                $update['last_inbound_at'] = now();
                $update['contact_name'] = $name ?: $conversation->contact_name;
                if ($conversation->status === 'resolved') {
                    $update += ['status' => $conversation->assigned_user_id ? 'open' : 'new', 'resolved_at' => null];
                }
            }
            DB::table('whatsapp_conversations')->where('id', $conversation->id)->update($update);

            return DB::table('whatsapp_conversations')->find($conversation->id);
        });
    }

    /**
     * The customer can stop the automatic notices by writing PARAR and start them again with VOLTAR.
     */
    private function handleKeywords(object $connection, object $conversation, string $body): void
    {
        $plain = self::plain($body);
        if (in_array($plain, self::STOP_WORDS, true) && ! self::isBlocked($conversation->tenant_id, $conversation->phone)) {
            DB::table('whatsapp_blocked_numbers')->insertOrIgnore(['tenant_id' => $conversation->tenant_id, 'phone' => $conversation->phone, 'reason' => 'customer_request', 'created_at' => now()]);
            $this->system($conversation->id, 'O cliente pediu para parar os avisos automáticos. Nenhum aviso de pedido será enviado a este número.');
            $store = DB::table('stores')->where('id', $conversation->store_id)->value('name');
            $this->autoReply($conversation, 'Combinado! Você não receberá mais avisos automáticos de pedidos da '.$store.'. Se quiser voltar a receber, envie VOLTAR.');
            Audit::record('whatsapp.opt_out', ['conversation_id' => $conversation->id], $conversation->tenant_id);
        } elseif (in_array($plain, self::START_WORDS, true) && self::isBlocked($conversation->tenant_id, $conversation->phone)) {
            DB::table('whatsapp_blocked_numbers')->where('tenant_id', $conversation->tenant_id)->where('phone', $conversation->phone)->delete();
            $this->system($conversation->id, 'O cliente pediu para voltar a receber os avisos automáticos.');
            $this->autoReply($conversation, 'Pronto! Você voltou a receber os avisos dos seus pedidos.');
        }
    }

    private function autoReply(object $conversation, string $text): void
    {
        if (! app(SaasSubscriptions::class)->features((int) $conversation->tenant_id)['whatsapp_inbox']) {
            return;
        }
        try {
            $this->send($conversation, null, $text, null);
        } catch (ValidationException) {
            // The notice is kept in the history as failed; the customer choice is already recorded.
        }
    }

    private function system(int $conversationId, string $text): void
    {
        DB::table('whatsapp_conversation_messages')->insert(['conversation_id' => $conversationId, 'direction' => 'system', 'body' => $text, 'message_type' => 'text', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('whatsapp_conversations')->where('id', $conversationId)->update(['updated_at' => now()]);
    }

    /**
     * Sends a reply from an attendant. The client key makes a double click or a repeated request harmless.
     */
    public function reply(object $conversation, int $userId, string $text, ?string $clientKey): object
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 2000) {
            throw ValidationException::withMessages(['body' => 'Escreva uma mensagem de até 2000 caracteres.']);
        }
        if ($clientKey && ($existing = DB::table('whatsapp_conversation_messages')->where('conversation_id', $conversation->id)->where('client_key', $clientKey)->first())) {
            return $existing;
        }

        return $this->send($conversation, $userId, $text, $clientKey);
    }

    private function send(object $conversation, ?int $userId, string $text, ?string $clientKey): object
    {
        $connection = DB::table('whatsapp_connections')->find($conversation->connection_id);
        if (! $connection || $connection->status !== 'connected') {
            throw ValidationException::withMessages(['body' => 'O WhatsApp desta loja está desconectado. Reconecte antes de responder.']);
        }
        $limiter = 'whatsapp-reply:'.$conversation->tenant_id;
        if (RateLimiter::tooManyAttempts($limiter, self::REPLIES_PER_MINUTE)) {
            throw ValidationException::withMessages(['body' => 'Muitas mensagens em pouco tempo. Aguarde um instante e envie de novo.']);
        }
        RateLimiter::hit($limiter, 60);
        $id = DB::table('whatsapp_conversation_messages')->insertGetId(['conversation_id' => $conversation->id, 'direction' => 'out', 'body' => $text, 'message_type' => 'text', 'client_key' => $clientKey, 'status' => 'sending', 'author_user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);

        return $this->deliver($conversation, $id, $connection);
    }

    private function deliver(object $conversation, int $messageId, object $connection): object
    {
        $message = DB::table('whatsapp_conversation_messages')->find($messageId);
        try {
            $externalId = $this->evolution->sendText($connection->instance, $conversation->phone, $message->body);
            DB::transaction(function () use ($conversation, $messageId, $externalId, $message): void {
                if ($externalId) {
                    DB::table('whatsapp_conversation_messages')->where('conversation_id', $conversation->id)->where('external_id', $externalId)->where('id', '!=', $messageId)->delete();
                }
                DB::table('whatsapp_conversation_messages')->where('id', $messageId)->update(['status' => 'sent', 'external_id' => $externalId, 'error' => null, 'updated_at' => now()]);
                $update = ['last_preview' => mb_substr($message->body, 0, 160), 'last_message_at' => now(), 'updated_at' => now()];
                if ($message->author_user_id) {
                    $current = DB::table('whatsapp_conversations')->where('id', $conversation->id)->lockForUpdate()->first();
                    $update += ['status' => $current->status === 'resolved' ? 'resolved' : 'open', 'assigned_user_id' => $current->assigned_user_id ?? $message->author_user_id, 'unread_count' => 0];
                }
                DB::table('whatsapp_conversations')->where('id', $conversation->id)->update($update);
            });
        } catch (RequestException $e) {
            $this->markFailed($messageId, $e->response->status() >= 400 && $e->response->status() < 500 ? 'O WhatsApp recusou o envio. O número pode não ter WhatsApp.' : 'O servidor do WhatsApp falhou. Tente reenviar.');
        } catch (ConnectionException) {
            $this->markFailed($messageId, 'O servidor do WhatsApp não respondeu. O envio pode ou não ter ocorrido; confira com o cliente antes de reenviar.');
        } catch (Throwable $e) {
            report($e);
            $this->markFailed($messageId, 'Não foi possível enviar a mensagem.');
        }

        return DB::table('whatsapp_conversation_messages')->find($messageId);
    }

    private function markFailed(int $messageId, string $error): void
    {
        DB::table('whatsapp_conversation_messages')->where('id', $messageId)->update(['status' => 'failed', 'error' => $error, 'updated_at' => now()]);
    }

    /**
     * Sends a failed reply again by hand.
     */
    public function retry(object $conversation, int $messageId): object
    {
        $message = DB::table('whatsapp_conversation_messages')->where('conversation_id', $conversation->id)->where('id', $messageId)->where('direction', 'out')->where('status', 'failed')->first();
        abort_unless($message, 409, 'Somente mensagens que falharam podem ser reenviadas.');
        $connection = DB::table('whatsapp_connections')->find($conversation->connection_id);
        if (! $connection || $connection->status !== 'connected') {
            throw ValidationException::withMessages(['body' => 'O WhatsApp desta loja está desconectado. Reconecte antes de reenviar.']);
        }
        DB::table('whatsapp_conversation_messages')->where('id', $messageId)->update(['status' => 'sending', 'error' => null, 'updated_at' => now()]);

        return $this->deliver($conversation, $messageId, $connection);
    }

    /**
     * Delivery receipts also apply to replies sent from the inbox.
     */
    public function receipt(int $connectionId, string $externalId, string $serverStatus): void
    {
        $status = match (strtoupper($serverStatus)) {
            'DELIVERY_ACK', 'DELIVERED' => 'delivered',
            'READ', 'PLAYED' => 'read',
            default => null,
        };
        if ($status === null) {
            return;
        }
        $rank = ['sent' => 1, 'delivered' => 2, 'read' => 3];
        $message = DB::table('whatsapp_conversation_messages')->join('whatsapp_conversations', 'whatsapp_conversations.id', '=', 'whatsapp_conversation_messages.conversation_id')->where('whatsapp_conversations.connection_id', $connectionId)->where('whatsapp_conversation_messages.external_id', $externalId)->where('whatsapp_conversation_messages.direction', 'out')->select('whatsapp_conversation_messages.*')->first();
        if ($message && isset($rank[$message->status]) && $rank[$status] > $rank[$message->status]) {
            DB::table('whatsapp_conversation_messages')->where('id', $message->id)->update(['status' => $status, 'updated_at' => now()]);
        }
    }

    /**
     * Who can attend this conversation: the company owners and the operators with access to the store.
     *
     * @return Collection<int, object>
     */
    public function attendants(object $conversation): Collection
    {
        return DB::table('users')->where('tenant_id', $conversation->tenant_id)->where('access_enabled', true)->where(fn ($query) => $query->where('role', 'owner')->orWhere(fn ($staff) => $staff->where('role', 'staff')->where('staff_profile', 'operator')->whereIn('id', DB::table('user_store_access')->where('store_id', $conversation->store_id)->where('tenant_id', $conversation->tenant_id)->select('user_id'))))->orderBy('name')->get(['id', 'name', 'role']);
    }

    /**
     * Gives the conversation to an attendant, whether taking it or transferring it.
     */
    public function assign(object $conversation, object $actor, int $targetId): void
    {
        $target = $this->attendants($conversation)->firstWhere('id', $targetId);
        if (! $target) {
            throw ValidationException::withMessages(['user_id' => 'Este usuário não pode atender esta loja.']);
        }
        DB::transaction(function () use ($conversation, $actor, $target): void {
            $current = DB::table('whatsapp_conversations')->where('id', $conversation->id)->lockForUpdate()->firstOrFail();
            $from = $current->assigned_user_id ? DB::table('users')->where('id', $current->assigned_user_id)->value('name') : null;
            $text = $target->id === $actor->id ? ($from && $current->assigned_user_id !== $actor->id ? $actor->name.' assumiu o atendimento de '.$from.'.' : $actor->name.' assumiu o atendimento.') : $actor->name.' transferiu o atendimento'.($from ? ' de '.$from : '').' para '.$target->name.'.';
            DB::table('whatsapp_conversations')->where('id', $conversation->id)->update(['assigned_user_id' => $target->id, 'status' => $current->status === 'resolved' ? 'resolved' : 'open', 'updated_at' => now()]);
            $this->system($conversation->id, $text);
            Audit::record('whatsapp.conversation_assigned', ['conversation_id' => $conversation->id, 'to' => $target->id], $conversation->tenant_id);
        });
    }

    public function resolve(object $conversation, object $actor): void
    {
        DB::table('whatsapp_conversations')->where('id', $conversation->id)->update(['status' => 'resolved', 'resolved_at' => now(), 'unread_count' => 0, 'updated_at' => now()]);
        $this->system($conversation->id, $actor->name.' marcou o atendimento como resolvido.');
    }

    public function reopen(object $conversation, object $actor): void
    {
        DB::table('whatsapp_conversations')->where('id', $conversation->id)->update(['status' => $conversation->assigned_user_id ? 'open' : 'new', 'resolved_at' => null, 'updated_at' => now()]);
        $this->system($conversation->id, $actor->name.' reabriu o atendimento.');
    }

    public function markRead(object $conversation): void
    {
        if ($conversation->unread_count > 0) {
            DB::table('whatsapp_conversations')->where('id', $conversation->id)->update(['unread_count' => 0]);
        }
    }

    /**
     * Recent orders of the same customer in this store, found by the phone number.
     *
     * @return Collection<int, object>
     */
    public function orders(object $conversation): Collection
    {
        return DB::table('orders')->where('tenant_id', $conversation->tenant_id)->where('store_id', $conversation->store_id)->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', ''), '+', '') like ?", ['%'.substr($conversation->phone, -8).'%'])->orderByDesc('id')->limit(20)->get()
            ->filter(fn (object $order) => ($phone = WhatsappNotifications::normalizePhone($order->phone)) !== null && WhatsappConnections::samePhone($phone, $conversation->phone))->take(5)->values();
    }
}
