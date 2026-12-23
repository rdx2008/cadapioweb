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
        <section class="card">
            <h2>{{ $campaign->status === 'active' ? 'Enviar pelo WhatsApp' : 'Campanha encerrada' }}</h2>
            <p>Abra a conversa e confirme o envio no WhatsApp. O painel conta conversas abertas pelo lojista.</p>
            <p>Um pedido é associado quando o cliente usa o link e informa o mesmo telefone em até {{ \App\Services\CustomerCampaigns::ATTRIBUTION_DAYS }} dias da primeira abertura, com a campanha ativa.</p>
            <div class="table-scroll"><table>
                <thead><tr><th>Telefone</th><th>Conversa</th><th></th></tr></thead>
                <tbody>
                    @foreach($recipients as $recipient)
                        <tr>
                            <td>+{{ $recipient->phone }}</td>
                            <td>{{ $recipient->opened_at ? 'Já aberta pelo lojista' : 'Pendente' }}</td>
                            <td>@if($campaign->status === 'active')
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
