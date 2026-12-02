@php($fiscalSettings=Illuminate\Support\Facades\DB::table('store_fiscal_settings')->where('store_id',$order->store_id)->first())
@if($fiscalSettings?->enabled)
@php($fiscalDocument=Illuminate\Support\Facades\DB::table('fiscal_documents')->where('order_id',$order->id)->orderByRaw("case when status in ('cancelled','denied') then 1 else 0 end")->orderByDesc('id')->first())
<section class="card" id="nota-fiscal"><h2>Nota fiscal (NFC-e)</h2>
@if($errors->has('fiscal'))<p class="notice" role="alert">{{ $errors->first('fiscal') }}</p>@endif
@if($fiscalDocument)
<p><strong>{{ App\Services\Fiscal\FiscalCatalog::STATUSES[$fiscalDocument->status]??$fiscalDocument->status }}</strong> · Nota {{ $fiscalDocument->number }}, série {{ $fiscalDocument->series }}@if($fiscalDocument->environment==='homologacao') · Homologação, sem valor fiscal @endif</p>
@if($fiscalDocument->status_message&&in_array($fiscalDocument->status,['rejected','denied','processing']))<p class="muted">{{ $fiscalDocument->status_code?$fiscalDocument->status_code.' · ':'' }}{{ $fiscalDocument->status_message }}</p>@endif
@if($order->status==='cancelled'&&$fiscalDocument->status==='authorized')<p class="notice">Este pedido foi cancelado, mas a nota fiscal continua autorizada. Cancele a nota se o prazo da SEFAZ permitir.</p>@endif
<p class="actions"><a class="button secondary" href="{{ route('fiscal.documents.show',$fiscalDocument->id) }}">Ver nota e histórico</a>@if($fiscalDocument->status==='authorized'&&$fiscalDocument->authorized_xml_path)<a class="button" href="{{ route('fiscal.documents.danfce',$fiscalDocument->id) }}" target="_blank" rel="noopener">Imprimir DANFCE</a>@endif</p>
@if(in_array($fiscalDocument->status,['cancelled','denied']))@include('partials.fiscal-emit-form')@endif
@elseif($order->status==='cancelled')<p class="muted">Pedido cancelado não recebe nota fiscal.</p>
@elseif($order->payment_status!=='paid'&&$order->status!=='completed')<p class="muted">Confirme o pagamento do pedido para emitir a nota fiscal.</p>
@else
@if($fiscalSettings->emission_mode==='automatic'&&$fiscalSettings->automatic_since&&$order->created_at>=$fiscalSettings->automatic_since)<p class="muted">Esta loja emite automaticamente após o pagamento confirmado. A nota aparece aqui em instantes.</p>@endif
@include('partials.fiscal-emit-form')
@endif
</section>
@endif
