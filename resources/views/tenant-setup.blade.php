@extends('layout')
@section('page-label','Configuração inicial')
@section('content')
<div class="page-heading">
    <div><span class="dashboard-eyebrow">MINHA EMPRESA</span><h1>Configuração inicial</h1>
    <p>Prepare cada loja para receber pedidos com um passo a passo.</p></div>
</div>
@if($stores->isEmpty())
    <section class="card"><h2>Crie sua primeira loja</h2><p>Depois de cadastrar a loja, volte aqui para acompanhar os próximos passos.</p>
    <a class="button" href="/dashboard#lojas">Cadastrar loja</a></section>
@else
    <section class="card">
        <form method="get" action="{{ route('tenant.setup') }}" class="board-toolbar">
            <label>Loja<select name="store_id">
                @foreach($stores as $item)<option value="{{ $item->id }}" @selected($store->id == $item->id)>{{ $item->name }}</option>@endforeach
            </select></label>
            <button class="secondary">Ver progresso</button>
        </form>
        @php($completed = collect($steps)->where('done', true)->count())
        <div class="setup-progress">
            <h2>{{ $store->name }}</h2>
            <p>{{ $completed }} de {{ count($steps) }} etapas concluídas</p>
            <progress value="{{ $completed }}" max="{{ count($steps) }}" aria-label="Progresso da configuração"></progress>
        </div>
        <div class="setup-list">
            @foreach($steps as $step)
                <article class="setup-item">
                    <span class="step-icon {{ $step['done'] ? 'is-done' : '' }}">@if($step['done'])@include('partials.icon',['name'=>'check'])@else{{ $loop->iteration }}@endif</span>
                    <div><h3>{{ $step['title'] }}</h3><p>{{ $step['description'] }}</p><small>{{ $step['done'] ? 'Concluído' : 'Pendente' }}</small></div>
                    <a class="button secondary" href="{{ $step['href'] }}" @if($step['external'] ?? false) target="_blank" rel="noopener" @endif>{{ $step['action'] }}</a>
                </article>
            @endforeach
        </div>
    </section>
    <section class="card setup-optional">
        <h2>Configurações complementares</h2>
        <p>Escolha os recursos que fazem sentido para esta loja.</p>
        <div class="setup-list">
            @foreach($optional as $step)
                <article class="setup-item">
                    <span class="step-icon {{ $step['done'] ? 'is-done' : '' }}">@if($step['done'])@include('partials.icon',['name'=>'check'])@endif</span>
                    <div><h3>{{ $step['title'] }}</h3><p>{{ $step['description'] }}</p><small>{{ $step['done'] ? 'Configuração encontrada' : 'Não configurado' }}</small></div>
                    <a class="button secondary" href="{{ $step['href'] }}">{{ $step['action'] }}</a>
                </article>
            @endforeach
        </div>
    </section>
@endif
<p><a href="/dashboard">Voltar à visão geral</a></p>
@endsection
@push('styles')
<style>
.setup-progress { margin:24px 0 8px; }
.setup-progress progress { width:100%; height:12px; accent-color:#ef6345; }
.setup-item { display:flex; align-items:center; gap:14px; padding:18px 0; border-top:1px solid var(--line,#e3e5e8); }
.setup-item > div { flex:1; }
.setup-item h3 { margin:0 0 4px; font-size:16px; }
.setup-item p { margin:0 0 4px; }
.setup-item small { color:#657286; }
.setup-item .step-icon { flex-shrink:0; }
.setup-optional { margin-top:20px; }
@media(max-width:640px) { .setup-item { flex-wrap:wrap; } .setup-item .button { margin-left:44px; } }
</style>
@endpush
