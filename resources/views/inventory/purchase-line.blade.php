<div class="purchase-line" data-purchase-line>
    <label>Insumo / unidade de estoque
        <select name="lines[{{ $rowIndex }}][item_id]" required data-purchase-item>
            <option value="">Selecione um insumo</option>
            @foreach($items as $item)
                <option value="{{ $item->id }}" data-unit="{{ $item->unit }}" @selected(($row['item_id'] ?? null) == $item->id)>{{ $item->name }} · {{ $item->unit }}{{ !$item->active ? ' (inativo)' : '' }}</option>
            @endforeach
        </select>
    </label>
    <label>Quantidade comprada
        <input name="lines[{{ $rowIndex }}][quantity]" value="{{ $row['quantity'] ?? '' }}" required inputmode="decimal" maxlength="15" placeholder="Ex. 2" data-purchase-quantity>
    </label>
    <label>Preço por unidade de compra (R$)
        <input name="lines[{{ $rowIndex }}][unit_price]" value="{{ $row['unit_price'] ?? '' }}" required inputmode="decimal" maxlength="16" placeholder="Ex. 30,00">
    </label>
    <button class="outline" type="button" data-purchase-remove aria-label="Remover insumo">Remover</button>
    <details class="purchase-conversion" @if(($row['purchase_unit'] ?? '') !== '' || ($row['stock_per_purchase_unit'] ?? '') !== '') open @endif>
        <summary>Comprei em caixa, pacote ou outra unidade</summary>
        <div class="fields">
            <label>Unidade usada pelo fornecedor
                <input name="lines[{{ $rowIndex }}][purchase_unit]" value="{{ is_string($row['purchase_unit'] ?? null) ? $row['purchase_unit'] : '' }}" maxlength="30" placeholder="Ex. caixa" data-purchase-unit>
            </label>
            <label>Quanto cada unidade comprada rende no estoque <span data-stock-unit></span>
                <input name="lines[{{ $rowIndex }}][stock_per_purchase_unit]" value="{{ is_string($row['stock_per_purchase_unit'] ?? null) ? $row['stock_per_purchase_unit'] : '' }}" inputmode="decimal" maxlength="15" placeholder="Ex. 1,500" data-purchase-factor>
            </label>
        </div>
        <small>Se uma caixa contém 1,5 kg de um insumo controlado em kg, informe caixa e 1,500.</small>
        <output data-purchase-preview></output>
    </details>
</div>
