<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\BuildsPlatform;
use Tests\TestCase;

class CustomerHistoryTest extends TestCase
{
    use BuildsPlatform, RefreshDatabase;

    public function test_preferences_and_loyalty_follow_store_and_order_status(): void
    {
        $this->travelTo(now()->startOfSecond());
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->actingAs($this->owner($tenant));
        $oldOrder = $this->order($tenant, $store);
        DB::table('orders')->where('id', $oldOrder)->update(['status' => 'completed', 'payment_status' => 'paid', 'created_at' => now()->subDay()]);

        $this->post(route('customers.loyalty.save', $store), ['enabled' => '1', 'spend' => '10,00', 'valid_days' => '2'])->assertRedirect();
        $order = $this->order($tenant, $store);
        DB::table('orders')->where('id', $order)->update(['status' => 'completed', 'payment_status' => 'paid', 'discount_cents' => 100]);
        $this->artisan('loyalty:sync')->assertSuccessful();
        $this->artisan('loyalty:sync')->assertSuccessful();
        $this->assertDatabaseCount('customer_loyalty_credits', 1);
        $this->assertDatabaseHas('customer_loyalty_credits', ['order_id' => $order, 'points' => 2]);

        $token = Crypt::encryptString($tenant.':11999999999');
        $detail = route('customers.show', ['storeId' => $store, 'customer' => $token]);
        $this->post(route('customers.preferences', $store), [
            'customer' => $token, 'whatsapp' => 'blocked', 'phone' => 'allowed', 'confirm' => '1',
        ])->assertRedirect($detail);
        $this->assertDatabaseHas('customer_contact_preferences', ['store_id' => $store, 'whatsapp' => 'blocked', 'phone' => 'allowed']);
        $this->assertEquals(2, $this->get($detail)->assertOk()->viewData('balance'));

        $this->travel(3)->days();
        $this->assertEquals(0, $this->get($detail)->assertSee('Expirado')->viewData('balance'));
        DB::table('orders')->where('id', $order)->update(['status' => 'cancelled']);
        $this->get($detail)->assertOk()->assertSee('Revertido');
        $this->get(route('customers.index', ['store_id' => $store, 'min_spend' => '500,00']))->assertOk()
            ->assertSee('Nenhum cliente neste filtro.');
    }

    public function test_history_groups_paid_completed_orders_and_enforces_store_scope(): void
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $other = $this->store($tenant, 'other');
        $foreignTenant = $this->tenant('foreign');
        $foreign = $this->store($foreignTenant, 'foreign');
        $this->actingAs($this->owner($tenant));

        foreach ([
            [$tenant, $store, '+55 (11) 99999-9999', 'completed', 'paid', 'menu'],
            [$tenant, $store, '11999999999', 'completed', 'paid', 'pos'],
            [$tenant, $store, '11999999999', 'cancelled', 'paid', 'menu'],
            [$tenant, $store, '11999999999', 'completed', 'pending', 'menu'],
            [$tenant, $store, '11999999999', 'completed', 'paid', 'ifood'],
            [$tenant, $store, 'sem telefone', 'completed', 'paid', 'pos'],
            [$tenant, $other, '11999999999', 'completed', 'paid', 'menu'],
            [$foreignTenant, $foreign, '11999999999', 'completed', 'paid', 'menu'],
        ] as [$owner, $unit, $phone, $status, $payment, $source]) {
            $id = $this->order($owner, $unit);
            DB::table('orders')->where('id', $id)->update([
                'phone' => $phone, 'status' => $status, 'payment_status' => $payment, 'source' => $source,
            ]);
        }
        $inactive = $this->order($tenant, $store);
        DB::table('orders')->where('id', $inactive)->update([
            'phone' => '11988888888', 'status' => 'completed', 'payment_status' => 'paid', 'created_at' => now()->subDays(70),
        ]);

        $response = $this->get('/customers?store_id='.$store.'&segment=returning')->assertOk();
        $this->assertSame(['identified' => 2, 'returning' => 1, 'inactive' => 1, 'unidentified' => 1], $response->viewData('metrics'));
        $this->assertCount(1, $response->viewData('customers'));
        $this->assertEquals(7000, $response->viewData('customers')->first()->total_cents);
        $this->get('/customers?store_id='.$store.'&segment=inactive')->assertOk()->assertSee('11988888888')->assertDontSee('11999999999');

        $path = route('customers.show', ['storeId' => $store, 'customer' => Crypt::encryptString($tenant.':11999999999')]);
        $detail = $this->get($path)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertCount(2, $detail->viewData('history'));
        $this->get('/customers/'.$store.'?customer=invalid')->assertNotFound();
        $this->get('/customers?store_id='.$foreign)->assertNotFound();
        $this->actingAs($this->owner($foreignTenant))->get($path)->assertNotFound();
    }
}
