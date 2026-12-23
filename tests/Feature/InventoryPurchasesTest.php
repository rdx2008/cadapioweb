<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\InventoryPurchases;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\BuildsPlatform;
use Tests\TestCase;

class InventoryPurchasesTest extends TestCase
{
    use BuildsPlatform, RefreshDatabase;

    private function fixture(): array
    {
        $tenant = $this->tenant();
        $owner = $this->owner($tenant);
        $store = $this->store($tenant);
        $this->actingAs($owner);
        $this->post('/inventory/suppliers', ['store_id' => $store, 'name' => 'Distribuidora', 'active' => 1])->assertSessionHasNoErrors();
        $supplier = DB::table('inventory_suppliers')->value('id');
        $items = [];
        foreach (['Farinha', 'Leite'] as $name) {
            $this->post('/inventory/items', ['store_id' => $store, 'name' => $name, 'unit' => 'kg', 'minimum' => '0', 'active' => 1])->assertSessionHasNoErrors();
            $items[] = DB::table('inventory_items')->where('name', $name)->value('id');
        }

        return compact('tenant', 'owner', 'store', 'supplier', 'items');
    }

    private function draft(array $f): array
    {
        return ['store_id' => $f['store'], 'supplier_id' => $f['supplier'], 'purchased_on' => '2026-11-08', 'reference' => 'NF 123', 'freight' => '3,01', 'discount' => '1,00', 'request_key' => (string) Str::uuid(),
            'lines' => [['item_id' => $f['items'][0], 'quantity' => '2', 'unit_price' => '7'], ['item_id' => $f['items'][1], 'quantity' => '1', 'unit_price' => '4']]];
    }

    private function receive(int $id): array
    {
        return ['request_key' => (string) Str::uuid(), 'confirmed' => 1, 'review_hash' => app(InventoryPurchases::class)->reviewHash(DB::table('inventory_purchases')->find($id), DB::table('inventory_purchase_lines')->where('purchase_id', $id)->get())];
    }

    public function test_multiline_receipt_allocates_every_cent_and_updates_weighted_cost_once(): void
    {
        $f = $this->fixture();
        $this->post('/inventory/items/'.$f['items'][0].'/movements', ['kind' => 'in', 'quantity' => '10', 'entry_value' => '50', 'reason' => 'Inicial', 'confirmed' => 1, 'request_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $draft = $this->draft($f);
        $this->post('/inventory/purchases', $draft)->assertSessionHasNoErrors();
        $this->post('/inventory/purchases', $draft)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('inventory_purchases', 1);
        $id = DB::table('inventory_purchases')->value('id');
        $this->assertDatabaseCount('inventory_movements', 1);
        $lines = DB::table('inventory_purchase_lines')->where('purchase_id', $id)->orderBy('item_id')->get();
        $this->assertSame(301, (int) $lines->sum('freight_cents'));
        $this->assertSame(100, (int) $lines->sum('discount_cents'));
        $this->assertSame(2001, (int) $lines->sum('total_cents'));
        $this->assertSame(1556, $lines[0]->total_cents);
        $this->get('/inventory/purchases/'.$id)->assertOk()->assertSee('Confirmar recebimento integral');
        $receive = $this->receive($id);
        $this->post('/inventory/purchases/'.$id.'/receive', $receive)->assertSessionHasNoErrors();
        $this->post('/inventory/purchases/'.$id.'/receive', $receive)->assertSessionHasNoErrors();
        $this->post('/inventory/purchases/'.$id.'/receive', $this->receive($id))->assertConflict();
        $this->assertDatabaseHas('inventory_items', ['id' => $f['items'][0], 'balance' => 12000, 'stock_value_cents' => 6556, 'average_cost_micros' => 5463333]);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['items'][1], 'balance' => 1000, 'stock_value_cents' => 445]);
        $this->assertDatabaseCount('inventory_movements', 3);
        $this->assertDatabaseCount('inventory_purchase_events', 2);
        $this->assertDatabaseCount('cash_entries', 0);
        $this->get('/inventory/purchases/'.$id)->assertOk()->assertDontSee('Confirmar recebimento integral');
        $this->get('/inventory/purchases/'.$id.'/edit')->assertConflict();
        $this->post('/inventory/purchases/'.$id, array_replace($draft, ['revision' => 2, 'request_key' => (string) Str::uuid()]))->assertConflict();
    }

    public function test_purchase_in_boxes_keeps_the_supplier_price_and_receives_in_stock_units(): void
    {
        $f = $this->fixture();
        $draft = $this->draft($f);
        $draft['lines'] = [[
            'item_id' => $f['items'][0],
            'quantity' => '2',
            'unit_price' => '30',
            'purchase_unit' => 'caixa',
            'stock_per_purchase_unit' => '1,500',
        ]];
        $this->post(route('purchases.store'), $draft)->assertSessionHasNoErrors();
        $this->post(route('purchases.store'), $draft)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('inventory_purchases', 1);
        $id = DB::table('inventory_purchases')->value('id');
        $lineId = DB::table('inventory_purchase_lines')->value('id');
        $this->assertDatabaseHas('inventory_purchase_lines', [
            'id' => $lineId, 'unit' => 'kg', 'quantity' => 3000,
            'purchase_unit' => 'caixa', 'purchase_quantity' => 2000, 'stock_per_purchase_unit' => 1500,
            'unit_price_cents' => 3000, 'subtotal_cents' => 6000, 'total_cents' => 6201,
        ]);
        $this->get(route('purchases.edit', $id))->assertOk()->assertSee('value="2,000"', false)->assertSee('value="1,500"', false);
        $this->get(route('purchases.show', $id))->assertOk()->assertSee('2,000 × caixa')->assertSee('R$ 30,00 / caixa')->assertSee('1 caixa = 1,500 kg');

        $this->post(route('purchases.receive', $id), $this->receive($id) + ['receipt_mode' => 'partial', 'quantities' => [$lineId => '1']])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inventory_movements', ['purchase_line_id' => $lineId, 'quantity' => 1000, 'value_cents' => 2067]);

        $this->post(route('purchases.receive', $id), $this->receive($id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inventory_items', ['id' => $f['items'][0], 'balance' => 3000, 'stock_value_cents' => 6201]);
        $this->assertDatabaseHas('inventory_movements', ['purchase_line_id' => $lineId, 'quantity' => 2000, 'value_cents' => 4134]);
    }

    public function test_conversion_requires_an_equivalence_that_fits_the_stock_precision(): void
    {
        $draft = $this->draft($this->fixture());
        $draft['lines'][0]['purchase_unit'] = 'pacote';
        $this->post(route('purchases.store'), $draft)->assertSessionHasErrors('lines.0.stock_per_purchase_unit');

        $draft['lines'][0]['quantity'] = '0,001';
        $draft['lines'][0]['stock_per_purchase_unit'] = '0,001';
        $this->post(route('purchases.store'), $draft)->assertSessionHasErrors('lines.0.stock_per_purchase_unit');

        $draft['lines'][0]['quantity'] = '2';
        $draft['lines'][0]['stock_per_purchase_unit'] = '999999,999';
        $this->post(route('purchases.store'), $draft)->assertSessionHasErrors('lines.0.stock_per_purchase_unit');
        $this->assertDatabaseCount('inventory_purchases', 0);
    }

    public function test_partial_receipts_keep_the_remaining_balance_and_allocate_the_exact_line_value(): void
    {
        $f = $this->fixture();
        $this->post('/inventory/purchases', $this->draft($f))->assertSessionHasNoErrors();
        $id = DB::table('inventory_purchases')->value('id');
        [$flour, $milk] = DB::table('inventory_purchase_lines')->where('purchase_id', $id)->orderBy('id')->pluck('id')->all();

        $partial = $this->receive($id) + ['receipt_mode' => 'partial', 'quantities' => [$flour => '0,333', $milk => '']];
        $this->post(route('purchases.receive', $id), $partial)->assertSessionHasNoErrors();
        $this->post(route('purchases.receive', $id), $partial)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inventory_purchases', ['id' => $id, 'status' => 'partial', 'revision' => 2, 'received_at' => null]);
        $this->assertDatabaseHas('inventory_movements', ['purchase_line_id' => $flour, 'quantity' => 333, 'value_cents' => 259]);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['items'][1], 'balance' => 0]);
        $this->assertDatabaseCount('inventory_movements', 1);

        $this->get(route('purchases.show', $id))->assertOk()->assertSee('Recebida parcialmente')->assertSee('Entrega parcial')
            ->assertSee('1,667')->assertSee('2,59')->assertDontSee('Gerar conta a pagar');
        $this->get(route('purchases.index', ['store_id' => $f['store'], 'status' => 'partial']))->assertOk()->assertSee('NF 123');
        $this->get(route('purchases.edit', $id))->assertConflict();

        $this->post(route('purchases.receive', $id), array_replace($partial, ['quantities' => [$flour => '0,500']]))->assertConflict();
        $this->post(route('purchases.receive', $id), array_replace($partial, ['request_key' => (string) Str::uuid()]))->assertConflict();
        $this->post(route('purchases.receive', $id), $this->receive($id) + ['quantities' => [$flour => '1,668']])->assertSessionHasErrors('quantities');
        $this->post(route('purchases.receive', $id), $this->receive($id) + ['quantities' => [999999 => '1']])->assertSessionHasErrors('quantities');
        $this->assertDatabaseCount('inventory_movements', 1);

        $this->post(route('purchases.receive', $id), $this->receive($id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inventory_purchases', ['id' => $id, 'status' => 'received', 'revision' => 3]);
        $this->assertDatabaseHas('inventory_movements', ['purchase_line_id' => $flour, 'quantity' => 1667, 'value_cents' => 1297]);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['items'][0], 'balance' => 2000, 'stock_value_cents' => 1556]);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['items'][1], 'balance' => 1000, 'stock_value_cents' => 445]);
        $this->assertDatabaseCount('inventory_movements', 3);
        $this->assertDatabaseCount('cash_entries', 0);
        $this->get(route('purchases.show', $id))->assertOk()->assertSee('Gerar conta a pagar');
    }

    public function test_closing_the_remainder_preserves_stock_and_limits_the_payable_to_receipts(): void
    {
        $f = $this->fixture();
        $this->post(route('purchases.store'), $this->draft($f))->assertSessionHasNoErrors();
        $id = DB::table('inventory_purchases')->value('id');
        $flour = DB::table('inventory_purchase_lines')->where('purchase_id', $id)->where('item_id', $f['items'][0])->value('id');
        $closureUrl = route('purchases.close-remainder', $id);
        $closure = ['request_key' => (string) Str::uuid(), 'revision' => 1, 'confirmed' => 1, 'reason' => 'Fornecedor confirmou o restante cancelado.'];
        $this->post($closureUrl, $closure)->assertConflict();

        $receive = $this->receive($id) + ['quantities' => [$flour => '0,500']];
        $this->post(route('purchases.receive', $id), $receive)->assertSessionHasNoErrors();
        $this->post($closureUrl, $closure)->assertConflict();
        $this->get(route('purchases.show', $id))->assertOk()->assertSee('Encerrar saldo pendente');

        $closure['revision'] = 2;
        $this->post($closureUrl, $closure)->assertRedirect(route('purchases.show', $id))->assertSessionHasNoErrors();
        $this->post($closureUrl, $closure)->assertRedirect();
        $this->post($closureUrl, array_replace($closure, ['reason' => 'Motivo diferente']))->assertConflict();
        $this->post($closureUrl, array_replace($closure, ['request_key' => (string) Str::uuid()]))->assertConflict();
        $this->post(route('purchases.receive', $id), $this->receive($id))->assertConflict();
        $this->post(route('purchases.receive', $id), $receive)->assertRedirect()->assertSessionHas('success', 'Entrega já registrada. O saldo da compra está encerrado.');

        $this->assertDatabaseHas('inventory_purchases', ['id' => $id, 'status' => 'closed_partial', 'revision' => 3,
            'total_cents' => 2001, 'closed_received_cents' => 389, 'remainder_closed_by' => $f['owner']->id]);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['items'][0], 'balance' => 500, 'stock_value_cents' => 389]);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['items'][1], 'balance' => 0]);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseCount('inventory_purchase_events', 3);
        $this->assertDatabaseCount('financial_accounts', 0);
        $this->assertDatabaseHas('inventory_purchase_events', ['purchase_id' => $id, 'action' => 'closed_partial']);

        $this->get(route('purchases.show', $id))->assertOk()->assertSee('Saldo encerrado')->assertSee($closure['reason'])
            ->assertSee('R$ 3,89')->assertSee('R$ 16,12')->assertSee('Gerar conta a pagar')->assertDontSee('Registrar recebimento');
        $this->get(route('purchases.index', ['store_id' => $f['store'], 'status' => 'closed_partial']))->assertOk()->assertSee('NF 123');
        $payable = ['request_key' => (string) Str::uuid(), 'revision' => 3, 'due_on' => '2026-12-30', 'confirmed' => 1];
        $this->post(route('finance.purchase', $id), $payable + ['amount' => '20,01'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('finance.purchase', $id), $payable)->assertRedirect();
        $this->assertDatabaseHas('financial_accounts', ['purchase_id' => $id, 'direction' => 'payable', 'amount_cents' => 389]);
        $this->assertDatabaseCount('financial_accounts', 1);
        $this->assertDatabaseCount('cash_entries', 0);

        $this->actingAs($this->owner($this->tenant('outra')));
        $this->post($closureUrl, array_replace($closure, ['request_key' => (string) Str::uuid()]))->assertNotFound();
    }

    public function test_draft_edit_requires_current_revision_and_receipt_requires_current_review(): void
    {
        $f = $this->fixture();
        $draft = $this->draft($f);
        $this->post('/inventory/purchases', $draft)->assertSessionHasNoErrors();
        $id = DB::table('inventory_purchases')->value('id');
        $old = $this->receive($id);
        $edit = array_replace($draft, ['revision' => 1, 'notes' => 'Corrigida', 'request_key' => (string) Str::uuid()]);
        $this->post('/inventory/purchases/'.$id, $edit)->assertSessionHasNoErrors();
        $this->post('/inventory/purchases/'.$id, array_replace($edit, ['request_key' => (string) Str::uuid()]))->assertConflict();
        $this->post('/inventory/purchases/'.$id.'/receive', $old)->assertConflict();
        $this->assertDatabaseCount('inventory_movements', 0);
        $snapshot = json_decode(DB::table('inventory_purchase_events')->where('action', 'created')->value('snapshot'), true);
        $this->assertNull($snapshot['purchase']['notes']);
        $this->post('/inventory/purchases/'.$id.'/cancel', ['revision' => 2, 'reason' => 'Duplicada', 'request_key' => (string) Str::uuid(), 'confirmed' => 1])->assertSessionHasNoErrors();
        $this->post('/inventory/purchases/'.$id.'/receive', $this->receive($id))->assertConflict();
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_later_line_failure_or_audit_failure_rolls_back_entire_receipt(): void
    {
        $f = $this->fixture();
        $this->post('/inventory/purchases', $this->draft($f))->assertSessionHasNoErrors();
        $id = DB::table('inventory_purchases')->value('id');
        $receive = $this->receive($id);
        DB::table('inventory_items')->where('id', $f['items'][1])->update(['active' => false]);
        $this->post('/inventory/purchases/'.$id.'/receive', $receive)->assertSessionHasErrors('purchase');
        $this->assertDatabaseHas('inventory_items', ['id' => $f['items'][0], 'balance' => 0, 'stock_value_cents' => 0]);
        $this->assertDatabaseCount('inventory_movements', 0);
        DB::table('inventory_items')->where('id', $f['items'][1])->update(['active' => true, 'balance' => 999999999]);
        $this->post('/inventory/purchases/'.$id.'/receive', $receive)->assertSessionHasErrors('quantity');
        $this->assertDatabaseCount('inventory_movements', 0);
        DB::table('inventory_items')->where('id', $f['items'][1])->update(['balance' => 0]);
        DB::statement("CREATE TRIGGER fail_purchase BEFORE INSERT ON audit_events WHEN NEW.action='inventory.purchase_received' BEGIN SELECT RAISE(FAIL,'audit unavailable'); END");
        $this->post('/inventory/purchases/'.$id.'/receive', $receive)->assertStatus(500);
        $this->assertDatabaseHas('inventory_purchases', ['id' => $id, 'status' => 'draft']);
        $this->assertDatabaseHas('inventory_items', ['id' => $f['items'][0], 'balance' => 0, 'stock_value_cents' => 0]);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('inventory_purchase_events', 1);
    }

    public function test_permissions_supplier_scoping_and_history_preservation(): void
    {
        $f = $this->fixture();
        $draft = $this->draft($f);
        $this->post('/inventory/suppliers', ['store_id' => $f['store'], 'name' => ' DISTRIBUIDORA ', 'active' => 1])->assertSessionHasErrors('name');
        $this->post('/inventory/purchases', $draft)->assertSessionHasNoErrors();
        $id = DB::table('inventory_purchases')->value('id');
        $this->post('/inventory/suppliers/'.$f['supplier'], ['store_id' => $f['store'], 'name' => 'Novo nome', 'active' => 0])->assertSessionHasNoErrors();
        $this->get('/inventory/purchases/'.$id)->assertOk()->assertSee('Distribuidora');
        $this->post('/inventory/purchases', array_replace($draft, ['request_key' => (string) Str::uuid()]))->assertSessionHasErrors('supplier_id');
        $otherStore = $this->store($f['tenant'], 'segunda');
        $this->post('/inventory/purchases', array_replace($draft, ['store_id' => $otherStore, 'request_key' => (string) Str::uuid()]))->assertSessionHasErrors('supplier_id');
        foreach (['/inventory/purchases', '/inventory/suppliers', '/inventory/costs'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->get('/inventory/purchases/create?store_id='.$f['store'])->assertOk();
        $this->actingAs($this->owner($this->tenant('other')));
        $this->get('/inventory/purchases/'.$id)->assertNotFound();
        $this->post('/inventory/purchases/'.$id.'/receive', $this->receive($id))->assertNotFound();
        $this->get('/inventory/suppliers?store_id='.$f['store'])->assertNotFound();
        $this->actingAs(User::factory()->create(['tenant_id' => $f['tenant'], 'role' => 'staff']));
        $this->get('/inventory/purchases')->assertForbidden();
        $this->post('/inventory/purchases', $draft)->assertForbidden();
        $this->actingAs($f['owner']);
        DB::table('tenants')->where('id', $f['tenant'])->update(['status' => 'suspended']);
        $this->get('/inventory/costs')->assertForbidden();
    }

    public function test_invalid_lines_prices_and_discount_never_create_stock_or_purchase(): void
    {
        $f = $this->fixture();
        $draft = $this->draft($f);
        foreach (['-1', '1.000,00', '1e6', '1000001'] as $price) {
            $bad = $draft;
            $bad['lines'][0]['unit_price'] = $price;
            $this->post('/inventory/purchases', $bad)->assertSessionHasErrors();
        }
        $this->post('/inventory/purchases', array_replace($draft, ['discount' => '19']))->assertSessionHasErrors('discount');
        $bad = $draft;
        $bad['lines'][1]['item_id'] = $bad['lines'][0]['item_id'];
        $this->post('/inventory/purchases', $bad)->assertSessionHasErrors();
        $bad = $draft;
        $bad['lines'][0]['quantity'] = '0';
        $this->post('/inventory/purchases', $bad)->assertSessionHasErrors();
        $this->assertDatabaseCount('inventory_purchases', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }
}
