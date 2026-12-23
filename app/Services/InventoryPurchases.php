<?php

namespace App\Services;

use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryPurchases
{
    /** Allocate all cents by largest remainder, with stable item ordering. */
    private function allocate(int $amount, array $weights): array
    {
        $sum = array_sum($weights);
        if ($sum === 0) {
            $weights = array_fill(0, count($weights), 1);
            $sum = count($weights);
        }
        $shares = $remainders = [];
        foreach ($weights as $index => $weight) {
            $product = $amount * $weight;
            $shares[$index] = intdiv($product, $sum);
            $remainders[$index] = $product % $sum;
        }
        arsort($remainders, SORT_NUMERIC);
        $remaining = $amount - array_sum($shares);
        foreach ($remainders as $index => $remainder) {
            if ($remaining-- <= 0) {
                break;
            }
            $shares[$index]++;
        }
        ksort($shares);

        return $shares;
    }

    private function normalized(array $data): array
    {
        $inventory = app(Inventory::class);
        $lines = [];
        foreach ($data['lines'] as $index => $line) {
            $purchaseUnit = trim($line['purchase_unit'] ?? '');
            $factor = trim($line['stock_per_purchase_unit'] ?? '');
            if (empty($line['item_id']) && empty($line['quantity']) && ! isset($line['unit_price']) && $purchaseUnit === '' && $factor === '') {
                continue;
            }
            if (empty($line['item_id']) || ! isset($line['quantity'], $line['unit_price'])) {
                throw ValidationException::withMessages(['lines' => 'Selecione insumo, quantidade e preço por unidade em cada linha.']);
            }
            $purchaseQuantity = $inventory->quantity($line['quantity'], 'lines.'.$index.'.quantity');
            if ($purchaseQuantity < 1 || isset($lines[(int) $line['item_id']])) {
                throw ValidationException::withMessages(['lines' => 'Use quantidades positivas e uma linha por insumo.']);
            }
            $price = InventoryCosts::money($line['unit_price'], 'lines.'.$index.'.unit_price', 100000000);
            $quantity = $purchaseQuantity;
            $conversion = [];
            if ($purchaseUnit !== '' || $factor !== '') {
                $field = 'lines.'.$index.'.stock_per_purchase_unit';
                if ($purchaseUnit === '' || $factor === '') {
                    throw ValidationException::withMessages([$field => 'Informe a unidade de compra e quanto cada uma contém na unidade do estoque.']);
                }
                $stockPerPurchaseUnit = $inventory->quantity($factor, $field);
                $scaledStockQuantity = $purchaseQuantity * $stockPerPurchaseUnit;
                $quantity = intdiv($scaledStockQuantity, 1000);
                if ($quantity < 1 || $quantity > 999999999 || $scaledStockQuantity % 1000 !== 0) {
                    throw ValidationException::withMessages([$field => 'A conversão deve resultar em uma quantidade positiva de até 999999,999 no estoque, com no máximo três casas decimais.']);
                }
                $conversion = ['purchase_unit' => $purchaseUnit, 'purchase_quantity' => $purchaseQuantity, 'stock_per_purchase_unit' => $stockPerPurchaseUnit];
            }
            $lines[(int) $line['item_id']] = [
                'item_id' => (int) $line['item_id'],
                'quantity' => $quantity,
                'unit_price_cents' => $price,
                'subtotal_cents' => intdiv($purchaseQuantity * $price + 500, 1000),
            ] + $conversion;
        }
        if (! $lines) {
            throw ValidationException::withMessages(['lines' => 'Adicione pelo menos um insumo.']);
        }
        ksort($lines);
        $lines = array_values($lines);
        $subtotal = array_sum(array_column($lines, 'subtotal_cents'));
        $freight = InventoryCosts::money($data['freight'] ?? '0', 'freight');
        $discount = InventoryCosts::money($data['discount'] ?? '0', 'discount');
        if ($discount > $subtotal || $subtotal + $freight - $discount > 999999999) {
            throw ValidationException::withMessages(['discount' => 'O desconto não pode ultrapassar os produtos e o total deve ser até R$ 9.999.999,99.']);
        }
        $weights = array_column($lines, 'subtotal_cents');
        $freights = $this->allocate($freight, $weights);
        $discounts = $this->allocate($discount, $weights);
        foreach ($lines as $index => &$line) {
            $line['freight_cents'] = $freights[$index];
            $line['discount_cents'] = $discounts[$index];
            $line['total_cents'] = $line['subtotal_cents'] + $freights[$index] - $discounts[$index];
        }
        unset($line);

        return ['store_id' => (int) $data['store_id'], 'supplier_id' => (int) $data['supplier_id'], 'purchased_on' => $data['purchased_on'], 'reference' => trim($data['reference'] ?? '') ?: null,
            'notes' => trim($data['notes'] ?? '') ?: null, 'subtotal_cents' => $subtotal, 'freight_cents' => $freight, 'discount_cents' => $discount, 'total_cents' => $subtotal + $freight - $discount, 'lines' => $lines];
    }

    private function replay(string $key, string $hash, string $action, object $user, ?int $purchaseId): ?int
    {
        $event = DB::table('inventory_purchase_events')->join('inventory_purchases', 'inventory_purchases.id', '=', 'inventory_purchase_events.purchase_id')->where('request_key', $key)->select('inventory_purchase_events.*', 'inventory_purchases.tenant_id')->first();
        if (! $event) {
            return null;
        }
        abort_unless($event->tenant_id === $user->tenant_id && $event->user_id === $user->id && $event->action === $action && hash_equals($event->request_hash, $hash) && ($purchaseId === null || $purchaseId === $event->purchase_id), 409, 'Esta solicitação já foi utilizada com outros dados.');

        return $event->purchase_id;
    }

    private function event(int $id, object $user, string $action, string $key, string $hash, ?array $receipt = null): void
    {
        $purchase = DB::table('inventory_purchases')->find($id);
        $lines = DB::table('inventory_purchase_lines')->where('purchase_id', $id)->orderBy('id')->get();
        DB::table('inventory_purchase_events')->insert(['purchase_id' => $id, 'user_id' => $user->id, 'action' => $action, 'snapshot' => json_encode(['purchase' => $purchase, 'lines' => $lines, 'receipt' => $receipt], JSON_THROW_ON_ERROR), 'request_key' => $key, 'request_hash' => $hash, 'created_at' => now()]);
        Audit::record('inventory.purchase_'.$action, ['purchase_id' => $id, 'revision' => $purchase->revision, 'total_cents' => $purchase->total_cents, 'closed_received_cents' => $purchase->closed_received_cents], $user->tenant_id);
    }

    public static function payableAmount(object $purchase): int
    {
        return match ($purchase->status) {
            'received' => (int) $purchase->total_cents,
            'closed_partial' => (int) $purchase->closed_received_cents,
            default => 0,
        };
    }

    public function save(object $user, array $data, ?int $id = null): int
    {
        $payload = $this->normalized($data);
        $action = $id ? 'edited' : 'created';
        $hash = hash('sha256', json_encode([$id, (int) ($data['revision'] ?? 0), $payload], JSON_THROW_ON_ERROR));
        if ($previous = $this->replay($data['request_key'], $hash, $action, $user, $id)) {
            return $previous;
        }
        DB::table('stores')->where('tenant_id', $user->tenant_id)->where('id', $payload['store_id'])->lockForUpdate()->firstOrFail();
        $current = $id ? DB::table('inventory_purchases')->where('tenant_id', $user->tenant_id)->where('id', $id)->lockForUpdate()->firstOrFail() : null;
        if ($current) {
            abort_unless($current->status === 'draft' && $current->store_id === $payload['store_id'] && $current->revision === (int) $data['revision'], 409, 'A compra mudou ou já foi encerrada. Reabra a conferência atual.');
        }
        $supplier = DB::table('inventory_suppliers')->where('tenant_id', $user->tenant_id)->where('store_id', $payload['store_id'])->where('active', true)->where('id', $payload['supplier_id'])->first();
        if (! $supplier) {
            throw ValidationException::withMessages(['supplier_id' => 'Escolha um fornecedor ativo desta loja.']);
        }
        $items = DB::table('inventory_items')->where('tenant_id', $user->tenant_id)->where('store_id', $payload['store_id'])->where('active', true)->whereIn('id', array_column($payload['lines'], 'item_id'))->get()->keyBy('id');
        if ($items->count() !== count($payload['lines'])) {
            throw ValidationException::withMessages(['lines' => 'Escolha somente insumos ativos da loja desta compra.']);
        }
        $lines = $payload['lines'];
        unset($payload['lines']);
        $values = $payload + ['supplier_name' => $supplier->name, 'revision' => ($current?->revision ?? 0) + 1, 'updated_at' => now()];
        if ($id) {
            DB::table('inventory_purchases')->where('id', $id)->update($values);
            DB::table('inventory_purchase_lines')->where('purchase_id', $id)->delete();
        } else {
            $id = DB::table('inventory_purchases')->insertGetId($values + ['tenant_id' => $user->tenant_id, 'created_by' => $user->id, 'status' => 'draft', 'created_at' => now()]);
        }
        foreach ($lines as $line) {
            DB::table('inventory_purchase_lines')->insert($line + ['purchase_id' => $id, 'item_name' => $items[$line['item_id']]->name, 'unit' => $items[$line['item_id']]->unit]);
        }
        $this->event($id, $user, $action, $data['request_key'], $hash);

        return $id;
    }

    public function reviewHash(object $purchase, iterable $lines): string
    {
        $reviewLines = collect($lines)->map(function (object $line): array {
            $values = [$line->id, $line->item_id, $line->item_name, $line->unit, $line->quantity, $line->unit_price_cents, $line->subtotal_cents, $line->freight_cents, $line->discount_cents, $line->total_cents];
            if ($line->purchase_unit !== null) {
                array_push($values, $line->purchase_unit, $line->purchase_quantity, $line->stock_per_purchase_unit);
            }

            return $values;
        })->all();

        return hash('sha256', json_encode([$purchase->id, $purchase->tenant_id, $purchase->store_id, $purchase->supplier_id, $purchase->supplier_name, $purchase->status,
            $purchase->reference, $purchase->purchased_on, $purchase->notes, $purchase->total_cents, $purchase->revision, $reviewLines], JSON_THROW_ON_ERROR));
    }

    public function receiptLines(int $purchaseId): Collection
    {
        $lines = DB::table('inventory_purchase_lines')->where('purchase_id', $purchaseId)->orderBy('id')->get();
        $received = DB::table('inventory_movements')->whereIn('purchase_line_id', $lines->pluck('id'))->where('kind', 'in')
            ->groupBy('purchase_line_id')->selectRaw('purchase_line_id, SUM(quantity) AS quantity_received, SUM(value_cents) AS value_received_cents')
            ->get()->keyBy('purchase_line_id');

        return $lines->each(function (object $line) use ($received): void {
            $movement = $received->get($line->id);
            $line->quantity_received = (int) ($movement->quantity_received ?? 0);
            $line->value_received_cents = (int) ($movement->value_received_cents ?? 0);
            $line->quantity_pending = (int) $line->quantity - $line->quantity_received;
        });
    }

    public function receive(object $user, int $id, string $key, string $review, ?array $quantities = null): string
    {
        $inventory = app(Inventory::class);
        $entered = $quantities === null ? null : $this->normalizeReceipt($inventory, $quantities);
        $hash = $entered === null ? hash('sha256', $id.':'.$review)
            : hash('sha256', json_encode([$id, $review, $entered], JSON_THROW_ON_ERROR));
        if ($this->replay($key, $hash, 'received', $user, $id)) {
            return DB::table('inventory_purchases')->where('id', $id)->value('status');
        }
        $purchase = DB::table('inventory_purchases')->where('tenant_id', $user->tenant_id)->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless(in_array($purchase->status, ['draft', 'partial'], true), 409, 'Esta compra já foi recebida ou cancelada.');
        $lines = $this->receiptLines($id)->keyBy('id');
        abort_unless(hash_equals($this->reviewHash($purchase, $lines->values()), $review), 409, 'A compra mudou. Confira o saldo atual antes de receber.');

        $amounts = $entered ?? $lines->pluck('quantity_pending', 'id')->filter(fn (int $pending): bool => $pending > 0)->all();
        if ($amounts === []) {
            throw ValidationException::withMessages(['quantities' => 'Informe a quantidade recebida de pelo menos um insumo.']);
        }
        foreach ($amounts as $lineId => $quantity) {
            $line = $lines->get($lineId);
            if (! $line || $quantity > $line->quantity_pending) {
                throw ValidationException::withMessages(['quantities' => 'Use apenas os insumos desta compra e respeite o saldo pendente de cada linha.']);
            }
        }

        $selected = $lines->only(array_keys($amounts));
        $items = DB::table('inventory_items')->where('tenant_id', $user->tenant_id)->where('store_id', $purchase->store_id)
            ->whereIn('id', $selected->pluck('item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $receipt = [];
        foreach ($selected as $line) {
            $item = $items->get($line->item_id);
            if (! $item || ! $item->active || $item->unit !== $line->unit) {
                throw ValidationException::withMessages(['purchase' => 'Os insumos recebidos precisam estar ativos e na unidade original da compra.']);
            }
            $quantity = $amounts[$line->id];
            $newQuantity = $line->quantity_received + $quantity;
            $cumulativeValue = intdiv($line->total_cents * $newQuantity, $line->quantity);
            $value = $cumulativeValue - $line->value_received_cents;
            $inventory->move($item, $user, 'in', $quantity, 'Recebimento da compra #'.$id, (string) Str::uuid(), purchaseLineId: $line->id, entryValue: $value);
            $receipt[] = ['line_id' => $line->id, 'item_name' => $line->item_name, 'unit' => $line->unit, 'quantity' => $quantity, 'value_cents' => $value];
        }

        $completed = $lines->every(fn (object $line): bool => ($amounts[$line->id] ?? 0) === $line->quantity_pending);
        $status = $completed ? 'received' : 'partial';
        DB::table('inventory_purchases')->where('id', $id)->update([
            'status' => $status, 'received_by' => $completed ? $user->id : null,
            'received_at' => $completed ? now() : null, 'revision' => $purchase->revision + 1, 'updated_at' => now(),
        ]);
        $this->event($id, $user, 'received', $key, $hash, $receipt);

        return $status;
    }

    private function normalizeReceipt(Inventory $inventory, array $quantities): array
    {
        $normalized = [];
        foreach ($quantities as $lineId => $value) {
            if (! is_int($lineId) || $lineId < 1) {
                throw ValidationException::withMessages(['quantities' => 'Confira os itens desta compra.']);
            }
            $quantity = $value === null || trim($value) === '' ? 0 : $inventory->quantity($value, 'quantities.'.$lineId);
            if ($quantity > 0) {
                $normalized[$lineId] = $quantity;
            }
        }
        ksort($normalized);

        return $normalized;
    }

    public function closeRemainder(object $user, int $id, int $revision, string $reason, string $key): void
    {
        $reason = trim($reason);
        abort_if($reason === '', 422);
        $hash = hash('sha256', json_encode([$id, $revision, $reason], JSON_THROW_ON_ERROR));
        if ($this->replay($key, $hash, 'closed_partial', $user, $id)) {
            return;
        }

        $purchase = DB::table('inventory_purchases')->where('tenant_id', $user->tenant_id)
            ->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($purchase->status === 'partial' && $purchase->revision === $revision, 409,
            'Confira a situação e o saldo atual da compra antes de encerrar.');
        abort_if(DB::table('financial_accounts')->where('purchase_id', $id)->exists(), 409, 'Esta compra já tem uma conta financeira vinculada.');
        $lines = $this->receiptLines($id);
        abort_unless($lines->contains(fn (object $line): bool => $line->quantity_pending > 0)
            && $lines->contains(fn (object $line): bool => $line->quantity_received > 0), 409, 'Confira as quantidades registradas nesta compra.');
        $receivedCents = (int) $lines->sum('value_received_cents');
        abort_unless($receivedCents >= 0 && $receivedCents <= $purchase->total_cents, 409, 'Confira os custos registrados nesta compra.');

        DB::table('inventory_purchases')->where('id', $id)->update([
            'status' => 'closed_partial', 'revision' => $revision + 1,
            'remainder_closed_by' => $user->id, 'remainder_closed_at' => now(),
            'remainder_close_reason' => $reason, 'closed_received_cents' => $receivedCents, 'updated_at' => now(),
        ]);
        $this->event($id, $user, 'closed_partial', $key, $hash);
    }

    public function cancel(object $user, int $id, int $revision, string $reason, string $key): void
    {
        $reason = trim($reason);
        abort_if($reason === '', 422);
        $hash = hash('sha256', json_encode([$id, $revision, $reason], JSON_THROW_ON_ERROR));
        if ($this->replay($key, $hash, 'cancelled', $user, $id)) {
            return;
        }
        $purchase = DB::table('inventory_purchases')->where('tenant_id', $user->tenant_id)->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($purchase->status === 'draft' && $purchase->revision === $revision, 409, 'Esta compra mudou, foi recebida ou cancelada.');
        DB::table('inventory_purchases')->where('id', $id)->update(['status' => 'cancelled', 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'cancel_reason' => $reason, 'revision' => $revision + 1, 'updated_at' => now()]);
        $this->event($id, $user, 'cancelled', $key, $hash);
    }
}
