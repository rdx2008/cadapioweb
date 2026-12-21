<!doctype html>
<html lang="pt-BR">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>@yield('title','CadapioWeb · Sua operação conectada')</title><link rel="stylesheet" href="/app.css?v=7"><link rel="stylesheet" href="/navigation.css?v=1">@if(in_array(auth()->user()?->role,['owner','admin'],true))<link rel="stylesheet" href="/tenant-theme.css?v=2">@endif<script src="/app.js?v=12" defer></script><script src="/menu-cart.js?v=4" defer></script><script src="/menu.js?v=11" defer></script><script src="/store-address.js?v=1" defer></script><link rel="stylesheet" href="/production.css?v=1"><script src="/production.js?v=1" defer></script>@stack('styles')</head>
<body><div class="shell">
<aside class="sidebar">
    <a class="brand" href="/app">cadapio<span>web</span></a>
    <div class="workspace-card"><span class="workspace-avatar">@include('partials.icon',['name'=>auth()->user()?->role==='admin'?'users':'store'])</span><div><strong>{{ auth()->user()?->role==='admin'?'Administração':($tenant->name??auth()->user()?->name??'Bem-vindo') }}</strong><small>{{ auth()->user()?->role==='admin'?'Controle da plataforma':(auth()->check()?'Seu espaço de trabalho':'Sua operação conectada') }}</small></div></div>
    <div class="workspace">{{ auth()->user()?->role==='admin'?'PLATAFORMA':'OPERAÇÃO' }}</div>
    <nav class="nav-accordion" aria-label="Navegação principal">
    @auth
        @php
        $nav = match(auth()->user()->role) {
            'admin' => [
                ['/admin','home','Visão geral'],
                ['Gestão','chart', [['/admin#empresas','users','Empresas'],['/admin/bi','chart','BI e crescimento'],['/admin/planos','orders','Planos e assinaturas']]],
                ['Operação','truck', [['/admin#entregadores','truck','Entregadores']]],
                ['Integrações','chat', [['/admin#evolution','chat','WhatsApp central'],['/admin/ifood','store','Integração iFood']]],
            ],
            'staff' => auth()->user()->staff_profile==='waiter'?[['/dining','store','Mesas e comandas']]:(auth()->user()->staff_profile==='operator' ? [
                ['Operação','orders', [['/operation','orders','Minha operação'],['/kitchen','menu','Cozinha'],['/pos','store','PDV'],['/expedition','truck','Entregas'],['/dining','store','Mesas e comandas'],['/whatsapp-inbox','chat','Atendimento WhatsApp']]],
                ['/cash','orders','Caixa'],
            ] : [['/operation','orders','Minha operação'],['/kitchen','menu','Cozinha']]),
            'courier' => [['/courier','home','Meu painel'],['/courier#ofertas','truck','Ofertas de corrida'],['/courier#corridas','orders','Minhas corridas']],
            default => [
                ['/dashboard','home','Visão geral'],
                ['Operação','orders', [['/dashboard#pedidos','orders','Pedidos'],['/kitchen','menu','Cozinha'],['/pos','store','PDV'],['/dining','store','Mesas e comandas'],['/expedition','truck','Entregas']]],
                ['Gestão','chart', [['/finance','chart','Financeiro'],['/cash','orders','Caixa'],['/bi','chart','BI e crescimento'],['/customers','users','Clientes'],['/inventory','menu','Estoque e insumos'],['/inventory/purchases','orders','Compras'],['/inventory/costs','chart','Custos e margens']]],
                ['Minha empresa','store', [['/catalog','menu','Cardápio'],['/configuracao-inicial','check','Configuração inicial'],['/dashboard#lojas','store','Lojas'],['/team','users','Equipe e acessos'],['/minha-assinatura','orders','Minha assinatura']]],
                ['Integrações','chat', [['/whatsapp-inbox','chat','Atendimento WhatsApp'],['/dashboard#whatsapp','chat','Conexão do WhatsApp'],['/integrations/ifood','store','Integração iFood']]],
            ],
        };
        $viewer = auth()->user();
        $planFeatures = in_array($viewer->role, ['owner', 'staff'], true) && $viewer->tenant_id
            ? app(\App\Services\SaasSubscriptions::class)->features((int) $viewer->tenant_id) : [];
        @endphp
        @foreach($nav as [$target,$icon,$label])
            @if(is_array($label))
            <details class="nav-section" data-nav-section><summary>@include('partials.icon',['name'=>$icon])<span>{{ $target }}</span><i class="nav-chevron" aria-hidden="true"></i></summary><div class="nav-children">
                @foreach($label as [$href,$childIcon,$childLabel])
                    @php($feature = \App\Services\SaasSubscriptions::featureForPath($href))
                    @if(!$feature || ($planFeatures[$feature] ?? true))
                        @include('partials.nav-link',['href'=>$href,'icon'=>$childIcon,'label'=>$childLabel])
                    @endif
                @endforeach
            </div></details>
            @else
                @include('partials.nav-link',['href'=>$target,'icon'=>$icon,'label'=>$label])
            @endif
        @endforeach
    @else
        <a href="/">@include('partials.icon',['name'=>'home']) Conheça a plataforma</a><a href="/login">@include('partials.icon',['name'=>'users']) Entrar no sistema</a><a href="/entregadores/cadastro">@include('partials.icon',['name'=>'truck']) Sou entregador</a>
    @endauth
    </nav>
    <div class="sidebar-bottom">@auth<div class="account"><span class="account-avatar">{{ mb_strtoupper(mb_substr(auth()->user()->name,0,2)) }}</span><div><strong>{{ auth()->user()->name }}</strong><small>{{ ['admin'=>'Superadministrador','owner'=>'Proprietário','courier'=>'Entregador','staff'=>'Equipe da loja'][auth()->user()->role]??'Minha conta' }}</small></div></div>@else<p>Seu negócio,<br>no seu ritmo.</p>@endauth</div>
</aside>
<main>
    <header class="topbar"><div class="breadcrumb"><span>{{ auth()->user()?->role==='admin'?'Plataforma':'Painel' }}</span><span>/</span><strong data-page-label>@yield('page-label','Visão geral')</strong></div><div class="topbar-actions">@if(isset($selectedStore)&&$selectedStore) @php($headerOpen=app(App\Services\StoreAvailability::class)->isOpen($selectedStore))<span class="store-status {{ $headerOpen?'':'is-closed' }}"><i></i>{{ $headerOpen?'Loja aberta':'Loja fechada' }}</span><a class="button outline" href="/cardapio/{{ $selectedStore->slug }}" target="_blank" rel="noopener">@include('partials.icon',['name'=>'external']) Ver cardápio</a>@else<span class="pill">{{ now()->timezone('America/Sao_Paulo')->format('d/m/Y') }}</span>@endif @auth<form action="/logout" method="post" class="logout-form">@csrf<button type="submit" class="logout-button" aria-label="Sair da conta">Sair<span class="logout-detail"> da conta</span> →</button></form>@endauth</div></header>
    <div class="content">@if(session('success'))<div class="notice" role="status">{{ session('success') }}</div>@endif @if($errors->any())<div class="notice error" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif @if(auth()->user()?->role==='owner' && !request()->routeIs('saas.mine'))<details class="card" data-delivery-alerts data-url="{{ route('delivery-alerts.live') }}"><summary>Ocorr&#234;ncias de entrega <span class="badge" data-delivery-alert-count aria-live="polite">Consultando</span></summary><div class="actions"><button type="button" class="secondary" data-delivery-alert-sound>Ativar som</button></div><p data-delivery-alert-message role="status" aria-live="polite">Atualiza enquanto o painel estiver aberto.</p><ul data-delivery-alert-list></ul><a href="{{ route('deliveries.index',['incidents'=>'open']) }}">Ver ocorr&#234;ncias abertas</a></details><script src="/delivery-alerts.js?v=1" defer></script>@endif @yield('content')</div>
    <footer>CadapioWeb · Canal próprio, operação conectada.</footer>
</main></div></body></html>
