@extends('layout')
@section('page-label','Notas fiscais')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
@php($statusClass=['authorized'=>'','pending'=>'muted','processing'=>'muted','rejected'=>'notice','denied'=>'notice','cancelled'=>'muted'])
<div class="inventory-page"><h1>Notas fiscais (NFC-e)</h1>
<p>Notas emitidas pelas lojas desta empresa. Notas rejeitadas mantêm o número reservado e podem ser reenviadas depois de corrigir os dados.</p>
<form class="card" method="get" action="{{ route('fiscal.documents.index') }}"><div class="fields">
<label>Loja<select name="store_id"><option value="">Todas</option>@foreach($stores as $s)<option value="{{ $s->id }}" @selected((int)($filters['store_id']??0)===$s->id)>{{ $s->name }}</option>@endforeach</select></label>
<label>Situação<select name="status"><option value="">Todas</option>@foreach(App\Services\Fiscal\FiscalCatalog::STATUSES as $key=>$label)<option value="{{ $key }}" @selected(($filters['status']??'')===$key)>{{ $label }}@if(($counts[$key]??0)>0) ({{ $counts[$key] }})@endif</option>@endforeach</select></label></div>
<div class="actions"><button>Filtrar</button></div></form>
<section class="card">@forelse($documents as $doc)
<article class="review-line"><div><strong>Nota {{ $doc->number }} · série {{ $doc->series }}</strong> <span class="badge {{ $statusClass[$doc->status]??'' }}">{{ App\Services\Fiscal\FiscalCatalog::STATUSES[$doc->status]??$doc->status }}</span>@if($doc->environment==='homologacao') <span class="badge muted">Homologação</span>@endif<br>
<span class="muted">{{ $doc->store_name }} · Pedido {{ $doc->order_id }} · R$ {{ number_format($doc->total_cents/100,2,',','.') }} · {{ Illuminate\Support\Carbon::parse($doc->created_at)->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</span>
@if($doc->status_message&&in_array($doc->status,['rejected','denied','processing']))<br><span class="muted">{{ $doc->status_code?$doc->status_code.' · ':'' }}{{ $doc->status_message }}</span>@endif</div>
<a class="button secondary" href="{{ route('fiscal.documents.show',$doc->id) }}">Detalhes</a></article>
@empty<p class="muted">Nenhuma nota encontrada.</p>@endforelse
{{ $documents->links() }}</section></div>
@endsection
