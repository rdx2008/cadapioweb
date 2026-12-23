<details class="card">
    <summary>Baixa automática ao iniciar preparo · {{ $store->inventory_auto ? 'Ativa' : 'Desligada' }} · Reserva {{ $store->inventory_reserve ? 'ativa' : 'desligada' }}</summary>
    <p>Com a baixa automática ativa, cada pedido do cardápio ou do PDV guarda a ficha técnica usada na venda. Os insumos saem do saldo físico uma vez, ao iniciar o preparo.</p>
    <p>Ative a reserva para que o saldo seja conferido antes de registrar o pedido, incluindo tamanhos, sabores, adicionais e combos. Pedidos agendados reservam desde o registro. Cancelar antes do preparo libera o saldo reservado. Após o preparo, registre uma entrada somente para insumos que voltaram fisicamente ao estoque.</p>
    <p>A configuração vale para pedidos novos. Reservas existentes continuam até o início do preparo ou o cancelamento. Se um pagamento expirar, confira o pagamento e cancele o pedido se ele não for atendido, para liberar a reserva.</p>
    <form method="post" class="stack-form" action="{{ route('inventory.settings') }}">
        @csrf
        <input type="hidden" name="store_id" value="{{ $store->id }}">
        <label>Baixa para novos pedidos
            <select name="inventory_auto">
                <option value="0" @selected(!$store->inventory_auto)>Desligada · controle manual</option>
                <option value="1" @selected($store->inventory_auto)>Ativa · baixar ao iniciar preparo</option>
            </select>
        </label>
        <input type="hidden" name="inventory_reserve" value="0">
        <label class="option-choice">
            <input type="checkbox" name="inventory_reserve" value="1" @checked($store->inventory_reserve)>
            Reservar insumos ao registrar o pedido, quando a baixa automática estiver ativa
        </label>
        <label class="option-choice"><input type="checkbox" name="confirmed" value="1" required>Conferi as fichas e os saldos desta loja.</label>
        <button>Salvar configuração de estoque</button>
    </form>
</details>
