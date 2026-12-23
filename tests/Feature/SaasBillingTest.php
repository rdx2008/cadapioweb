<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\BuildsPlatform;
use Tests\TestCase;

class SaasBillingTest extends TestCase
{
    use BuildsPlatform, RefreshDatabase;

    public function test_checkout_and_confirmed_renewals_are_reconciled_once(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 21)->setTime(18, 0));
        $tenant = $this->tenant();
        $owner = $this->owner($tenant)->refresh();
        $subscription = $this->subscription($tenant, false);
        $token = str_repeat('a', 40);
        config(['services.saas_asaas.environment' => 'sandbox', 'services.saas_asaas.key' => 'test-key', 'services.saas_asaas.webhook_token' => $token]);

        $initial = ['id' => 'pay_first', 'subscription' => 'sub_1', 'checkoutSession' => 'checkout-1',
            'status' => 'CONFIRMED', 'billingType' => 'CREDIT_CARD', 'value' => 85.00, 'dueDate' => '2026-12-21'];
        $renewal = array_replace($initial, ['id' => 'pay_second', 'checkoutSession' => null, 'dueDate' => '2027-01-21']);
        Http::preventStrayRequests();
        Http::fake([
            '*/v3/checkouts' => Http::response(['id' => 'checkout-1']),
            '*/v3/payments?*' => Http::response(['data' => [$initial]]),
            '*/v3/payments/pay_first' => Http::response($initial),
            '*/v3/payments/pay_second' => Http::response($renewal),
            '*/v3/subscriptions/sub_1' => Http::response(['deleted' => true, 'id' => 'sub_1']),
        ]);

        $this->actingAs($owner)->post(route('saas.checkout'), ['confirm' => '1'])->assertRedirect(
            'https://sandbox.asaas.com/checkoutSession/show?id=checkout-1'
        );
        $this->post(route('saas.checkout'), ['confirm' => '1'])->assertRedirect();
        Http::assertSentCount(1);
        $event = ['event' => 'CHECKOUT_PAID', 'checkout' => ['id' => 'checkout-1']];
        $this->postJson(route('saas.webhook'), $event)->assertForbidden();
        $this->assertDatabaseCount('saas_payments', 0);
        $headers = ['asaas-access-token' => $token];
        $this->postJson(route('saas.webhook'), $event, $headers)->assertOk();

        $renew = ['event' => 'PAYMENT_CONFIRMED', 'payment' => ['id' => 'pay_second', 'subscription' => 'sub_1']];
        $this->postJson(route('saas.webhook'), $renew, $headers)->assertOk();
        $this->postJson(route('saas.webhook'), $renew, $headers)->assertOk();
        $this->assertDatabaseCount('saas_payments', 2);
        $this->assertDatabaseHas('saas_subscriptions', ['id' => $subscription, 'period_ends_at' => '2027-02-21 03:00:00']);
        $this->post(route('saas.billing.cancel'), ['confirm' => '1'])->assertRedirect();
        $this->assertDatabaseHas('saas_billing_agreements', ['remote_subscription_id' => 'sub_1', 'status' => 'closed']);
    }

    public function test_feature_restrictions_apply_to_routes_and_leave_existing_companies_accessible(): void
    {
        $tenant = $this->tenant();
        $owner = $this->owner($tenant)->refresh();
        $this->subscription($tenant, true);
        $this->actingAs($owner)->get('/bi/export')->assertForbidden();
        $this->get('/customers')->assertForbidden();
        $this->get('/whatsapp-inbox')->assertForbidden();
        $this->get(route('saas.mine'))->assertOk()->assertSee('Indisponível');

        $other = $this->tenant('other');
        $this->actingAs($this->owner($other)->refresh())->get('/customers')->assertOk();
    }

    private function subscription(int $tenant, bool $active): int
    {
        $plan = DB::table('saas_plans')->insertGetId(['name' => 'Plano', 'code' => 'base', 'price_cents' => 8500, 'grace_days' => 2,
            'enabled' => true, 'features' => json_encode(['analytics' => false, 'customers' => false, 'whatsapp_inbox' => false])]);
        $end = $active ? now()->addDay() : now()->subDay();

        return DB::table('saas_subscriptions')->insertGetId(['tenant_id' => $tenant, 'plan_id' => $plan, 'status' => 'active',
            'price_cents' => 8500, 'starts_at' => now()->subMonth(), 'period_ends_at' => $end, 'grace_ends_at' => $end->copy()->addDays(2)]);
    }
}
