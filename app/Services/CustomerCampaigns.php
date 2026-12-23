<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerCampaigns
{
    public const SEGMENTS = [
        'inactive' => 'Sem comprar há 60 dias ou mais',
        'returning' => 'Clientes recorrentes ativos',
        'new' => 'Clientes com uma compra recente',
        'all' => 'Todos os clientes autorizados',
    ];

    public const ATTRIBUTION_DAYS = 14;

    public function audience(object $store, string $segment): Builder
    {
        $bi = app(BusinessIntelligence::class);
        $identity = $bi->customerExpression();
        $digits = $bi->phoneDigitsExpression();
        $prefix = 'SUBSTR(TRIM(orders.phone), 1, 1)';
        $phone = "CASE WHEN $prefix <> '+' AND LENGTH($digits) IN (10,11) THEN '55' || $digits ELSE $digits END";
        $buyers = DB::table('orders')->where('store_id', $store->id)->where('tenant_id', $store->tenant_id)
            ->whereIn('source', ['menu', 'pos'])->where('status', 'completed')->where('payment_status', 'paid')
            ->whereRaw("($identity) IS NOT NULL")->groupByRaw($identity)->havingRaw("COUNT(DISTINCT ($phone)) = 1")
            ->selectRaw("$identity AS customer_key, COUNT(*) AS visits, MAX(created_at) AS last_purchase, MIN($phone) AS phone");
        $query = DB::query()->fromSub($buyers, 'buyers')->join('customer_contact_preferences as preferences', function ($join) use ($store): void {
            $join->on('preferences.customer_key', '=', 'buyers.customer_key')->where('preferences.store_id', '=', $store->id);
        })->where('preferences.whatsapp', 'allowed')->whereRaw('LENGTH(buyers.phone) BETWEEN 10 AND 15')
            ->whereRaw("SUBSTR(buyers.phone, 1, 1) <> '0'")
            ->whereNotExists(fn ($blocked) => $blocked->selectRaw('1')->from('whatsapp_blocked_numbers')
                ->where('tenant_id', $store->tenant_id)->whereColumn('whatsapp_blocked_numbers.phone', 'buyers.phone'))
            ->select('buyers.customer_key', 'buyers.phone');

        $cutoff = Carbon::today($store->timezone ?? 'America/Sao_Paulo')->subDays(60)->utc();

        return match ($segment) {
            'inactive' => $query->where('buyers.last_purchase', '<=', $cutoff),
            'returning' => $query->where('buyers.last_purchase', '>', $cutoff)->where('buyers.visits', '>', 1),
            'new' => $query->where('buyers.last_purchase', '>', $cutoff)->where('buyers.visits', 1),
            default => $query,
        };
    }

    public function mayContact(object $store, object $recipient): bool
    {
        return DB::table('customer_contact_preferences')->where('store_id', $store->id)
            ->where('customer_key', $recipient->customer_key)->where('whatsapp', 'allowed')->exists()
            && ! WhatsappInbox::isBlocked((int) $store->tenant_id, $recipient->phone);
    }

    public function message(object $store, object $campaign, object $recipient): string
    {
        $menu = route('menu.public', ['slug' => $store->slug, 'campanha' => $recipient->token]);
        $unsubscribe = route('campaigns.unsubscribe', ['token' => $recipient->token]);

        return $store->name."\n".$campaign->message."\n\nCardápio ".$menu."\nPara deixar de receber ofertas ".$unsubscribe;
    }

    public function contacted(Builder $recipients): Builder
    {
        return $recipients->whereRaw('COALESCE(recipient.opened_at, recipient.sent_at, recipient.send_started_at) IS NOT NULL');
    }

    public function recipient(string $token): Builder
    {
        return DB::table('customer_campaign_recipients as recipient')
            ->join('customer_campaigns as campaign', 'campaign.id', '=', 'recipient.campaign_id')
            ->where('recipient.token', $token);
    }

    public function attribute(object $store, int $orderId, ?string $token): void
    {
        if (! $token || ! Str::isUuid($token) || ! app(SaasSubscriptions::class)->features((int) $store->tenant_id)['customers']) {
            return;
        }
        $recipient = $this->recipient($token)->where('campaign.store_id', $store->id)
            ->where('campaign.status', 'active')->whereRaw('COALESCE(recipient.opened_at, recipient.sent_at, recipient.send_started_at) >= ?', [now()->subDays(self::ATTRIBUTION_DAYS)])
            ->select('recipient.*')->first();
        if ($recipient && app(Referrals::class)->identity($orderId) === $recipient->customer_key && $this->mayContact($store, $recipient)) {
            DB::table('orders')->where('id', $orderId)->where('store_id', $store->id)->update(['campaign_recipient_id' => $recipient->id]);
        }
    }
}
