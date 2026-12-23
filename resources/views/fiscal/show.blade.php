@extends('layout')
@section('page-label','Nota fiscal')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
<div class="inventory-page"><a href="{{ route('fiscal.documents.index') }}">← Notas fiscais</a><h1>Nota {{ $document->number }} · série {{ $document->series }}</h1>
<section class="card"><p><strong>{{ App\Services\Fiscal\FiscalCatalog::STATUSES[$document->status]??$document->status }}</strong>@if($document->environment==='homologacao') · Ambiente de homologação, sem valor fiscal @endif</p>
@if($document->status_message)<p>{{ $document->status_code?$document->status_code.' · ':'' }}{{ $document->status_message }}</p>@endif
<p>Pedido <a href="{{ url('/orders/'.$document->order_id) }}">{{ $document->order_id }}</a> · R$ {{ number_format($document->total_cents/100,2,',','.') }}@if($document->consumer_document) · Documento do consumidor informado @endif</p>
@if($document->access_key)<p class="muted">Chave de acesso: {{ $document->access_key }}@if($document->protocol)<br>Protocolo de autorização: {{ $document->protocol }}@endif</p>@endif
@if($errors->has('fiscal'))<p class="notice" role="alert">{{ $errors->first('fiscal') }}</p>@endif
<div class="actions">
@if(in_array($document->status,['authorized','cancelled'])&&$document->authorized_xml_path)<a class="button" href="{{ route('fiscal.documents.danfce',$document->id) }}" target="_blank" rel="noopener">Imprimir DANFCE</a>@endif
@if($document->xml_path||$document->authorized_xml_path)<a class="button secondary" href="{{ route('fiscal.documents.xml',$document->id) }}">Baixar XML</a>@endif
@if($document->access_key&&in_array($document->status,['processing','authorized']))<form method="post" action="{{ route('fiscal.documents.consult',$document->id) }}">@csrf<button class="secondary">Consultar situação</button></form>@endif
@if($document->status==='rejected')<form method="post" action="{{ route('fiscal.documents.retry',$document->id) }}">@csrf<button>Corrigir e reenviar</button></form>@endif
</div></section>
@if($document->status==='authorized')
<section class="card"><h2>Cancelar nota</h2><p>O cancelamento só é aceito dentro do prazo definido pela SEFAZ do estado. Depois dele, procure o contador.</p>
<form method="post" action="{{ route('fiscal.documents.cancel',$document->id) }}" class="stack-form">@csrf
<label>Motivo (15 a 255 caracteres)<input name="reason" minlength="15" maxlength="255" required value="{{ old('reason') }}"></label>
<label class="option-choice"><input type="checkbox" name="confirmation" value="1" required> Confirmo o cancelamento desta nota fiscal.</label>
<div class="actions"><button class="secondary">Cancelar nota na SEFAZ</button></div></form></section>
@endif
<section class="card"><h2>Histórico</h2>@forelse($events as $event)<p><span class="muted">{{ Illuminate\Support\Carbon::parse($event->created_at)->timezone('America/Sao_Paulo')->format('d/m/Y H:i:s') }}</span> · {{ $event->code?$event->code.' · ':'' }}{{ $event->message }}</p>@empty<p class="muted">Sem eventos.</p>@endforelse</section></div>
@endsection
