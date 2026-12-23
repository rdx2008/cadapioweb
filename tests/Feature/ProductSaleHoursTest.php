<?php

namespace Tests\Feature;

use App\Services\CheckoutQuote;
use App\Services\MenuCatalog;
use App\Services\ProductSaleHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\BuildsPlatform;
use Tests\TestCase;

class ProductSaleHoursTest extends TestCase
{
    use BuildsPlatform, RefreshDatabase;

    private function fixture(): array
    {
        $this->travelTo(Carbon::parse('2026-11-21 14:59:00', 'UTC'));
        $tenant = $this->tenant();
        $store = DB::table('stores')->find($this->store($tenant));
        $owner = $this->owner($tenant);
        $this->actingAs($owner);
        $product = DB::table('products')->insertGetId(['tenant_id' => $tenant, 'store_id' => $store->id, 'name' => 'Almoço especial', 'category' => 'Menu', 'price_cents' => 2500]);

        return compact('tenant', 'store', 'owner', 'product');
    }

    private function hours(): array
    {
        return array_fill(0, 7, ['enabled' => 0, 'opens_at' => '11:00', 'closes_at' => '12:00', 'second_opens_at' => null, 'second_closes_at' => null]);
    }

    private function configuration(): array
    {
        $hours = $this->hours();
        $hours[6]['enabled'] = 1;

        return ['limited' => 1, 'revision' => 0, 'confirmed' => 1, 'hours' => $hours];
    }

    private function cart(array $fixture): array
    {
        return ['customer_name' => 'Cliente', 'phone' => '11999999999', 'mode' => 'pickup', 'payment_method' => 'cash', 'items' => [$fixture['product'] => 1], 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_owner_can_configure_remove_and_review_hours_with_audit_and_conflict_protection(): void
    {
        $f = $this->fixture();
        $url = '/products/'.$f['product'].'/sale-hours';
        $this->get($url)->assertOk()->assertSee('Horários de venda')->assertSee('America/Sao_Paulo');
        $this->post($url, $this->configuration())->assertRedirect($url)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $f['product'], 'sale_hours_revision' => 1]);
        $hours = json_decode(DB::table('products')->find($f['product'])->sale_hours, true);
        $this->assertTrue($hours[6]['enabled']);
        $this->assertFalse($hours[0]['enabled']);
        $this->assertDatabaseHas('audit_events', ['tenant_id' => $f['tenant'], 'action' => 'catalog.sale_hours']);
        $this->post($url, $this->configuration())->assertConflict();
        $this->assertDatabaseCount('audit_events', 1);
        $this->post($url, array_replace($this->configuration(), ['limited' => 0, 'revision' => 1]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $f['product'], 'sale_hours' => null, 'sale_hours_revision' => 2]);
        $this->get('/products/'.$f['product'].'/edit')->assertOk()->assertSee('Horários de venda');
    }

    public function test_windows_use_store_timezone_exclusive_closing_two_periods_and_previous_day(): void
    {
        $f = $this->fixture();
        $hours = $this->hours();
        $hours[5] = ['enabled' => true, 'opens_at' => '23:00', 'closes_at' => '02:00'];
        $hours[6] = ['enabled' => true, 'opens_at' => '11:00', 'closes_at' => '14:00', 'second_opens_at' => '18:00', 'second_closes_at' => '22:00'];
        $product = (object) ['available' => true, 'sale_hours' => json_encode($hours)];
        $service = app(ProductSaleHours::class);
        foreach (['2026-11-21 02:00:00' => true, '2026-11-21 04:59:59' => true, '2026-11-21 05:00:00' => false, '2026-11-21 14:00:00' => true, '2026-11-21 17:00:00' => false, '2026-11-21 21:00:00' => true, '2026-11-22 01:00:00' => false] as $at => $expected) {
            $this->assertSame($expected, $service->isAvailable($product, $f['store'], Carbon::parse($at, 'UTC')), $at);
        }
        $hours[0] = ['enabled' => true, 'opens_at' => '00:00', 'closes_at' => '00:00'];
        $product->sale_hours = json_encode($hours);
        $this->assertTrue($service->isAvailable($product, $f['store'], Carbon::parse('2026-11-22 20:00', 'UTC')));
        $product->available = false;
        $this->assertFalse($service->isAvailable($product, $f['store'], Carbon::parse('2026-11-22 20:00', 'UTC')));
    }

    public function test_public_menu_hides_closed_products_while_internal_catalog_and_quote_remain_available(): void
    {
        $f = $this->fixture();
        $this->post('/products/'.$f['product'].'/sale-hours', $this->configuration())->assertSessionHasNoErrors();
        $this->get('/cardapio/loja')->assertOk()->assertSee('Almoço especial');
        $this->travel(2)->minutes();
        $this->get('/cardapio/loja')->assertOk()->assertDontSee('Almoço especial');
        $this->assertTrue(app(MenuCatalog::class)->data($f['store'], false)['products']->contains('id', $f['product']));
        $this->assertFalse(app(MenuCatalog::class)->data($f['store'])['products']->contains('id', $f['product']));
        $this->assertSame(2500, app(CheckoutQuote::class)->calculate($f['store'], $this->cart($f), true)['total_cents']);
        $this->post('/cardapio/loja/review', $this->cart($f))->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_confirmation_rechecks_expired_hours_without_creating_an_order(): void
    {
        $f = $this->fixture();
        $this->post('/products/'.$f['product'].'/sale-hours', $this->configuration())->assertSessionHasNoErrors();
        $cart = $this->cart($f);
        $this->post('/cardapio/loja/review', $cart)->assertSessionHasNoErrors();
        $this->travel(2)->minutes();
        $this->post('/cardapio/loja', ['draft_id' => $cart['idempotency_key']])->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_changed_hours_are_rechecked_but_confirmed_orders_are_preserved(): void
    {
        $f = $this->fixture();
        $cart = $this->cart($f);
        $this->post('/cardapio/loja/review', $cart)->assertSessionHasNoErrors();
        $this->post('/cardapio/loja', ['draft_id' => $cart['idempotency_key']])->assertSessionHasNoErrors();
        $otherCart = $this->cart($f);
        $this->post('/cardapio/loja/review', $otherCart)->assertSessionHasNoErrors();
        $config = $this->configuration();
        $config['hours'][6]['opens_at'] = '18:00';
        $config['hours'][6]['closes_at'] = '22:00';
        $this->post('/products/'.$f['product'].'/sale-hours', $config)->assertSessionHasNoErrors();
        $this->post('/cardapio/loja', ['draft_id' => $otherCart['idempotency_key']])->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('order_items', ['name' => 'Almoço especial', 'unit_cents' => 2500]);
    }

    public function test_validation_and_tenant_access_prevent_invalid_or_unauthorized_changes(): void
    {
        $f = $this->fixture();
        $url = '/products/'.$f['product'].'/sale-hours';
        $config = $this->configuration();
        $config['hours'][6]['second_opens_at'] = '18:00';
        $this->postJson($url, $config)->assertUnprocessable();
        $config = $this->configuration();
        $config['hours'][6]['opens_at'] = '25:00';
        $this->postJson($url, $config)->assertUnprocessable();
        $this->postJson($url, array_replace($this->configuration(), ['hours' => $this->hours()]))->assertUnprocessable();
        $this->postJson($url, array_replace($this->configuration(), ['hours' => []]))->assertUnprocessable();
        $this->postJson($url, array_replace($this->configuration(), ['confirmed' => 0]))->assertUnprocessable();
        $this->assertDatabaseHas('products', ['id' => $f['product'], 'sale_hours' => null, 'sale_hours_revision' => 0]);
        $foreign = $this->tenant('foreign');
        $this->actingAs($this->owner($foreign))->get($url)->assertNotFound();
        $this->post($url, $this->configuration())->assertNotFound();
        $this->actingAs($f['owner']);
        DB::table('users')->where('id', $f['owner']->id)->update(['access_enabled' => false]);
        $this->get($url)->assertForbidden();
        $this->post($url, $this->configuration())->assertForbidden();

    }

    public function test_sale_window_applies_to_purchase_time_even_when_delivery_is_scheduled_later(): void
    {
        $f = $this->fixture();
        DB::table('stores')->where('id', $f['store']->id)->update(['scheduling_enabled' => true, 'scheduling_lead_minutes' => 60, 'scheduling_prep_minutes' => 30, 'scheduling_days' => 2]);
        $this->post('/products/'.$f['product'].'/sale-hours', $this->configuration())->assertSessionHasNoErrors();
        $cart = $this->cart($f) + ['scheduled_for' => '2026-11-21T18:00'];
        $this->post('/cardapio/loja/review', $cart)->assertSessionHasNoErrors();
        $this->post('/cardapio/loja', ['draft_id' => $cart['idempotency_key']])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('orders', ['scheduled_at' => '2026-11-21 21:00:00']);
        $this->travel(2)->minutes();
        $this->post('/cardapio/loja/review', array_replace($cart, ['idempotency_key' => (string) Str::uuid()]))->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_combo_uses_its_own_sale_window_instead_of_component_sale_windows(): void
    {
        $f = $this->fixture();
        $this->post('/products/'.$f['product'].'/sale-hours', $this->configuration())->assertSessionHasNoErrors();
        $combo = DB::table('products')->insertGetId(['tenant_id' => $f['tenant'], 'store_id' => $f['store']->id, 'name' => 'Combo especial', 'category' => 'Menu', 'price_cents' => 3500, 'product_type' => 'combo']);
        $group = DB::table('combo_groups')->insertGetId(['product_id' => $combo, 'name' => 'Prato', 'minimum' => 1, 'maximum' => 1]);
        $option = DB::table('combo_options')->insertGetId(['combo_group_id' => $group, 'component_product_id' => $f['product'], 'quantity' => 1, 'surcharge_cents' => 0]);
        $this->travel(2)->minutes();
        $products = app(MenuCatalog::class)->data($f['store'])['products'];
        $this->assertTrue($products->contains('id', $combo));
        $this->assertFalse($products->contains('id', $f['product']));
        $cart = ['mode' => 'pickup', 'payment_method' => 'cash', 'cart_lines' => [['product_id' => $combo, 'quantity' => 1, 'combo_choices' => [$group => [$option]]]]];
        $this->assertSame(3500, app(CheckoutQuote::class)->calculate($f['store'], $cart)['total_cents']);
        $this->post('/products/'.$combo.'/sale-hours', $this->configuration())->assertSessionHasNoErrors();
        $this->assertFalse(app(MenuCatalog::class)->data($f['store'])['products']->contains('id', $combo));
    }
}
