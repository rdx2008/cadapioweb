document.querySelectorAll('[data-inventory-transfer]').forEach(form => {
    const list = form.querySelector('[data-transfer-lines]');
    const template = form.querySelector('[data-transfer-template]');
    const status = form.querySelector('[data-transfer-status]');
    let next = list.children.length;
    const filterUnits = row => {
        const source = row.querySelector('[data-transfer-source]');
        const destination = row.querySelector('[data-transfer-destination]');
        const unit = source.selectedOptions[0]?.dataset.unit;
        for (const option of destination.options) {
            option.disabled = Boolean(unit && option.value && option.dataset.unit !== unit);
            option.hidden = option.disabled;
        }
        if (destination.selectedOptions[0]?.disabled) destination.value = '';
    };
    for (const row of list.children) filterUnits(row);
    form.querySelector('[data-transfer-add]').addEventListener('click', () => {
        if (list.children.length >= 50) {
            status.textContent = 'Cada transferência aceita até 50 insumos.';
            return;
        }
        list.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__INDEX__', String(next++)));
        list.lastElementChild.querySelector('select').focus();
        status.textContent = '';
    });
    list.addEventListener('change', event => {
        if (event.target.matches('[data-transfer-source]')) filterUnits(event.target.closest('[data-transfer-line]'));
    });
    list.addEventListener('click', event => {
        const button = event.target.closest('[data-transfer-remove]');
        if (button && list.children.length > 1) button.closest('[data-transfer-line]').remove();
    });
});
