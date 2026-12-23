<div class="fields card" data-transfer-line>
    <label>Insumo na origem
        <select name="lines[{{ $lineIndex }}][source_item_id]" required data-transfer-source>
            <option value="">Selecione</option>
            @foreach($sourceItems as $item)
                <option value="{{ $item->id }}" data-unit="{{ $item->unit }}" @selected(($row['source_item_id'] ?? null) == $item->id)>
                    {{ $item->name }} · {{ \App\Services\Inventory::format($item->balance) }} {{ $item->unit }} em estoque
                </option>
            @endforeach
        </select>
    </label>
    <label>Insumo no destino
        <select name="lines[{{ $lineIndex }}][destination_item_id]" required data-transfer-destination>
            <option value="">Selecione</option>
            @foreach($destinationItems as $item)
                <option value="{{ $item->id }}" data-unit="{{ $item->unit }}" @selected(($row['destination_item_id'] ?? null) == $item->id)>
                    {{ $item->name }} · {{ $item->unit }}
                </option>
            @endforeach
        </select>
    </label>
    <label>Quantidade
        <input name="lines[{{ $lineIndex }}][quantity]" required inputmode="decimal" maxlength="15"
            value="{{ is_string($row['quantity'] ?? null) ? $row['quantity'] : '' }}" placeholder="Ex. 1,500">
    </label>
    <button type="button" class="secondary" data-transfer-remove>Remover insumo</button>
</div>
