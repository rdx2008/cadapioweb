@extends('layout')
@section('page-label','Conferência da compra')
@push('styles')<link rel="stylesheet" href="/inventory.css?v=4">@endpush
@section('content')
@php
    $money = fn ($value) => 'R$ '.number_format($value / 100, 2, ',', '.');
    $quantity = fn ($value) => \App\Services\Inventory::format((int) $value);
    $date = fn ($value) => \Illuminate\Support\Carbon::parse($value)->timezone($store->timezone)->format('d/m/Y H:i');
    $statuses = ['draft' => 'Rascunho', 'partial' => 'Recebida parcialmente', 'received' => 'Recebida', 'closed_partial' => 'Encerrada com entrega parcial', 'cancelled' => 'Cancelada'];
@endphp
<div class="inventory-page">
    <div class="heading">
        <h1>Compra #{{ $purchase->id }}</h1>
        <p>{{ $store->name }} · {{ $purchase->supplier_name }} · {{ $statuses[$purchase->status] }}</p>
    </div>
    @include('inventory.nav')
    <section class="card">
        <p>{{ \Illuminate\Support\Carbon::parse($purchase->purchased_on)->format('d/m/Y') }} · Referência {{ $purchase->reference ?? 'Não informada' }} · Versão {{ $purchase->revision }}</p>
        @if($purchase->notes)<p>{{ $purchase->notes }}</p>@endif
        <div class="table-scroll"><table>
            <thead><tr><th>Insumo</th><th>Pedido em unidade de estoque</th><th>Recebido</th><th>{{ $purchase->status === 'closed_partial' ? 'Saldo encerrado' : 'Pendente' }}</th><th>Preço por unidade de compra</th><th>Frete</th><th>Desconto</th><th>Custo da linha</th></tr></thead>
            <tbody>
                @foreach($lines as $line)
                    <tr>
                        <td>{{ $line->item_name }}</td>
                        <td>
                            {{ $quantity($line->quantity) }} {{ $line->unit }}
                            @if($line->purchase_unit !== null)
                                <br><small>{{ $quantity($line->purchase_quantity) }} × {{ $line->purchase_unit }}</small>
                            @endif
                        </td>
                        <td>{{ $quantity($line->quantity_received) }} {{ $line->unit }}</td>
                        <td>{{ $purchase->status === 'cancelled' ? '—' : $quantity($line->quantity_pending).' '.$line->unit }}</td>
                        <td>{{ $money($line->unit_price_cents) }} / {{ $line->purchase_unit ?? $line->unit }}</td>
                        <td>{{ $money($line->freight_cents) }}</td>
                        <td>{{ $money($line->discount_cents) }}</td>
                        <td>{{ $money($line->total_cents) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
        <p>Produtos {{ $money($purchase->subtotal_cents) }} + frete {{ $money($purchase->freight_cents) }} − desconto {{ $money($purchase->discount_cents) }}</p>
        <h2>{{ $purchase->status === 'closed_partial' ? 'Total do pedido original' : 'Total' }} {{ $money($purchase->total_cents) }}</h2>
        @if($purchase->status === 'partial')
            <p>Valor recebido {{ $money($lines->sum('value_received_cents')) }} · Valor pendente {{ $money($purchase->total_cents - $lines->sum('value_received_cents')) }}</p>
        @elseif($purchase->status === 'closed_partial')
            <p>Valor recebido {{ $money($payableCents) }} · Valor do saldo encerrado {{ $money($purchase->total_cents - $payableCents) }}</p>
        @endif
    </section>

    @if(in_array($purchase->status, ['draft', 'partial'], true))
        <section class="card">
            <h2>Registrar entrega</h2>
            <p>Informe quanto chegou na unidade de estoque indicada para cada insumo. A quantidade recebida e sua parte no custo da compra entram no estoque.</p>
            @if($purchase->status === 'draft')
                <p><a href="{{ route('purchases.edit', $purchase->id) }}">Editar itens e valores antes do primeiro recebimento</a></p>
            @endif
            <form class="fields" method="post" action="{{ route('purchases.receive', $purchase->id) }}">
                @csrf
                <input type="hidden" name="receipt_mode" value="partial">
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="review_hash" value="{{ $reviewHash }}">
                @foreach($lines as $line)
                    @if($line->quantity_pending > 0)
                        <label>{{ $line->item_name }} ({{ $line->unit }})
                            <input name="quantities[{{ $line->id }}]" inputmode="decimal" maxlength="15" placeholder="Ex. 1,500"
                                value="{{ is_string(old('quantities.'.$line->id)) ? old('quantities.'.$line->id) : '' }}">
                            <small>Pendente {{ $quantity($line->quantity_pending) }} {{ $line->unit }}</small>
                            @if($line->purchase_unit !== null)
                                <small>1 {{ $line->purchase_unit }} = {{ $quantity($line->stock_per_purchase_unit) }} {{ $line->unit }}</small>
                            @endif
                        </label>
                    @endif
                @endforeach
                <label class="option-choice full"><input type="checkbox" name="confirmed" value="1" required>Conferi as quantidades informadas para esta entrega.</label>
                <button>Registrar recebimento</button>
            </form>
            <details class="card">
                <summary>Receber todo o saldo pendente</summary>
                <form class="stack-form" method="post" action="{{ route('purchases.receive', $purchase->id) }}">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="review_hash" value="{{ $reviewHash }}">
                    <label class="option-choice"><input type="checkbox" name="confirmed" value="1" required>Conferi e recebi todo o saldo pendente desta compra.</label>
                    <button>Confirmar recebimento integral</button>
                </form>
            </details>
        </section>
    @endif
    @if($purchase->status === 'draft')
        <details class="card">
            <summary>Cancelar rascunho</summary>
            <form class="stack-form" method="post" action="{{ route('purchases.cancel', $purchase->id) }}">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="revision" value="{{ $purchase->revision }}">
                <label>Motivo<textarea name="reason" required maxlength="500"></textarea></label>
                <label class="option-choice"><input type="checkbox" name="confirmed" value="1" required>Confirmo o cancelamento deste rascunho.</label>
                <button>Cancelar rascunho</button>
            </form>
        </details>
    @elseif($purchase->status === 'partial')
        <details class="card">
            <summary>Encerrar saldo pendente</summary>
            <form class="stack-form" method="post" action="{{ route('purchases.close-remainder', $purchase->id) }}">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="revision" value="{{ $purchase->revision }}">
                <p>Use esta opção quando o fornecedor confirmar o cancelamento do restante. As entradas já registradas são mantidas, e a compra fica encerrada para novas entregas.</p>
                <label>Motivo do encerramento
                    <textarea name="reason" required maxlength="500">{{ is_string(old('reason')) ? old('reason') : '' }}</textarea>
                </label>
                <label class="option-choice"><input type="checkbox" name="confirmed" value="1" required>Confirmo o encerramento do saldo pendente e o valor recebido de {{ $money($lines->sum('value_received_cents')) }}.</label>
                <button class="secondary">Encerrar saldo da compra</button>
            </form>
        </details>
    @elseif($purchase->status === 'closed_partial')
        <div class="notice">
            <p>Saldo encerrado em {{ $date($purchase->remainder_closed_at) }}. As movimentações das entregas recebidas ficam preservadas.</p>
            <p>{{ $purchase->remainder_close_reason }}</p>
        </div>
    @elseif($purchase->status === 'received')
        <p class="notice">Recebida em {{ $date($purchase->received_at) }}. Para devoluções físicas, registre uma saída com motivo no estoque. Eventuais créditos do fornecedor são tratados no financeiro.</p>
    @elseif($purchase->status === 'cancelled')
        <p class="notice">Compra cancelada. Motivo informado {{ $purchase->cancel_reason }}</p>
    @endif

    @if($payableCents > 0)
        <section class="card">
            <h2>Pagamento da compra</h2>
            @if($financialAccount)
                <p><a href="{{ route('finance.show', $financialAccount->id) }}">Abrir conta a pagar #{{ $financialAccount->id }} →</a></p>
            @else
                <p>Se esta compra ainda precisa ser paga, gere uma conta a pagar pelo valor recebido de {{ $money($payableCents) }} após conferir a cobrança do fornecedor.</p>
                <form class="fields" method="post" action="{{ route('finance.purchase', $purchase->id) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $purchase->revision }}">
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <label>Vencimento<input type="date" name="due_on" required value="{{ \Illuminate\Support\Carbon::now($store->timezone)->toDateString() }}" min="1970-01-01" max="2100-12-31"></label>
                    <label class="option-choice"><input type="checkbox" name="confirmed" value="1" required>Conferi que esta compra deve gerar uma conta a pagar de {{ $money($payableCents) }}.</label>
                    <button>Gerar conta a pagar</button>
                </form>
            @endif
        </section>
    @endif

    <section class="card">
        <h2>Histórico da compra</h2>
        @foreach($events as $event)
            @php
                $snapshot = json_decode($event->snapshot, true);
                $receipt = $snapshot['receipt'] ?? null;
                $actions = ['created' => 'Criada', 'edited' => 'Editada', 'received' => 'Recebida', 'closed_partial' => 'Saldo encerrado', 'cancelled' => 'Cancelada'];
                $action = $snapshot['purchase']['status'] === 'partial' ? 'Entrega parcial' : $actions[$event->action];
            @endphp
            <details>
                <summary>{{ $action }} · {{ $date($event->created_at) }} · {{ $event->operator_name }}</summary>
                <p>Versão {{ $snapshot['purchase']['revision'] }} · {{ $snapshot['purchase']['supplier_name'] }}</p>
                @if($event->action === 'closed_partial')
                    <p>Valor recebido {{ $money($snapshot['purchase']['closed_received_cents']) }} · Valor do saldo encerrado {{ $money($snapshot['purchase']['total_cents'] - $snapshot['purchase']['closed_received_cents']) }}</p>
                    <p>{{ $snapshot['purchase']['remainder_close_reason'] }}</p>
                @elseif($receipt)
                    <p>Total desta entrega {{ $money(array_sum(array_column($receipt, 'value_cents'))) }}</p>
                    <ul>@foreach($receipt as $line)
                        <li>{{ $line['item_name'] }} · {{ $quantity($line['quantity']) }} {{ $line['unit'] }} · {{ $money($line['value_cents']) }}</li>
                    @endforeach</ul>
                @else
                    <p>Total {{ $money($snapshot['purchase']['total_cents']) }} · {{ $snapshot['purchase']['notes'] }}</p>
                    <ul>@foreach($snapshot['lines'] as $line)
                        <li>{{ $line['item_name'] }} · {{ $quantity($line['quantity']) }} {{ $line['unit'] }} · {{ $money($line['total_cents']) }}</li>
                    @endforeach</ul>
                @endif
            </details>
        @endforeach
        {{ $events->links() }}
    </section>
</div>
@endsection
