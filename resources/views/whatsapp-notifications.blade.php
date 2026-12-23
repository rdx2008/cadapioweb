@extends('layout')
@section('page-label','Avisos de pedido pelo WhatsApp')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
<div class="inventory-page"><a href="/dashboard#whatsapp">← WhatsApp da loja</a><h1>Avisos de pedido</h1><p>{{ $store->name }} · Número {{ $connection->connected_phone??$connection->phone }}</p>
<section class="card"><p>Os avisos saem pelo WhatsApp conectado desta loja, somente para clientes que aceitaram receber no pedido. Cada aviso é enviado uma única vez por pedido. Se o WhatsApp estiver desconectado, o aviso aguarda até duas horas e depois é descartado.</p>
@if($connection->status!=='connected')<p class="notice">O WhatsApp desta loja não está conectado agora. <a href="{{ route('whatsapp.show',$connection->id) }}">Abrir a conexão</a></p>@endif
<p class="actions"><a class="button secondary" href="{{ route('whatsapp.messages') }}?store_id={{ $store->id }}">Ver mensagens enviadas</a></p></section>
<form class="card stack-form" method="post" action="{{ route('whatsapp.notifications.save',$connection->id) }}">@csrf
<label>Avisos de pedido<select name="notifications_enabled"><option value="0" @selected(!old('notifications_enabled',$connection->notifications_enabled))>Desligados</option><option value="1" @selected(old('notifications_enabled',$connection->notifications_enabled))>Ligados</option></select></label>
<p class="muted">Variáveis que você pode usar nos textos: @foreach(App\Services\WhatsappNotifications::VARIABLES as $name=>$help)<code>{{ '{'.$name.'}' }}</code> {{ $help }}@if(!$loop->last) · @endif @endforeach</p>
@foreach(App\Services\WhatsappNotifications::EVENTS as $event=>$label)
<fieldset><legend>{{ $label }}</legend>
<label class="option-choice"><input type="checkbox" name="templates[{{ $event }}][enabled]" value="1" @checked(old('templates.'.$event.'.enabled',$templates[$event]['enabled']))> Enviar este aviso</label>
<label>Texto<textarea name="templates[{{ $event }}][body]" rows="3" maxlength="600">{{ old('templates.'.$event.'.body',$templates[$event]['body']) }}</textarea></label>
@error('templates.'.$event.'.body')<p class="notice" role="alert">{{ $message }}</p>@enderror
@if($event==='ready_pickup')<small class="muted">Enviado somente para pedidos de retirada.</small>@elseif($event==='out_for_delivery')<small class="muted">Enviado somente para entregas, quando o motoboy confirma a coleta.</small>@endif
</fieldset>
@endforeach
<div class="actions"><button>Salvar avisos</button></div></form></div>
@endsection
