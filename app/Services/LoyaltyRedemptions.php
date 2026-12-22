<?php

namespace App\Services;

use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoyaltyRedemptions
{
    public const CODE_RULE = 'nullable|string|regex:/\AP[A-Z0-9]{24}\z/i';

    public function offered(object $store): bool
    {
        return (DB::table('customer_loyalty_rules')->where('store_id', $store->id)
            ->whereNull('ends_at')->where('redeem_cents_per_point', '>', 0)->exists()
            || DB::table('customer_loyalty_redemptions')->where('store_id', $store->id)
                ->whereNull('order_id')->where('expires_at', '>', now())->exists())
            && app(SaasSubscriptions::class)->features((int) $store->tenant_id)['customers'];
    }

    public function available(int $storeId, string $identity): Builder
    {
        $used = DB::table('customer_loyalty_allocations as allocation')
            ->join('customer_loyalty_redemptions as redemption', 'redemption.id', '=', 'allocation.redemption_id')
            ->join('orders as purchase', 'purchase.id', '=', 'redemption.order_id')
            ->whereColumn('allocation.credit_id', 'credit.id')
            ->where('purchase.status', '!=', 'cancelled')
            ->selectRaw('COALESCE(SUM(allocation.points), 0)');
        $credits = DB::table('customer_loyalty_credits as credit')
            ->join('orders as origin', 'origin.id', '=', 'credit.order_id')
            ->where('credit.store_id', $storeId)->where('credit.customer_key', $identity)
            ->where('origin.status', 'completed')->where('origin.payment_status', 'paid')
            ->where('credit.expires_at', '>', now())->select('credit.id', 'credit.expires_at')
            ->selectRaw('credit.points - ('.$used->toSql().') as remaining', $used->getBindings());

        return DB::query()->fromSub($credits, 'available')->where('remaining', '>', 0);
    }

    public function issue(object $store, string $identity, int $points): string
    {
        return DB::transaction(function () use ($store, $identity, $points): string {
            DB::table('stores')->where('id', $store->id)->lockForUpdate()->firstOrFail();
            $value = (int) DB::table('customer_loyalty_rules')->where('store_id', $store->id)
                ->whereNull('ends_at')->value('redeem_cents_per_point');
            $discount = $points * $value;
            if ($value < 1 || $points > $this->available($store->id, $identity)->sum('remaining') || $discount > 100000000) {
                throw ValidationException::withMessages(['points' => 'Confira o saldo de pontos e o valor de resgate configurado para a loja.']);
            }
            $code = 'P'.strtoupper(Str::random(24));
            DB::table('customer_loyalty_redemptions')->insert(['store_id' => $store->id,
                'customer_key' => $identity, 'code_hash' => hash('sha256', $code), 'points' => $points,
                'discount_cents' => $discount, 'expires_at' => now()->addDay(), 'created_at' => now()]);

            Audit::record('crm.loyalty_code_issued', ['store_id' => $store->id, 'points' => $points, 'discount_cents' => $discount], $store->tenant_id);

            return $code;
        });
    }

    public function quote(object $store, array $draft, int $subtotal, int $fee, bool $hasPromotion): array
    {
        $code = $draft['loyalty_code'] ?? null;
        if (! $code) {
            return [];
        }
        if (! app(SaasSubscriptions::class)->features((int) $store->tenant_id)['customers']
            || ! empty($draft['coupon_code']) || $hasPromotion) {
            $this->reject('O resgate exige fidelidade habilitada e um pedido sem cupom ou item promocional.');
        }
        $phone = preg_replace('/[ +().\-\t\r\n\x{00A0}]/u', '', $draft['phone'] ?? '');
        if (in_array(strlen((string) $phone), [12, 13], true) && str_starts_with($phone, '55')) {
            $phone = substr($phone, 2);
        }
        $identity = $store->tenant_id.':'.$phone;
        $redemption = DB::table('customer_loyalty_redemptions')->where('store_id', $store->id)
            ->where('code_hash', hash('sha256', strtoupper($code)))->where('customer_key', $identity)
            ->whereNull('order_id')->where('expires_at', '>', now())->first();

        if (! $redemption || $this->available($store->id, $identity)->sum('remaining') < $redemption->points) {
            $this->reject('Código de fidelidade indisponível. Confira o código e o telefone informado à loja.');
        }
        if ($redemption->discount_cents > $subtotal || $subtotal + $fee - $redemption->discount_cents < 1) {
            $this->reject('Aumente o valor em produtos para usar este resgate. O total do pedido precisa ser positivo.');
        }

        return ['loyalty_id' => $redemption->id, 'loyalty_points' => $redemption->points, 'discount_cents' => $redemption->discount_cents];
    }

    /**
     * Called inside checkout after locking the store and recalculating the quote.
     */
    public function redeem(array $quote, int $orderId): void
    {
        if (! isset($quote['loyalty_id'])) {
            return;
        }
        $redemption = DB::table('customer_loyalty_redemptions')->where('id', $quote['loyalty_id'])
            ->whereNull('order_id')->where('expires_at', '>', now())->lockForUpdate()->first();
        if (! $redemption) {
            $this->reject('Este código de fidelidade já foi usado ou expirou.');
        }
        $left = (int) $redemption->points;
        $allocations = [];
        foreach ($this->available($redemption->store_id, $redemption->customer_key)->orderBy('expires_at')->orderBy('id')->cursor() as $credit) {
            $points = min($left, (int) $credit->remaining);
            $allocations[] = ['credit_id' => $credit->id, 'redemption_id' => $redemption->id, 'points' => $points];
            $left -= $points;
            if ($left === 0) {
                break;
            }
        }
        if ($left !== 0) {
            $this->reject('O saldo de fidelidade mudou. Revise o pedido antes de confirmar.');
        }
        foreach (array_chunk($allocations, 200) as $batch) {
            DB::table('customer_loyalty_allocations')->insert($batch);
        }
        DB::table('customer_loyalty_redemptions')->where('id', $redemption->id)->update(['order_id' => $orderId]);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['loyalty_code' => $message]);
    }
}
