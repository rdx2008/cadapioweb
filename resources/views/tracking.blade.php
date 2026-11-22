@extends('menu-layout')
@section('content')
<div class="auth" data-tracking-url="/pedido/{{ $order->public_id }}/status">
<div class="heading">
<div class="eyebrow">Acompanhe seu pedido</div>
<h1>Pedido #{{ $order->id }}</h1>
@if($order->source==='menu')<p data-repeat-order @if($order->status!=='completed') hidden @endif><a class="button" href="{{ route('orders.repeat',$order->public_id) }}">Pedir novamente →</a></p>@endif
@include('partials.payment-details',['payment'=>$order])
@if($scheduleLabel=app(App\Services\OrderScheduling::class)->label($order))<p class="badge">Agendado: {{ $scheduleLabel }}<br>Preparo a partir de {{ Illuminate\Support\Carbon::parse($order->prepare_at,'UTC')->timezone($order->scheduled_timezone)->format('d/m H:i') }}</p>@endif
<p class="muted">Guarde este link. O andamento é atualizado automaticamente enquanto esta página estiver aberta.</p>
</div>
<div class="card">
@include('partials.online-payment')
<span class="badge" data-tracking-status>{{ ['pending'=>'Aguardando aceite','accepted'=>'Aceito','preparing'=>'Em preparo','ready'=>'Pronto','completed'=>'Concluído','cancelled'=>'Cancelado'][$order->status]??$order->status }}</span>
@foreach($items as $item)<div class="review-line">
<strong>{{ $item->quantity }} × {{ $item->name }}</strong>
<span>R$ {{ number_format($item->quantity*$item->unit_cents/100,2,',','.') }}</span>
</div>@foreach(json_decode($item->options??'[]',true) as $option)<p class="compact muted">{{ $option['group'] }}: {{ $option['name'] }}</p>@endforeach
@endforeach<hr>
<p class="freight-row">@include('partials.motoboy') Frete: R$ {{ number_format($order->fee_cents/100,2,',','.') }}</p>
<h2>Total: R$ {{ number_format($order->total_cents/100,2,',','.') }}</h2>
<p>Pagamento: <span data-tracking-payment>{{ $order->payment_status==='paid'?'Recebido':($order->payment_status==='review'?'Em conferência':(app(App\Services\OnlinePayment::class)->isOnline($order)?'Aguardando pagamento online':'Na entrega ou retirada')) }}</span>
</p>
<p>Entrega: <span data-tracking-ride>{{ App\Services\DeliveryRecords::STATUSES[$ride->status??'']??'Aguardando despacho ou retirada' }}</span>
</p>
<p data-cancel-reason>{{ $order->cancellation_reason }}</p>
@php($deliveryCode=app(App\Services\DeliveryConfirmation::class)->forCustomer($order->status==='ready'?$ride:null))
<section data-delivery-code-panel @if(!$deliveryCode) hidden @endif><h2>Código de entrega</h2><p>Informe ao motoboy somente quando receber seu pedido.</p><strong data-delivery-code style="font-size:2rem;letter-spacing:.2em">{{ $deliveryCode }}</strong><p class="muted">O código confirma a entrega. O pagamento combinado continua sendo necessário.</p></section>
<p class="muted compact" data-tracking-connection role="status">Consultando andamento…</p>
</div>
<section class="card" data-feedback-form @if(!$canEvaluate) hidden @endif>
    <h2>Como foi seu pedido?</h2>
    <p>Sua avaliação é privada e ajuda a loja a melhorar. Envie uma vez por pedido.</p>
    <form method="post" action="{{ route('feedback.submit',$order->public_id) }}">
        @csrf
        <label>Nota do pedido<select name="rating" required><option value="">Escolha uma nota</option>@foreach([5=>'Excelente',4=>'Bom',3=>'Regular',2=>'Ruim',1=>'Muito ruim'] as $score=>$label)<option value="{{ $score }}" @selected((int)old('rating')===$score)>{{ $score }} ★ · {{ $label }}</option>@endforeach</select></label>
        <label>Quer contar mais? (opcional)<textarea name="comment" maxlength="1000" rows="3" placeholder="Conte o que gostou ou o que podemos melhorar.">{{ old('comment') }}</textarea></label>
        <button>Enviar avaliação</button>
    </form>
</section>
<section class="card" data-feedback-sent @if(!$feedback) hidden @endif role="status"><h2>Obrigado pela avaliação!</h2><p>Sua opinião foi enviada à loja.</p>@if($feedback)<strong>{{ $feedback->rating }} de 5 ★</strong><p>{{ $feedback->comment }}</p>@endif</section>
</div>
@endsection
