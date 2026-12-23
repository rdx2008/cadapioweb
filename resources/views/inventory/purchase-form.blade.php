@extends('layout')
@section('page-label','Registrar compra')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=5">@endpush
@section('content')
@php
    $rows = old('lines', $lines->map(fn ($line) => [
        'item_id' => $line->item_id,
        'quantity' => number_format(($line->purchase_quantity ?? $line->quantity) / 1000, 3, ',', ''),
        'unit_price' => number_format($line->unit_price_cents / 100, 2, ',', ''),
        'purchase_unit' => $line->purchase_unit,
        'stock_per_purchase_unit' => $line->stock_per_purchase_unit === null ? '' : number_format($line->stock_per_purchase_unit / 1000, 3, ',', ''),
    ])->all() ?: [[]]);
@endphp
<div class="inventory-page"><div class="heading"><h1>{{ $purchase?'Editar compra #'.$purchase->id:'Nova compra' }}</h1><p>{{ $store->name }} · Primeiro salve um rascunho para conferir os valores.</p></div>@include('inventory.nav')
@if($suppliers->where('active',true)->isEmpty())<p class="notice">Cadastre um <a href="{{ route('suppliers.index',['store_id'=>$store->id]) }}">fornecedor ativo</a> antes de salvar.</p>@endif
<form class="stack-form card" method="post" action="{{ $purchase?route('purchases.update',$purchase->id):route('purchases.store') }}" data-purchase-form>@csrf
<input type="hidden" name="store_id" value="{{ $store->id }}"><input type="hidden" name="revision" value="{{ old('revision',$purchase?->revision??0) }}"><input type="hidden" name="request_key" value="{{ old('request_key',(string)Illuminate\Support\Str::uuid()) }}">
<div class="fields"><label>Fornecedor<select name="supplier_id" required><option value="">Selecione</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected(old('supplier_id',$purchase?->supplier_id)==$supplier->id)>{{ $supplier->name }}{{ !$supplier->active?' (inativo)':'' }}</option>@endforeach</select></label><label>Data da compra<input type="date" name="purchased_on" required value="{{ old('purchased_on',$purchase?->purchased_on??now()->timezone($store->timezone)->format('Y-m-d')) }}"></label><label>Nota / referência (opcional)<input name="reference" maxlength="80" value="{{ old('reference',$purchase?->reference) }}"></label></div>
<h2>O que foi comprado?</h2><p>Informe a quantidade e o preço de cada unidade comprada. Se o fornecedor usa caixa, pacote ou outra unidade diferente da do estoque, abra a opção de conversão na linha do insumo.</p>
<div data-purchase-lines>@foreach($rows as $index=>$row)@include('inventory.purchase-line',['rowIndex'=>$index])@endforeach</div><template data-purchase-template>@include('inventory.purchase-line',['rowIndex'=>'__INDEX__','row'=>[]])</template><button type="button" class="outline" data-purchase-add>+ Adicionar insumo</button><p data-purchase-status role="status"></p>
<div class="fields"><label>Frete total (R$)<input name="freight" inputmode="decimal" maxlength="16" value="{{ old('freight',number_format(($purchase?->freight_cents??0)/100,2,',','')) }}"></label><label>Desconto nos produtos (R$)<input name="discount" inputmode="decimal" maxlength="16" value="{{ old('discount',number_format(($purchase?->discount_cents??0)/100,2,',','')) }}"></label><label>Observações<textarea name="notes" maxlength="500">{{ old('notes',$purchase?->notes) }}</textarea></label></div><p>Frete e desconto serão distribuídos proporcionalmente entre os insumos. Na próxima tela, registre as quantidades de cada entrega para atualizar o estoque.</p><button>Salvar e conferir compra</button></form></div><script src="/inventory-purchases.js?v=2" defer></script>
@endsection
