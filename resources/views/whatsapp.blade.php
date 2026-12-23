@extends('layout')
@section('page-label','WhatsApp da loja')
@section('content')
@php($store=Illuminate\Support\Facades\DB::table('stores')->where('id',$connection->store_id)->value('name'))
<div class="auth card" data-whatsapp-live data-refresh-url="{{ route('whatsapp.refresh',$connection->id) }}" data-qr-url="{{ route('whatsapp.qr',$connection->id) }}" data-status="{{ $connection->status }}">
<div class="eyebrow">Conecte seu atendimento</div><h1>WhatsApp da loja</h1>
<p>{{ $store }} · Número informado: {{ $connection->phone }}</p>
@if($errors->has('whatsapp'))<p class="notice" role="alert">{{ $errors->first('whatsapp') }}</p>@endif
<p><span class="badge" data-whatsapp-status>{{ App\Services\WhatsappConnections::label($connection->status) }}</span> <span class="muted" data-whatsapp-phone>@if($connection->connected_phone)Número conectado: {{ $connection->connected_phone }}@if($connection->profile_name) · {{ $connection->profile_name }}@endif @endif</span></p>
<p class="notice" data-whatsapp-error role="alert" @if(!$connection->last_error||$connection->status==='connected') hidden @endif>{{ $connection->last_error }}</p>
@if($connection->mode==='qr')
<div data-whatsapp-qr-box @if(in_array($connection->status,['connected','number_mismatch'])) hidden @endif>
@if($qr)<img class="qr" data-whatsapp-qr src="{{ $qr }}" alt="QR Code de conexão do WhatsApp">@else<img class="qr" data-whatsapp-qr alt="QR Code de conexão do WhatsApp" hidden><p class="notice" data-whatsapp-qr-missing>O servidor ainda não entregou o QR Code. Ele será renovado automaticamente; se não aparecer, confira o servidor com o administrador.</p>@endif
<ol class="muted"><li>No celular, abra o WhatsApp da loja.</li><li>Toque em Aparelhos conectados e depois em Conectar um aparelho.</li><li>Aponte a câmera para este QR Code. Ele se renova sozinho a cada poucos segundos.</li></ol>
</div>
@endif
<p class="muted" data-whatsapp-live-note role="status">A situação é atualizada automaticamente com esta página aberta.</p>
@if(count($events))<h2>Histórico</h2>@foreach($events as $event)<p class="muted">{{ Illuminate\Support\Carbon::parse($event->created_at)->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }} · {{ $event->message }}</p>@endforeach @endif
<div class="actions"><a class="button" href="/dashboard#whatsapp">Voltar ao painel</a></div>
@if($connection->mode==='qr'&&in_array($connection->status,['connected','connecting','number_mismatch']))
<form method="post" action="{{ route('whatsapp.disconnect',$connection->id) }}" class="stack-form">@csrf<label class="option-choice"><input type="checkbox" name="confirmation" value="1" required> Confirmo que quero desconectar este WhatsApp.</label><div class="actions"><button class="secondary">Desconectar</button></div></form>
@endif
</div>
<script src="/whatsapp.js?v=1" defer></script>
@endsection
