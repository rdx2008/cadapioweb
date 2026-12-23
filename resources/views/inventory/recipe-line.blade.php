<div class="recipe-line" data-recipe-line>
    <label>Insumo
        <select name="lines[{{ $rowIndex }}][item_id]">
            <option value="">Selecione um insumo</option>
            @foreach($items as $ingredient)
                <option value="{{ $ingredient->id }}" @selected(($row['item_id'] ?? null) == $ingredient->id)>{{ $ingredient->name }} · {{ $ingredient->unit }}{{ $ingredient->active ? '' : ' · INATIVO (remova ou substitua)' }}</option>
            @endforeach
        </select>
    </label>
    <label>Quantidade da porção
        <input name="lines[{{ $rowIndex }}][quantity]" inputmode="decimal" maxlength="15" value="{{ is_string($row['quantity'] ?? null) ? $row['quantity'] : '' }}" placeholder="Ex. 0,250">
    </label>
    <button type="button" class="outline" data-recipe-remove>Remover linha</button>
    <details class="recipe-preparation" @if(!empty($row['portion_unit']) || !empty($row['yield_percent'])) open @endif>
        <summary>Alterar unidade da porção ou informar rendimento</summary>
        <div class="fields">
            <label>Unidade da porção
                <select name="lines[{{ $rowIndex }}][portion_unit]">
                    <option value="">Usar a unidade do estoque</option>
                    @foreach(App\Services\Inventory::UNITS as $unit => $label)
                        <option value="{{ $unit }}" @selected(($row['portion_unit'] ?? null) === $unit)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>Rendimento no preparo (%)
                <input name="lines[{{ $rowIndex }}][yield_percent]" inputmode="decimal" maxlength="7" value="{{ is_string($row['yield_percent'] ?? null) ? $row['yield_percent'] : '' }}" placeholder="100">
            </label>
        </div>
        <small>Se a receita usa 200 g depois de limpar o insumo e o rendimento é 80%, informe 200 g e 80%. A baixa considera 250 g. Deixe o rendimento em branco quando aproveitar tudo.</small>
    </details>
</div>
