@forelse($conversations as $c)
<a class="review-line whatsapp-conversation @if($c->unread_count>0) is-unread @endif" href="{{ route('whatsapp.inbox.show',$c->id) }}">
<div><strong>{{ $c->contact_name?:'+'.$c->phone }}</strong> @if($c->contact_name)<span class="muted">+{{ $c->phone }}</span>@endif
<span class="badge">{{ App\Services\WhatsappInbox::STATUS_LABELS[$c->status]??$c->status }}</span>@if($c->unread_count>0) <span class="badge active">{{ $c->unread_count }} nova(s)</span>@endif<br>
<span class="muted">{{ $c->store_name }} · {{ $c->assigned_name?'Com '.$c->assigned_name:'Sem responsável' }}@if($c->last_message_at) · {{ Illuminate\Support\Carbon::parse($c->last_message_at)->timezone('America/Sao_Paulo')->format('d/m H:i') }}@endif</span><br>
<span>{{ $c->last_preview }}</span></div></a>
@empty<p class="muted">Nenhuma conversa nesta lista.</p>@endforelse
