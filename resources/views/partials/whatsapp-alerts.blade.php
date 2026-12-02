@php($whatsappAlerts=app(App\Services\WhatsappConnections::class)->alerts((int)auth()->user()->tenant_id))
@foreach($whatsappAlerts as $alert)
<p class="notice" role="alert" data-whatsapp-alert><strong>WhatsApp da loja {{ $alert->store_name }}:</strong> {{ $alert->status==='number_mismatch'?'o número lido é diferente do informado.':'a sessão foi desconectada e as mensagens não estão sendo recebidas.' }} <a href="{{ route('whatsapp.show',$alert->id) }}">Reconectar agora</a></p>
@endforeach
