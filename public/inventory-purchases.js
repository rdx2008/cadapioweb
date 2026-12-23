document.querySelectorAll('[data-purchase-form]').forEach(form => {
    const list = form.querySelector('[data-purchase-lines]');
    const stockNumber = new Intl.NumberFormat('pt-BR', {maximumFractionDigits: 3});
    const thousandths = value => {
        const [whole, fraction = ''] = value.trim().split(/[,.]/);
        return /^\d{1,6}(?:[,.]\d{1,3})?$/.test(value.trim())
            ? BigInt(whole + fraction.padEnd(3, '0'))
            : 0n;
    };
    const updateConversion = line => {
        const unit = line.querySelector('[data-purchase-item]').selectedOptions[0]?.dataset.unit;
        const quantity = thousandths(line.querySelector('[data-purchase-quantity]').value);
        const purchaseUnit = line.querySelector('[data-purchase-unit]').value.trim();
        const factor = thousandths(line.querySelector('[data-purchase-factor]').value);
        const preview = line.querySelector('[data-purchase-preview]');
        line.querySelector('[data-stock-unit]').textContent = unit ? '(' + unit + ')' : '';
        preview.textContent = '';
        if (unit && purchaseUnit && quantity > 0n && factor > 0n) {
            const scaled = quantity * factor;
            preview.textContent = scaled % 1000n === 0n && scaled <= 999999999000n
                ? 'Entrada prevista no estoque: ' + stockNumber.format(Number(scaled) / 1000000) + ' ' + unit
                : 'Revise a conversão. A quantidade no estoque deve ser de até 999999,999, com no máximo três casas decimais.';
        }
    };
    list.querySelectorAll('[data-purchase-line]').forEach(updateConversion);
    const updateLine = event => {
        const line = event.target.closest('[data-purchase-line]');
        if (line) updateConversion(line);
    };
    list.addEventListener('input', updateLine);
    list.addEventListener('change', updateLine);
    let next = Math.max(-1, ...Array.from(list.querySelectorAll('select')).map(el => Number(el.name.match(/\[(\d+)\]/)?.[1] ?? 0))) + 1;
    form.querySelector('[data-purchase-add]').addEventListener('click', () => {
        if (list.children.length >= 50) { form.querySelector('[data-purchase-status]').textContent = 'Limite de 50 insumos por compra.'; return; }
        list.insertAdjacentHTML('beforeend', form.querySelector('template').innerHTML.replaceAll('__INDEX__', String(next++)));
    });
    list.addEventListener('click', event => {
        const button = event.target.closest('[data-purchase-remove]');
        if (button && list.children.length > 1) button.closest('[data-purchase-line]').remove();
    });
});
document.querySelectorAll('[data-stock-movement]').forEach(form => {
    const select = form.querySelector('[name="kind"]');
    const input = form.querySelector('[name="entry_value"]');
    const loss = form.querySelector('[name="loss_type"]');
    const update = () => {
        input.disabled = select.value !== 'in';
        input.closest('label').hidden = input.disabled;
        if (loss) {
            loss.disabled = select.value !== 'loss';
            loss.required = !loss.disabled;
            loss.closest('label').hidden = loss.disabled;
        }
    };
    select.addEventListener('change', update); update();
});
