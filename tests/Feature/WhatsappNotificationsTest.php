<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CampaignDelivery;
use App\Services\RideProgress;
use App\Services\WhatsappNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\BuildsPlatform;
use Tests\TestCase;

class WhatsappNotificationsTest extends TestCase
{
    use BuildsPlatform, RefreshDatabase;

    private function resetHttp(): void
    {
        $this->app->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
    }

    /**
     * @return array{tenant: int, store: int, connection: int, owner: User}
     */
    private function fixture(array $connection = [], string $slug = 'demo'): array
    {
        $tenant = $this->tenant($slug);
        $store = $this->store($tenant, $slug);
        DB::table('settings')->insertOrIgnore([['key' => 'evolution_url', 'value' => 'https://evolution.example.test'], ['key' => 'evolution_key', 'value' => Crypt::encryptString('global-secret')]]);
        $id = DB::table('whatsapp_connections')->insertGetId($connection + ['tenant_id' => $tenant, 'store_id' => $store, 'phone' => '5511999999999', 'mode' => 'qr', 'instance' => 'tenant-'.$tenant.'-abc', 'secret' => Crypt::encryptString('token'), 'status' => 'connected', 'connected_phone' => '5511999999999', 'connected_at' => now()->subDay(), 'notifications_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return ['tenant' => $tenant, 'store' => $store, 'connection' => $id, 'owner' => $this->owner($tenant)];
    }

    private function noticeOrder(array $f, array $override = []): int
    {
        $order = $this->order($f['tenant'], $f['store']);
        DB::table('orders')->where('id', $order)->update($override + ['status' => 'pending', 'mode' => 'pickup', 'customer_name' => 'maria silva', 'phone' => '(11) 99999-1234', 'whatsapp_opt_in' => true, 'whatsapp_opt_in_at' => now(), 'total_cents' => 5800]);

        return $order;
    }

    private function sendOk(string $id = 'WAID1'): void
    {
        $this->resetHttp();
        Http::fake(['*/message/sendText/*' => Http::response(['key' => ['remoteJid' => '5511999991234@s.whatsapp.net', 'fromMe' => true, 'id' => $id], 'status' => 'PENDING'], 201), '*/webhook/set/*' => Http::response([], 200)]);
    }

    private function service(): WhatsappNotifications
    {
        return app(WhatsappNotifications::class);
    }

    public function test_campaign_queue_rechecks_consent_and_applies_early_and_late_delivery_receipts(): void
    {
        $this->travelTo(now()->startOfMinute());
        $f = $this->fixture();
        $this->actingAs($f['owner']);
        $campaign = DB::table('customer_campaigns')->insertGetId(['store_id' => $f['store'], 'name' => 'Recompra',
            'segment' => 'all', 'message' => 'Veja as novidades.', 'status' => 'active']);
        foreach (['11999991234', '11999991235'] as $phone) {
            DB::table('customer_contact_preferences')->insert(['store_id' => $f['store'], 'customer_key' => $f['tenant'].':'.$phone,
                'whatsapp' => 'allowed', 'phone' => 'unknown']);
            DB::table('customer_campaign_recipients')->insert(['campaign_id' => $campaign, 'customer_key' => $f['tenant'].':'.$phone,
                'phone' => '55'.$phone, 'token' => (string) Str::uuid()]);
        }
        $this->resetHttp();
        Http::preventStrayRequests();
        $service = app(CampaignDelivery::class);
        Http::fake(['*/message/sendText/*' => function () use ($service, $f) {
            $service->receipt($f['connection'], 'CAMPAIGN-ID', 'DELIVERY_ACK');

            return Http::response(['key' => ['id' => 'CAMPAIGN-ID']], 201);
        }]);
        $time = now()->addHour()->timezone('America/Sao_Paulo')->format('Y-m-d\TH:i');
        $schedule = route('customers.campaigns.schedule', [$f['store'], $campaign]);
        $this->post($schedule, ['scheduled_for' => $time, 'confirm' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('customer_campaign_recipients', 2);
        $this->assertSame(0, $service->process());
        Http::assertNothingSent();

        DB::table('customer_contact_preferences')->where('customer_key', $f['tenant'].':11999991235')->update(['whatsapp' => 'blocked']);
        $this->travel(1)->hours();
        $this->assertSame(1, $service->process());
        $this->assertSame(0, $service->process());
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $sent) => $sent['number'] === '5511999991234'
            && str_contains($sent['text'], '/cardapio/demo?campanha=') && str_contains($sent['text'], '/ofertas/'));
        $this->assertDatabaseHas('customer_campaign_recipients', ['phone' => '5511999991234', 'external_id' => 'CAMPAIGN-ID', 'delivery_status' => 'delivered']);
        $this->assertDatabaseHas('customer_campaign_recipients', ['phone' => '5511999991235', 'delivery_status' => 'skipped']);
        $this->assertDatabaseCount('customer_campaign_receipts', 0);

        $event = ['event' => 'MESSAGES_UPDATE', 'instance' => 'tenant-'.$f['tenant'].'-abc',
            'data' => ['keyId' => 'CAMPAIGN-ID', 'status' => 'READ']];
        $hook = '/webhooks/evolution/'.$f['connection'];
        $this->postJson($hook, $event, ['X-Webhook-Token' => 'token'])->assertOk();
        $event['data']['status'] = 'DELIVERED';
        $this->postJson($hook, $event, ['X-Webhook-Token' => 'token'])->assertOk();
        $this->assertDatabaseHas('customer_campaign_recipients', ['external_id' => 'CAMPAIGN-ID', 'delivery_status' => 'read']);
        $recipient = DB::table('customer_campaign_recipients')->where('external_id', 'CAMPAIGN-ID')->firstOrFail();
        $this->get(route('campaigns.unsubscribe', $recipient->token))->assertOk()->assertSee('Parar de receber ofertas');
        $this->get(route('customers.campaigns.show', [$f['store'], $campaign]))->assertOk()->assertSee('Leitura confirmada');
    }

    public function test_uncertain_campaign_sends_are_never_retried_and_queued_sends_can_be_withdrawn(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['owner']);
        $campaign = DB::table('customer_campaigns')->insertGetId(['store_id' => $f['store'], 'name' => 'Recompra',
            'segment' => 'all', 'message' => 'Veja as novidades.', 'status' => 'active']);
        $recipient = DB::table('customer_campaign_recipients')->insertGetId(['campaign_id' => $campaign,
            'customer_key' => $f['tenant'].':11999991234', 'phone' => '5511999991234', 'token' => (string) Str::uuid()]);
        DB::table('customer_contact_preferences')->insert(['store_id' => $f['store'], 'customer_key' => $f['tenant'].':11999991234',
            'whatsapp' => 'allowed', 'phone' => 'unknown']);
        $this->resetHttp();
        Http::preventStrayRequests();
        Http::fake(['*/message/sendText/*' => Http::failedConnection()]);
        $schedule = route('customers.campaigns.schedule', [$f['store'], $campaign]);
        $this->post($schedule, ['confirm' => '1'])->assertRedirect();
        $this->post(route('customers.campaigns.cancel-schedule', [$f['store'], $campaign]))->assertRedirect();
        $service = app(CampaignDelivery::class);
        $this->assertSame(0, $service->process());
        $this->post($schedule, ['confirm' => '1'])->assertRedirect();
        $this->assertSame(1, $service->process());
        $this->assertDatabaseHas('customer_campaign_recipients', ['id' => $recipient, 'delivery_status' => 'uncertain']);
        $this->post($schedule, ['confirm' => '1'])->assertRedirect();
        $this->assertSame(0, $service->process());
        $this->assertDatabaseHas('customer_campaign_recipients', ['id' => $recipient, 'delivery_status' => 'uncertain']);
    }

    public function test_phone_normalization_and_template_rendering(): void
    {
        $this->assertSame('5511999991234', WhatsappNotifications::normalizePhone('(11) 99999-1234'));
        $this->assertSame('551133334444', WhatsappNotifications::normalizePhone('11 3333-4444'));
        $this->assertSame('5511999991234', WhatsappNotifications::normalizePhone('+55 11 99999-1234'));
        $this->assertSame('14155550123', WhatsappNotifications::normalizePhone('+1 415 555 0123'));
        $this->assertNull(WhatsappNotifications::normalizePhone('12345'));
        $this->assertNull(WhatsappNotifications::normalizePhone(''));
        $this->assertSame('Olá Ana, pedido #7 {desconhecida}', WhatsappNotifications::render('Olá {cliente}, pedido {pedido} {desconhecida}', ['cliente' => 'Ana', 'pedido' => '#7']));
    }

    public function test_received_notice_is_queued_once_rendered_and_sent_once_with_the_server_message_id(): void
    {
        $f = $this->fixture();
        $order = $this->noticeOrder($f);
        $first = $this->service()->notify($order, 'received');
        $this->assertNotNull($first);
        $this->assertNull($this->service()->notify($order, 'received'));
        $message = DB::table('whatsapp_messages')->first();
        $this->assertSame(1, DB::table('whatsapp_messages')->count());
        $this->assertSame('5511999991234', $message->to_phone);
        $this->assertSame('queued', $message->status);
        $this->assertStringContainsString('Olá, Maria!', $message->body);
        $this->assertStringContainsString('#'.$order, $message->body);
        $this->assertStringContainsString('/pedido/', $message->body);
        $this->assertStringContainsString('Loja demo', $message->body);
        $this->sendOk('WAID1');
        $this->assertSame(1, $this->service()->process());
        $sent = DB::table('whatsapp_messages')->first();
        $this->assertSame('sent', $sent->status);
        $this->assertSame('WAID1', $sent->external_id);
        $this->assertSame(1, (int) $sent->attempts);
        $this->assertNotNull($sent->sent_at);
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/message/sendText/tenant-'.$f['tenant'].'-abc') && $request['number'] === '5511999991234' && str_contains($request['text'], 'Maria') && $request->header('apikey')[0] === 'global-secret');
        $this->assertSame(0, $this->service()->process());
        Http::assertSentCount(1);
    }

    public function test_nothing_is_queued_without_consent_connection_template_or_a_valid_phone(): void
    {
        $f = $this->fixture();
        $service = $this->service();
        $this->assertNull($service->notify($this->noticeOrder($f, ['whatsapp_opt_in' => false]), 'received'));
        $this->assertNull($service->notify($this->noticeOrder($f, ['phone' => '123']), 'received'));
        $this->assertNull($service->notify($this->noticeOrder($f, ['mode' => 'dine_in']), 'accepted'));
        $this->assertNull($service->notify($this->noticeOrder($f, ['mode' => 'delivery']), 'ready_pickup'));
        $this->assertNull($service->notify($this->noticeOrder($f, ['mode' => 'pickup']), 'out_for_delivery'));
        $this->assertNull($service->notify($this->noticeOrder($f), 'inexistente'));
        DB::table('whatsapp_notification_templates')->insert(['tenant_id' => $f['tenant'], 'store_id' => $f['store'], 'event' => 'accepted', 'enabled' => false, 'body' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull($service->notify($this->noticeOrder($f), 'accepted'));
        DB::table('whatsapp_connections')->update(['notifications_enabled' => false]);
        $this->assertNull($service->notify($this->noticeOrder($f), 'received'));
        DB::table('whatsapp_connections')->update(['notifications_enabled' => true, 'connected_at' => null]);
        $this->assertNull($service->notify($this->noticeOrder($f), 'received'));
        $this->assertSame(0, DB::table('whatsapp_messages')->count());
    }

    public function test_status_changes_by_the_operator_queue_the_matching_notice_once(): void
    {
        $f = $this->fixture();
        $pickup = $this->noticeOrder($f);
        $delivery = $this->noticeOrder($f, ['mode' => 'delivery']);
        $this->actingAs($f['owner']);
        $this->post('/orders/'.$pickup.'/status', ['status' => 'accepted'])->assertRedirect();
        $this->assertDatabaseHas('whatsapp_messages', ['order_id' => $pickup, 'event' => 'accepted']);
        $this->post('/orders/'.$pickup.'/status', ['status' => 'preparing'])->assertRedirect();
        $this->post('/orders/'.$pickup.'/status', ['status' => 'ready'])->assertRedirect();
        $this->assertDatabaseHas('whatsapp_messages', ['order_id' => $pickup, 'event' => 'ready_pickup']);
        $this->post('/orders/'.$delivery.'/status', ['status' => 'accepted'])->assertRedirect();
        $this->post('/orders/'.$delivery.'/status', ['status' => 'preparing'])->assertRedirect();
        $this->post('/orders/'.$delivery.'/status', ['status' => 'ready'])->assertRedirect();
        $this->assertDatabaseMissing('whatsapp_messages', ['order_id' => $delivery, 'event' => 'ready_pickup']);
        $this->post('/orders/'.$delivery.'/status', ['status' => 'cancelled', 'cancellation_reason' => 'Cliente pediu o cancelamento'])->assertRedirect();
        $this->assertDatabaseHas('whatsapp_messages', ['order_id' => $delivery, 'event' => 'cancelled']);
        $body = DB::table('whatsapp_messages')->where('order_id', $delivery)->where('event', 'cancelled')->value('body');
        $this->assertStringContainsString('foi cancelado', $body);
        $this->assertStringNotContainsString('Cliente pediu', $body);
        $this->assertSame(4, DB::table('whatsapp_messages')->count());
    }

    public function test_courier_pickup_queues_out_for_delivery_once_per_dispatch_round(): void
    {
        $f = $this->fixture();
        $order = $this->noticeOrder($f, ['mode' => 'delivery', 'status' => 'ready', 'payment_status' => 'paid', 'payment_method' => 'pix']);
        $driver = $this->driver($f['store']);
        $ride = DB::table('rides')->insertGetId(['tenant_id' => $f['tenant'], 'store_id' => $f['store'], 'order_id' => $order, 'driver_id' => $driver, 'status' => 'assigned', 'rate_mode' => 'fixed', 'fare_cents' => 800, 'created_at' => now(), 'updated_at' => now()]);
        $driverRow = DB::table('drivers')->find($driver);
        app(RideProgress::class)->advance($driverRow, $ride, ['status' => 'collected', 'expected_round' => 1], null);
        $this->assertDatabaseHas('whatsapp_messages', ['order_id' => $order, 'event' => 'out_for_delivery', 'dedupe_key' => $order.':out_for_delivery:1']);
        app(RideProgress::class)->advance($driverRow, $ride, ['status' => 'collected', 'expected_round' => 1], null, true);
        $this->assertSame(1, DB::table('whatsapp_messages')->count());
    }

    public function test_temporary_failures_back_off_and_stop_after_the_limit_while_client_errors_end_at_once(): void
    {
        $f = $this->fixture();
        $service = $this->service();
        $this->resetHttp();
        Http::fake(['*/message/sendText/*' => Http::response(['error' => 'down'], 503)]);
        $id = $service->notify($this->noticeOrder($f), 'received');
        $service->process();
        $row = DB::table('whatsapp_messages')->find($id);
        $this->assertSame('queued', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNotNull($row->next_attempt_at);
        $this->assertSame(0, $service->process());
        foreach ([2, 3, 4] as $attempt) {
            $this->travel(10)->minutes();
            $this->assertSame(1, $service->process());
            $this->assertSame($attempt, (int) DB::table('whatsapp_messages')->find($id)->attempts);
        }
        $this->travel(10)->minutes();
        $service->process();
        $failed = DB::table('whatsapp_messages')->find($id);
        $this->assertSame('failed', $failed->status);
        $this->assertSame(5, (int) $failed->attempts);
        $this->assertStringContainsString('5 tentativas', $failed->error);
        $this->resetHttp();
        Http::fake(['*/message/sendText/*' => Http::response(['message' => 'exists: false'], 400)]);
        $other = $service->notify($this->noticeOrder($f), 'accepted');
        $service->process();
        $this->assertSame('failed', DB::table('whatsapp_messages')->find($other)->status);
        $this->assertSame(1, (int) DB::table('whatsapp_messages')->find($other)->attempts);
        $this->assertStringContainsString('não ter WhatsApp', DB::table('whatsapp_messages')->find($other)->error);
    }

    public function test_messages_wait_for_the_connection_expire_when_stale_and_uncertain_sends_are_never_repeated(): void
    {
        $f = $this->fixture(['status' => 'disconnected']);
        $service = $this->service();
        $this->sendOk();
        $id = $service->notify($this->noticeOrder($f), 'received');
        $this->assertSame(0, $service->process());
        $waiting = DB::table('whatsapp_messages')->find($id);
        $this->assertSame('queued', $waiting->status);
        $this->assertSame(0, (int) $waiting->attempts);
        $this->assertStringContainsString('ficar conectado', $waiting->error);
        Http::assertNothingSent();
        $this->travel(3)->hours();
        $this->assertSame(0, $service->process());
        $this->assertSame('skipped', DB::table('whatsapp_messages')->find($id)->status);
        $this->travel(-3)->hours();
        DB::table('whatsapp_connections')->update(['status' => 'connected']);
        $stuck = DB::table('whatsapp_messages')->insertGetId(['tenant_id' => $f['tenant'], 'store_id' => $f['store'], 'connection_id' => $f['connection'], 'event' => 'accepted', 'dedupe_key' => '9:accepted', 'to_phone' => '5511999991234', 'body' => 'x', 'status' => 'sending', 'claimed_at' => now()->subMinutes(10), 'attempts' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $service->process();
        $this->assertSame('failed', DB::table('whatsapp_messages')->find($stuck)->status);
        $this->assertStringContainsString('Resultado incerto', DB::table('whatsapp_messages')->find($stuck)->error);
        Http::assertNothingSent();
    }

    public function test_each_company_has_its_own_per_minute_limit(): void
    {
        $a = $this->fixture();
        $b = $this->fixture([], 'segunda');
        $this->sendOk();
        $messages = [];
        for ($i = 0; $i < 22; $i++) {
            $messages[] = $this->service()->notify($this->noticeOrder($a), 'received');
        }
        for ($i = 0; $i < 3; $i++) {
            $this->service()->notify($this->noticeOrder($b), 'received');
        }
        $this->service()->process(100);
        $this->assertSame(20, DB::table('whatsapp_messages')->where('tenant_id', $a['tenant'])->where('status', 'sent')->count());
        $this->assertSame(2, DB::table('whatsapp_messages')->where('tenant_id', $a['tenant'])->where('status', 'queued')->count());
        $this->assertSame(3, DB::table('whatsapp_messages')->where('tenant_id', $b['tenant'])->where('status', 'sent')->count());
        $this->travel(2)->minutes();
        Cache::flush();
        $this->service()->process(100);
        $this->assertSame(22, DB::table('whatsapp_messages')->where('tenant_id', $a['tenant'])->where('status', 'sent')->count());
    }

    public function test_delivery_receipts_only_move_forward_and_need_the_token(): void
    {
        $f = $this->fixture();
        $this->sendOk('WAID9');
        $id = $this->service()->notify($this->noticeOrder($f), 'received');
        $this->service()->process();
        $send = fn (array $data, string $event = 'messages.update') => $this->withHeader('x-webhook-token', 'token')->postJson('/webhooks/evolution/'.$f['connection'], ['event' => $event, 'instance' => 'tenant-'.$f['tenant'].'-abc', 'data' => $data]);
        $send(['keyId' => 'WAID9', 'status' => 'SERVER_ACK'])->assertOk();
        $this->assertSame('sent', DB::table('whatsapp_messages')->find($id)->status);
        $send(['keyId' => 'WAID9', 'status' => 'DELIVERY_ACK'])->assertOk();
        $this->assertSame('delivered', DB::table('whatsapp_messages')->find($id)->status);
        $send([['key' => ['id' => 'WAID9'], 'status' => 'READ']])->assertOk();
        $read = DB::table('whatsapp_messages')->find($id);
        $this->assertSame('read', $read->status);
        $this->assertNotNull($read->read_at);
        $send(['keyId' => 'WAID9', 'status' => 'DELIVERY_ACK'])->assertOk();
        $this->assertSame('read', DB::table('whatsapp_messages')->find($id)->status);
        $send(['keyId' => 'OUTRO', 'status' => 'READ'])->assertOk();
        $send(['keyId' => 'WAID9', 'status' => 'ERROR'])->assertOk();
        $this->assertSame('read', DB::table('whatsapp_messages')->find($id)->status);
        $this->withoutHeader('x-webhook-token')->postJson('/webhooks/evolution/'.$f['connection'], ['event' => 'messages.update', 'instance' => 'tenant-'.$f['tenant'].'-abc', 'data' => ['keyId' => 'WAID9', 'status' => 'READ']])->assertForbidden();
    }

    public function test_receipt_for_a_message_of_another_connection_is_ignored(): void
    {
        $a = $this->fixture();
        $b = $this->fixture([], 'segunda');
        $this->sendOk('WAIDA');
        $id = $this->service()->notify($this->noticeOrder($a), 'received');
        $this->service()->process();
        $this->service()->receipt($b['connection'], 'WAIDA', 'READ');
        $this->assertSame('sent', DB::table('whatsapp_messages')->find($id)->status);
    }

    public function test_owner_configures_notices_with_validated_templates_and_the_receipt_webhook_is_registered(): void
    {
        $f = $this->fixture(['notifications_enabled' => false]);
        $this->resetHttp();
        Http::fake(['*/webhook/set/*' => Http::response([], 200)]);
        $this->actingAs($f['owner']);
        $this->get('/whatsapp/'.$f['connection'].'/notifications')->assertOk()->assertSee('Avisos de pedido')->assertSee('Olá, {cliente}! Recebemos seu pedido')->assertSee('Pronto para retirada');
        $templates = collect(WhatsappNotifications::EVENTS)->map(fn ($label, $event) => ['enabled' => 1, 'body' => WhatsappNotifications::DEFAULTS[$event]])->all();
        $this->post('/whatsapp/'.$f['connection'].'/notifications', ['notifications_enabled' => 1, 'templates' => array_replace_recursive($templates, ['received' => ['body' => 'Oi {cliente}, {loja} recebeu o pedido {pedido} de {total}!'], 'accepted' => ['body' => 'Oi {desconhecida}']])])->assertSessionHasErrors('templates.accepted.body');
        $this->assertSame(0, (int) DB::table('whatsapp_connections')->value('notifications_enabled'));
        $templates['accepted']['enabled'] = 0;
        $templates['cancelled']['body'] = '';
        $this->post('/whatsapp/'.$f['connection'].'/notifications', ['notifications_enabled' => 1, 'templates' => $templates])->assertSessionHasErrors('templates.cancelled.body');
        $templates['cancelled']['body'] = WhatsappNotifications::DEFAULTS['cancelled'];
        $templates['received']['body'] = 'Oi {cliente}, {loja} recebeu o pedido {pedido} de {total}!';
        $this->post('/whatsapp/'.$f['connection'].'/notifications', ['notifications_enabled' => 1, 'templates' => $templates])->assertRedirect()->assertSessionHas('success');
        $this->assertSame(1, (int) DB::table('whatsapp_connections')->value('notifications_enabled'));
        $this->assertSame(5, DB::table('whatsapp_notification_templates')->count());
        $this->assertSame(0, (int) DB::table('whatsapp_notification_templates')->where('event', 'accepted')->value('enabled'));
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/webhook/set/') && in_array('MESSAGES_UPDATE', $request['webhook']['events']) && $request['webhook']['headers']['x-webhook-token'] === 'token');
        $this->assertNull($this->service()->notify($this->noticeOrder($f), 'accepted'));
        $this->service()->notify($this->noticeOrder($f), 'received');
        $this->assertStringContainsString('recebeu o pedido', DB::table('whatsapp_messages')->value('body'));
        $this->assertStringContainsString('R$ 58,00', DB::table('whatsapp_messages')->value('body'));
    }

    public function test_message_list_filters_and_manual_retry_of_failed_messages(): void
    {
        $f = $this->fixture();
        $service = $this->service();
        $ok = $service->notify($this->noticeOrder($f), 'received');
        $bad = $service->notify($this->noticeOrder($f), 'accepted');
        DB::table('whatsapp_messages')->where('id', $bad)->update(['status' => 'failed', 'error' => 'O WhatsApp recusou o envio.']);
        $this->actingAs($f['owner']);
        $this->get('/whatsapp/messages')->assertOk()->assertSee('Pedido recebido')->assertSee('Pedido aceito')->assertSee('Reenviar');
        $this->get('/whatsapp/messages?status=failed')->assertOk()->assertSee('O WhatsApp recusou o envio.')->assertDontSee('Pedido recebido');
        $this->get('/whatsapp/messages?status=nada')->assertSessionHasErrors('status');
        $this->post('/whatsapp/messages/'.$ok.'/retry')->assertStatus(409);
        $this->post('/whatsapp/messages/'.$bad.'/retry')->assertRedirect()->assertSessionHas('success');
        $row = DB::table('whatsapp_messages')->find($bad);
        $this->assertSame('queued', $row->status);
        $this->assertSame(0, (int) $row->attempts);
        $this->assertDatabaseHas('audit_events', ['action' => 'whatsapp.message_retry']);
    }

    public function test_other_companies_and_staff_cannot_read_or_change_notices(): void
    {
        $f = $this->fixture();
        $message = $this->service()->notify($this->noticeOrder($f), 'received');
        DB::table('whatsapp_messages')->where('id', $message)->update(['status' => 'failed']);
        $other = $this->tenant('outra');
        $this->actingAs($this->owner($other));
        $this->get('/whatsapp/'.$f['connection'].'/notifications')->assertNotFound();
        $this->post('/whatsapp/'.$f['connection'].'/notifications', ['notifications_enabled' => 0, 'templates' => []])->assertNotFound();
        $this->post('/whatsapp/messages/'.$message.'/retry')->assertStatus(409);
        $this->get('/whatsapp/messages')->assertOk()->assertDontSee('Pedido recebido');
        $this->assertSame('failed', DB::table('whatsapp_messages')->find($message)->status);
        $this->actingAs(User::factory()->create(['tenant_id' => $f['tenant'], 'role' => 'staff']));
        $this->get('/whatsapp/messages')->assertForbidden();
        $this->get('/whatsapp/'.$f['connection'].'/notifications')->assertForbidden();
    }

    public function test_checkout_asks_for_consent_only_when_the_store_can_send_and_stores_it_on_the_order(): void
    {
        $f = $this->fixture();
        $slug = DB::table('stores')->where('id', $f['store'])->value('slug');
        $this->get('/cardapio/'.$slug)->assertOk()->assertSee('name="whatsapp_opt_in"', false)->assertSee('avisos deste pedido pelo WhatsApp');
        DB::table('whatsapp_connections')->update(['notifications_enabled' => false]);
        $this->get('/cardapio/'.$slug)->assertOk()->assertDontSee('name="whatsapp_opt_in"', false);
        DB::table('whatsapp_connections')->update(['notifications_enabled' => true, 'connected_at' => null]);
        $this->get('/cardapio/'.$slug)->assertOk()->assertDontSee('name="whatsapp_opt_in"', false);
    }

    public function test_orders_made_through_the_public_menu_keep_the_customer_choice_and_queue_the_received_notice(): void
    {
        $f = $this->fixture();
        $slug = DB::table('stores')->where('id', $f['store'])->value('slug');
        $product = DB::table('products')->insertGetId(['tenant_id' => $f['tenant'], 'store_id' => $f['store'], 'name' => 'Prato', 'category' => 'Menu', 'price_cents' => 3000]);
        foreach ([true, false] as $optIn) {
            $draft = (string) Str::uuid();
            $payload = ['idempotency_key' => $draft, 'customer_name' => 'Joana Souza', 'phone' => '11 98888-7777', 'mode' => 'pickup', 'payment_method' => 'cash', 'items' => [$product => 1]] + ($optIn ? ['whatsapp_opt_in' => 1] : []);
            $this->post('/cardapio/'.$slug.'/review', $payload)->assertRedirect('/cardapio/'.$slug.'/review/'.$draft);
            $this->post('/cardapio/'.$slug, ['draft_id' => $draft])->assertRedirect();
        }
        $orders = DB::table('orders')->orderBy('id')->get();
        $this->assertCount(2, $orders);
        $this->assertTrue((bool) $orders[0]->whatsapp_opt_in);
        $this->assertNotNull($orders[0]->whatsapp_opt_in_at);
        $this->assertFalse((bool) $orders[1]->whatsapp_opt_in);
        $this->assertSame(1, DB::table('whatsapp_messages')->count());
        $this->assertSame($orders[0]->id, (int) DB::table('whatsapp_messages')->value('order_id'));
        $this->assertSame('5511988887777', DB::table('whatsapp_messages')->value('to_phone'));
    }

    public function test_send_command_works_the_queue(): void
    {
        $f = $this->fixture();
        $this->sendOk();
        $this->service()->notify($this->noticeOrder($f), 'received');
        $this->artisan('whatsapp:send')->assertSuccessful()->expectsOutput('Mensagens processadas: 1');
        $this->assertSame('sent', DB::table('whatsapp_messages')->value('status'));
    }
}
