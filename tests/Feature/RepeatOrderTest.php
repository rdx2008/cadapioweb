<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\BuildsPlatform;
use Tests\TestCase;

class RepeatOrderTest extends TestCase
{
    use BuildsPlatform, RefreshDatabase;

    private function fixture(): array
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $product = DB::table('products')->insertGetId(['tenant_id' => $tenant, 'store_id' => $store, 'name' => 'Prato da casa', 'category' => 'Menu', 'price_cents' => 100, 'uses_variants' => true]);
        $small = DB::table('product_variants')->insertGetId(['product_id' => $product, 'name' => 'Pequeno', 'price_cents' => 3000]);
        $large = DB::table('product_variants')->insertGetId(['product_id' => $product, 'name' => 'Grande', 'price_cents' => 4000]);
        $group = DB::table('option_groups')->insertGetId(['product_id' => $product, 'name' => 'Extra', 'minimum' => 1, 'maximum' => 1]);
        $option = DB::table('product_options')->insertGetId(['option_group_id' => $group, 'name' => 'Queijo', 'price_cents' => 200]);
        $cart = ['customer_name' => 'Contato anterior privado', 'phone' => '11987654321', 'mode' => 'pickup', 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid(), 'cart_lines' => [
            ['product_id' => $product, 'quantity' => 1, 'variant_id' => $small, 'choices' => [$group => [$option]]],
            ['product_id' => $product, 'quantity' => 2, 'variant_id' => $large, 'choices' => [$group => [$option]]],
        ]];
        $this->post('/cardapio/loja/review', $cart)->assertSessionHasNoErrors();
        $this->post('/cardapio/loja', ['draft_id' => $cart['idempotency_key']])->assertSessionHasNoErrors();
        $order = DB::table('orders')->first();
        DB::table('orders')->where('id', $order->id)->update(['status' => 'completed', 'payment_status' => 'paid', 'coupon_code' => 'ANTIGO', 'discount_cents' => 500]);

        return compact('tenant', 'store', 'product', 'small', 'large', 'group', 'option', 'cart', 'order');
    }

    public function test_preview_reprices_choices_and_preparing_basket_never_creates_a_sale_or_copies_personal_data(): void
    {
        $f = $this->fixture();
        DB::table('product_variants')->where('id', $f['small'])->update(['price_cents' => 3500]);
        DB::table('product_variants')->where('id', $f['large'])->update(['price_cents' => 4500]);
        DB::table('product_options')->where('id', $f['option'])->update(['price_cents' => 300]);
        $url = '/pedido/'.$f['order']->public_id.'/repetir';
        $this->get('/pedido/'.$f['order']->public_id)->assertOk()->assertSee('Pedir novamente');
        $this->get($url)->assertOk()->assertSee('134,00')->assertSee('Pequeno')->assertSee('Grande')->assertSee('Queijo')->assertDontSee('Contato anterior privado')->assertDontSee('11987654321')->assertDontSee('ANTIGO');
        $this->post($url, ['confirmed' => 1, 'phone' => 'forged', 'coupon_code' => 'FORGED', 'cart_lines' => [['product_id' => 99999, 'quantity' => 50]]])->assertRedirect('/cardapio/loja#checkout');
        $seed = session('_old_input');
        $this->assertSame(['cart_lines', 'idempotency_key', 'mode'], array_keys($seed));
        $this->assertNotSame($f['cart']['idempotency_key'], $seed['idempotency_key']);
        $this->assertSame($f['product'], $seed['cart_lines'][0]['product_id']);
        $this->assertSame($f['large'], $seed['cart_lines'][1]['variant_id']);
        $this->assertSame([$f['group'] => [$f['option']]], $seed['cart_lines'][1]['choices']);
        $this->assertSame(2, $seed['cart_lines'][1]['quantity']);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payment_attempts', 0);
        $this->get('/cardapio/loja')->assertOk()->assertDontSee('Contato anterior privado')->assertDontSee('11987654321');
        $new = $seed + ['customer_name' => 'Novo contato', 'phone' => '11999999999', 'payment_method' => 'cash'];
        $this->post('/cardapio/loja/review', $new)->assertSessionHasNoErrors();
        $this->post('/cardapio/loja', ['draft_id' => $new['idempotency_key']])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseHas('orders', ['idempotency_key' => $new['idempotency_key'], 'subtotal_cents' => 13400, 'discount_cents' => 0, 'coupon_code' => null]);
        $this->assertDatabaseHas('order_items', ['order_id' => $f['order']->id, 'unit_cents' => 3200]);
    }

    public function test_repeat_requires_explicit_confirmation_and_private_response_headers(): void
    {
        $f = $this->fixture();
        $url = '/pedido/'.$f['order']->public_id.'/repetir';
        $response = $this->get($url)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->postJson($url, [])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_option_changes_between_preview_and_prepare_are_rechecked_without_partial_basket(): void
    {
        $f = $this->fixture();
        $url = '/pedido/'.$f['order']->public_id.'/repetir';
        $this->get($url)->assertOk()->assertSee('Preparar nova sacola');
        DB::table('product_options')->where('id', $f['option'])->update(['available' => false]);
        $this->post($url, ['confirmed' => 1])->assertRedirect($url)->assertSessionHasErrors('repeat');
        $this->get($url)->assertOk()->assertSee('Não foi possível recuperar todas as escolhas')->assertDontSee('Preparar nova sacola');
        $this->assertDatabaseCount('orders', 1);
        $this->assertNull(session('_old_input.cart_lines'));
    }

    public function test_legacy_and_malformed_snapshots_do_not_guess_product_identity(): void
    {
        $f = $this->fixture();
        $url = '/pedido/'.$f['order']->public_id.'/repetir';
        DB::table('order_items')->where('order_id', $f['order']->id)->update(['reorder_entry' => null]);
        $this->get($url)->assertOk()->assertSee('não tem todas as escolhas')->assertDontSee('Preparar nova sacola');
        $this->post($url, ['confirmed' => 1])->assertSessionHasErrors('repeat');
        DB::table('order_items')->where('order_id', $f['order']->id)->update(['reorder_entry' => json_encode(['version' => 1, 'entry' => ['product_id' => $f['product'], 'quantity' => 100000]])]);
        $this->get($url)->assertOk()->assertSee('precisam ser refeitas');
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_inactive_tenants_non_menu_and_non_completed_orders_are_not_eligible(): void
    {
        $f = $this->fixture();
        $url = '/pedido/'.$f['order']->public_id.'/repetir';
        DB::table('orders')->where('id', $f['order']->id)->update(['status' => 'accepted']);
        $this->get($url)->assertNotFound();
        $this->post($url, ['confirmed' => 1])->assertNotFound();
        DB::table('orders')->where('id', $f['order']->id)->update(['status' => 'completed', 'source' => 'pos']);
        $this->get($url)->assertNotFound();
        DB::table('orders')->where('id', $f['order']->id)->update(['source' => 'menu']);
        DB::table('tenants')->where('id', $f['tenant'])->update(['status' => 'suspended']);
        $this->get($url)->assertNotFound();
        $this->post($url, ['confirmed' => 1])->assertNotFound();
    }

    public function test_foreign_product_references_and_paused_products_are_rejected(): void
    {
        $f = $this->fixture();
        $url = '/pedido/'.$f['order']->public_id.'/repetir';
        DB::table('products')->where('id', $f['product'])->update(['available' => false]);
        $this->get($url)->assertOk()->assertSee('Um produto não está mais disponível');
        DB::table('products')->where('id', $f['product'])->update(['available' => true]);
        $foreign = $this->tenant('foreign');
        $foreignStore = $this->store($foreign, 'foreign');
        $foreignProduct = DB::table('products')->insertGetId(['tenant_id' => $foreign, 'store_id' => $foreignStore, 'name' => 'Privado', 'category' => 'Menu', 'price_cents' => 100]);
        $item = DB::table('order_items')->where('order_id', $f['order']->id)->first();
        $snapshot = json_decode($item->reorder_entry, true);
        $snapshot['entry']['product_id'] = $foreignProduct;
        DB::table('order_items')->where('id', $item->id)->update(['reorder_entry' => json_encode($snapshot)]);
        $this->get($url)->assertOk()->assertSee('Um produto não está mais disponível');
        $this->post($url, ['confirmed' => 1])->assertSessionHasErrors('repeat');

    }

    public function test_pizza_flavors_borders_and_combo_choices_are_preserved_by_identity(): void
    {
        $f = $this->fixture();
        $pizza = DB::table('products')->insertGetId(['tenant_id' => $f['tenant'], 'store_id' => $f['store'], 'name' => 'Pizza da casa', 'category' => 'Menu', 'price_cents' => 100, 'uses_variants' => true, 'pizza_enabled' => true, 'product_type' => 'pizza']);
        $size = DB::table('product_variants')->insertGetId(['product_id' => $pizza, 'name' => 'Grande', 'price_cents' => 100, 'max_flavors' => 2]);
        $flavorA = DB::table('pizza_flavors')->insertGetId(['product_id' => $pizza, 'name' => 'Calabresa', 'prices' => json_encode([$size => 5000])]);
        $flavorB = DB::table('pizza_flavors')->insertGetId(['product_id' => $pizza, 'name' => 'Queijos', 'prices' => json_encode([$size => 7000])]);
        $borderGroup = DB::table('option_groups')->insertGetId(['product_id' => $pizza, 'name' => 'Borda', 'kind' => 'border', 'minimum' => 1, 'maximum' => 1]);
        $border = DB::table('product_options')->insertGetId(['option_group_id' => $borderGroup, 'name' => 'Recheada', 'price_cents' => 500]);
        $component = DB::table('products')->insertGetId(['tenant_id' => $f['tenant'], 'store_id' => $f['store'], 'name' => 'Bebida', 'category' => 'Menu', 'price_cents' => 500]);
        $combo = DB::table('products')->insertGetId(['tenant_id' => $f['tenant'], 'store_id' => $f['store'], 'name' => 'Combo da casa', 'category' => 'Menu', 'price_cents' => 1000, 'product_type' => 'combo']);
        $comboGroup = DB::table('combo_groups')->insertGetId(['product_id' => $combo, 'name' => 'Escolha', 'minimum' => 1, 'maximum' => 1]);
        $comboOption = DB::table('combo_options')->insertGetId(['combo_group_id' => $comboGroup, 'component_product_id' => $component, 'quantity' => 2, 'surcharge_cents' => 100]);
        $cart = array_replace($f['cart'], ['idempotency_key' => (string) Str::uuid(), 'cart_lines' => [
            ['product_id' => $pizza, 'quantity' => 1, 'variant_id' => $size, 'flavors' => [$flavorA, $flavorB], 'choices' => [$borderGroup => [$border]]],
            ['product_id' => $combo, 'quantity' => 2, 'combo_choices' => [$comboGroup => [$comboOption]]],
        ]]);
        $this->post('/cardapio/loja/review', $cart)->assertSessionHasNoErrors();
        $this->post('/cardapio/loja', ['draft_id' => $cart['idempotency_key']])->assertSessionHasNoErrors();
        $order = DB::table('orders')->where('idempotency_key', $cart['idempotency_key'])->first();
        DB::table('orders')->where('id', $order->id)->update(['status' => 'completed']);
        $url = '/pedido/'.$order->public_id.'/repetir';
        $this->get($url)->assertOk()->assertSee('Calabresa')->assertSee('Queijos')->assertSee('Recheada')->assertSee('Bebida');
        $this->post($url, ['confirmed' => 1])->assertSessionHasNoErrors();
        $seed = session('_old_input.cart_lines');
        $this->assertSame([$flavorA, $flavorB], $seed[0]['flavors']);
        $this->assertSame($size, $seed[0]['variant_id']);
        $this->assertSame([$borderGroup => [$border]], $seed[0]['choices']);
        $this->assertSame([$comboGroup => [$comboOption]], $seed[1]['combo_choices']);
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_preparing_basket_does_not_bypass_real_store_hours_or_order_minimum_at_checkout(): void
    {
        $f = $this->fixture();
        DB::table('stores')->where('id', $f['store'])->update(['open' => false, 'minimum_order_cents' => 100000]);
        $url = '/pedido/'.$f['order']->public_id.'/repetir';
        $this->get($url)->assertOk()->assertSee('Preparar nova sacola');
        $this->post($url, ['confirmed' => 1])->assertSessionHasNoErrors();
        $new = session('_old_input') + ['customer_name' => 'Novo', 'phone' => '11999999999', 'payment_method' => 'cash'];
        $this->post('/cardapio/loja/review', $new)->assertSessionHasErrors('cart');
        DB::table('stores')->where('id', $f['store'])->update(['open' => true]);
        $this->post('/cardapio/loja/review', $new)->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('orders', 1);
    }
}
