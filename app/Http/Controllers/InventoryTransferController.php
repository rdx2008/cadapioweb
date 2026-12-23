<?php

namespace App\Http\Controllers;

use App\Services\Inventory;
use App\Services\InventoryTransfers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class InventoryTransferController extends Controller
{
    public function index(Request $request, Inventory $inventory): Response
    {
        $user = $inventory->member($request->user());
        $data = $request->validate(['store_id' => 'nullable|integer|min:1']);
        $stores = DB::table('stores')->where('tenant_id', $user->tenant_id)->orderBy('name')->get();
        $store = isset($data['store_id']) ? $stores->firstWhere('id', (int) $data['store_id']) : null;
        abort_if(isset($data['store_id']) && ! $store, 404);
        $transfers = DB::table('inventory_transfers')->where('tenant_id', $user->tenant_id)
            ->when($store, fn ($query) => $query->where(fn ($both) => $both->where('source_store_id', $store->id)
                ->orWhere('destination_store_id', $store->id)))
            ->orderByDesc('id')->paginate(20)->appends($data);

        return response()->view('inventory.transfers', compact('store', 'stores', 'transfers'))->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request, Inventory $inventory): Response
    {
        $user = $inventory->member($request->user());
        $data = $request->validate(['source_store_id' => 'nullable|integer|min:1',
            'destination_store_id' => 'nullable|integer|min:1|different:source_store_id']);
        $stores = DB::table('stores')->where('tenant_id', $user->tenant_id)->orderBy('name')->get();
        $sourceStore = isset($data['source_store_id']) ? $stores->firstWhere('id', (int) $data['source_store_id']) : null;
        $destinationStore = isset($data['destination_store_id']) ? $stores->firstWhere('id', (int) $data['destination_store_id']) : null;
        abort_if((isset($data['source_store_id']) && ! $sourceStore) || (isset($data['destination_store_id']) && ! $destinationStore), 404);
        $sourceItems = $destinationItems = collect();
        if ($sourceStore && $destinationStore) {
            $active = DB::table('inventory_items')->where('tenant_id', $user->tenant_id)->where('active', true)->orderBy('name');
            $sourceItems = (clone $active)->where('store_id', $sourceStore->id)->where('balance', '>', 0)->get();
            $destinationItems = $active->where('store_id', $destinationStore->id)->get();
        }

        return response()->view('inventory.transfer-form', compact('stores', 'sourceStore', 'destinationStore', 'sourceItems', 'destinationItems')
            + ['store' => $sourceStore])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, Inventory $inventory, InventoryTransfers $transfers): RedirectResponse
    {
        $data = $request->validate(['source_store_id' => 'required|integer|min:1', 'destination_store_id' => 'required|integer|min:1|different:source_store_id',
            'reason' => 'required|string|max:500', 'request_key' => 'required|uuid', 'confirmed' => 'accepted',
            'lines' => 'required|array|min:1|max:50', 'lines.*' => 'array:source_item_id,destination_item_id,quantity',
            'lines.*.source_item_id' => 'required|integer|min:1|distinct', 'lines.*.destination_item_id' => 'required|integer|min:1|distinct',
            'lines.*.quantity' => 'required|string|max:15']);
        $id = DB::transaction(function () use ($inventory, $transfers, $request, $data): int {
            $user = $inventory->member($request->user(), true);

            return $transfers->record($user, $data);
        }, 3);

        return redirect()->route('transfers.show', $id)->with('success', 'Transferência registrada. Os dois estoques foram atualizados.');
    }

    public function show(Request $request, int $id, Inventory $inventory): Response
    {
        $user = $inventory->member($request->user());
        $transfer = DB::table('inventory_transfers')->join('users', 'users.id', '=', 'inventory_transfers.user_id')
            ->where('inventory_transfers.tenant_id', $user->tenant_id)->where('inventory_transfers.id', $id)
            ->select('inventory_transfers.*', 'users.name as operator')->firstOrFail();
        $store = DB::table('stores')->where('tenant_id', $user->tenant_id)->where('id', $transfer->source_store_id)->firstOrFail();
        $lines = DB::table('inventory_transfer_lines as line')
            ->join('inventory_movements as outgoing', 'outgoing.id', '=', 'line.out_movement_id')
            ->join('inventory_movements as incoming', 'incoming.id', '=', 'line.in_movement_id')
            ->where('line.transfer_id', $id)->orderBy('line.id')
            ->get(['outgoing.item_name as source_name', 'incoming.item_name as destination_name', 'outgoing.item_id as source_item_id',
                'incoming.item_id as destination_item_id', 'outgoing.quantity', 'outgoing.unit', 'outgoing.value_cents',
                'outgoing.balance_after as source_balance', 'incoming.balance_after as destination_balance']);

        return response()->view('inventory.transfer', compact('store', 'transfer', 'lines'))->header('Cache-Control', 'private, no-store');
    }
}
