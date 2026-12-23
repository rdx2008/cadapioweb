<?php

namespace Tests\Feature;

use App\Services\Inventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\BuildsPlatform;
use Tests\TestCase;

class InventoryLossesTest extends TestCase
{
    use BuildsPlatform, RefreshDatabase;

    private function item(int $tenant, int $store, string $name, ?int $value): int
    {
        return DB::table('inventory_items')->insertGetId(['tenant_id' => $tenant, 'store_id' => $store,
            'name' => $name, 'name_key' => mb_strtolower($name), 'unit' => 'kg', 'balance' => 2000,
            'stock_value_cents' => $value, 'active' => true]);
    }

    private function loss(array $changes = []): array
    {
        return $changes + ['kind' => 'loss', 'loss_type' => 'expired', 'quantity' => '0,500',
            'reason' => '=descarte de embalagem vencida', 'request_key' => (string) Str::uuid(), 'confirmed' => 1];
    }

    public function test_reports_production_and_losses_separately_and_keeps_unknown_costs_visible(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 14:00:00', 'UTC'));
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $owner = $this->owner($tenant);
        $this->actingAs($owner);
        $item = $this->item($tenant, $store, 'Farinha', 1000);
        $unknownCost = $this->item($tenant, $store, 'Queijo', null);
        $loss = $this->loss();
        $this->post(route('inventory.move', $item), $loss)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('inventory.move', $item), $loss)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('inventory.move', $item), array_replace($loss, ['loss_type' => 'other']))->assertConflict();

        $this->post(route('inventory.move', $unknownCost), $this->loss(['loss_type' => 'damaged', 'reason' => 'Embalagem rasgada']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inventory_items', ['id' => $item, 'balance' => 1500, 'stock_value_cents' => 750]);
        $this->assertDatabaseHas('inventory_movements', ['item_id' => $item, 'kind' => 'out', 'loss_type' => 'expired', 'value_cents' => 250]);
        $this->assertDatabaseHas('inventory_movements', ['item_id' => $unknownCost, 'loss_type' => 'damaged', 'value_cents' => null]);
        $this->assertDatabaseCount('inventory_movements', 2);

        $order = $this->order($tenant, $store);
        DB::transaction(fn () => app(Inventory::class)->move(DB::table('inventory_items')->find($item),
            $owner, 'out', 500, 'Preparo do pedido', (string) Str::uuid(), orderId: $order));
        $this->post(route('inventory.move', $item), ['kind' => 'out', 'quantity' => '0,100',
            'reason' => 'Transferência de teste', 'request_key' => (string) Str::uuid(), 'confirmed' => 1])->assertSessionHasNoErrors();

        $period = ['store_id' => $store, 'start' => '2026-12-23', 'end' => '2026-12-23'];
        $response = $this->get(route('inventory.consumption', $period))->assertOk()
            ->assertSee('Validade vencida')->assertSee('Avaria ou quebra')->assertDontSee('Transferência de teste');
        $this->assertEquals(250, $response->viewData('production')->cost_cents);
        $this->assertEquals(250, $response->viewData('losses')->sum('cost_cents'));
        $this->assertEquals(1, $response->viewData('losses')->sum('unvalued'));
        $this->assertCount(3, $response->viewData('movements'));

        $csv = $this->get(route('inventory.consumption.export', $period))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=descarte", $csv);
        $this->assertStringContainsString('Produção', $csv);
        $this->assertStringNotContainsString('Transferência de teste', $csv);
        $this->get(route('inventory.index', ['store_id' => $store, 'item' => $item]))->assertOk()->assertSee('Perda · Validade vencida');
        $this->assertDatabaseCount('cash_entries', 0);

        $this->actingAs($this->owner($this->tenant('outra')));
        $this->get(route('inventory.consumption', $period))->assertNotFound();
        $this->get(route('inventory.consumption.export', $period))->assertNotFound();
    }

    public function test_loss_types_are_required_for_losses_and_forbidden_on_adjustments(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->actingAs($this->owner($tenant));
        $item = $this->item($tenant, $store, 'Farinha', 1000);
        $url = route('inventory.move', $item);
        $this->post($url, $this->loss(['loss_type' => null]))->assertSessionHasErrors('loss_type');
        $this->post($url, $this->loss(['loss_type' => 'custom']))->assertSessionHasErrors('loss_type');
        $this->post($url, $this->loss(['kind' => 'out']))->assertSessionHasErrors('loss_type');
        $this->post($url, $this->loss(['quantity' => '3']))->assertSessionHasErrors('quantity');
        $this->assertDatabaseCount('inventory_movements', 0);
    }
}
