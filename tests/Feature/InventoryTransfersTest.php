<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\BuildsPlatform;
use Tests\TestCase;

class InventoryTransfersTest extends TestCase
{
    use BuildsPlatform, RefreshDatabase;

    private function item(int $tenant, int $store, string $name, string $unit, int $balance, ?int $value): int
    {
        return DB::table('inventory_items')->insertGetId(['tenant_id' => $tenant, 'store_id' => $store,
            'name' => $name, 'name_key' => mb_strtolower($name), 'unit' => $unit, 'balance' => $balance,
            'stock_value_cents' => $value, 'active' => true]);
    }

    private function fixture(): array
    {
        $tenant = $this->tenant();
        $source = $this->store($tenant, 'origem');
        $destination = $this->store($tenant, 'destino');
        $this->actingAs($this->owner($tenant));
        $flourSource = $this->item($tenant, $source, 'Farinha', 'kg', 3000, 1000);
        $flourDestination = $this->item($tenant, $destination, 'Farinha branca', 'kg', 1000, 500);
        $milkSource = $this->item($tenant, $source, 'Leite', 'l', 1000, 251);
        $milkDestination = $this->item($tenant, $destination, 'Leite integral', 'l', 0, 0);
        $data = ['source_store_id' => $source, 'destination_store_id' => $destination, 'reason' => 'Reposição de insumos',
            'request_key' => (string) Str::uuid(), 'confirmed' => 1, 'lines' => [
                ['source_item_id' => $flourSource, 'destination_item_id' => $flourDestination, 'quantity' => '1,000'],
                ['source_item_id' => $milkSource, 'destination_item_id' => $milkDestination, 'quantity' => '1'],
            ]];

        return compact('tenant', 'source', 'destination', 'flourSource', 'flourDestination', 'milkSource', 'milkDestination', 'data');
    }

    public function test_transfer_preserves_value_and_is_recorded_once_across_both_stores(): void
    {
        $f = $this->fixture();
        $this->get(route('transfers.create', ['source_store_id' => $f['source'], 'destination_store_id' => $f['destination']]))
            ->assertOk()->assertSee('Farinha branca')->assertSee('Confirmar transferência');
        $this->post(route('transfers.save'), $f['data'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('transfers.save'), $f['data'])->assertRedirect()->assertSessionHasNoErrors();
        $altered = $f['data'];
        $altered['lines'][0]['quantity'] = '0,500';
        $this->post(route('transfers.save'), $altered)->assertConflict();

        $this->assertDatabaseCount('inventory_transfers', 1);
        $this->assertDatabaseCount('inventory_transfer_lines', 2);
        $this->assertDatabaseCount('inventory_movements', 4);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['flourSource'], 'balance' => 2000, 'stock_value_cents' => 667]);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['flourDestination'], 'balance' => 2000, 'stock_value_cents' => 833]);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['milkSource'], 'balance' => 0, 'stock_value_cents' => 0]);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['milkDestination'], 'balance' => 1000, 'stock_value_cents' => 251]);
        $this->assertDatabaseHas('inventory_movements', ['item_id' => $f['flourSource'], 'kind' => 'out', 'value_cents' => 333]);
        $this->assertDatabaseHas('inventory_movements', ['item_id' => $f['flourDestination'], 'kind' => 'in', 'value_cents' => 333]);
        $this->assertDatabaseHas('audit_events', ['tenant_id' => $f['tenant'], 'action' => 'inventory.transferred']);
        $this->assertDatabaseCount('cash_entries', 0);

        $id = DB::table('inventory_transfers')->value('id');
        $this->get(route('transfers.show', $id))->assertOk()->assertSee('R$ 5,84')->assertSee('Farinha branca');
        $this->get(route('transfers.index', ['store_id' => $f['destination']]))->assertOk()->assertSee('Loja origem');
        $this->actingAs($this->owner($this->tenant('outra')))->get(route('transfers.show', $id))->assertNotFound();
    }

    public function test_invalid_items_balances_and_costs_roll_back_the_whole_transfer(): void
    {
        $f = $this->fixture();
        $data = $f['data'];
        $data['lines'][1]['quantity'] = '2';
        $this->post(route('transfers.save'), $data)->assertSessionHasErrors('quantity');

        DB::table('inventory_items')->where('id', $f['milkDestination'])->update(['unit' => 'ml']);
        $this->post(route('transfers.save'), $f['data'])->assertSessionHasErrors('lines');
        DB::table('inventory_items')->where('id', $f['milkDestination'])->update(['unit' => 'l', 'balance' => 1000, 'stock_value_cents' => null]);
        $this->post(route('transfers.save'), $f['data'])->assertSessionHasErrors('lines');

        $foreign = $this->store($this->tenant('outra'), 'externa');
        $this->post(route('transfers.save'), array_replace($f['data'], ['destination_store_id' => $foreign]))->assertNotFound();
        $this->post(route('transfers.save'), array_replace($f['data'], ['destination_store_id' => $f['source']]))
            ->assertSessionHasErrors('destination_store_id');
        $this->assertDatabaseCount('inventory_transfers', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['flourSource'], 'balance' => 3000, 'stock_value_cents' => 1000]);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['flourDestination'], 'balance' => 1000, 'stock_value_cents' => 500]);
    }
}
