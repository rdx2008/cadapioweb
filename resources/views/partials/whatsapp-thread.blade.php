@foreach($messages as $m)
@if($m->direction==='system')
<p class="muted whatsapp-system" data-message-id="{{ $m->id }}">{{ $m->body }} · {{ Illuminate\Support\Carbon::parse($m->created_at)->timezone('America/Sao_Paulo')->format('d/m H:i') }}</p>
@else
<div class="whatsapp-message {{ $m->direction==='in'?'is-in':'is-out' }}" data-message-id="{{ $m->id }}"><span class="muted">{{ $m->direction==='in'?($conversation->contact_name?:'Cliente'):($m->author_name?:($m->author_user_id?'Atendente':'Automático / celular da loja')) }} · {{ Illuminate\Support\Carbon::parse($m->created_at)->timezone('America/Sao_Paulo')->format('d/m H:i') }}@if($m->direction==='out' && $m->status) · {{ ['sending'=>'Enviando','sent'=>'Enviada','delivered'=>'Entregue','read'=>'Lida','failed'=>'Falhou'][$m->status]??$m->status }}@endif</span>
<p>{{ $m->body }}</p>@if($m->status==='failed')<p class="notice">{{ $m->error }}</p><form method="post" action="{{ route('whatsapp.inbox.retry',[$conversation->id,$m->id]) }}">@csrf<button class="secondary">Reenviar</button></form>@endif</div>
@endif
@endforeach
@if($messages->isEmpty())<p class="muted">Ainda não há mensagens.</p>@endif
