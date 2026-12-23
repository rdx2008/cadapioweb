@extends('layout')
@section('page-label', 'Clientes')
@push('styles')
    <link rel="stylesheet" href="/inventory.css?v=4">
@endpush
@section('content')
<div class="inventory-page">
    <a href="{{ route('customers.index', ['store_id' => $store->id]) }}">← Clientes da loja</a>
    <div class="heading">
        <h1>{{ $latest->customer_name ?: 'Cliente' }}</h1>
        <p>{{ $latest->phone }} · {{ $store->name }}</p>
        @if($referralsEnabled && $totals->visits > 0)
            <form method="post" action="{{ route('referrals.invite', $latest->id) }}">
                @csrf
                <button>Criar ou consultar link de indicação</button>
            </form>
        @endif
        <a href="{{ route('referrals.index', ['store_id' => $store->id]) }}">Configurar indicações</a>
    </div>
    <div class="grid">
        <section class="card"><small>Compras</small><h2>{{ $totals->visits }}</h2></section>
        <section class="card"><small>Total gasto</small><h2>R$ {{ number_format($totals->total_cents / 100, 2, ',', '.') }}</h2></section>
        <section class="card"><small>Ticket médio</small><h2>R$ {{ number_format($totals->total_cents / max(1, $totals->visits) / 100, 2, ',', '.') }}</h2></section>
    </div>
    <section class="card">
        <h2>Preferências para ofertas</h2>
        <p>Registre a escolha comunicada pelo cliente para cada canal.</p>
        @if($preferences)
            <p class="muted">Último registro em {{ Illuminate\Support\Carbon::parse($preferences->updated_at, 'UTC')->timezone($store->timezone ?? 'America/Sao_Paulo')->format('d/m/Y H:i') }}.</p>
        @endif
        @if($whatsappBlocked)<p class="notice">Este número pediu bloqueio pelo WhatsApp. A escolha abaixo não altera esse bloqueio.</p>@endif
        <form class="fields" method="post" action="{{ route('customers.preferences', $store->id) }}">
            @csrf
            <input type="hidden" name="customer" value="{{ request('customer') }}">
            @foreach(['whatsapp' => 'WhatsApp', 'phone' => 'Ligação'] as $channel => $label)
                <label>{{ $label }}
                    <select name="{{ $channel }}">
                        @foreach(['unknown' => 'Sem confirmação', 'allowed' => 'Autorizado', 'blocked' => 'Recusado'] as $value => $status)
                            <option value="{{ $value }}" @selected(old($channel, $preferences?->$channel ?? 'unknown') === $value)>{{ $status }}</option>
                        @endforeach
                    </select>
                </label>
            @endforeach
            <label class="option-choice full"><input type="checkbox" name="confirm" value="1" required>Confirmo que a escolha foi informada pelo cliente.</label>
            <button>Registrar preferências</button>
        </form>
    </section>
    <section class="card">
        <h2>Extrato de fidelidade</h2>
        <p><strong>{{ $balance }}</strong> ponto(s) válidos</p>
        @php
            $issued = session('loyalty_issued');
        @endphp
        @if($issued && $issued['customer'] === request('customer') && $issued['store_id'] === $store->id)
            <div class="notice">
                <strong>Código de uso único</strong><br>
                <code>{{ $issued['code'] }}</code>
                <p>Compartilhe com o cliente em particular. O código vale por 24 horas e exige o telefone cadastrado.</p>
            </div>
        @endif
        @if($redemptionValue > 0 && $balance > 0)
            <form class="fields" method="post" action="{{ route('customers.loyalty.issue', $store->id) }}">
                @csrf
                <input type="hidden" name="customer" value="{{ request('customer') }}">
                <label>Pontos que o cliente deseja usar
                    <input type="number" name="points" min="1" max="{{ min($balance,100000) }}" value="{{ old('points') }}" required>
                    <small>Desconto de R$ {{ number_format($redemptionValue/100,2,',','.') }} por ponto. O saldo é conferido na confirmação do pedido.</small>
                </label>
                <button>Gerar código de resgate</button>
            </form>
        @endif
        <h3>Créditos</h3>
        @forelse($ledger as $credit)
            @php
                $expiry = Illuminate\Support\Carbon::parse($credit->expires_at, 'UTC');
                $status = $credit->status !== 'completed' || $credit->payment_status !== 'paid'
                    ? 'Revertido' : ($expiry->isPast() ? 'Expirado' : 'Disponível');
            @endphp
            <p><a href="{{ url('/orders/'.$credit->order_id) }}">Pedido #{{ $credit->order_id }}</a>
                · {{ $credit->points }} ponto(s) · {{ $status }}
                · Validade {{ $expiry->timezone($store->timezone ?? 'America/Sao_Paulo')->format('d/m/Y') }}</p>
        @empty
            <p class="muted">Nenhum crédito registrado para este cliente.</p>
        @endforelse
        {{ $ledger->links() }}
        <h3>Resgates</h3>
        @forelse($usedCodes as $redemption)
            <p><a href="{{ url('/orders/'.$redemption->order_id) }}">Pedido #{{ $redemption->order_id }}</a>
                · {{ $redemption->points }} ponto(s) · R$ {{ number_format($redemption->discount_cents/100,2,',','.') }} de desconto
                @if($redemption->status === 'cancelled') · Cancelado @endif</p>
        @empty
            <p class="muted">Nenhum resgate registrado.</p>
        @endforelse
        {{ $usedCodes->links() }}
    </section>
    <section class="card">
        <h2>Pedidos concluídos e pagos</h2>
        @if($totals->first_purchase)<p>Primeira compra em {{ Illuminate\Support\Carbon::parse($totals->first_purchase, 'UTC')->timezone($store->timezone)->format('d/m/Y') }}.</p>@endif
        <div class="table-scroll">
            <table>
                <thead><tr><th>Pedido</th><th>Data</th><th>Canal</th><th>Total</th></tr></thead>
                <tbody>
                    @foreach($history as $order)
                        <tr>
                            <td><a href="{{ url('/orders/'.$order->id) }}">#{{ $order->id }}</a></td>
                            <td>{{ Illuminate\Support\Carbon::parse($order->created_at, 'UTC')->timezone($store->timezone)->format('d/m/Y H:i') }}</td>
                            <td>{{ $order->source === 'menu' ? 'Cardápio' : (['counter' => 'Balcão', 'phone' => 'Telefone', 'whatsapp' => 'WhatsApp'][$order->pos_channel] ?? 'PDV') }}</td>
                            <td>R$ {{ number_format($order->total_cents / 100, 2, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $history->links() }}
    </section>
</div>
@endsection
