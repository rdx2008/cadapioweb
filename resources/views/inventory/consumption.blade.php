@extends('layout')
@section('page-label', 'Consumo e perdas')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
@php
    $money = fn ($value) => 'R$ '.number_format($value / 100, 2, ',', '.');
    $types = \App\Services\Inventory::LOSS_TYPES;
@endphp
<div class="inventory-page">
    <div class="heading"><h1>Consumo e perdas de estoque</h1><p>Compare o custo apurado das saídas para produção com as perdas registradas em cada loja.</p></div>
    @include('inventory.nav')
    @if($store)
        <form class="fields card" method="get" action="{{ route('inventory.consumption') }}">
            <label>Loja<select name="store_id">
                @foreach($stores as $unit)<option value="{{ $unit->id }}" @selected($store->id === $unit->id)>{{ $unit->name }}</option>@endforeach
            </select></label>
            <label>De<input type="date" name="start" value="{{ $start->toDateString() }}"></label>
            <label>Até<input type="date" name="end" value="{{ $end->toDateString() }}"></label>
            <button>Aplicar período</button>
        </form>
        <div class="grid">
            <section class="card">
                <small>Custo apurado na produção</small><h2>{{ $money($production?->cost_cents ?? 0) }}</h2>
                <p>{{ $production?->movements ?? 0 }} saída(s) vinculada(s) a pedidos · {{ $production?->unvalued ?? 0 }} com custo pendente.</p>
            </section>
            <section class="card">
                <small>Custo apurado nas perdas</small><h2>{{ $money($losses->sum('cost_cents')) }}</h2>
                <p>{{ $losses->sum('movements') }} perda(s) registrada(s) · {{ $losses->sum('unvalued') }} com custo pendente.</p>
            </section>
        </div>
        <p>O período usa a data das movimentações no fuso da loja. Os valores apurados somam os movimentos com custo registrado.</p>
        <section class="card">
            <h2>Perdas por motivo</h2>
            <div class="table-scroll"><table>
                <thead><tr><th>Classificação</th><th>Registros</th><th>Custo apurado</th><th>Custo pendente</th></tr></thead>
                <tbody>
                    @forelse($losses as $loss)
                        <tr><td>{{ $types[$loss->loss_type] ?? 'Outra perda' }}</td><td>{{ $loss->movements }}</td><td>{{ $money($loss->cost_cents) }}</td><td>{{ $loss->unvalued }}</td></tr>
                    @empty
                        <tr><td colspan="4">Nenhuma perda neste período.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
        </section>
        <section class="card">
            <div class="section-head">
                <h2>Movimentos do período</h2>
                <a class="button secondary" href="{{ route('inventory.consumption.export', ['store_id' => $store->id, 'start' => $start->toDateString(), 'end' => $end->toDateString()]) }}">Exportar CSV</a>
            </div>
            <div class="table-scroll"><table>
                <thead><tr><th>Data e responsável</th><th>Insumo</th><th>Tipo</th><th>Quantidade</th><th>Custo</th><th>Referência</th></tr></thead>
                <tbody>
                    @forelse($movements as $movement)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($movement->created_at, 'UTC')->timezone($timezone)->format('d/m/Y H:i') }}<br>{{ $movement->operator }}</td>
                            <td>{{ $movement->item_name }}</td>
                            <td>{{ $movement->loss_type ? ($types[$movement->loss_type] ?? 'Outra perda') : 'Produção' }}</td>
                            <td>{{ \App\Services\Inventory::format($movement->quantity) }} {{ $movement->unit }}</td>
                            <td>{{ $movement->value_cents === null ? 'Pendente' : $money($movement->value_cents) }}</td>
                            <td>@if($movement->order_id)<a href="{{ url('/orders/'.$movement->order_id) }}">Pedido #{{ $movement->order_id }}</a>@else{{ $movement->reason }}@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="6">Nenhum movimento de produção ou perda neste período.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            {{ $movements->links() }}
        </section>
    @else
        <p class="notice">Cadastre uma loja para acompanhar o consumo e as perdas de estoque.</p>
    @endif
</div>
@endsection
