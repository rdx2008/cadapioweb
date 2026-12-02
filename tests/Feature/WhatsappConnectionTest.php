<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WhatsappConnections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\BuildsPlatform;
use Tests\TestCase;

class WhatsappConnectionTest extends TestCase
{
    use BuildsPlatform, RefreshDatabase;

    private const SERVER = 'https://evolution.example.test';

    private const QR = 'data:image/png;base64,YQ==';

    private function server(): void
    {
        DB::table('settings')->insert([['key' => 'evolution_url', 'value' => self::SERVER], ['key' => 'evolution_key', 'value' => Crypt::encryptString('global-secret')]]);
    }

    /**
     * @return array{tenant: int, store: int, owner: User, connection: int}
     */
    private function connection(string $status = 'connecting', array $override = []): array
    {
        $tenant = $this->tenant();
        $store = $this->store($tenant);
        $this->server();
        $connection = DB::table('whatsapp_connections')->insertGetId($override + ['tenant_id' => $tenant, 'store_id' => $store, 'phone' => '5511999999999', 'mode' => 'qr', 'instance' => 'tenant-'.$tenant.'-abc', 'secret' => Crypt::encryptString('token'), 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);

        return ['tenant' => $tenant, 'store' => $store, 'owner' => $this->owner($tenant), 'connection' => $connection];
    }

    /**
     * A second Http::fake() does not replace the first one, so each new script starts from a clean client.
     */
    private function resetHttp(): void
    {
        $this->app->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
    }

    private function fakeServer(?string $state, ?string $ownerJid = null, ?string $name = 'Loja Teste'): void
    {
        $this->resetHttp();
        Http::fake([
            '*/instance/connectionState/*' => $state === null ? Http::response([], 404) : Http::response(['instance' => ['instanceName' => 'x', 'state' => $state]]),
            '*/instance/fetchInstances*' => Http::response([['name' => 'x', 'ownerJid' => $ownerJid, 'profileName' => $name]]),
            '*/instance/connect/*' => Http::response(['base64' => self::QR, 'code' => 'abc', 'count' => 1]),
            '*/instance/create' => Http::response(['instance' => []]),
            '*/webhook/set/*' => Http::response(['webhook' => []]),
            '*/instance/logout/*' => Http::response(['status' => 'SUCCESS']),
        ]);
    }

    public function test_samephone_accepts_the_brazilian_ninth_digit_variation_only(): void
    {
        $this->assertTrue(WhatsappConnections::samePhone('5511999999999', '5511999999999'));
        $this->assertTrue(WhatsappConnections::samePhone('5511999999999', '551199999999'));
        $this->assertTrue(WhatsappConnections::samePhone('+55 (11) 99999-9999', '551199999999'));
        $this->assertFalse(WhatsappConnections::samePhone('5511999999999', '5511888888888'));
        $this->assertFalse(WhatsappConnections::samePhone('5511999999999', '5521999999999'));
        $this->assertFalse(WhatsappConnections::samePhone('', ''));
    }

    public function test_confirmed_scan_connects_with_the_real_number_and_records_history(): void
    {
        $f = $this->connection();
        $this->fakeServer('open', '5511999999999:12@s.whatsapp.net');
        $this->actingAs($f['owner'])->getJson('/whatsapp/'.$f['connection'].'/refresh')->assertOk()->assertJsonPath('status', 'connected')->assertJsonPath('label', 'Conectado')->assertJsonPath('connected_phone', '5511999999999')->assertJsonPath('error', null);
        $row = DB::table('whatsapp_connections')->first();
        $this->assertSame('connected', $row->status);
        $this->assertSame('Loja Teste', $row->profile_name);
        $this->assertNotNull($row->connected_at);
        $this->assertDatabaseHas('whatsapp_connection_events', ['connection_id' => $f['connection'], 'kind' => 'connected']);
        $this->getJson('/whatsapp/'.$f['connection'].'/refresh')->assertOk();
        Http::assertSentCount(3);
        $this->assertSame(1, DB::table('whatsapp_connection_events')->count());
    }

    public function test_a_different_number_is_not_accepted_and_the_owner_is_told_to_reconnect(): void
    {
        $f = $this->connection();
        $this->fakeServer('open', '5521888888888@s.whatsapp.net');
        $this->actingAs($f['owner'])->getJson('/whatsapp/'.$f['connection'].'/refresh')->assertOk()->assertJsonPath('status', 'number_mismatch')->assertJsonPath('connected_phone', '5521888888888');
        $this->assertStringContainsString('diferente do informado', DB::table('whatsapp_connections')->value('last_error'));
        $this->get('/dashboard')->assertOk()->assertSee('o número lido é diferente do informado')->assertSee('Reconectar agora');
        $this->get('/whatsapp/'.$f['connection'])->assertOk()->assertSee('Número diferente do informado')->assertSee('Desconectar');
    }

    public function test_server_without_account_data_still_connects_and_the_number_is_checked_later(): void
    {
        $f = $this->connection();
        Http::fake(['*/instance/connectionState/*' => Http::response(['instance' => ['state' => 'open']]), '*/instance/fetchInstances*' => Http::response([], 500)]);
        $this->actingAs($f['owner'])->getJson('/whatsapp/'.$f['connection'].'/refresh')->assertOk()->assertJsonPath('status', 'connected')->assertJsonPath('connected_phone', null);
        $this->resetHttp();
        Http::fake(['*/instance/connectionState/*' => Http::response(['instance' => ['state' => 'open']]), '*/instance/fetchInstances*' => Http::response([['ownerJid' => '5521888888888@s.whatsapp.net']])]);
        DB::table('whatsapp_connections')->update(['status' => 'connecting']);
        $this->getJson('/whatsapp/'.$f['connection'].'/refresh')->assertJsonPath('status', 'number_mismatch');
    }

    public function test_webhook_updates_state_and_a_dropped_session_raises_an_alert(): void
    {
        $f = $this->connection('connected', ['connected_phone' => '5511999999999', 'connected_at' => now()->subDay()]);
        $this->fakeServer('close');
        $send = fn (array $payload) => $this->withHeader('x-webhook-token', 'token')->postJson('/webhooks/evolution/'.$f['connection'], $payload + ['instance' => 'tenant-'.$f['tenant'].'-abc']);
        $send(['event' => 'connection.update', 'data' => ['state' => 'close']])->assertOk();
        $row = DB::table('whatsapp_connections')->first();
        $this->assertSame('disconnected', $row->status);
        $this->assertNotNull($row->disconnected_at);
        $this->assertDatabaseHas('whatsapp_connection_events', ['kind' => 'disconnected']);
        $this->actingAs($f['owner'])->get('/dashboard')->assertOk()->assertSee('a sessão foi desconectada')->assertSee('Reconectar agora');
        $send(['event' => 'connection.update', 'data' => ['state' => 'close']])->assertOk();
        $this->assertSame(1, DB::table('whatsapp_connection_events')->count());
        $send(['event' => 'qrcode.updated', 'data' => ['qrcode' => ['base64' => self::QR]]])->assertOk();
        $this->assertSame('connecting', DB::table('whatsapp_connections')->value('status'));
        $send(['event' => 'connection.update', 'data' => ['state' => 'weird']])->assertOk();
        $this->assertSame('connecting', DB::table('whatsapp_connections')->value('status'));
        $this->withoutHeader('x-webhook-token')->post('/webhooks/evolution/'.$f['connection'], ['instance' => 'tenant-'.$f['tenant'].'-abc', 'data' => ['state' => 'open']])->assertForbidden();
    }

    public function test_close_events_while_waiting_for_the_scan_do_not_count_as_a_drop(): void
    {
        $f = $this->connection('connecting');
        $this->withHeader('x-webhook-token', 'token')->postJson('/webhooks/evolution/'.$f['connection'], ['event' => 'connection.update', 'instance' => 'tenant-'.$f['tenant'].'-abc', 'data' => ['state' => 'close']])->assertOk();
        $this->assertSame('connecting', DB::table('whatsapp_connections')->value('status'));
        $this->assertSame(0, DB::table('whatsapp_connection_events')->count());
        $this->actingAs($f['owner'])->get('/dashboard')->assertOk()->assertDontSee('data-whatsapp-alert', false);
    }

    public function test_reconcile_detects_drops_skips_fresh_checks_and_survives_server_failures(): void
    {
        $dropped = $this->connection('connected', ['connected_phone' => '5511999999999', 'connected_at' => now()->subDay()]);
        $stillUp = DB::table('whatsapp_connections')->insertGetId(['tenant_id' => $dropped['tenant'], 'store_id' => $this->store($dropped['tenant'], 'segunda'), 'phone' => '5511888888888', 'mode' => 'qr', 'instance' => 'tenant-up', 'secret' => Crypt::encryptString('token'), 'status' => 'connected', 'connected_phone' => '5511888888888', 'connected_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);
        $fresh = DB::table('whatsapp_connections')->insertGetId(['tenant_id' => $dropped['tenant'], 'store_id' => $this->store($dropped['tenant'], 'terceira'), 'phone' => '5511777777777', 'mode' => 'qr', 'instance' => 'tenant-fresh', 'secret' => Crypt::encryptString('token'), 'status' => 'connected', 'connected_phone' => '5511777777777', 'connected_at' => now(), 'last_checked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $waba = DB::table('whatsapp_connections')->insertGetId(['tenant_id' => $dropped['tenant'], 'store_id' => $this->store($dropped['tenant'], 'quarta'), 'phone' => '5511666666666', 'mode' => 'waba', 'instance' => 'tenant-waba', 'secret' => Crypt::encryptString('token'), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        Http::fake(fn (HttpRequest $request) => str_contains($request->url(), 'tenant-up') ? Http::response(['instance' => ['state' => 'open']]) : Http::response(['instance' => ['state' => 'close']]));
        $this->assertSame(2, app(WhatsappConnections::class)->reconcile());
        $this->assertSame('disconnected', DB::table('whatsapp_connections')->where('id', $dropped['connection'])->value('status'));
        $this->assertSame('connected', DB::table('whatsapp_connections')->where('id', $stillUp)->value('status'));
        $this->assertSame('connected', DB::table('whatsapp_connections')->where('id', $fresh)->value('status'));
        $this->assertSame('pending', DB::table('whatsapp_connections')->where('id', $waba)->value('status'));
        $this->assertSame(0, app(WhatsappConnections::class)->reconcile());
        DB::table('whatsapp_connections')->where('id', $stillUp)->update(['last_checked_at' => now()->subMinutes(2)]);
        $this->resetHttp();
        Http::fake(['*' => Http::response([], 500)]);
        $this->assertSame(1, app(WhatsappConnections::class)->reconcile());
        $this->assertSame('connected', DB::table('whatsapp_connections')->where('id', $stillUp)->value('status'));
        $this->assertStringContainsString('não respondeu', DB::table('whatsapp_connections')->where('id', $stillUp)->value('last_error'));
        $this->artisan('whatsapp:reconcile')->assertSuccessful();
    }

    public function test_reconcile_does_nothing_without_a_configured_server(): void
    {
        $f = $this->connection('connected');
        DB::table('settings')->delete();
        Http::fake();
        $this->assertSame(0, app(WhatsappConnections::class)->reconcile());
        Http::assertNothingSent();
        $this->assertSame('connected', DB::table('whatsapp_connections')->where('id', $f['connection'])->value('status'));
    }

    public function test_page_shows_a_qr_and_renews_it_and_disconnect_closes_the_session(): void
    {
        $f = $this->connection('pending');
        $this->fakeServer('connecting');
        $this->actingAs($f['owner'])->get('/whatsapp/'.$f['connection'])->assertOk()->assertSee(self::QR, false)->assertSee('Aguardando a leitura do QR Code')->assertSee('whatsapp.js', false)->assertDontSee('global-secret');
        $this->assertSame('connecting', DB::table('whatsapp_connections')->value('status'));
        $this->getJson('/whatsapp/'.$f['connection'].'/qr')->assertOk()->assertJsonPath('qr', self::QR);
        $this->resetHttp();
        Http::fake(['*/instance/connectionState/*' => Http::response(['instance' => ['state' => 'connecting']]), '*/instance/connect/*' => Http::response(['base64' => 'javascript:alert(1)'])]);
        $this->getJson('/whatsapp/'.$f['connection'].'/qr')->assertOk()->assertJsonPath('qr', null);
        DB::table('whatsapp_connections')->update(['status' => 'connected', 'connected_phone' => '5511999999999', 'connected_at' => now()]);
        $this->getJson('/whatsapp/'.$f['connection'].'/qr')->assertJsonPath('qr', null);
        $this->fakeServer('open', '5511999999999@s.whatsapp.net');
        $this->post('/whatsapp/'.$f['connection'].'/disconnect', [])->assertSessionHasErrors('confirmation');
        $this->post('/whatsapp/'.$f['connection'].'/disconnect', ['confirmation' => 1])->assertRedirect('/dashboard#whatsapp')->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'DELETE' && str_contains($request->url(), '/instance/logout/tenant-'));
        $this->assertSame('disconnected', DB::table('whatsapp_connections')->value('status'));
        $this->assertDatabaseHas('audit_events', ['action' => 'whatsapp.disconnected']);
        $this->get('/dashboard')->assertSee('Reconectar agora');
    }

    public function test_disconnect_is_not_recorded_when_the_server_is_unreachable(): void
    {
        $f = $this->connection('connected', ['connected_phone' => '5511999999999', 'connected_at' => now()]);
        Http::fake(['*' => Http::response([], 500)]);
        $this->actingAs($f['owner'])->post('/whatsapp/'.$f['connection'].'/disconnect', ['confirmation' => 1])->assertSessionHasErrors('whatsapp');
        $this->assertSame('connected', DB::table('whatsapp_connections')->value('status'));
        $this->assertSame(0, DB::table('whatsapp_connection_events')->count());
    }

    public function test_changing_the_number_is_only_allowed_after_disconnecting(): void
    {
        $f = $this->connection('connected', ['connected_phone' => '5511999999999', 'connected_at' => now()]);
        $this->fakeServer('open', '5511999999999@s.whatsapp.net');
        $this->actingAs($f['owner'])->post('/whatsapp/connect', ['store_id' => $f['store'], 'phone' => '5511888888888', 'mode' => 'qr'])->assertStatus(422);
        $this->post('/whatsapp/connect', ['store_id' => $f['store'], 'phone' => '5511999999999', 'mode' => 'qr'])->assertRedirect(route('whatsapp.show', $f['connection']));
        DB::table('whatsapp_connections')->update(['status' => 'disconnected']);
        $this->post('/whatsapp/connect', ['store_id' => $f['store'], 'phone' => '5511888888888', 'mode' => 'qr'])->assertOk()->assertSee(self::QR, false)->assertSee('5511888888888');
        $row = DB::table('whatsapp_connections')->first();
        $this->assertSame('connecting', $row->status);
        $this->assertSame('5511888888888', $row->phone);
        $this->assertNull($row->connected_phone);
        $this->assertSame(1, DB::table('whatsapp_connections')->count());
        $this->post('/whatsapp/connect', ['store_id' => $f['store'], 'phone' => '5511888888888', 'mode' => 'waba'])->assertStatus(422);
    }

    public function test_a_wrong_number_is_logged_out_before_the_new_number_is_requested(): void
    {
        $f = $this->connection('number_mismatch', ['connected_phone' => '5521888888888']);
        $this->fakeServer('connecting');
        $this->actingAs($f['owner'])->post('/whatsapp/connect', ['store_id' => $f['store'], 'phone' => '5521888888888', 'mode' => 'qr'])->assertOk();
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'DELETE' && str_contains($request->url(), '/instance/logout/'));
        $this->assertSame('5521888888888', DB::table('whatsapp_connections')->value('phone'));
        $this->assertSame('connecting', DB::table('whatsapp_connections')->value('status'));
    }

    public function test_other_companies_and_staff_cannot_see_or_change_a_connection(): void
    {
        $f = $this->connection();
        $this->fakeServer('open', '5511999999999@s.whatsapp.net');
        $other = $this->tenant('outra');
        $this->actingAs($this->owner($other));
        foreach (['/whatsapp/'.$f['connection'], '/whatsapp/'.$f['connection'].'/qr', '/whatsapp/'.$f['connection'].'/refresh'] as $url) {
            $this->get($url)->assertNotFound();
        }
        $this->post('/whatsapp/'.$f['connection'].'/disconnect', ['confirmation' => 1])->assertNotFound();
        $this->get('/dashboard')->assertOk()->assertDontSee('data-whatsapp-alert', false);
        $this->actingAs(User::factory()->create(['tenant_id' => $f['tenant'], 'role' => 'staff']))->get('/whatsapp/'.$f['connection'])->assertForbidden();
        $this->assertSame('connecting', DB::table('whatsapp_connections')->value('status'));
    }

    public function test_admin_can_test_the_central_server(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/admin/evolution/test')->assertSessionHasErrors('evolution');
        $this->server();
        Http::fake(['*/instance/fetchInstances*' => Http::sequence()->push([], 200)->push(['message' => 'Unauthorized'], 401)->push([], 500)]);
        $this->post('/admin/evolution/test')->assertSessionHas('success');
        $this->post('/admin/evolution/test')->assertSessionHasErrors(['evolution' => 'O servidor respondeu, mas recusou a chave administrativa.']);
        $this->post('/admin/evolution/test')->assertSessionHasErrors('evolution');
        $this->actingAs($this->owner($this->tenant()))->post('/admin/evolution/test')->assertForbidden();
        $this->actingAs($admin)->get('/admin')->assertOk()->assertSee('Testar servidor');
    }
}
