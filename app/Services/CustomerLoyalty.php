<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class CustomerLoyalty
{
    public function sync(BusinessIntelligence $bi): int
    {
        $identity = $bi->customerExpression();
        $candidates = DB::table('orders')
            ->join('customer_loyalty_rules as rules', 'rules.store_id', '=', 'orders.store_id')
            ->whereColumn('orders.created_at', '>=', 'rules.starts_at')
            ->where(fn ($query) => $query->whereNull('rules.ends_at')->orWhereColumn('orders.created_at', '<', 'rules.ends_at'))
            ->where('orders.status', 'completed')->where('orders.payment_status', 'paid')
            ->whereIn('orders.source', ['menu', 'pos'])->whereRaw("($identity) IS NOT NULL")
            ->whereRaw('orders.subtotal_cents - orders.discount_cents >= rules.cents_per_point')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('customer_loyalty_credits')
                ->whereColumn('order_id', 'orders.id'))
            ->select('orders.id as order_id', 'orders.store_id', 'orders.subtotal_cents', 'orders.discount_cents',
                'rules.id as rule_id', 'rules.cents_per_point', 'rules.valid_days')
            ->selectRaw("$identity as customer_key");
        $count = 0;
        $candidates->chunkById(200, function ($orders) use (&$count): void {
            $earned = now();
            $rows = $orders->map(fn ($order) => [
                'rule_id' => $order->rule_id,
                'store_id' => $order->store_id,
                'order_id' => $order->order_id,
                'customer_key' => $order->customer_key,
                'points' => intdiv($order->subtotal_cents - $order->discount_cents, $order->cents_per_point),
                'earned_at' => $earned,
                'expires_at' => $earned->copy()->addDays($order->valid_days),
            ])->all();
            $count += DB::table('customer_loyalty_credits')->insertOrIgnore($rows);
        }, 'orders.id', 'order_id');

        return $count;
    }

    public function credits(int $storeId, string $identity): Builder
    {
        return DB::table('customer_loyalty_credits as credit')->join('orders', 'credit.order_id', '=', 'orders.id')
            ->where('credit.store_id', $storeId)->where('credit.customer_key', $identity)
            ->select('credit.*', 'orders.status', 'orders.payment_status');
    }
}
