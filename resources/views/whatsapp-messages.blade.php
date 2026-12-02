@extends('layout')
@section('page-label','Mensagens do WhatsApp')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
<div class="inventory-page"><a href="/dashboard#whatsapp">← WhatsApp da loja</a><h1>Mensagens enviadas</h1>
<p>Avisos de pedido enviados pelas lojas, com a situação de cada um. Mensagens que falharam podem ser reenviadas manualmente.</p>
<form class="card" method="get" action="{{ route('whatsapp.messages') }}"><div class="fields">
<label>Loja<select name="store_id"><option value="">Todas</option>@foreach($stores as $s)<option value="{{ $s->id }}" @selected((int)($filters['store_id']??0)===$s->id)>{{ $s->name }}</option>@endforeach</select></label>
<label>Situação<select name="status"><option value="">Todas</option>@foreach(App\Services\WhatsappNotifications::STATUS_LABELS as $key=>$label)<option value="{{ $key }}" @selected(($filters['status']??'')===$key)>{{ $label }}@if(($counts[$key]??0)>0) ({{ $counts[$key] }})@endif</option>@endforeach</select></label></div>
<div class="actions"><button>Filtrar</button></div></form>
@if($errors->any())<p class="notice" role="alert">{{ $errors->first() }}</p>@endif
<section class="card">@forelse($messages as $m)
<article class="review-line"><div><strong>{{ App\Services\WhatsappNotifications::EVENTS[$m->event]??$m->event }}</strong> <span class="badge">{{ App\Services\WhatsappNotifications::STATUS_LABELS[$m->status]??$m->status }}</span><br>
<span class="muted">{{ $m->store_name }} · Pedido #{{ $m->order_id }} · para {{ $m->to_phone }} · {{ Illuminate\Support\Carbon::parse($m->created_at)->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</span>
<br><span>{{ $m->body }}</span>@if($m->error)<br><span class="muted">{{ $m->error }}</span>@endif</div>
@if($m->status==='failed')<form method="post" action="{{ route('whatsapp.messages.retry',$m->id) }}">@csrf<button class="secondary">Reenviar</button></form>@endif</article>
@empty<p class="muted">Nenhuma mensagem encontrada.</p>@endforelse
{{ $messages->links() }}</section></div>
@endsection
