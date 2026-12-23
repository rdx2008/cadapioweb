<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CheckoutQuote
{
    public function __construct(private StoreAvailability $availability) {}

    public function calculate(object $store, array $draft, bool $pointOfSale = false, bool $lockStock = false): array
    {
        $this->require(app(TenantState::class)->active($store->tenant_id), 'Esta empresa não está recebendo novos pedidos.');
        $schedule = $pointOfSale ? ['scheduled_at' => null, 'prepare_at' => null, 'scheduled_timezone' => null] : app(OrderScheduling::class)->quote($store, $draft['scheduled_for'] ?? null);
        $this->require(! str_starts_with($draft['payment_method'] ?? '', 'online_') || ! $schedule['prepare_at'] || Carbon::parse($schedule['prepare_at'], 'UTC')->gte(now()->addMinutes(10)), 'Escolha um horário que permita pelo menos 10 minutos para o pagamento online antes do preparo.');
        $lines = [];
        $stockLines = [];
        $subtotal = 0;
        $promotions = $pointOfSale ? collect() : app(ProductPromotions::class)->active($store);
        $hasPromotion = false;
        $entries = $draft['cart_lines'] ?? collect($draft['items'])->map(fn ($quantity, $id) => ['product_id' => $id, 'quantity' => $quantity, 'variant_id' => $draft['variants'][$id] ?? null, 'choices' => $draft['choices'][$id] ?? []])->values()->all();
        $quantities = [];
        foreach ($entries as $entry) {
            $productId = $entry['product_id'];
            $quantity = $entry['quantity'];
            $this->require(ctype_digit((string) $productId) && (int) $productId > 0, 'Identificador de produto inválido.');
            if (! $quantity) {
                continue;
            }
            $quantities[$productId] = ($quantities[$productId] ?? 0) + $quantity;
            $this->require($quantities[$productId] <= 50, 'O limite é de 50 unidades do mesmo produto, somando suas combinações.');
            $product = DB::table('products')->where('tenant_id', $store->tenant_id)->where('store_id', $store->id)->where('id', $productId)->where('available', true)->first();
            $this->require($product !== null, 'Um produto não está mais disponível. Revise o carrinho.');
            $this->require($pointOfSale || app(ProductSaleHours::class)->isAvailable($product, $store), 'O horário de venda de '.$product->name.' encerrou ou ainda não começou. Revise o carrinho.');
            $groups = DB::table('option_groups')->where('product_id', $product->id)->when($product->product_type !== 'pizza', fn ($query) => $query->where('kind', '!=', 'border'))->orderBy('id')->get();
            $chosen = $entry['choices'] ?? [];
            $this->require(count(array_diff(array_map('strval', array_keys($chosen)), $groups->pluck('id')->map(fn ($id) => (string) $id)->all())) === 0, 'Grupo de adicionais inválido para este produto.');
            $options = [];
            $unit = (int) $product->price_cents;
            if ($product->uses_variants) {
                $variantId = $entry['variant_id'] ?? null;
                $variant = DB::table('product_variants')->where('product_id', $product->id)->where('id', $variantId)->where('available', true)->first();
                $this->require($variant !== null, 'Escolha uma variação disponível de '.$product->name.'.');
                $unit = (int) $variant->price_cents;
                if ($product->pizza_enabled) {
                    $pizza = app(PizzaPricing::class)->quote($product, $variant, $entry['flavors'] ?? []);
                    $unit = $pizza['price_cents'];
                }
                $options[] = ['group' => 'Variação', 'name' => $variant->name, 'price_cents' => $unit, 'kind' => 'variant'];
                if (isset($pizza)) {
                    $options[] = ['group' => 'Sabores (partes iguais)', 'name' => $pizza['description'], 'price_cents' => 0, 'kind' => 'description'];
                    $options[] = ['group' => 'Cálculo da pizza', 'name' => $pizza['rule'], 'price_cents' => 0, 'kind' => 'description'];
                    unset($pizza);
                }
            } else {
                $this->require(empty($entry['variant_id']), 'O modo de preço de '.$product->name.' mudou. Revise o carrinho.');
            }
            if (! $product->pizza_enabled) {
                $this->require(empty($entry['flavors']), 'O modo pizza mudou. Revise as escolhas deste produto.');
            }
            if ($promotion = $promotions->get($product->id)) {
                $original = $unit;
                $unit = ProductPromotions::price($unit, $promotion->basis_points);
                if ($unit < $original) {
                    $hasPromotion = true;
                    $options[] = ['group' => 'Promoção', 'name' => $promotion->name.' · '.number_format($promotion->basis_points / 100, 2, ',', '').'% no preço do produto, antes dos adicionais', 'price_cents' => 0, 'kind' => 'promotion', 'promotion_id' => $promotion->id, 'original_base_cents' => $original, 'discount_cents' => $original - $unit];
                }
            }
            if ($product->product_type === 'combo') {
                $this->require(! $product->uses_variants && ! $product->pizza_enabled, 'O combo está com configuração incompatível.');
                foreach (app(ComboCatalog::class)->quote($product, $entry['combo_choices'] ?? []) as $component) {
                    $unit += $component['price_cents'];
                    $options[] = $component;
                }
            } else {
                $this->require(empty($entry['combo_choices']), 'O tipo do produto mudou. Revise o combo.');
            }
            foreach ($groups as $group) {
                $ids = array_map('intval', $chosen[$group->id] ?? []);
                $this->require(count($ids) === count(array_unique($ids)), 'Um adicional não pode ser selecionado duas vezes.');
                $this->require(count($ids) >= $group->minimum && count($ids) <= $group->maximum, 'Confira as escolhas de '.$product->name.': '.$group->name.' exige de '.$group->minimum.' a '.$group->maximum.' opções.');
                $available = DB::table('product_options')->where('option_group_id', $group->id)->where('available', true)->whereIn('id', $ids)->orderBy('id')->get();
                $this->require($available->count() === count($ids), 'Adicional indisponível ou pertencente a outro produto.');
                foreach ($available as $option) {
                    $unit += $option->price_cents;
                    $options[] = ['group' => $group->name, 'name' => $option->name, 'price_cents' => (int) $option->price_cents];
                }
            }
            $reorderEntry = ['version' => 1, 'entry' => ['product_id' => (int) $product->id, 'quantity' => (int) $quantity, 'variant_id' => isset($entry['variant_id']) ? (int) $entry['variant_id'] : null,
                'choices' => $chosen, 'flavors' => array_values($entry['flavors'] ?? []), 'combo_choices' => $entry['combo_choices'] ?? []]];
            $lines[] = ['product_id' => (int) $product->id, 'name' => $product->name, 'quantity' => (int) $quantity, 'unit_cents' => $unit, 'options' => $options, 'kitchen_station' => $product->kitchen_station ?? null, 'reorder_entry' => json_encode($reorderEntry, JSON_THROW_ON_ERROR)];
            $stockLines[] = compact('product', 'entry');
            $subtotal += $unit * $quantity;
            $this->require(count($lines) <= 50 && $subtotal <= 100000000, 'O pedido excede o limite de 50 itens ou o valor máximo permitido.');
        }
        $this->require(count($lines) > 0, 'Selecione pelo menos um produto.');
        $this->require($pointOfSale || $subtotal >= $store->minimum_order_cents, 'O pedido mínimo em produtos é R$ '.number_format($store->minimum_order_cents / 100, 2, ',', '.').'.');
        $fee = 0;
        $zoneName = null;
        $deliveryAddress = null;
        if ($draft['mode'] === 'delivery') {
            $zone = app(DeliveryCoverage::class)->verify($store, $draft['address'], $draft['delivery_token'] ?? null);
            $this->require($zone !== null, 'Selecione uma região atendida pela loja.');
            $fee = (int) $zone->fee_cents;
            $zoneName = $zone->name;
            $deliveryAddress = $zone->resolved_address ?? $draft['address'];
            if (! empty($draft['address_complement'])) {
                $deliveryAddress .= ' · '.$draft['address_complement'];
            }
        }

        if ($hasPromotion && ! empty($draft['coupon_code'])) {
            throw ValidationException::withMessages(['coupon_code' => 'Promoções de produtos não acumulam com cupons. Remova o cupom ou os produtos promocionais.']);
        }
        $coupon = app(Coupons::class)->quote($store, $pointOfSale ? null : ($draft['coupon_code'] ?? null), $draft['phone'] ?? null, $subtotal, $fee);
        $discount = app(LoyaltyRedemptions::class)->quote($store, $draft, $subtotal, $fee, $hasPromotion) + $coupon;
        $total = $subtotal + $fee - $discount['discount_cents'];

        $stock = app(OrderInventory::class);
        $plan = $stock->snapshot($store, $stockLines);
        if (($store->inventory_reserve ?? false) && $plan !== null) {
            $stock->checkReservable($store, $plan, $lockStock);
        }

        return $schedule + app(CheckoutPayment::class)->quote($store, $draft, $total) + $discount + ['inventory_plan' => $plan, 'items' => $lines, 'subtotal_cents' => $subtotal, 'fee_cents' => $fee, 'total_cents' => $total, 'delivery_zone_name' => $zoneName, 'delivery_address' => $deliveryAddress];
    }

    public function fingerprint(array $quote): string
    {
        return hash('sha256', json_encode($quote, JSON_THROW_ON_ERROR));
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['cart' => $message]);
        }
    }
}
