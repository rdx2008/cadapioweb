<section class="card" style="margin-bottom:16px"><div class="section-head"><h3>{{ $item->name }}</h3><span class="badge">{{ !$item->active?'Inativo':($item->balance<=$item->minimum?'Repor estoque':'Em estoque') }}</span></div><p>Saldo: <strong>{{ $quantity($item->balance) }} {{ $item->unit }}</strong> · Mínimo: {{ $quantity($item->minimum) }} {{ $item->unit }}</p>
@php
    $reserved = (int) ($reservedQuantities[$item->id] ?? 0);
@endphp
@if($store->inventory_reserve || $reserved > 0)
    <p>Reservado em pedidos <strong>{{ $quantity($reserved) }} {{ $item->unit }}</strong> · Disponível para reservar <strong>{{ $quantity(max(0, $item->balance - $reserved)) }} {{ $item->unit }}</strong></p>
    @if($reserved > $item->balance)<p class="notice">O saldo físico está abaixo da quantidade reservada. Confira os pedidos pendentes e reponha o insumo.</p>@endif
@endif<a href="{{ route('inventory.index',['store_id'=>$store->id,'item'=>$item->id]) }}#historico">Ver movimentações deste insumo</a>
@include('inventory.valuation')
@if($item->active)
@php
    $movementValue = fn ($key) => old('movement_item') == $item->id && is_string(old($key)) ? old($key) : '';
@endphp
<details @if(old('movement_item') == $item->id) open @endif>
    <summary>Registrar entrada, saída ou perda</summary>
    <form class="fields" data-stock-movement method="post" action="{{ route('inventory.move', $item->id) }}">
        @csrf
        <input type="hidden" name="movement_item" value="{{ $item->id }}">
        <input type="hidden" name="request_key" value="{{ $movementValue('request_key') ?: (string) \Illuminate\Support\Str::uuid() }}">
        <label>Movimento<select name="kind">
            <option value="in">Entrada</option>
            <option value="out" @selected($movementValue('kind') === 'out')>Saída por ajuste</option>
            <option value="loss" @selected($movementValue('kind') === 'loss')>Perda de insumo</option>
        </select></label>
        <label>Quantidade ({{ $item->unit }})
            <input name="quantity" required inputmode="decimal" maxlength="15" value="{{ $movementValue('quantity') }}">
        </label>
        <label>Valor total da entrada (R$, opcional)
            <input name="entry_value" inputmode="decimal" maxlength="16" placeholder="Vazio para custo pendente" value="{{ $movementValue('entry_value') }}">
        </label>
        <label>Classificação da perda
            <select name="loss_type"><option value="">Selecione</option>
                @foreach(\App\Services\Inventory::LOSS_TYPES as $key => $label)
                    <option value="{{ $key }}" @selected($movementValue('loss_type') === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <small>Use esta opção para insumos que ainda constam no saldo.</small>
        </label>
        <label>Motivo<input name="reason" required maxlength="500" value="{{ $movementValue('reason') }}"></label>
        <label class="option-choice"><input type="checkbox" name="confirmed" value="1" required>Conferi a unidade e a quantidade deste movimento.</label>
        <button>Confirmar movimentação</button>
    </form>
</details>
@endif
<details @if(old('edit_item')==$item->id) open @endif><summary>Editar cadastro</summary><form class="fields" method="post" action="{{ route('inventory.update',$item->id) }}">@csrf<input type="hidden" name="edit_item" value="{{ $item->id }}"><input type="hidden" name="store_id" value="{{ $store->id }}"><label>Nome<input name="name" required maxlength="120" value="{{ old('edit_item')==$item->id?old('name'):$item->name }}"></label><label>Estoque mínimo ({{ $item->unit }})<input name="minimum" required maxlength="15" inputmode="decimal" value="{{ old('edit_item')==$item->id?old('minimum'):intdiv($item->minimum,1000).','.str_pad((string)($item->minimum%1000),3,'0',STR_PAD_LEFT) }}"></label><label>Situação<select name="active"><option value="1" @selected($item->active)>Ativo</option><option value="0" @selected(!$item->active)>Inativo</option></select></label><p>A unidade permanece {{ $item->unit }} para preservar o histórico. Para usar outra unidade, cadastre outro insumo.</p><button>Salvar cadastro</button></form></details></section>
