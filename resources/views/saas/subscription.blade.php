@extends('layout')
@section('page-label','Assinatura')
@section('content')
@php
    $labels = ['unassigned'=>'Sem plano','trial'=>'Em teste','active'=>'Ativa','grace'=>'Em tolerância','expired'=>'Vencida','suspended'=>'Suspensa'];
    $methods = ['pix'=>'Pix','bank_transfer'=>'Transferência','cash'=>'Dinheiro','other'=>'Outro','courtesy'=>'Cortesia','asaas_card'=>'Cartão pelo Asaas'];
    $billing = app(\App\Services\SaasBilling::class);
    $date = fn($value) => \Illuminate\Support\Carbon::parse($value)->timezone('America/Sao_Paulo')->format('d/m/Y H:i');
@endphp
<div class="heading"><span class="eyebrow">{{ $admin?'Plataforma':'Minha empresa' }}</span><h1>{{ $admin?'Assinatura da empresa':'Minha assinatura' }}</h1><p class="muted">{{ $tenant->name }}</p></div>
@if($admin)<p><a class="button outline" href="{{ route('saas.plans') }}">Voltar aos planos</a></p>@endif
<section class="card">
    <h2>{{ $plan->name ?? 'Nenhum plano atribuído' }}</h2>
    <p><span class="badge">{{ $labels[$state] }}</span></p>
    @if($subscription)
        <p>Mensalidade contratada <strong>R$ {{ number_format($subscription->price_cents/100,2,',','.') }}</strong></p>
        <p>Fim do período {{ $date($subscription->period_ends_at) }}</p>
        @if($state==='active' || $state==='grace' || ($subscription->status==='active' && $state==='expired'))
            <p>Tolerância até {{ $date($subscription->grace_ends_at) }}</p>
        @endif
        <p>Lojas {{ $stores }} / {{ $plan->max_stores ?? 'Ilimitado' }} · Usuários ativos {{ $users }} / {{ $plan->max_users ?? 'Ilimitado' }}</p>
        <h3>Funcionalidades do plano</h3>
        <ul>
            @foreach(\App\Services\SaasSubscriptions::FEATURES as $key => $label)
                <li>{{ $label }} · {{ $features[$key] ? 'Incluído' : 'Indisponível' }}</li>
            @endforeach
        </ul>
    @else
        <p class="muted">O acesso atual permanece disponível até a atribuição de um plano.</p>
    @endif
    @if($state==='expired' || $state==='suspended')
        <p class="notice">A operação está indisponível por causa da assinatura. Entre em contato com a administração para regularizar o acesso.</p>
    @endif
</section>
@if($subscription && ($agreement || (!$admin && $billing->configured() && $subscription->price_cents > 0)))
<section class="card" style="margin-top:18px">
    <h2>Cobrança automática</h2>
    @if($agreement)
        <p>{{ $agreement->status === 'active' ? 'Renovação mensal por cartão ativa.' : 'Aguardando confirmação do checkout.' }} {{ $agreement->environment === 'sandbox' ? 'Ambiente de teste.' : '' }}</p>
        @if($billing->configured() && $agreement->environment === $billing->environment())
            <form method="post" action="{{ $admin ? route('saas.billing.admin-cancel',$tenant->id) : route('saas.billing.cancel') }}" class="fields">
                @csrf
                <label class="option-choice"><input type="checkbox" name="confirm" value="1" required>Confirmo o encerramento de novas cobranças.</label>
                <button class="secondary">Encerrar cobrança automática</button>
            </form>
        @endif
    @endif
    @if(!$admin && $billing->configured() && $state !== 'suspended')
        @if((!$agreement && in_array($state,['expired','grace'],true)) || ($agreement && $agreement->status === 'pending' && $agreement->environment === $billing->environment() && now()->lt(\Illuminate\Support\Carbon::parse($agreement->expires_at))))
            <form method="post" action="{{ route('saas.checkout') }}" class="fields">
                @csrf
                <p class="full">O cartão é cadastrado no Asaas. A mensalidade de R$ {{ number_format($subscription->price_cents/100,2,',','.') }} é renovada automaticamente. {{ $billing->environment() === 'sandbox' ? 'Ambiente de teste.' : '' }}</p>
                <label class="option-choice"><input type="checkbox" name="confirm" value="1" required>Concordo com a cobrança mensal por cartão.</label>
                <button>{{ $agreement ? 'Abrir checkout novamente' : 'Ativar no Asaas' }}</button>
            </form>
        @elseif(!$agreement)
            <p>A adesão ao cartão fica disponível ao final do período atual.</p>
        @endif
    @endif
</section>
@endif
@if($admin && !$agreement)
<section class="card" style="margin-top:18px">
    <h2>{{ $subscription?'Alterar atribuição':'Atribuir plano' }}</h2>
    <p class="muted">A atribuição substitui o período e o preço contratado. O histórico de pagamentos é preservado.</p>
    @if($plans->isEmpty())<p>Crie um plano disponível antes de atribuir uma assinatura.</p>
    @else
    <form method="post" action="{{ route('saas.assign',$tenant->id) }}" class="fields">
        @csrf
        <label>Plano<select name="plan_id" required>@foreach($plans as $option)<option value="{{ $option->id }}" @selected(($plan->id ?? null)===$option->id)>{{ $option->name }} · R$ {{ number_format($option->price_cents/100,2,',','.') }}/mês</option>@endforeach</select></label>
        <label>Período inicial<select name="mode"><option value="active">Ativo até a data informada</option>@if(!$subscription)<option value="trial">Teste conforme o plano</option>@endif</select></label>
        <label>Último dia do período ativo<input type="date" name="ends_on"></label>
        <label class="option-choice"><input type="checkbox" name="confirm" value="1" required>Confirmo a atribuição e a substituição do período atual, se houver.</label>
        <button>Salvar atribuição</button>
    </form>
    @endif
</section>
@if($subscription)
<section class="card" style="margin-top:18px">
    <h2>Registrar renovação</h2>
    <p class="muted">Registre somente após conferir o pagamento. A renovação acrescenta um mês ao período ativo ou inicia um mês a partir de hoje. Também reativa a assinatura suspensa.</p>
    <form method="post" action="{{ route('saas.renew',$tenant->id) }}" class="fields">
        @csrf
        <input type="hidden" name="request_key" value="{{ $requestKey }}">
        <label>Forma de pagamento<select name="method">@foreach($methods as $key=>$label)@if(($key==='courtesy')===((int)$subscription->price_cents===0))<option value="{{ $key }}">{{ $label }}</option>@endif @endforeach</select></label>
        <label>Referência opcional<input name="reference" maxlength="160" placeholder="Identificador do comprovante"></label>
        <label class="option-choice"><input type="checkbox" name="confirm" value="1" required>Confirmo o recebimento ou a cortesia.</label>
        <button>Registrar renovação</button>
    </form>
    @if($state!=='suspended')
    <form method="post" action="{{ route('saas.suspend',$tenant->id) }}" style="margin-top:18px">
        @csrf
        <label class="option-choice"><input type="checkbox" name="confirm" value="1" required>Confirmo a suspensão da assinatura.</label>
        <button class="secondary">Suspender assinatura</button>
    </form>
    @endif
</section>
@endif
@endif
<section class="card" style="margin-top:18px">
    <h2>Histórico de renovações</h2>
    @forelse($payments as $payment)
    <div style="padding:12px 0;border-bottom:1px solid #e4e7eb">
        <strong>R$ {{ number_format($payment->amount_cents/100,2,',','.') }}</strong> · {{ $methods[$payment->method] ?? $payment->method }}
        <br><span class="muted">Registrado em {{ $date($payment->paid_at) }} · Período de {{ $date($payment->period_starts_at) }} até {{ $date($payment->period_ends_at) }}</span>
        @if($payment->refunded_at)<br><span class="badge">Estorno ou contestação · conferir período com a administração</span>@endif
        @if($payment->reference)<br><span class="muted">Referência {{ $payment->reference }}</span>@endif
    </div>
    @empty
    <p class="muted">Nenhuma renovação registrada.</p>
    @endforelse
</section>
@endsection