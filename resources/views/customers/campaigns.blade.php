@extends('layout')
@section('page-label', 'Campanhas')
@section('content')
<div class="inventory-page">
    <a href="{{ route('customers.index', ['store_id' => $store->id]) }}">← Clientes da loja</a>
    <div class="heading"><h1>Campanhas de recompra</h1><p>{{ $store->name }}</p></div>
    <section class="card">
        <h2>Nova campanha</h2>
        <form class="fields" method="post" action="{{ route('customers.campaigns.create', $store->id) }}">
            @include('customers.campaign-fields')
        </form>
    </section>
    <section class="card">
        <h2>Suas campanhas</h2>
        <div class="table-scroll"><table>
            <thead><tr><th>Campanha</th><th>Público</th><th>Situação</th></tr></thead>
            <tbody>
                @forelse($campaigns as $campaign)
                    <tr>
                        <td><a href="{{ route('customers.campaigns.show', [$store->id, $campaign->id]) }}">{{ $campaign->name }}</a></td>
                        <td>{{ \App\Services\CustomerCampaigns::SEGMENTS[$campaign->segment] }}</td>
                        <td>{{ ['draft' => 'Rascunho', 'active' => 'Ativa', 'closed' => 'Encerrada'][$campaign->status] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3">Nenhuma campanha criada.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        {{ $campaigns->links() }}
    </section>
</div>
@endsection
