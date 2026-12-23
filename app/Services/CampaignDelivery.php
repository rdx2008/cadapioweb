<?php

namespace App\Services;

use App\Support\Audit;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

class CampaignDelivery
{
    public const LABELS = [
        'queued' => 'Na fila', 'sending' => 'Enviando', 'sent' => 'Aceita pelo servidor',
        'delivered' => 'Entrega confirmada', 'read' => 'Leitura confirmada',
        'failed' => 'Falhou', 'uncertain' => 'Envio incerto', 'skipped' => 'Descartada',
    ];

    private const RANK = ['failed' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    public function __construct(private EvolutionService $evolution, private CustomerCampaigns $campaigns) {}

    public function connection(object $store): ?object
    {
        return DB::table('whatsapp_connections')->where('store_id', $store->id)->where('tenant_id', $store->tenant_id)
            ->where('status', 'connected')->first();
    }

    public function enqueue(object $store, int $campaignId, Carbon $scheduledAt): int
    {
        if (! $this->hasPublicAddress()) {
            throw ValidationException::withMessages(['scheduled_for' => 'Configure o endereço público do cardápio antes de programar o envio.']);
        }

        return DB::transaction(function () use ($store, $campaignId, $scheduledAt): int {
            DB::table('stores')->where('id', $store->id)->lockForUpdate()->firstOrFail();
            $campaign = DB::table('customer_campaigns')->where('store_id', $store->id)->where('id', $campaignId)->lockForUpdate()->firstOrFail();
            abort_unless($campaign->status === 'active', 409);
            $connection = $this->connection($store);
            if (! $connection || ! $this->evolution->isConfigured()) {
                throw ValidationException::withMessages(['scheduled_for' => 'Conecte o WhatsApp desta loja antes de programar o envio.']);
            }
            $count = DB::table('customer_campaign_recipients')->where('campaign_id', $campaignId)
                ->whereNull('opened_at')->whereNull('delivery_status')->update([
                    'connection_id' => $connection->id, 'delivery_status' => 'queued', 'scheduled_at' => $scheduledAt,
                ]);
            Audit::record('crm.campaign_scheduled', ['campaign_id' => $campaignId, 'contacts' => $count,
                'scheduled_at' => $scheduledAt->toIso8601String()], $store->tenant_id);

            return $count;
        });
    }

    public function process(int $limit = 20): int
    {
        DB::table('customer_campaign_recipients')->where('delivery_status', 'sending')
            ->where('send_started_at', '<=', now()->subMinutes(5))->update([
                'delivery_status' => 'uncertain', 'delivery_issue' => 'Envio iniciado sem confirmação do servidor.',
            ]);
        DB::table('customer_campaign_receipts')->where('recorded_at', '<', now()->subMinutes(10))->delete();
        DB::table('customer_campaign_recipients')->where('delivery_status', 'queued')
            ->where('scheduled_at', '<=', now()->subDay())->update([
                'delivery_status' => 'skipped', 'delivery_issue' => 'O envio expirou após 24 horas na fila.',
            ]);
        if (! $this->evolution->isConfigured() || ! $this->hasPublicAddress()) {
            return 0;
        }
        $ready = DB::table('customer_campaign_recipients as recipient')
            ->join('customer_campaigns as campaign', 'campaign.id', '=', 'recipient.campaign_id')
            ->join('whatsapp_connections as connection', 'connection.id', '=', 'recipient.connection_id')
            ->where('connection.status', 'connected')
            ->where('recipient.delivery_status', 'queued')->where('recipient.scheduled_at', '<=', now())
            ->select('recipient.id', 'recipient.campaign_id', 'recipient.scheduled_at', 'campaign.store_id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY connection.tenant_id ORDER BY recipient.scheduled_at, recipient.id) AS send_rank');
        $candidates = DB::query()->fromSub($ready, 'ready')->orderBy('send_rank')
            ->orderBy('scheduled_at')->orderBy('id')->limit($limit * 5)->get();

        $attempts = 0;
        foreach ($candidates as $candidate) {
            $claimed = $this->claim($candidate);
            if ($claimed === null) {
                continue;
            }
            $this->deliver($claimed);
            if (++$attempts >= $limit) {
                break;
            }
        }

        return $attempts;
    }

    private function hasPublicAddress(): bool
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return ! app()->environment('production') || ($host && ! in_array(strtolower($host), ['localhost', '127.0.0.1', '[::1]'], true));
    }

    private function claim(object $candidate): ?object
    {
        return DB::transaction(function () use ($candidate): ?object {
            $store = DB::table('stores')->where('id', $candidate->store_id)->lockForUpdate()->firstOrFail();
            $campaign = DB::table('customer_campaigns')->where('id', $candidate->campaign_id)->lockForUpdate()->firstOrFail();
            $query = DB::table('customer_campaign_recipients')->where('id', $candidate->id);
            $recipient = (clone $query)->where('delivery_status', 'queued')->lockForUpdate()->first();
            if (! $recipient) {
                return null;
            }
            $issue = match (true) {
                $campaign->status !== 'active' => 'Campanha encerrada.',
                ! app(TenantState::class)->active($store->tenant_id) || ! app(SaasSubscriptions::class)->features((int) $store->tenant_id)['customers'] => 'Campanhas indisponíveis nesta empresa.',
                now()->gte(Carbon::parse($recipient->scheduled_at)->addDay()) => 'O envio expirou após 24 horas na fila.',
                ! $this->campaigns->mayContact($store, $recipient) => 'O cliente está sem autorização para receber ofertas.',
                $this->recentAttempt($store->id, $recipient->phone) => 'Já houve uma tentativa automática para este número nas últimas 24 horas.',
                default => null,
            };
            if ($issue) {
                $query->update(['delivery_status' => 'skipped', 'delivery_issue' => $issue]);

                return null;
            }
            $connection = $this->connection($store);
            if (! $connection || (int) $connection->id !== (int) $recipient->connection_id || ! $this->evolution->isConfigured()) {
                $query->update(['delivery_issue' => 'Aguardando a conexão de WhatsApp da loja.']);

                return null;
            }

            $limiter = 'whatsapp-send:'.$store->tenant_id;
            if (RateLimiter::tooManyAttempts($limiter, WhatsappNotifications::PER_MINUTE_PER_TENANT)) {
                return null;
            }
            $message = $this->campaigns->message($store, $campaign, $recipient);
            RateLimiter::hit($limiter, 60);
            $query->update(['delivery_status' => 'sending', 'send_started_at' => now(), 'delivery_issue' => null]);

            return (object) ['id' => $recipient->id, 'connection' => $connection, 'phone' => $recipient->phone, 'message' => $message];
        });
    }

    private function recentAttempt(int $storeId, string $phone): bool
    {
        return DB::table('customer_campaign_recipients as recipient')
            ->join('customer_campaigns as campaign', 'campaign.id', '=', 'recipient.campaign_id')
            ->where('campaign.store_id', $storeId)->where('recipient.phone', $phone)
            ->where('recipient.send_started_at', '>=', now()->subDay())->exists();
    }

    private function deliver(object $claimed): void
    {
        $query = DB::table('customer_campaign_recipients')->where('id', $claimed->id)->where('delivery_status', 'sending');
        try {
            $externalId = $this->evolution->sendText($claimed->connection->instance, $claimed->phone, $claimed->message);
        } catch (RequestException $exception) {
            $status = $exception->response->status();
            $rejected = $status >= 400 && $status < 500;
            $query->update(['delivery_status' => $rejected ? 'failed' : 'uncertain',
                'delivery_issue' => $rejected ? 'O servidor recusou o envio (HTTP '.$status.').' : 'O servidor não confirmou o envio.']);

            return;
        } catch (Throwable) {
            $query->update(['delivery_status' => 'uncertain', 'delivery_issue' => 'O servidor não confirmou o envio.']);

            return;
        }
        if (! $externalId || strlen($externalId) > 190) {
            $query->update(['delivery_status' => 'uncertain', 'delivery_issue' => 'O servidor não retornou um identificador da mensagem.']);

            return;
        }
        DB::transaction(function () use ($claimed, $externalId): void {
            DB::table('whatsapp_connections')->where('id', $claimed->connection->id)->lockForUpdate()->firstOrFail();
            $early = DB::table('customer_campaign_receipts')->where('connection_id', $claimed->connection->id)->where('external_id', $externalId);
            $status = $early->value('status') ?? 'sent';
            DB::table('customer_campaign_recipients')->where('id', $claimed->id)->whereIn('delivery_status', ['sending', 'uncertain'])
                ->update(['external_id' => $externalId, 'delivery_status' => $status, 'sent_at' => now(),
                    'delivery_issue' => $status === 'failed' ? 'O WhatsApp informou erro na entrega.' : null]);
            $early->delete();
        });
    }

    public function receipt(int $connectionId, string $externalId, string $serverStatus): void
    {
        $status = match (strtoupper($serverStatus)) {
            'DELIVERY_ACK', 'DELIVERED' => 'delivered',
            'READ', 'PLAYED' => 'read',
            'ERROR' => 'failed',
            default => null,
        };
        if (! $status || $externalId === '' || strlen($externalId) > 190) {
            return;
        }
        $match = DB::table('customer_campaign_recipients')->where('connection_id', $connectionId)
            ->where(fn ($query) => $query->where('external_id', $externalId)->orWhere('delivery_status', 'sending'));
        if (! $match->exists()) {
            return;
        }
        DB::transaction(function () use ($connectionId, $externalId, $status): void {
            DB::table('whatsapp_connections')->where('id', $connectionId)->lockForUpdate()->firstOrFail();
            $delivery = DB::table('customer_campaign_recipients')->where('connection_id', $connectionId)->where('external_id', $externalId);
            $current = $delivery->value('delivery_status');
            if ($current !== null) {
                if (($status === 'failed' && $current === 'sent') || self::RANK[$status] > (self::RANK[$current] ?? 0)) {
                    $delivery->update(['delivery_status' => $status,
                        'delivery_issue' => $status === 'failed' ? 'O WhatsApp informou erro na entrega.' : null]);
                }

                return;
            }
            if (! DB::table('customer_campaign_recipients')->where('connection_id', $connectionId)->where('delivery_status', 'sending')->exists()) {
                return;
            }
            $early = DB::table('customer_campaign_receipts')->where('connection_id', $connectionId)->where('external_id', $externalId)->value('status');
            if ($early === null || self::RANK[$status] > self::RANK[$early]) {
                DB::table('customer_campaign_receipts')->updateOrInsert(
                    ['connection_id' => $connectionId, 'external_id' => $externalId], ['status' => $status, 'recorded_at' => now()]);
            }
        });
    }
}
