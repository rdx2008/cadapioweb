@extends('layout')
@section('page-label','Planos e assinaturas')
@section('content')
@php
    $labels = ['unassigned'=>'Sem plano','trial'=>'Em teste','active'=>'Ativa','grace'=>'Em tolerância','expired'=>'Vencida','suspended'=>'Suspensa'];
    $emptyPlan = (object) ['id'=>null,'name'=>'','code'=>'','price_cents'=>0,'trial_days'=>0,'grace_days'=>0,'max_stores'=>null,'max_users'=>null,'enabled'=>true];
    $billing = app(\App\Services\SaasBilling::class);
@endphp
<div class="heading"><span class="eyebrow">Plataforma</span><h1>Planos e assinaturas</h1><p class="muted">Defina os planos comerciais e acompanhe a assinatura de cada empresa.</p></div>
<div class="notice">
    Cobrança automática pelo Asaas {{ $billing->configured() ? ($billing->environment() === 'sandbox' ? '· Ambiente de teste' : '· Produção') : '· Aguardando configuração' }}.
    <details><summary>Configuração do webhook</summary>
        <p><code>{{ route('saas.webhook') }}</code></p>
        <p>Eventos <code>CHECKOUT_PAID</code>, <code>CHECKOUT_EXPIRED</code>, <code>CHECKOUT_CANCELED</code>, <code>PAYMENT_CONFIRMED</code>, <code>PAYMENT_RECEIVED</code>, <code>PAYMENT_REFUNDED</code>, <code>PAYMENT_CHARGEBACK_REQUESTED</code> <code>SUBSCRIPTION_CREATED</code> e <code>SUBSCRIPTION_DELETED</code>.</p>
    </details>
</div>
<div class="grid">
    <section class="card"><span class="muted">Receita mensal contratada</span><h2>R$ {{ number_format($monthlyRevenue/100,2,',','.') }}</h2><small>Assinaturas ativas e em tolerância</small></section>
    <section class="card"><span class="muted">Recebimentos registrados no mês</span><h2>R$ {{ number_format($receipts/100,2,',','.') }}</h2><small>Renovações registradas manualmente</small></section>
    <section class="card"><span class="muted">Empresas em teste</span><h2>{{ $tenants->where('state','trial')->count() }}</h2></section>
    <section class="card"><span class="muted">Assinaturas vencidas</span><h2>{{ $tenants->where('state','expired')->count() }}</h2></section>
</div>
<h2>Planos comerciais</h2>
@foreach(collect([$emptyPlan])->concat($plans) as $plan)
<details class="card" style="margin-bottom:16px" @if(!$plan->id) open @endif>
    <summary>{{ $plan->id ? $plan->name : '+ Criar plano' }} @if($plan->id) · R$ {{ number_format($plan->price_cents/100,2,',','.') }}/mês · {{ $plan->enabled?'Disponível':'Arquivado' }} @endif</summary>
    <form method="post" action="{{ $plan->id ? route('saas.plans.update',$plan->id) : route('saas.plans.create') }}" class="fields">
        @csrf
        <label>Nome do plano<input name="name" required maxlength="100" value="{{ $plan->name }}"></label>
        <label>Identificador<input name="code" required maxlength="60" value="{{ $plan->code }}"></label>
        <label>Mensalidade (R$)<input name="price" required inputmode="decimal" value="{{ number_format($plan->price_cents/100,2,',','') }}"></label>
        <label>Dias de teste<input type="number" name="trial_days" required min="0" max="365" value="{{ $plan->trial_days }}"></label>
        <label>Dias de tolerância após vencimento<input type="number" name="grace_days" required min="0" max="90" value="{{ $plan->grace_days }}"></label>
        <label>Limite de lojas<input type="number" name="max_stores" min="1" max="100000" placeholder="Sem limite" value="{{ $plan->max_stores }}"></label>
        <label>Limite de usuários ativos<input type="number" name="max_users" min="1" max="100000" placeholder="Sem limite" value="{{ $plan->max_users }}"></label>
        <label>Disponível para atribuição<select name="enabled"><option value="1" @selected($plan->enabled)>Sim</option><option value="0" @selected(!$plan->enabled)>Não</option></select></label>
        @php($included = app(\App\Services\SaasSubscriptions::class)->planFeatures($plan->features ?? null))
        <div class="full"><h3>Funcionalidades do plano</h3></div>
        @foreach(\App\Services\SaasSubscriptions::FEATURES as $key => $label)
            <label>{{ $label }}<select name="features[{{ $key }}]">
                <option value="1" @selected($included[$key])>Incluído</option>
                <option value="0" @selected(!$included[$key])>Indisponível</option>
            </select></label>
        @endforeach
        <p class="muted full">Deixe os limites vazios para uso ilimitado. Alterações de limites valem para empresas vinculadas. O preço contratado permanece na assinatura.</p>
        <button>{{ $plan->id?'Salvar plano':'Criar plano' }}</button>
    </form>
</details>
@endforeach
<h2>Assinaturas por empresa</h2>
<div class="card">
@forelse($tenants as $tenant)
    <div class="actions" style="justify-content:space-between;padding:12px 0;border-bottom:1px solid #e4e7eb">
        <div><strong>{{ $tenant->name }}</strong><br><span class="muted">{{ $tenant->plan_name ?? 'Sem plano' }} · {{ $labels[$tenant->state] }} @if($tenant->status!=='active') · Empresa suspensa @endif</span></div>
        <a class="button outline" href="{{ route('saas.subscription',$tenant->id) }}">Gerenciar</a>
    </div>
@empty
    <p>Nenhuma empresa cadastrada.</p>
@endforelse
</div>
@endsection