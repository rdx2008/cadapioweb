@extends('layout')
@section('page-label', 'Transferências')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
<div class="inventory-page">
    <div class="heading"><h1>Transferências de estoque</h1><p>Acompanhe os insumos movimentados entre suas lojas.</p></div>
    @include('inventory.nav')
    <form class="fields card" method="get" action="{{ route('transfers.index') }}">
        <label>Loja de origem ou destino
            <select name="store_id"><option value="">Todas as lojas</option>
                @foreach($stores as $unit)
                    <option value="{{ $unit->id }}" @selected($store?->id === $unit->id)>{{ $unit->name }}</option>
                @endforeach
            </select>
        </label>
        <button>Filtrar</button>
    </form>
    @if($stores->count() >= 2)
        <p><a class="button" href="{{ route('transfers.create', ['source_store_id' => $store?->id]) }}">Nova transferência</a></p>
    @else
        <p class="notice">Cadastre duas lojas para transferir insumos entre elas.</p>
    @endif
    <section class="card">
        <div class="table-scroll"><table>
            <thead><tr><th>Transferência</th><th>Origem</th><th>Destino</th><th>Data</th></tr></thead>
            <tbody>
                @forelse($transfers as $transfer)
                    <tr>
                        <td><a href="{{ route('transfers.show', $transfer->id) }}">#{{ $transfer->id }} · Ver movimentação</a></td>
                        <td>{{ $transfer->source_store_name }}</td>
                        <td>{{ $transfer->destination_store_name }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($transfer->created_at)->timezone($store?->timezone ?? 'America/Sao_Paulo')->format('d/m/Y H:i') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4">Nenhuma transferência encontrada.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        {{ $transfers->links() }}
    </section>
</div>
@endsection
