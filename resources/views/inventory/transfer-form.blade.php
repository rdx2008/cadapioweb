@extends('layout')
@section('page-label', 'Nova transferência')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
<div class="inventory-page">
    <div class="heading"><h1>Nova transferência</h1></div>
    @include('inventory.nav')
    <form class="fields card" method="get" action="{{ route('transfers.create') }}">
        <label>Loja de origem
            <select name="source_store_id" required><option value="">Selecione</option>
                @foreach($stores as $unit)
                    <option value="{{ $unit->id }}" @selected($sourceStore?->id === $unit->id)>{{ $unit->name }}</option>
                @endforeach
            </select>
        </label>
        <label>Loja de destino
            <select name="destination_store_id" required><option value="">Selecione</option>
                @foreach($stores as $unit)
                    <option value="{{ $unit->id }}" @selected($destinationStore?->id === $unit->id)>{{ $unit->name }}</option>
                @endforeach
            </select>
        </label>
        <button>Conferir insumos das lojas</button>
    </form>

    @if($sourceStore && $destinationStore)
        <section class="card">
            <h2>{{ $sourceStore->name }} → {{ $destinationStore->name }}</h2>
            @if($sourceItems->isEmpty() || $destinationItems->isEmpty())
                <p>Confira se a origem tem insumos ativos com saldo e se os insumos correspondentes já estão cadastrados no destino.</p>
            @else
                <p>Escolha o insumo correspondente na mesma unidade de medida. Estoques com custo pendente precisam de avaliação antes da transferência.</p>
                <form class="stack-form" method="post" data-inventory-transfer action="{{ route('transfers.save') }}">
                    @csrf
                    <input type="hidden" name="source_store_id" value="{{ $sourceStore->id }}">
                    <input type="hidden" name="destination_store_id" value="{{ $destinationStore->id }}">
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    @php
                        $rows = old('source_store_id') == $sourceStore->id && old('destination_store_id') == $destinationStore->id
                            && is_array(old('lines')) ? array_values(old('lines')) : [];
                        $rows = array_slice($rows ?: [[]], 0, 50);
                    @endphp
                    <div data-transfer-lines>
                        @foreach($rows as $index => $row)
                            @include('inventory.transfer-line', ['row' => (array) $row, 'lineIndex' => $index])
                        @endforeach
                    </div>
                    <template data-transfer-template>@include('inventory.transfer-line', ['row' => [], 'lineIndex' => '__INDEX__'])</template>
                    <button type="button" class="secondary" data-transfer-add>Adicionar insumo</button>
                    <p data-transfer-status role="status"></p>
                    <label>Motivo da transferência<textarea name="reason" maxlength="500" required>{{ is_string(old('reason')) ? old('reason') : '' }}</textarea></label>
                    <label class="option-choice"><input type="checkbox" name="confirmed" value="1" required>Conferi os insumos e as quantidades. A confirmação registra a saída e a entrada juntas.</label>
                    <button>Confirmar transferência</button>
                </form>
            @endif
        </section>
    @endif
</div>
<script src="/inventory-transfers.js?v=1" defer></script>
@endsection
