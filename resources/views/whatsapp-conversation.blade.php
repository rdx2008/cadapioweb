@extends('layout')
@section('page-label','Conversa do WhatsApp')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
@php($isOwner=$actor->role==='owner')
<div class="inventory-page" data-whatsapp-conversation data-live-url="{{ route('whatsapp.inbox.messages',$conversation->id) }}">
<a href="{{ route('whatsapp.inbox.index') }}">← Atendimento</a>
<h1>{{ $conversation->contact_name?:'+'.$conversation->phone }}</h1>
<p>+{{ $conversation->phone }} · {{ $store->name }} · <span class="badge">{{ App\Services\WhatsappInbox::STATUS_LABELS[$conversation->status]??$conversation->status }}</span> · {{ $assignedName?'Com '.$assignedName:'Sem responsável' }}</p>
@if(session('success'))<p class="notice" role="status">{{ session('success') }}</p>@endif
@if(session('error'))<p class="notice" role="alert">{{ session('error') }}</p>@endif
@if($errors->any())<p class="notice" role="alert">{{ $errors->first() }}</p>@endif
@if($connection->status!=='connected')<p class="notice" role="alert">O WhatsApp desta loja está desconectado. Você consegue ler o histórico, mas não responder.@if($isOwner) <a href="{{ route('whatsapp.show',$connection->id) }}">Reconectar</a>@endif</p>@endif
@if($blocked)<p class="notice">Este cliente pediu para parar os avisos automáticos. Respostas manuais continuam permitidas.</p>@endif
<div class="actions">
@if($conversation->assigned_user_id!==$actor->id && $conversation->status!=='resolved')<form method="post" action="{{ route('whatsapp.inbox.assign',$conversation->id) }}">@csrf<input type="hidden" name="user_id" value="{{ $actor->id }}"><button>Assumir atendimento</button></form>@endif
@if($conversation->status==='resolved')<form method="post" action="{{ route('whatsapp.inbox.reopen',$conversation->id) }}">@csrf<button class="secondary">Reabrir</button></form>
@else<form method="post" action="{{ route('whatsapp.inbox.resolve',$conversation->id) }}">@csrf<button class="secondary">Marcar como resolvido</button></form>@endif
</div>
@if($conversation->status!=='resolved' && $attendants->count()>1)
<form method="post" action="{{ route('whatsapp.inbox.assign',$conversation->id) }}" class="card"><label>Transferir para<select name="user_id">@foreach($attendants as $a)@if($a->id!==$actor->id)<option value="{{ $a->id }}" @selected($a->id===$conversation->assigned_user_id)>{{ $a->name }}{{ $a->role==='owner'?' (proprietário)':'' }}</option>@endif @endforeach</select></label><div class="actions"><button class="secondary">Transferir</button></div></form>
@endif
<section class="card"><h2>Mensagens</h2><div class="whatsapp-thread" data-thread>@include('partials.whatsapp-thread')</div></section>
@if($conversation->status!=='resolved')
<form method="post" action="{{ route('whatsapp.inbox.reply',$conversation->id) }}" class="card stack-form">@csrf<input type="hidden" name="client_key" value="{{ (string) Illuminate\Support\Str::uuid() }}">
<label>Responder<textarea name="body" rows="3" maxlength="2000" required @disabled($connection->status!=='connected')>{{ old('body') }}</textarea></label>
<div class="actions"><button @disabled($connection->status!=='connected')>Enviar</button></div></form>
@endif
<section class="card"><h2>Pedidos deste cliente nesta loja</h2>
@forelse($orders as $o)<p><a href="{{ $isOwner?url('/orders/'.$o->id):url('/operation/orders/'.$o->id) }}">Pedido #{{ $o->id }}</a> · {{ App\Services\OrderPrinting::STATUSES[$o->status]??$o->status }} · R$ {{ number_format($o->total_cents/100,2,',','.') }} · {{ Illuminate\Support\Carbon::parse($o->created_at)->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</p>@empty<p class="muted">Nenhum pedido encontrado com este telefone.</p>@endforelse</section>
</div>
<script src="/whatsapp-inbox.js?v=1" defer></script>
@endsection
