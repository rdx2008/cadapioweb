@extends('layout')
@section('page-label','Atendimento pelo WhatsApp')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
<div class="inventory-page" data-whatsapp-inbox data-live-url="{{ route('whatsapp.inbox.live') }}?{{ http_build_query(request()->only(['store_id','view'])) }}">
<h1>Atendimento pelo WhatsApp</h1>
<p>Conversas dos clientes com as lojas. Responda pelo painel, assuma ou transfira o atendimento e marque como resolvido. A lista se atualiza sozinha com esta página aberta.</p>
@if(session('success'))<p class="notice" role="status">{{ session('success') }}</p>@endif
<form class="card" method="get" action="{{ route('whatsapp.inbox.index') }}"><div class="fields">
<label>Loja<select name="store_id"><option value="">Todas</option>@foreach($stores as $s)<option value="{{ $s->id }}" @selected((int)($filters['store_id']??0)===$s->id)>{{ $s->name }}</option>@endforeach</select></label>
<label>Lista<select name="view">@foreach(App\Http\Controllers\WhatsappInboxController::VIEWS as $key=>$label)<option value="{{ $key }}" @selected($view===$key)>{{ $label }}</option>@endforeach</select></label></div>
<div class="actions"><button>Filtrar</button></div></form>
<p class="muted" data-inbox-unread role="status">@if($unread>0){{ $unread }} mensagem(ns) não lida(s).@else Nenhuma mensagem não lida.@endif</p>
<section class="card" data-inbox-list>@include('partials.whatsapp-conversations')</section></div>
<script src="/whatsapp-inbox.js?v=1" defer></script>
@endsection
