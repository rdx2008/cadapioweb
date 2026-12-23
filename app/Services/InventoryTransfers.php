<?php

namespace App\Services;

use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryTransfers
{
    public function __construct(private Inventory $inventory) {}

    public function record(object $user, array $data): int
    {
        $sourceId = (int) $data['source_store_id'];
        $destinationId = (int) $data['destination_store_id'];
        $reason = trim($data['reason']);
        $lines = [];
        foreach ($data['lines'] as $index => $line) {
            $quantity = $this->inventory->quantity($line['quantity'], 'lines.'.$index.'.quantity');
            if ($quantity < 1) {
                throw ValidationException::withMessages(['lines.'.$index.'.quantity' => 'Informe uma quantidade maior que zero.']);
            }
            $sourceItem = (int) $line['source_item_id'];
            $lines[$sourceItem] = ['source_item_id' => $sourceItem, 'destination_item_id' => (int) $line['destination_item_id'], 'quantity' => $quantity];
        }
        ksort($lines);
        $hash = hash('sha256', json_encode([$sourceId, $destinationId, $reason, array_values($lines)], JSON_THROW_ON_ERROR));
        $previous = DB::table('inventory_transfers')->where('request_key', $data['request_key'])->first();
        if ($previous) {
            abort_unless((int) $previous->tenant_id === (int) $user->tenant_id && (int) $previous->user_id === (int) $user->id
                && hash_equals($previous->request_hash, $hash), 409, 'Esta solicitação já foi usada com outros dados.');

            return (int) $previous->id;
        }

        $stores = DB::table('stores')->where('tenant_id', $user->tenant_id)->whereIn('id', [$sourceId, $destinationId])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_unless($stores->count() === 2, 404);
        $itemIds = array_merge(array_keys($lines), array_column($lines, 'destination_item_id'));
        $items = DB::table('inventory_items')->where('tenant_id', $user->tenant_id)->whereIn('id', $itemIds)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $transferId = DB::table('inventory_transfers')->insertGetId([
            'tenant_id' => $user->tenant_id, 'source_store_id' => $sourceId, 'destination_store_id' => $destinationId,
            'source_store_name' => $stores->get($sourceId)->name, 'destination_store_name' => $stores->get($destinationId)->name,
            'user_id' => $user->id, 'reason' => $reason, 'request_key' => $data['request_key'], 'request_hash' => $hash, 'created_at' => now(),
        ]);
        $totalCents = 0;
        foreach ($lines as $line) {
            $source = $items->get($line['source_item_id']);
            $destination = $items->get($line['destination_item_id']);
            $this->checkItems($source, $destination, $sourceId, $destinationId);
            $quantity = $line['quantity'];
            $movementReason = 'Transferência #'.$transferId;
            $outKey = (string) Str::uuid();
            $inKey = (string) Str::uuid();

            $this->inventory->move($source, $user, 'out', $quantity, $movementReason, $outKey);
            $out = DB::table('inventory_movements')->where('request_key', $outKey)->firstOrFail();
            abort_if($out->value_cents === null, 409, 'O custo da saída não pôde ser apurado.');
            $cost = (int) $out->value_cents;
            $this->inventory->move($destination, $user, 'in', $quantity, $movementReason, $inKey, entryValue: $cost);
            $inId = DB::table('inventory_movements')->where('request_key', $inKey)->value('id');

            DB::table('inventory_transfer_lines')->insert(['transfer_id' => $transferId, 'out_movement_id' => $out->id, 'in_movement_id' => $inId]);
            $totalCents += $cost;
        }
        Audit::record('inventory.transferred', ['transfer_id' => $transferId, 'source_store_id' => $sourceId,
            'destination_store_id' => $destinationId, 'lines' => count($lines), 'cost_cents' => $totalCents], $user->tenant_id);

        return $transferId;
    }

    private function checkItems(?object $source, ?object $destination, int $sourceId, int $destinationId): void
    {
        if (! $source || ! $destination || (int) $source->store_id !== $sourceId || (int) $destination->store_id !== $destinationId
            || ! $source->active || ! $destination->active || $source->unit !== $destination->unit) {
            throw ValidationException::withMessages(['lines' => 'Selecione insumos ativos nas lojas corretas e com a mesma unidade de medida.']);
        }
        if (($source->balance > 0 && $source->stock_value_cents === null) || ($destination->balance > 0 && $destination->stock_value_cents === null)) {
            throw ValidationException::withMessages(['lines' => 'Avalie o estoque com custo pendente antes de transferir '.$source->name.'.']);
        }
    }
}
