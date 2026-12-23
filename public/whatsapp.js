(() => {
    const root = document.querySelector('[data-whatsapp-live]');
    if (!root) return;
    const badge = root.querySelector('[data-whatsapp-status]');
    const phone = root.querySelector('[data-whatsapp-phone]');
    const error = root.querySelector('[data-whatsapp-error]');
    const box = root.querySelector('[data-whatsapp-qr-box]');
    const image = root.querySelector('[data-whatsapp-qr]');
    const missing = root.querySelector('[data-whatsapp-qr-missing]');
    const note = root.querySelector('[data-whatsapp-live-note]');
    let status = root.dataset.status;
    let stopped = false;
    const done = () => status === 'connected' || status === 'number_mismatch';
    const get = async url => {
        const response = await fetch(url, {headers: {Accept: 'application/json'}, credentials: 'same-origin'});
        if ([401, 403, 404, 419].includes(response.status) || response.redirected) { stopped = true; note.textContent = 'Sessão encerrada. Entre novamente para acompanhar.'; return null; }
        return response.ok ? response.json() : null;
    };
    const poll = async () => {
        if (stopped) return;
        try {
            if (!document.hidden) {
                const data = await get(root.dataset.refreshUrl);
                if (data) {
                    status = data.status;
                    badge.textContent = data.label;
                    phone.textContent = data.connected_phone ? 'Número conectado: ' + data.connected_phone : '';
                    error.textContent = data.error || '';
                    error.hidden = !data.error || status === 'connected';
                    if (box) box.hidden = done();
                    if (done()) { note.textContent = status === 'connected' ? 'WhatsApp conectado.' : 'Desconecte e leia o QR Code com o número correto.'; if (status === 'connected') return; }
                }
            }
        } catch { note.textContent = 'Sem conexão com o painel. Tentaremos novamente.'; }
        setTimeout(poll, 4000);
    };
    const renew = async () => {
        if (stopped || done()) return;
        try {
            if (!document.hidden && image) {
                const data = await get(root.dataset.qrUrl);
                if (data && data.qr) { image.src = data.qr; image.hidden = false; if (missing) missing.hidden = true; }
            }
        } catch { /* the next cycle tries again */ }
        setTimeout(renew, 40000);
    };
    setTimeout(poll, 3000);
    setTimeout(renew, 40000);
})();
