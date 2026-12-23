(() => {
    const getJson = async url => {
        const response = await fetch(url, {headers: {Accept: 'application/json'}, credentials: 'same-origin'});
        if ([401, 403, 404, 419].includes(response.status) || response.redirected) return null;
        return response.ok ? response.json() : null;
    };
    const list = document.querySelector('[data-whatsapp-inbox]');
    if (list) {
        const target = list.querySelector('[data-inbox-list]');
        const counter = list.querySelector('[data-inbox-unread]');
        const baseTitle = document.title;
        let signature = null;
        let stopped = false;
        const poll = async () => {
            if (stopped) return;
            try {
                if (!document.hidden) {
                    const data = await getJson(list.dataset.liveUrl);
                    if (!data) { stopped = true; return; }
                    if (signature !== null && data.signature !== signature) target.innerHTML = data.html;
                    signature = data.signature;
                    counter.textContent = data.unread > 0 ? data.unread + ' mensagem(ns) não lida(s).' : 'Nenhuma mensagem não lida.';
                    document.title = data.unread > 0 ? '(' + data.unread + ') ' + baseTitle : baseTitle;
                }
            } catch (error) { /* tries again on the next cycle */ }
            setTimeout(poll, 5000);
        };
        poll();
    }
    const thread = document.querySelector('[data-whatsapp-conversation]');
    if (thread) {
        const box = thread.querySelector('[data-thread]');
        let signature = null;
        let stopped = false;
        box.scrollTop = box.scrollHeight;
        const poll = async () => {
            if (stopped) return;
            try {
                if (!document.hidden) {
                    const data = await getJson(thread.dataset.liveUrl);
                    if (!data) { stopped = true; return; }
                    if (signature !== null && data.signature !== signature) {
                        const atEnd = box.scrollHeight - box.scrollTop - box.clientHeight < 80;
                        box.innerHTML = data.html;
                        if (atEnd) box.scrollTop = box.scrollHeight;
                    }
                    signature = data.signature;
                }
            } catch (error) { /* tries again on the next cycle */ }
            setTimeout(poll, 4000);
        };
        poll();
    }
})();
