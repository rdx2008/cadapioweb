@extends('layout')
@section('page-label', 'Transferência de estoque')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
<div class="inventory-page">
    <a href="{{ route('transfers.index') }}">← Transferências</a>
    <div class="heading">
        <h1>Transferência #{{ $transfer->id }}</h1>
        <p>{{ $transfer->source_store_name }} → {{ $transfer->destination_store_name }}</p>
    </div>
    <section class="card">
        <p>Registrada por {{ $transfer->operator }} em {{ \Illuminate\Support\Carbon::parse($transfer->created_at)->timezone($store->timezone)->format('d/m/Y H:i') }}</p>
        <p>{{ $transfer->reason }}</p>
        <div class="table-scroll"><table>
            <thead><tr><th>Insumo na origem</th><th>Insumo no destino</th><th>Quantidade</th><th>Custo transferido</th></tr></thead>
            <tbody>
                @foreach($lines as $line)
                    <tr>
                        <td><a href="{{ route('inventory.index', ['store_id' => $transfer->source_store_id, 'item' => $line->source_item_id]) }}">{{ $line->source_name }}</a>
                            <br><small>Saldo após a saída {{ \App\Services\Inventory::format($line->source_balance) }} {{ $line->unit }}</small>
                        </td>
                        <td><a href="{{ route('inventory.index', ['store_id' => $transfer->destination_store_id, 'item' => $line->destination_item_id]) }}">{{ $line->destination_name }}</a>
                            <br><small>Saldo após a entrada {{ \App\Services\Inventory::format($line->destination_balance) }} {{ $line->unit }}</small>
                        </td>
                        <td>{{ \App\Services\Inventory::format($line->quantity) }} {{ $line->unit }}</td>
                        <td>R$ {{ number_format($line->value_cents / 100, 2, ',', '.') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
        <p><strong>Custo total transferido R$ {{ number_format($lines->sum('value_cents') / 100, 2, ',', '.') }}</strong></p>
    </section>
</div>
@endsection
