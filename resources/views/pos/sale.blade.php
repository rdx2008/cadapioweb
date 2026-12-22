@extends('pos.layout')
@section('content')
<div class="ops-sale-title"><h1>Frente de caixa</h1><p>Venda e acompanhe a operação na mesma tela.</p></div><div class="pos-sale-shell">
<form method="post" action="{{ route('pos.prepare',$store->id) }}" data-menu-cart data-pos-cart data-pos-restore="{{ old('idempotency_key')?'1':'0' }}">@csrf
<input type="hidden" name="idempotency_key" value="{{ old('idempotency_key',(string)Illuminate\Support\Str::uuid()) }}">
@if($tab)<input type="hidden" name="dining_tab_id" value="{{ $tab->id }}">@endif
@php($cartSeed=['cart_lines'=>old('cart_lines'),'items'=>[],'choices'=>[],'variants'=>[]])
<div data-cart-payload></div><script type="application/json" data-cart-seed>@json($cartSeed)</script>
<div class="pos-workspace"><section class="pos-catalog"><p class="notice">@if($cashSession)Caixa #{{ $cashSession->id }} aberto. <a href="{{ route('cash.show',$cashSession->id) }}">Acompanhar turno</a>@else
Caixa fechado. <a href="{{ route('cash.index') }}">Abra o caixa</a> antes de confirmar um recebimento presencial.@endif</p><label class="pos-search">Buscar produto<input type="search" data-menu-search placeholder="Buscar produto pelo nome" autocomplete="off"></label>
<nav class="pos-categories" aria-label="Categorias"><button type="button" data-pos-category="" aria-pressed="true">Todos</button>@foreach($products->groupBy('category') as $category=>$rows)<button type="button" data-pos-category="category-{{ $loop->index }}" aria-pressed="false">{{ $category }}</button>@endforeach</nav><p class="muted">Toque em um produto para adicionar.</p><p data-search-empty hidden class="empty">Nenhum produto encontrado.</p>
@include('partials.menu-products')
<p class="muted">Produtos com opções abrem uma janela para você escolher.</p><a href="{{ route('pos.index') }}">Trocar loja / iniciar outra venda</a></section>
<aside class="pos-cart"><div class="pos-cart-title"><h1>Nova venda <span data-menu-count>0</span></h1><button type="button" class="outline" data-pos-clear>Limpar</button></div><label>Nome do cliente <span data-pos-optional>(opcional no atendimento local)</span><input name="customer_name" @readonly($tab!==null) maxlength="120" value="{{ old('customer_name',$tab?->guest_label??$tab?->table_name) }}" autocomplete="name"></label><p data-cart-message role="status" aria-live="polite"></p><div data-menu-lines class="bag-lines"></div>
@if($tab)<p class="notice"><strong>{{ $tab->table_name }} · Comanda #{{ $tab->id }}</strong><br>Consumo no local. <a href="{{ route('dining.show',$tab->id) }}">Voltar à comanda</a></p>@endif
<div class="pos-cart-settings"><label @if($tab) hidden @endif>Como chegou o pedido?<select name="pos_channel"><option value="counter" @selected(old('pos_channel','counter')==='counter')>Balcão</option><option value="phone" @selected(old('pos_channel')==='phone')>Telefone</option><option value="whatsapp" @selected(old('pos_channel')==='whatsapp')>WhatsApp</option></select></label>
<label>Como o cliente vai receber?<select name="mode" data-mode>@if($tab)<option value="dine_in">Consumo no local · {{ $tab->table_name }}</option>@else
<option value="pickup" @selected(old('mode','pickup')==='pickup')>Retirada no balcão</option><option value="delivery" @selected(old('mode')==='delivery')>Enviar para o endereço do cliente</option>@endif</select></label></div>
<label>Como deseja cobrar?<select name="payment_method" data-payment-method required>@foreach($methods as $value=>$label)<option value="{{ $value }}" @selected(old('payment_method')===$value)>{{ ['cash'=>'Dinheiro','pix'=>'Pix conferido manualmente','card'=>'Cartão na maquininha','online_infinitepay'=>'Enviar link · InfinitePay','online_pagbank'=>'Enviar link · PagBank'][$value] }}</option>@endforeach</select></label><div class="pos-total"><div><span>Produtos</span><strong data-menu-subtotal>R$ 0,00</strong></div><div><span>Frete</span><strong data-menu-freight>Sem frete</strong></div><div class="pos-total-main"><strong>Total</strong><strong data-menu-total>R$ 0,00</strong></div></div><span data-mobile-total hidden></span>
<button type="button" class="pos-primary" data-pos-continue @disabled(!$methods||$products->isEmpty())>Continuar para entrega e pagamento →</button><small>Você confere tudo antes de confirmar.</small></aside></div>
<dialog class="pos-checkout" data-pos-checkout><div class="pos-dialog-head"><h2>{{ $tab?'Conferir lançamento da mesa':'Entrega e pagamento' }}</h2><button type="button" class="outline" data-pos-back>Voltar à venda</button></div><p class="muted">Preencha o necessário e revise antes de enviar.</p><div class="fields">
@if($tab)@include('pos.dining-person')@endif
<label>Telefone / WhatsApp<input name="phone" minlength="8" maxlength="25" value="{{ old('phone') }}" inputmode="tel" autocomplete="tel"></label>
@if(old('loyalty_code') || app(\App\Services\LoyaltyRedemptions::class)->offered($store))
    <label>Código de fidelidade (opcional)
        <input name="loyalty_code" maxlength="25" autocomplete="off" spellcheck="false" value="{{ is_string(old('loyalty_code')) ? old('loyalty_code') : '' }}">
        <small>Informe o telefone cadastrado e confira o desconto na revisão.</small>
    </label>
@endif
@if(app(App\Services\WhatsappNotifications::class)->acceptsOptIn($store->id))<label class="option-choice full"><input type="checkbox" name="whatsapp_opt_in" value="1" @checked(old('whatsapp_opt_in'))> O cliente aceitou receber avisos deste pedido pelo WhatsApp</label>@endif
@include('partials.delivery-address',['postcodeUrl'=>route('pos.postcode',$store->id),'deliveryUrl'=>route('pos.delivery',$store->id)])
<label data-delivery-field>Motoboy<select name="preferred_driver_id"><option value="">Fila automática · solicitar quando estiver pronto</option>@foreach($drivers as $driver)<option value="{{ $driver->id }}" @selected(old('preferred_driver_id')==$driver->id)>{{ $driver->name }}</option>@endforeach</select><small>A escolha não reserva o motoboy. Ele precisa estar disponível e aceitar a oferta no despacho. Sem motoboy disponível, confira a entrega no sistema.</small></label>

<label data-cash-change>Troco para quanto? (opcional)<input name="change_for" inputmode="decimal" maxlength="10" value="{{ old('change_for',old('change_for_cents')?number_format(old('change_for_cents')/100,2,',',''):'') }}" placeholder="Ex.: 50,00"></label>
<label data-pos-received>Você já recebeu?<select name="received"><option value="no" @selected(old('received','no')==='no')>Ainda não · cobrar ao finalizar o atendimento</option><option value="yes" @selected(old('received')==='yes')>Sim · conferi o recebimento</option></select><small>Dinheiro, Pix e maquininha são conferidos pelo operador.</small></label>
<p class="notice full" data-pos-online hidden>O cliente receberá um link para pagar. O sistema consulta o provedor e só permite iniciar o preparo após confirmar o pagamento. Nenhuma mensagem é enviada automaticamente.</p></div><button class="pos-primary" type="submit">Revisar pedido →</button></dialog></form><aside class="pos-operation" data-ops-root><h2>Acompanhar operação</h2><p data-ops-message role="status">Carregando operação…</p><div data-ops-feed data-url="{{ route('pos.operations',$store->id) }}"><p>Consultando pedidos desta loja.</p></div></aside></div>
@endsection
