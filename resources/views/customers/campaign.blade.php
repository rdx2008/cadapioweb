@extends('layout')
@section('page-label', 'Campanha')
@section('content')
<div class="inventory-page">
    <a href="{{ route('customers.campaigns', $store->id) }}">← Campanhas da loja</a>
    <div class="heading"><h1>{{ $campaign->name }}</h1><p>{{ $store->name }} · {{ \App\Services\CustomerCampaigns::SEGMENTS[$campaign->segment] }}</p></div>
    @if($campaign->status === 'draft')
        <section class="card">
            <h2>Editar rascunho</h2>
            <form class="fields" method="post" action="{{ route('customers.campaigns.save', [$store->id, $campaign->id]) }}">
                @include('customers.campaign-fields')
            </form>
        </section>
        <section class="card">
            <h2>Público da campanha</h2>
            <p>{{ $previewCount }} cliente(s) com autorização para ofertas pelo WhatsApp, após aplicar o segmento e os bloqueios.</p>
            @if($previewCount)
                <form method="post" action="{{ route('customers.campaigns.activate', [$store->id, $campaign->id]) }}">
                    @csrf
                    <label class="option-choice"><input type="checkbox" name="confirm" value="1" required>Confirmo a preparação desta campanha para os clientes autorizados.</label>
                    <button>Preparar campanha</button>
                </form>
            @endif
        </section>
    @else
        <div class="grid">
            <section class="card"><small>Contatos no público</small><h2>{{ $previewCount }}</h2></section>
            <section class="card"><small>Conversas abertas pelo lojista</small><h2>{{ $opened }}</h2></section>
            <section class="card"><small>Pedidos pagos e concluídos</small><h2>{{ $metrics->purchases }}</h2><p>{{ $metrics->buyers }} cliente(s) compraram</p></section>
            <section class="card"><small>Valor dos pedidos associados</small><h2>R$ {{ number_format($metrics->total_cents / 100,2,',','.') }}</h2></section>
        </div>
        @if($campaign->status === 'active' || $deliveryCounts->isNotEmpty())
        <section class="card">
            <h2>Envio automático pelo WhatsApp</h2>
            @if($deliveryCounts->isNotEmpty())
                <p><strong>{{ $acceptedCount }}</strong> aceita(s) pelo servidor · <strong>{{ ($deliveryCounts['delivered'] ?? 0) + ($deliveryCounts['read'] ?? 0) }}</strong> entrega(s) confirmada(s) · <strong>{{ $deliveryCounts['read'] ?? 0 }}</strong> leitura(s) confirmada(s)</p>
                <ul>
                    @foreach($deliveryCounts as $status => $quantity)
                        <li>{{ \App\Services\CampaignDelivery::LABELS[$status] }} · {{ $quantity }}</li>
                    @endforeach
                </ul>
            @endif
            @if($nextSend)
                <p>Fila a partir de {{ \Illuminate\Support\Carbon::parse($nextSend, 'UTC')->timezone($store->timezone ?? 'America/Sao_Paulo')->format('d/m/Y H:i') }}.</p>
                @if(!$connection)<p class="notice">A fila aguarda a conexão do WhatsApp da loja.</p>@endif
                @if($campaign->status === 'active')
                    <form method="post" action="{{ route('customers.campaigns.cancel-schedule', [$store->id, $campaign->id]) }}">
                        @csrf
                        <button class="secondary">Retirar mensagens ainda na fila</button>
                    </form>
                @endif
            @endif
            @if($campaign->status === 'active' && $toSchedule && $connection)
                <form class="fields" method="post" action="{{ route('customers.campaigns.schedule', [$store->id, $campaign->id]) }}">
                    @csrf
                    <p class="full">Até {{ $toSchedule }} contato(s) sem tentativa anterior. A fila confere a autorização antes de enviar e limita a uma tentativa automática por cliente da loja a cada 24 horas.</p>
                    <label>Quando enviar ({{ $store->timezone ?? 'America/Sao_Paulo' }})
                        <input type="datetime-local" name="scheduled_for" value="{{ old('scheduled_for') }}">
                        <small>Deixe em branco para iniciar na próxima execução da fila.</small>
                    </label>
                    <label class="option-choice"><input type="checkbox" name="confirm" value="1" required>Autorizo o envio automático desta campanha.</label>
                    <button>Colocar na fila</button>
                </form>
            @elseif($campaign->status === 'active' && $toSchedule)
                <p>Conecte o WhatsApp da loja para programar o envio.</p>
            @endif
        </section>
        @endif
        <section class="card">
            <h2>{{ $campaign->status === 'active' ? 'Contatos da campanha' : 'Campanha encerrada' }}</h2>
            <p>Para enviar manualmente, abra a conversa e confirme o envio no WhatsApp.</p>
            <p>Um pedido é associado quando o cliente usa o link e informa o mesmo telefone em até {{ \App\Services\CustomerCampaigns::ATTRIBUTION_DAYS }} dias do contato, com a campanha ativa.</p>
            <div class="table-scroll"><table>
                <thead><tr><th>Telefone</th><th>Conversa</th><th></th></tr></thead>
                <tbody>
                    @foreach($recipients as $recipient)
                        <tr>
                            <td>+{{ $recipient->phone }}</td>
                            <td>
                                @if($recipient->delivery_status)
                                    {{ \App\Services\CampaignDelivery::LABELS[$recipient->delivery_status] }}
                                    @if($recipient->delivery_issue)<br><small>{{ $recipient->delivery_issue }}</small>@endif
                                @else
                                    {{ $recipient->opened_at ? 'Já aberta pelo lojista' : 'Pendente' }}
                                @endif
                            </td>
                            <td>@if($campaign->status === 'active' && !$recipient->delivery_status)
                                <form method="post" target="_blank" action="{{ route('customers.campaigns.open', [$store->id, $campaign->id, $recipient->id]) }}">
                                    @csrf
                                    <button class="secondary">{{ $recipient->opened_at ? 'Reabrir conversa' : 'Abrir WhatsApp' }}</button>
                                </form>
                            @endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div>
            {{ $recipients->links() }}
            @if($campaign->status === 'active')
                <form method="post" action="{{ route('customers.campaigns.close', [$store->id, $campaign->id]) }}">
                    @csrf
                    <label class="option-choice"><input type="checkbox" name="confirm" value="1" required>Confirmo o encerramento da campanha.</label>
                    <button class="secondary">Encerrar campanha</button>
                </form>
            @endif
        </section>
    @endif
</div>
@endsection
