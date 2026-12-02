@extends('layout')
@section('page-label','Dados fiscais do produto')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
@php($value=fn(string $field,$default=null)=>old($field,$profile->{$field}??null))
<div class="inventory-page"><a href="{{ url('/products/'.$product->id.'/edit') }}">← Editar {{ $product->name }}</a><h1>Dados fiscais</h1><p>{{ $product->name }} · {{ $store->name }}</p>
<section class="card"><p>Preencha somente o que for diferente do padrão da loja. Campos vazios usam o padrão definido em <a href="{{ route('stores.edit',$store->id) }}#fiscal">Configurações da loja, Nota fiscal</a>. Os códigos devem ser definidos com o contador da empresa.</p>
@if(!$settings)<p class="notice">A loja ainda não tem dados fiscais cadastrados. Os padrões abaixo aparecem depois que você os salvar nas configurações da loja.</p>@endif</section>
<form class="card stack-form" method="post" action="{{ route('product-fiscal.save',$product->id) }}">@csrf
<label>NCM (8 dígitos)<input name="ncm" value="{{ $value('ncm') }}" inputmode="numeric" maxlength="10" autocomplete="off" placeholder="{{ $settings->default_ncm??'' }}"></label>
<label>CEST (7 dígitos, quando exigido)<input name="cest" value="{{ $value('cest') }}" inputmode="numeric" maxlength="9" autocomplete="off"></label>
<label>CFOP<input name="cfop" value="{{ $value('cfop') }}" inputmode="numeric" maxlength="4" autocomplete="off" placeholder="{{ $settings->default_cfop??'5102' }}"></label>
<label>Origem da mercadoria<select name="origin"><option value="">Padrão da loja ({{ $settings->default_origin??0 }})</option>@foreach(App\Services\Fiscal\FiscalCatalog::ORIGINS as $code=>$label)<option value="{{ $code }}" @selected((string)$value('origin')===(string)$code)>{{ $code }} · {{ $label }}</option>@endforeach</select></label>
<label>ICMS: CSOSN (Simples) ou CST (regime normal)<input name="icms_code" value="{{ $value('icms_code') }}" inputmode="numeric" maxlength="3" autocomplete="off" placeholder="{{ $settings->default_icms_code??'102' }}"></label>
<label>Alíquota de ICMS (%)<input name="icms_rate" value="{{ $value('icms_rate') }}" inputmode="decimal" autocomplete="off"></label>
<label>PIS: CST<input name="pis_cst" value="{{ $value('pis_cst') }}" inputmode="numeric" maxlength="2" autocomplete="off" placeholder="{{ $settings->default_pis_cst??'49' }}"></label>
<label>Alíquota de PIS (%)<input name="pis_rate" value="{{ $value('pis_rate') }}" inputmode="decimal" autocomplete="off"></label>
<label>COFINS: CST<input name="cofins_cst" value="{{ $value('cofins_cst') }}" inputmode="numeric" maxlength="2" autocomplete="off" placeholder="{{ $settings->default_cofins_cst??'49' }}"></label>
<label>Alíquota de COFINS (%)<input name="cofins_rate" value="{{ $value('cofins_rate') }}" inputmode="decimal" autocomplete="off"></label>
<label>Unidade comercial<input name="unit" value="{{ $value('unit') }}" maxlength="6" autocomplete="off" placeholder="{{ $settings->default_unit??'UN' }}"></label>
<div class="actions"><button>Salvar dados fiscais do produto</button></div></form></div>
@endsection
