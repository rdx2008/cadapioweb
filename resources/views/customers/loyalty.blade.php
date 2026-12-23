@extends('layout')
@section('page-label', 'Fidelidade')
@section('content')
<div class="inventory-page">
    <a href="{{ route('customers.index', ['store_id' => $store->id]) }}">← Clientes da loja</a>
    <div class="heading"><h1>Fidelidade</h1><p>{{ $store->name }}</p></div>
    <form class="card fields" method="post" action="{{ route('customers.loyalty.save', $store->id) }}">
        @csrf
        <h2 class="full">Regra de pontuação</h2>
        <label>Programa<select name="enabled">
            <option value="1" @selected(old('enabled', $rule ? '1' : '0') === '1')>Ativo</option>
            <option value="0" @selected(old('enabled', $rule ? '1' : '0') === '0')>Pausado</option>
        </select></label>
        <label>Valor em produtos para ganhar 1 ponto (R$)
            <input name="spend" inputmode="decimal" value="{{ old('spend', number_format(($rule?->cents_per_point ?? 1000) / 100, 2, ',', '')) }}">
        </label>
        <label>Validade dos pontos em dias
            <input type="number" name="valid_days" min="1" max="730" value="{{ old('valid_days', $rule?->valid_days ?? 180) }}">
        </label>
        <label>Desconto por ponto resgatado (R$)
            <input name="redeem_value" inputmode="decimal" value="{{ old('redeem_value', number_format(($rule?->redeem_cents_per_point ?? 0) / 100, 2, ',', '')) }}">
            <small>Com R$ 0,00, a loja mantém o acúmulo de pontos e pausa a emissão de códigos.</small>
        </label>
        <p class="muted full">Pedidos do cardápio e do PDV feitos durante a vigência da regra geram pontos quando estiverem pagos e concluídos. O cálculo usa o valor dos produtos após descontos e arredonda para baixo. A validade começa quando os pontos são registrados.</p>
        <button>Salvar regra</button>
    </form>
    <section class="card">
        <h2>Créditos recentes</h2>
        @forelse($recent as $credit)
            <p><a href="{{ route('customers.show', ['storeId' => $store->id, 'customer' => Illuminate\Support\Facades\Crypt::encryptString($credit->customer_key)]) }}">
                Pedido #{{ $credit->order_id }} · Extrato do cliente
            </a> · {{ $credit->points }} ponto(s) creditado(s)</p>
        @empty
            <p class="muted">Nenhum crédito registrado.</p>
        @endforelse
    </section>
</div>
@endsection
