<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WhatsappNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\BuildsPlatform;
use Tests\TestCase;

class WhatsappInboxTest extends TestCase
{
    use BuildsPlatform, RefreshDatabase;

    private function resetHttp(): void
    {
        $this->app->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
    }

    private function sendOk(string $id = 'OUT1'): void
    {
        $this->resetHttp();
        Http::fake(['*/message/sendText/*' => Http::response(['key' => ['id' => $id]], 201)]);
    }

    /**
     * @return array{tenant: int, store: int, connection: int, owner: User, operator: User, instance: string}
     */
    private function fixture(string $slug = 'demo'): array
    {
        $tenant = $this->tenant($slug);
        $store = $this->store($tenant, $slug);
        DB::table('settings')->insertOrIgnore([['key' => 'evolution_url', 'value' => 'https://evolution.example.test'], ['key' => 'evolution_key', 'value' => Crypt::encryptString('global-secret')]]);
        $instance = 'tenant-'.$tenant.'-abc';
        $connection = DB::table('whatsapp_connections')->insertGetId(['tenant_id' => $tenant, 'store_id' => $store, 'phone' => '5511999999999', 'mode' => 'qr', 'instance' => $instance, 'secret' => Crypt::encryptString('token'), 'status' => 'connected', 'connected_phone' => '5511999999999', 'connected_at' => now()->subDay(), 'notifications_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $operator = User::factory()->create(['role' => 'staff', 'tenant_id' => $tenant, 'staff_profile' => 'operator', 'access_enabled' => true, 'name' => 'Operador Ana']);
        DB::table('user_store_access')->insert(['tenant_id' => $tenant, 'store_id' => $store, 'user_id' => $operator->id]);

        return ['tenant' => $tenant, 'store' => $store, 'connection' => $connection, 'owner' => $this->owner($tenant), 'operator' => $operator, 'instance' => $instance];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function webhook(array $f, array $data, string $event = 'messages.upsert')
    {
        return $this->withHeader('x-webhook-token', 'token')->postJson('/webhooks/evolution/'.$f['connection'], ['event' => $event, 'instance' => $f['instance'], 'data' => $data]);
    }

    /**
     * @return array<string, mixed>
     */
    private function inbound(string $text, string $id = 'IN1', string $phone = '5511988887777', string $name = 'Joana'): array
    {
        return ['key' => ['remoteJid' => $phone.'@s.whatsapp.net', 'fromMe' => false, 'id' => $id], 'pushName' => $name, 'messageType' => 'conversation', 'message' => ['conversation' => $text]];
    }

    private function conversation(): object
    {
        return DB::table('whatsapp_conversations')->first();
    }

    public function test_inbound_messages_create_one_conversation_with_unread_count_and_ignore_repeats_groups_and_media_details(): void
    {
        $f = $this->fixture();
        $this->webhook($f, $this->inbound('Oi, vocês abrem hoje?'))->assertOk();
        $conversation = $this->conversation();
        $this->assertSame('new', $conversation->status);
        $this->assertSame('5511988887777', $conversation->phone);
        $this->assertSame('Joana', $conversation->contact_name);
        $this->assertSame(1, (int) $conversation->unread_count);
        $this->assertSame('Oi, vocês abrem hoje?', $conversation->last_preview);
        $this->webhook($f, $this->inbound('Oi, vocês abrem hoje?'))->assertOk();
        $this->webhook($f, [$this->inbound('Tem pizza?', 'IN2'), ['key' => ['remoteJid' => '1203@g.us', 'fromMe' => false, 'id' => 'G1'], 'message' => ['conversation' => 'grupo']], ['key' => ['remoteJid' => 'status@broadcast', 'fromMe' => false, 'id' => 'S1'], 'message' => ['conversation' => 'status']]])->assertOk();
        $this->webhook($f, ['key' => ['remoteJid' => '5511988887777@s.whatsapp.net', 'fromMe' => false, 'id' => 'IN3'], 'messageType' => 'imageMessage', 'message' => ['imageMessage' => ['url' => 'x']]])->assertOk();
        $this->assertSame(1, DB::table('whatsapp_conversations')->count());
        $this->assertSame(3, DB::table('whatsapp_conversation_messages')->count());
        $this->assertSame(3, (int) $this->conversation()->unread_count);
        $this->assertSame('[Imagem]', DB::table('whatsapp_conversation_messages')->where('external_id', 'IN3')->value('body'));
        $this->withoutHeader('x-webhook-token')->postJson('/webhooks/evolution/'.$f['connection'], ['event' => 'messages.upsert', 'instance' => $f['instance'], 'data' => $this->inbound('x', 'IN9')])->assertForbidden();
        $this->assertSame(3, DB::table('whatsapp_conversation_messages')->count());
    }

    public function test_messages_typed_on_the_phone_join_known_conversations_but_never_create_new_ones(): void
    {
        $f = $this->fixture();
        $echo = fn (string $phone, string $id) => ['key' => ['remoteJid' => $phone.'@s.whatsapp.net', 'fromMe' => true, 'id' => $id], 'messageType' => 'conversation', 'message' => ['conversation' => 'Aviso automático do pedido']];
        $this->webhook($f, $echo('5511977776666', 'E1'))->assertOk();
        $this->assertSame(0, DB::table('whatsapp_conversations')->count());
        $this->webhook($f, $this->inbound('Oi'))->assertOk();
        $this->webhook($f, $echo('5511988887777', 'E2'))->assertOk();
        $this->assertSame(1, DB::table('whatsapp_conversations')->count());
        $out = DB::table('whatsapp_conversation_messages')->where('direction', 'out')->first();
        $this->assertSame('E2', $out->external_id);
        $this->assertNull($out->author_user_id);
        $this->assertSame(1, (int) $this->conversation()->unread_count);
    }

    public function test_customer_can_stop_and_restart_automatic_notices_by_message(): void
    {
        $f = $this->fixture();
        $this->sendOk();
        $order = $this->order($f['tenant'], $f['store']);
        DB::table('orders')->where('id', $order)->update(['phone' => '(11) 98888-7777', 'whatsapp_opt_in' => true, 'mode' => 'pickup', 'status' => 'pending']);
        $this->webhook($f, $this->inbound('quero parar de receber isso por favor'))->assertOk();
        $this->assertSame(0, DB::table('whatsapp_blocked_numbers')->count());
        $this->webhook($f, $this->inbound(' Parar! ', 'IN2'))->assertOk();
        $this->assertSame(1, DB::table('whatsapp_blocked_numbers')->count());
        $this->assertDatabaseHas('whatsapp_conversation_messages', ['direction' => 'system']);
        $this->assertDatabaseHas('audit_events', ['action' => 'whatsapp.opt_out']);
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/message/sendText/') && str_contains($request['text'], 'Combinado') && $request['number'] === '5511988887777');
        $this->assertNull(app(WhatsappNotifications::class)->notify($order, 'accepted'));
        $this->webhook($f, $this->inbound('PARAR', 'IN3'))->assertOk();
        Http::assertSentCount(1);
        $this->webhook($f, $this->inbound('voltar', 'IN4'))->assertOk();
        $this->assertSame(0, DB::table('whatsapp_blocked_numbers')->count());
        $this->assertNotNull(app(WhatsappNotifications::class)->notify($order, 'accepted'));
    }

    public function test_a_resolved_conversation_returns_to_the_list_when_the_customer_writes_again(): void
    {
        $f = $this->fixture();
        $this->webhook($f, $this->inbound('Oi'))->assertOk();
        $this->actingAs($f['owner'])->post('/whatsapp-inbox/'.$this->conversation()->id.'/resolve')->assertRedirect(route('whatsapp.inbox.index'));
        $this->assertSame('resolved', $this->conversation()->status);
        $this->webhook($f, $this->inbound('Esqueci uma coisa', 'IN2'))->assertOk();
        $this->assertSame('new', $this->conversation()->status);
        $this->assertNull($this->conversation()->resolved_at);
    }

    public function test_owner_lists_filters_polls_and_opening_a_conversation_marks_it_read_with_order_context(): void
    {
        $f = $this->fixture();
        $other = $this->store($f['tenant'], 'filial');
        $order = $this->order($f['tenant'], $f['store']);
        DB::table('orders')->where('id', $order)->update(['phone' => '(11) 8888-7777', 'total_cents' => 5800]);
        $foreign = $this->order($f['tenant'], $other);
        DB::table('orders')->where('id', $foreign)->update(['phone' => '(11) 98888-7777']);
        $this->webhook($f, $this->inbound('Meu pedido saiu?'))->assertOk();
        $id = $this->conversation()->id;
        $this->actingAs($f['owner']);
        $this->get('/whatsapp-inbox')->assertOk()->assertSee('Atendimento pelo WhatsApp')->assertSee('Joana')->assertSee('Meu pedido saiu?')->assertSee('1 mensagem(ns) não lida(s).')->assertSee('Atendimento WhatsApp');
        $live = $this->getJson('/whatsapp-inbox/live')->assertOk()->assertJsonPath('unread', 1)->json();
        $this->assertSame(hash('sha256', $live['html']), $live['signature']);
        $this->get('/whatsapp-inbox?view=mine')->assertOk()->assertDontSee('Meu pedido saiu?');
        $this->get('/whatsapp-inbox?view=unassigned')->assertOk()->assertSee('Meu pedido saiu?');
        $this->get('/whatsapp-inbox?view=resolved')->assertOk()->assertDontSee('Meu pedido saiu?');
        $this->get('/whatsapp-inbox?store_id='.$other)->assertOk()->assertDontSee('Meu pedido saiu?');
        $this->get('/whatsapp-inbox?view=nada')->assertSessionHasErrors('view');
        $this->get('/whatsapp-inbox/'.$id)->assertOk()->assertSee('Meu pedido saiu?')->assertSee('Pedido #'.$order)->assertDontSee('Pedido #'.$foreign)->assertSee('R$ 58,00')->assertSee('Assumir atendimento')->assertSee('Marcar como resolvido');
        $this->assertSame(0, (int) $this->conversation()->unread_count);
        $this->getJson('/whatsapp-inbox/live')->assertJsonPath('unread', 0);
        $thread = $this->getJson('/whatsapp-inbox/'.$id.'/messages')->assertOk()->json();
        $this->assertStringContainsString('Meu pedido saiu?', $thread['html']);
    }

    public function test_reply_is_sent_once_recorded_and_assigns_the_attendant(): void
    {
        $f = $this->fixture();
        $this->webhook($f, $this->inbound('Oi'))->assertOk();
        $id = $this->conversation()->id;
        $this->sendOk('OUT1');
        $key = (string) Str::uuid();
        $this->actingAs($f['operator']);
        $this->post('/whatsapp-inbox/'.$id.'/reply', ['body' => 'Olá! Abrimos às 18h.', 'client_key' => $key])->assertRedirect(route('whatsapp.inbox.show', $id))->assertSessionHas('success');
        $this->post('/whatsapp-inbox/'.$id.'/reply', ['body' => 'Olá! Abrimos às 18h.', 'client_key' => $key])->assertRedirect();
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/message/sendText/'.$f['instance']) && $request['number'] === '5511988887777' && $request['text'] === 'Olá! Abrimos às 18h.' && $request->header('apikey')[0] === 'global-secret');
        $out = DB::table('whatsapp_conversation_messages')->where('direction', 'out')->get();
        $this->assertCount(1, $out);
        $this->assertSame('sent', $out[0]->status);
        $this->assertSame('OUT1', $out[0]->external_id);
        $this->assertSame($f['operator']->id, (int) $out[0]->author_user_id);
        $conversation = $this->conversation();
        $this->assertSame('open', $conversation->status);
        $this->assertSame($f['operator']->id, (int) $conversation->assigned_user_id);
        $this->assertSame(0, (int) $conversation->unread_count);
        $this->get('/whatsapp-inbox/'.$id)->assertSee('Operador Ana')->assertSee('Enviada');
        $this->post('/whatsapp-inbox/'.$id.'/reply', ['body' => '   '])->assertSessionHasErrors('body');
        $this->post('/whatsapp-inbox/'.$id.'/reply', ['body' => str_repeat('a', 2001)])->assertSessionHasErrors('body');
    }

    public function test_failed_replies_show_the_reason_and_can_be_retried_and_a_disconnected_number_blocks_sending(): void
    {
        $f = $this->fixture();
        $this->webhook($f, $this->inbound('Oi'))->assertOk();
        $id = $this->conversation()->id;
        $this->actingAs($f['owner']);
        $this->resetHttp();
        Http::fake(['*/message/sendText/*' => Http::response(['message' => 'down'], 503)]);
        $this->post('/whatsapp-inbox/'.$id.'/reply', ['body' => 'Resposta', 'client_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHas('error');
        $failed = DB::table('whatsapp_conversation_messages')->where('direction', 'out')->first();
        $this->assertSame('failed', $failed->status);
        $this->get('/whatsapp-inbox/'.$id)->assertSee('Reenviar')->assertSee('O servidor do WhatsApp falhou');
        $this->sendOk('OUT2');
        $this->post('/whatsapp-inbox/'.$id.'/messages/'.$failed->id.'/retry')->assertRedirect()->assertSessionHas('success');
        $this->assertSame('sent', DB::table('whatsapp_conversation_messages')->find($failed->id)->status);
        $this->post('/whatsapp-inbox/'.$id.'/messages/'.$failed->id.'/retry')->assertStatus(409);
        DB::table('whatsapp_connections')->update(['status' => 'disconnected']);
        $this->get('/whatsapp-inbox/'.$id)->assertSee('desconectado')->assertSee('Reconectar');
        $this->post('/whatsapp-inbox/'.$id.'/reply', ['body' => 'Outra'])->assertSessionHasErrors('body');
        $this->assertSame(1, DB::table('whatsapp_conversation_messages')->where('direction', 'out')->count());
    }

    public function test_reply_rate_limit_is_per_company(): void
    {
        $f = $this->fixture();
        $this->webhook($f, $this->inbound('Oi'))->assertOk();
        $id = $this->conversation()->id;
        $this->sendOk();
        RateLimiter::clear('whatsapp-reply:'.$f['tenant']);
        $this->actingAs($f['owner']);
        for ($i = 0; $i < 30; $i++) {
            RateLimiter::hit('whatsapp-reply:'.$f['tenant'], 60);
        }
        $this->post('/whatsapp-inbox/'.$id.'/reply', ['body' => 'x'])->assertSessionHasErrors('body');
        Http::assertNothingSent();
    }

    public function test_the_echo_of_our_own_send_is_never_duplicated_in_either_order(): void
    {
        $f = $this->fixture();
        $this->webhook($f, $this->inbound('Oi'))->assertOk();
        $id = $this->conversation()->id;
        $echo = ['key' => ['remoteJid' => '5511988887777@s.whatsapp.net', 'fromMe' => true, 'id' => 'OUT1'], 'messageType' => 'conversation', 'message' => ['conversation' => 'Olá']];
        $this->actingAs($f['owner']);
        $this->sendOk('OUT1');
        $this->post('/whatsapp-inbox/'.$id.'/reply', ['body' => 'Olá'])->assertRedirect();
        $this->webhook($f, $echo)->assertOk();
        $this->assertSame(1, DB::table('whatsapp_conversation_messages')->where('direction', 'out')->count());
        $this->webhook($f, ['key' => ['remoteJid' => '5511988887777@s.whatsapp.net', 'fromMe' => true, 'id' => 'OUT2'], 'messageType' => 'conversation', 'message' => ['conversation' => 'Segunda']])->assertOk();
        $this->assertSame(2, DB::table('whatsapp_conversation_messages')->where('direction', 'out')->count());
        $this->sendOk('OUT2');
        $this->post('/whatsapp-inbox/'.$id.'/reply', ['body' => 'Segunda'])->assertRedirect();
        $outs = DB::table('whatsapp_conversation_messages')->where('direction', 'out')->get();
        $this->assertCount(2, $outs);
        $this->assertSame(['OUT1', 'OUT2'], $outs->pluck('external_id')->sort()->values()->all());
        $this->assertSame(2, $outs->whereNotNull('author_user_id')->count());
    }

    public function test_delivery_receipts_update_inbox_replies_only_forward(): void
    {
        $f = $this->fixture();
        $this->webhook($f, $this->inbound('Oi'))->assertOk();
        $id = $this->conversation()->id;
        $this->sendOk('OUT7');
        $this->actingAs($f['owner'])->post('/whatsapp-inbox/'.$id.'/reply', ['body' => 'Oi!'])->assertRedirect();
        $status = fn () => DB::table('whatsapp_conversation_messages')->where('external_id', 'OUT7')->value('status');
        $this->webhook($f, ['keyId' => 'OUT7', 'status' => 'DELIVERY_ACK'], 'messages.update')->assertOk();
        $this->assertSame('delivered', $status());
        $this->webhook($f, ['keyId' => 'OUT7', 'status' => 'READ'], 'messages.update')->assertOk();
        $this->assertSame('read', $status());
        $this->webhook($f, ['keyId' => 'OUT7', 'status' => 'DELIVERY_ACK'], 'messages.update')->assertOk();
        $this->assertSame('read', $status());
    }

    public function test_attendants_take_transfer_resolve_and_reopen_with_a_visible_history(): void
    {
        $f = $this->fixture();
        $this->webhook($f, $this->inbound('Oi'))->assertOk();
        $id = $this->conversation()->id;
        $outsider = User::factory()->create(['role' => 'staff', 'tenant_id' => $f['tenant'], 'staff_profile' => 'operator', 'access_enabled' => true]);
        $foreignOwner = $this->owner($this->tenant('outra'));
        $this->actingAs($f['owner']);
        $this->post('/whatsapp-inbox/'.$id.'/assign', ['user_id' => $f['owner']->id])->assertRedirect();
        $this->assertSame($f['owner']->id, (int) $this->conversation()->assigned_user_id);
        $this->assertSame('open', $this->conversation()->status);
        $this->get('/whatsapp-inbox?view=mine')->assertSee('Joana');
        $this->post('/whatsapp-inbox/'.$id.'/assign', ['user_id' => $outsider->id])->assertSessionHasErrors('user_id');
        $this->post('/whatsapp-inbox/'.$id.'/assign', ['user_id' => $foreignOwner->id])->assertSessionHasErrors('user_id');
        $this->post('/whatsapp-inbox/'.$id.'/assign', ['user_id' => $f['operator']->id])->assertRedirect()->assertSessionHas('success');
        $this->assertSame($f['operator']->id, (int) $this->conversation()->assigned_user_id);
        $system = DB::table('whatsapp_conversation_messages')->where('direction', 'system')->orderBy('id')->pluck('body')->all();
        $this->assertStringContainsString('assumiu o atendimento', $system[0]);
        $this->assertStringContainsString('transferiu o atendimento', $system[1]);
        $this->assertStringContainsString('Operador Ana', $system[1]);
        $this->actingAs($f['operator'])->post('/whatsapp-inbox/'.$id.'/resolve')->assertRedirect(route('whatsapp.inbox.index'));
        $this->assertSame('resolved', $this->conversation()->status);
        $this->get('/whatsapp-inbox')->assertDontSee('Joana');
        $this->get('/whatsapp-inbox?view=resolved')->assertSee('Joana');
        $this->post('/whatsapp-inbox/'.$id.'/reply', ['body' => 'x'])->assertRedirect();
        $this->post('/whatsapp-inbox/'.$id.'/reopen')->assertRedirect();
        $this->assertSame('open', $this->conversation()->status);
        $this->assertDatabaseHas('audit_events', ['action' => 'whatsapp.conversation_assigned']);
    }

    public function test_operators_only_see_their_stores_and_other_roles_and_companies_are_refused(): void
    {
        $f = $this->fixture();
        $second = $this->store($f['tenant'], 'segunda');
        $secondConnection = DB::table('whatsapp_connections')->insertGetId(['tenant_id' => $f['tenant'], 'store_id' => $second, 'phone' => '5511777777777', 'mode' => 'qr', 'instance' => 'tenant-segunda', 'secret' => Crypt::encryptString('token2'), 'status' => 'connected', 'connected_phone' => '5511777777777', 'connected_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->webhook($f, $this->inbound('Cliente da primeira'))->assertOk();
        $this->withHeader('x-webhook-token', 'token2')->postJson('/webhooks/evolution/'.$secondConnection, ['event' => 'messages.upsert', 'instance' => 'tenant-segunda', 'data' => $this->inbound('Cliente da segunda', 'S1', '5511966665555', 'Carlos')])->assertOk();
        $this->assertSame(2, DB::table('whatsapp_conversations')->count());
        $firstId = DB::table('whatsapp_conversations')->where('store_id', $f['store'])->value('id');
        $secondId = DB::table('whatsapp_conversations')->where('store_id', $second)->value('id');
        $this->actingAs($f['operator']);
        $this->get('/whatsapp-inbox')->assertOk()->assertSee('Cliente da primeira')->assertDontSee('Cliente da segunda')->assertSee('Atendimento WhatsApp');
        $this->get('/whatsapp-inbox/'.$firstId)->assertOk();
        $this->get('/whatsapp-inbox/'.$secondId)->assertNotFound();
        $this->get('/whatsapp-inbox/'.$secondId.'/messages')->assertNotFound();
        $this->post('/whatsapp-inbox/'.$secondId.'/reply', ['body' => 'x'])->assertNotFound();
        $this->post('/whatsapp-inbox/'.$secondId.'/resolve')->assertNotFound();
        $this->get('/whatsapp-inbox?store_id='.$second)->assertNotFound();
        foreach (['kitchen', 'waiter'] as $profile) {
            $this->actingAs(User::factory()->create(['role' => 'staff', 'tenant_id' => $f['tenant'], 'staff_profile' => $profile, 'access_enabled' => true]))->get('/whatsapp-inbox')->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'staff', 'tenant_id' => $f['tenant'], 'staff_profile' => 'operator', 'access_enabled' => false]))->get('/whatsapp-inbox')->assertForbidden();
        $this->actingAs($this->owner($this->tenant('outra')))->get('/whatsapp-inbox/'.$firstId)->assertNotFound();
        $this->get('/whatsapp-inbox')->assertOk()->assertDontSee('Cliente da primeira');
        $this->actingAs($this->owner($f['tenant']))->get('/whatsapp-inbox')->assertSee('Cliente da primeira')->assertSee('Cliente da segunda');
        auth()->logout();
        $this->get('/whatsapp-inbox')->assertRedirect('/login');
    }
}
