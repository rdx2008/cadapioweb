@extends('menu-layout')
@section('content')
<section class="menu-cover {{ $store->cover_path?'has-photo':'' }}">
@if($store->cover_path)<img src="/media/stores/{{ $store->id }}/cover?v={{ urlencode($store->updated_at) }}" alt="" class="cover-photo">@endif
<div class="cover-copy"><span>ESCOLHA. APROVEITE. REPITA.</span><h1>Hoje combina<br>com algo especial.</h1><p>Da nossa cozinha para o seu momento.</p></div><div class="cover-decoration" aria-hidden="true">✳</div>
</section>
<section class="restaurant-intro"><div class="restaurant-logo">@if($store->logo_path)<img src="/media/stores/{{ $store->id }}/logo?v={{ urlencode($store->updated_at) }}" alt="Logo {{ $store->name }}">@else{{ mb_strtoupper(mb_substr($store->name,0,2)) }}@endif</div><div><span class="menu-kicker">BEM-VINDO À NOSSA CASA</span><h2>{{ $store->name }}</h2><p><span class="open-status {{ $isOpen?'':'closed' }}">● {{ $isOpen?'Aberto agora':'Fechado no momento' }}</span><span> · Retirada @if($hasDelivery)e entrega @endif</span></p><p class="muted">{{ $store->address }}</p></div><div class="restaurant-hours"><small>Horários de hoje</small><strong>{{ app(App\Services\StoreAvailability::class)->todayLabel($store) }}</strong><small>Pedido mínimo R$ {{ number_format($store->minimum_order_cents/100,2,',','.') }}</small></div></section>
@php($scheduleSlots=app(App\Services\OrderScheduling::class)->slots($store))
<form method="post" action="/cardapio/{{ $store->slug }}/review" data-menu-cart>@csrf
<input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) Illuminate\Support\Str::uuid()) }}">
@php($cartSeed = ['cart_lines'=>old('cart_lines'),'items'=>old('items',[]),'choices'=>old('choices',[]),'variants'=>old('variants',[])])
<div data-cart-payload></div><script type="application/json" data-cart-seed>@json($cartSeed)</script><p data-cart-message role="status" aria-live="polite"></p><div class="menu-layout"><div class="menu-catalog">
<div class="catalog-tools"><nav class="category-pills" aria-label="Categorias">@foreach($products->groupBy('category') as $category=>$categoryProducts)<a href="#category-{{ $loop->index }}">{{ $category }}</a>@endforeach</nav><label class="menu-search"><span>⌕</span><input type="search" data-menu-search placeholder="O que você quer saborear?" aria-label="Buscar produto"></label></div>
@if($products->isNotEmpty())<div class="discovery-banner"><span class="discovery-spark">✦</span><div><strong>Encontre seu novo favorito</strong><span>Escolha um prato e deixe o resto com a gente.</span></div></div>@endif
@if($products->isNotEmpty())<section class="menu-discover"><div class="category-heading"><h2>Para começar bem</h2><span>Explore o cardápio</span></div><div class="discover-products">@foreach(($products->where('featured',true)->isNotEmpty()?$products->where('featured',true):$products)->take(6) as $suggestion)<button type="button" class="discover-product" data-discover-open="product-title-{{ $suggestion->id }}">@if($suggestion->photo_path)<img src="/media/products/{{ $suggestion->id }}?v={{ urlencode($suggestion->updated_at) }}" alt="{{ $suggestion->name }}" loading="lazy">@else<span class="discover-art" aria-hidden="true">✳</span>@endif<span class="discover-copy"><strong>{{ $suggestion->name }}</strong><span>{{ $suggestion->uses_variants ? 'A partir de ' : '' }}R$ {{ number_format(($suggestion->display_price_cents??$suggestion->price_cents)/100,2,',','.') }} <b>+</b></span></span></button>@endforeach</div></section>@endif
<p data-search-empty hidden class="empty">Nenhum produto encontrado. Tente outro nome.</p>
@include('partials.menu-products')
@if($store->scheduling_enabled)<section class="card"><h2>Quando deseja receber?</h2><label>Horário de entrega ou retirada<select name="scheduled_for">@if($isOpen)<option value="">O quanto antes</option>@else<option value="" disabled @selected(!old('scheduled_for'))>Escolha um horário disponível</option>@endif
@foreach($scheduleSlots as $value=>$label)<option value="{{ $value }}" @selected(old('scheduled_for')===$value)>{{ $label }}</option>@endforeach</select></label><p class="muted">Horário desejado, sujeito ao aceite da loja. Fuso {{ $store->timezone }}. @if(!$scheduleSlots)Sem horários disponíveis para agendamento.@endif</p></section>@endif
<section class="menu-checkout card" id="checkout"><span class="menu-kicker">QUASE NA SUA MESA</span><h2>Vamos finalizar?</h2><div class="fields"><label>Seu nome<input name="customer_name" value="{{ old('customer_name') }}" required maxlength="120" autocomplete="name"></label><label>Telefone<input name="phone" value="{{ old('phone') }}" required minlength="8" maxlength="25" autocomplete="tel"></label>@if(app(App\Services\WhatsappNotifications::class)->acceptsOptIn($store->id))<label class="option-choice full"><input type="checkbox" name="whatsapp_opt_in" value="1" @checked(session()->hasOldInput()?old('whatsapp_opt_in'):true)> Quero receber avisos deste pedido pelo WhatsApp (pedido recebido, aceito, pronto ou saiu para entrega, e cancelamento). </label>@endif<label>Como você prefere?<select name="mode" data-mode><option value="pickup" @selected(old('mode')!=='delivery')>Retirar na loja · sem frete</option>@if($hasDelivery)<option value="delivery" @selected(old('mode')==='delivery')>Receber no meu endereço</option>@endif</select></label>

@include('partials.delivery-address')
<label>Cupom de desconto (opcional)
    <input name="coupon_code" maxlength="24" autocomplete="off" value="{{ is_string(old('coupon_code')) ? old('coupon_code') : '' }}">
    <small>O desconto é calculado na revisão do pedido.</small>
</label>
@if(old('loyalty_code') || app(\App\Services\LoyaltyRedemptions::class)->offered($store))
    <label>Código de fidelidade (opcional)
        <input name="loyalty_code" maxlength="25" autocomplete="off" spellcheck="false" value="{{ is_string(old('loyalty_code')) ? old('loyalty_code') : '' }}">
        <small>Use o código da loja e o telefone cadastrado. Valide o desconto na revisão do pedido.</small>
    </label>
@endif
@if(!empty($campaignToken))
    <input type="hidden" name="campaign_token" value="{{ $campaignToken }}">
    <p class="muted full">A loja pode associar este pedido à campanha que enviou para você.</p>
@endif
@if($referralsEnabled ?? false)
    <label>Código de indicação (opcional)
        <input name="referral_code" value="{{ is_string(old('referral_code', $referralCode)) ? old('referral_code', $referralCode) : '' }}" maxlength="24" autocomplete="off">
    </label>
@endif
<label>Como deseja pagar?<select name="payment_method" data-payment-method required>@foreach(app(App\Services\CheckoutPayment::class)->methods($store) as $key=>$label)<option value="{{ $key }}" @selected(old('payment_method',array_key_first(app(App\Services\CheckoutPayment::class)->methods($store)))===$key)>{{ $label }}</option>@endforeach</select></label><label data-cash-change>Troco para quanto? (opcional)<input name="change_for" value="{{ old('change_for',old('change_for_cents')?number_format(old('change_for_cents')/100,2,',',''):'') }}" inputmode="decimal" maxlength="10" placeholder="Ex.: 50,00"><small>Deixe vazio se tiver o valor exato. O valor precisa cobrir produtos e frete.</small></label></div><p class="muted">Você confere tudo antes de enviar. Se escolher pagamento online, será direcionado ao provedor.</p><button class="full-button" @disabled((!$isOpen && !$scheduleSlots) || $products->isEmpty())>Revisar meu pedido →</button></section></div>
<aside class="menu-bag"><div class="bag-heading"><h2>Sua sacola</h2><span data-menu-count>0</span></div><div data-menu-lines class="bag-lines"><div class="bag-empty"><span>♧</span><strong>Sua próxima delícia<br>começa aqui.</strong><p>Escolha seus favoritos no cardápio.</p></div></div><div class="bag-totals"><div><span>Produtos</span><strong data-menu-subtotal>R$ 0,00</strong></div><div class="freight-row"><span>@include('partials.motoboy') Frete</span><strong data-menu-freight>Sem frete</strong></div><div class="bag-total"><span>Total estimado</span><strong data-menu-total>R$ 0,00</strong></div></div><a href="#checkout" class="button bag-checkout">Continuar pedido →</a><small>Preparado com carinho. Pedido feito com segurança.</small></aside></div>
<a href="#checkout" class="mobile-bag"><span>Sacola <b data-mobile-count>0</b></span><strong data-mobile-total>R$ 0,00</strong><span>Continuar →</span></a></form>
@endsection
