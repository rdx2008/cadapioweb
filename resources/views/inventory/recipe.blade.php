@extends('layout')
@section('page-label','Ficha técnica')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=6">@endpush
@section('content')
@php
    $quantity = fn ($value) => App\Services\Inventory::format($value);
    $inputQuantity = fn ($value) => number_format($value / 1000, 3, ',', '');
    $savedLines = json_decode($current?->lines ?? '[]', true);
    $editingLines = old('lines', array_map(fn ($line) => [
        'item_id' => $line['item_id'],
        'quantity' => $inputQuantity($line['portion_quantity'] ?? $line['quantity']),
        'portion_unit' => $line['portion_unit'] ?? null,
        'yield_percent' => isset($line['yield_thousandths']) ? $inputQuantity($line['yield_thousandths']) : null,
    ], $savedLines) ?: [[]]);
@endphp
<div class="inventory-page"><div class="heading"><h1>Ficha técnica · {{ $product->name }}</h1><div class="recipe-links"><a href="{{ url('/products/'.$product->id.'/edit') }}">← Voltar ao produto</a><a href="{{ route('inventory.index',['store_id'=>$product->store_id]) }}">Estoque da loja</a></div></div>
<section class="card"><h2>Custo desta composição</h2><p>{{ App\Services\InventoryCosts::micros($estimate['cost_micros']) }}</p><p>Considera somente os insumos da ficha selecionada. Para calcular a venda completa com tamanhos, sabores e adicionais, <a href="{{ route('costs.simulator',$product->id) }}">simule a composição</a>.</p></section><p class="notice">Defina os insumos para preparar uma unidade vendida. Salvar a ficha não altera saldos. Após conferir as composições, ative a baixa ao iniciar preparo em Estoque da loja.</p>
<form class="fields card" method="get" action="{{ route('recipes.edit',$product->id) }}"><label>Qual composição deseja configurar?<select name="target">@foreach($targets as $key=>$label)<option value="{{ $key }}" @selected($target===$key)>{{ $label }}</option>@endforeach</select></label><button>Abrir composição</button></form>
<details class="card"><summary>Como organizar as composições</summary><p>A base informa os insumos de uma unidade do produto. Uma ficha de tamanho é a composição completa daquele tamanho e substitui a base; não repita quantidades nas duas esperando uma soma. Adicionais e bordas têm consumo extra por unidade escolhida.</p><p>Para pizza, a base/tamanho representa massa e embalagem. Cada sabor informa a cobertura de uma pizza inteira no tamanho escolhido, sem repetir a massa; na baixa automática, a cobertura é dividida pelas partes iguais dos sabores. Para combo, configure apenas extras/embalagem na base; os componentes têm fichas nos próprios produtos.</p><p>Informe quantidades com até três casas decimais. A ficha converte kg e g ou l e ml. Se informar rendimento, a ficha calcula a quantidade que precisa sair do estoque para obter a porção desejada. Quando necessário, a quantidade é arredondada para cima para caber nas três casas decimais do estoque. A perda prevista pelo rendimento já faz parte da baixa do pedido. Linhas vazias são ignoradas. Salvar sem insumos deixa esta composição sem ficha ativa, preservando o histórico. Com baixa automática ativa, composições obrigatórias ausentes impedem novos pedidos.</p></details>
<section class="card"><h2>{{ $targets[$target] }}</h2><p>Versão atual: {{ $current?->revision??0 }} · {{ count($savedLines) }} insumo(s)</p>
@if($savedLines)
    <ul>
        @foreach($savedLines as $line)
            <li>
                {{ $line['name'] }} · {{ $quantity($line['quantity']) }} {{ $line['unit'] }} de estoque
                @isset($line['portion_quantity'])
                    <small>para {{ $quantity($line['portion_quantity']) }} {{ $line['portion_unit'] ?? $line['unit'] }} de porção, com {{ rtrim(rtrim($inputQuantity($line['yield_thousandths']), '0'), ',') }}% de rendimento</small>
                @endisset
            </li>
        @endforeach
    </ul>
@endif
@if($items->isEmpty())<p>Cadastre os insumos desta loja no estoque antes de montar a ficha.</p>@endif
@if($editable)
<form class="stack-form" method="post" action="{{ route('recipes.save',$product->id) }}" data-recipe-form>@csrf<input type="hidden" name="target" value="{{ $target }}"><input type="hidden" name="revision" value="{{ old('revision',$current?->revision??0) }}"><input type="hidden" name="context_hash" value="{{ old('context_hash',$contextHash) }}"><input type="hidden" name="request_key" value="{{ old('request_key',(string)Illuminate\Support\Str::uuid()) }}">
<div data-recipe-lines>@foreach($editingLines as $index=>$line)@include('inventory.recipe-line',['rowIndex'=>$index,'row'=>$line])@endforeach</div>
<template data-recipe-template>@include('inventory.recipe-line',['rowIndex'=>'__INDEX__','row'=>[]])</template><button class="outline" type="button" data-recipe-add>+ Adicionar insumo</button><p data-recipe-status role="status"></p><label>Motivo desta versão<textarea name="reason" required maxlength="500" placeholder="Ex.: ficha inicial ou ajuste da porção">{{ old('reason') }}</textarea></label><label class="option-choice"><input type="checkbox" name="confirmed" value="1" required>Conferi os insumos, as unidades e as quantidades desta composição.</label><button>Salvar nova versão</button></form>
@else<p class="notice">Esta composição não está mais disponível no catálogo. Seu histórico permanece abaixo para consulta.</p>@endif
</section>
<section class="card"><h2>Histórico desta composição</h2>@forelse($history as $version)<details><summary>Versão {{ $version->revision }} · {{ Illuminate\Support\Carbon::parse($version->created_at)->timezone($store->timezone)->format('d/m/Y H:i') }} · {{ $version->operator_name }}</summary><p>{{ $version->product_name }} · {{ $version->target_label }}</p><p>{{ $version->reason }}</p><ul>@forelse(json_decode($version->lines,true) as $line)<li>
    {{ $line['name'] }} · {{ $quantity($line['quantity']) }} {{ $line['unit'] }} de estoque
    @isset($line['portion_quantity'])
        <small>para {{ $quantity($line['portion_quantity']) }} {{ $line['portion_unit'] ?? $line['unit'] }} de porção, com {{ rtrim(rtrim($inputQuantity($line['yield_thousandths']), '0'), ',') }}% de rendimento</small>
    @endisset
</li>@empty<li>Sem insumos nesta versão.</li>@endforelse</ul></details>@empty<p>Nenhuma versão salva.</p>@endforelse{{ $history->links() }}</section></div>
<script src="/product-recipe.js?v=1" defer></script>
@endsection
