<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CashRegister;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\BuildsPlatform;
use Tests\TestCase;

class BlindCashClosingTest extends TestCase
{
    use BuildsPlatform, RefreshDatabase;

    private function fixture(bool $blind = true): array
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $owner = $this->owner($tenant);
        $operator = User::factory()->create(['tenant_id' => $tenant, 'role' => 'staff', 'staff_profile' => 'operator']);
        DB::table('user_store_access')->insert(['tenant_id' => $tenant, 'store_id' => $store, 'user_id' => $operator->id]);
        DB::table('stores')->where('id', $store)->update(['cash_blind_closing' => $blind]);
        $this->actingAs($operator);
        $cash = app(CashRegister::class);
        $session = $cash->open(DB::table('stores')->find($store), $operator->id, 12345, (string) Str::uuid());
        $cash->movement(DB::table('cash_sessions')->find($session), $operator->id, 'supply', 6789, 'Fundo adicional conferido', (string) Str::uuid());

        return compact('tenant', 'store', 'owner', 'operator', 'session');
    }

    private function countData(string $amount = '180,00', string $note = 'Contagem da gaveta conferida'): array
    {
        return ['counted' => $amount, 'closing_note' => $note, 'confirmed' => 1, 'request_key' => (string) Str::uuid()];
    }

    public function test_blind_open_turn_hides_summary_and_entries_in_server_response_but_owner_can_follow(): void
    {
        $f = $this->fixture();
        $response = $this->get('/cash/'.$f['session']);
        $response->assertOk()->assertViewHas('blind', true)->assertViewHas('totals', null)->assertViewHas('entries', null)
            ->assertSee('Contagem sem saldo esperado')->assertDontSee('R$ 123,45')->assertDontSee('R$ 67,89')->assertDontSee('R$ 191,34')->assertDontSee('Fundo adicional conferido');
        $this->get('/cash/'.$f['session'].'?blind=0')->assertOk()->assertViewHas('blind', true);
        $this->get('/cash/'.$f['session'].'/print')->assertConflict();
        $this->actingAs($f['owner'])->get('/cash/'.$f['session'])->assertOk()->assertViewHas('blind', false)->assertSee('R$ 191,34')->assertSee('Fundo adicional conferido');
    }

    public function test_count_is_final_idempotent_and_comparison_becomes_visible_after_close(): void
    {
        $f = $this->fixture();
        $url = '/cash/'.$f['session'];
        $data = $this->countData();
        $this->post($url.'/close', $data)->assertRedirect($url)->assertSessionHasNoErrors();
        $this->post($url.'/close', $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('cash_sessions', ['id' => $f['session'], 'counted_cents' => 18000, 'expected_cents' => 19134, 'difference_cents' => -1134, 'blind_closing' => true, 'open_store_id' => null]);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'cash.close')->count());
        $this->get($url)->assertOk()->assertViewHas('blind', false)->assertSee('R$ 191,34')->assertSee('R$ 180,00')->assertSee('R$ -11,34')->assertSee('Fundo adicional conferido');
        $this->get($url.'/print')->assertOk()->assertSee('191,34');
        $this->post($url.'/close', array_replace($data, ['counted' => '191,34']))->assertConflict();
        $this->post($url.'/movements', ['kind' => 'supply', 'amount' => '1,00', 'note' => 'Depois do fechamento', 'request_key' => (string) Str::uuid()])->assertConflict();
    }

    public function test_blind_closing_requires_note_for_every_count_without_revealing_if_it_matches(): void
    {
        $f = $this->fixture();
        $url = '/cash/'.$f['session'].'/close';
        $exact = $this->postJson($url, $this->countData('191,34', ''))->assertUnprocessable()->json('errors.closing_note');
        $different = $this->postJson($url, $this->countData('100,00', ''))->assertUnprocessable()->json('errors.closing_note');
        $this->assertSame($exact, $different);
        $this->assertDatabaseHas('cash_sessions', ['id' => $f['session'], 'closed_at' => null, 'counted_cents' => null]);
        $this->post($url, $this->countData('191,34'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('cash_sessions', ['id' => $f['session'], 'difference_cents' => 0]);
    }

    public function test_policy_is_owner_only_versioned_audited_and_applies_only_to_new_turns(): void
    {
        $f = $this->fixture(false);
        $url = '/cash/stores/'.$f['store'].'/policy';
        $policy = ['blind_closing' => 1, 'revision' => 0, 'confirmed' => 1];
        $this->get('/cash')->assertOk()->assertDontSee('Configurar fechamento do caixa');
        $this->post($url, $policy)->assertForbidden();
        $this->actingAs($f['owner'])->get('/cash')->assertOk()->assertSee('Configurar fechamento do caixa');
        $this->post($url, $policy)->assertRedirect('/cash')->assertSessionHasNoErrors();
        $this->post($url, $policy)->assertConflict();
        $this->assertDatabaseHas('stores', ['id' => $f['store'], 'cash_blind_closing' => true, 'cash_policy_revision' => 1]);
        $this->assertDatabaseHas('cash_sessions', ['id' => $f['session'], 'blind_closing' => false]);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'cash.policy')->count());
        $this->actingAs($f['operator'])->get('/cash/'.$f['session'])->assertOk()->assertSee('R$ 191,34');
        $this->post('/cash/'.$f['session'].'/close', $this->countData('191,34', ''))->assertSessionHasNoErrors();
        $staleStore = DB::table('stores')->find($f['store']);
        $staleStore->cash_blind_closing = false;
        $new = app(CashRegister::class)->open($staleStore, $f['operator']->id, 0, (string) Str::uuid());
        $this->assertDatabaseHas('cash_sessions', ['id' => $new, 'blind_closing' => true]);
        $this->actingAs($f['owner'])->post($url, ['blind_closing' => 0, 'revision' => 1, 'confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('cash_sessions', ['id' => $new, 'blind_closing' => true]);
    }

    public function test_access_is_scoped_and_fresh_role_and_access_are_respected(): void
    {
        $f = $this->fixture();
        $foreign = $this->owner($this->tenant('other'));
        $this->actingAs($foreign)->get('/cash/'.$f['session'])->assertNotFound();
        $this->post('/cash/stores/'.$f['store'].'/policy', ['blind_closing' => 0, 'revision' => 0, 'confirmed' => 1])->assertNotFound();
        $this->actingAs($f['owner']);
        DB::table('user_store_access')->insert(['tenant_id' => $f['tenant'], 'store_id' => $f['store'], 'user_id' => $f['owner']->id]);
        DB::table('users')->where('id', $f['owner']->id)->update(['role' => 'staff', 'staff_profile' => 'operator']);
        $this->get('/cash/'.$f['session'])->assertOk()->assertViewHas('blind', true)->assertDontSee('R$ 191,34');
        DB::table('users')->where('id', $f['owner']->id)->update(['access_enabled' => false]);
        $this->get('/cash/'.$f['session'])->assertForbidden();
        $this->post('/cash/'.$f['session'].'/close', $this->countData())->assertForbidden();
    }

    public function test_configuration_validation_does_not_mutate_store_or_turn(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner']);
        $url = '/cash/stores/'.$f['store'].'/policy';
        $this->postJson($url, ['blind_closing' => 0, 'revision' => 0])->assertUnprocessable();
        $this->postJson($url, ['blind_closing' => 4, 'revision' => 0, 'confirmed' => 1])->assertUnprocessable();
        $this->postJson($url, ['blind_closing' => 0, 'revision' => -1, 'confirmed' => 1])->assertUnprocessable();
        $this->assertDatabaseHas('stores', ['id' => $f['store'], 'cash_blind_closing' => true, 'cash_policy_revision' => 0]);
        $this->assertDatabaseHas('cash_sessions', ['id' => $f['session'], 'blind_closing' => true, 'closed_at' => null]);

    }
}
