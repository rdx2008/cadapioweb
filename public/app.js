document.querySelectorAll("[data-location]").forEach((button) =>
    button.addEventListener("click", () => {
        const form = button.closest("form"),
            message = form.querySelector("[data-location-message]");
        if (!navigator.geolocation) {
            message.textContent = "Localização indisponível neste navegador.";
            return;
        }
        button.disabled = true;
        message.textContent = "Obtendo localização…";
        navigator.geolocation.getCurrentPosition(
            (pos) => {
                for (const [name, value] of Object.entries({
                    latitude: pos.coords.latitude,
                    longitude: pos.coords.longitude,
                    accuracy: pos.coords.accuracy,
                }))
                    form.querySelector("[name=" + name + "]").value = value;
                form.requestSubmit();
            },
            () => {
                message.textContent =
                    "Autorize a localização e tente novamente.";
                button.disabled = false;
            },
            { enableHighAccuracy: true, maximumAge: 0, timeout: 20000 },
        );
    }),
);

// Web sales
document.querySelectorAll("[data-cart]").forEach((form) => {
    const money = (value) =>
        new Intl.NumberFormat("pt-BR", {
            style: "currency",
            currency: "BRL",
        }).format(value / 100);
    const update = () => {
        let total = 0;
        form.querySelectorAll("[data-cart-product]").forEach((product) => {
            let unit = Number(product.dataset.price);
            product
                .querySelectorAll("[data-option-price]:checked")
                .forEach((option) => {
                    unit += Number(option.dataset.optionPrice);
                });
            total +=
                unit *
                Math.max(
                    0,
                    Number(product.querySelector("[data-quantity]").value) || 0,
                );
        });
        const delivery = form.querySelector("[data-mode]").value === "delivery";
        const zone = form.querySelector("[data-zone]");
        zone.required = delivery;
        zone.disabled = !delivery;
        form.querySelector("[data-delivery-address]").required = delivery;
        if (delivery) {
            total += Number(zone.selectedOptions[0]?.dataset.fee || 0);
        }
        form.querySelector("[data-cart-total]").textContent = money(total);
    };
    form.addEventListener("input", update);
    form.addEventListener("change", update);
    update();
});
document.querySelectorAll('[data-staff-feed]').forEach(feed=>{
    const message=document.querySelector('[data-staff-connection]');
    let signature='',running=false,stopped=false;
    const refresh=async()=>{
        if(stopped)return;
        if(document.hidden||running){setTimeout(refresh,5000);return;}
        running=true;
        const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),10000);
        try{
            const response=await fetch(feed.dataset.url,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},signal:controller.signal});
            if([401,403,404].includes(response.status)||response.redirected){feed.replaceChildren();message.textContent='Seu acesso foi alterado ou expirou. Entre novamente.';stopped=true;return;}
            if(!response.ok)throw new Error('Conexão indisponível. Tentaremos novamente.');
            const data=await response.json();
            const editing=feed.contains(document.activeElement)||feed.querySelector('details[open]');
            if(!editing&&signature!==data.signature){feed.innerHTML=data.html;signature=data.signature;}
            message.textContent=editing?'Conectado. Termine a ação para atualizar a fila.':'Atualizado às '+new Date().toLocaleTimeString('pt-BR');
        }catch{message.textContent='Sem atualização no momento. Tentaremos novamente.';}
        finally{clearTimeout(timeout);running=false;if(!stopped)setTimeout(refresh,5000);}
    };
    setTimeout(refresh,5000);
});

async function readLiveJson(url) {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 10000);
    try {
        const response = await fetch(url, {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
            cache: "no-store",
            signal: controller.signal,
        });
        if (
            !response.ok ||
            !response.headers.get("content-type")?.includes("application/json")
        ) {
            throw new Error(
                response.status === 401 || response.redirected
                    ? "Sua sessão expirou. Entre novamente."
                    : "Atualização indisponível. Tentaremos novamente.",
            );
        }
        return await response.json();
    } finally {
        clearTimeout(timeout);
    }
}
document.querySelectorAll("[data-order-board]").forEach((board) => {
    const status = document.querySelector("[data-board-connection]");
    const alert = document.querySelector("[data-order-alert]");
    const sound = document.querySelector("[data-enable-sound]");
    let latest = Number(board.dataset.latestId),
        signature = "",
        timer,
        running = false,
        audio;
    sound?.addEventListener("click", async () => {
        try {
            const Audio = window.AudioContext || window.webkitAudioContext;
            audio = audio || new Audio();
            await audio.resume();
            sound.textContent = "Som ativado";
        } catch {
            sound.textContent = "Som indisponível neste navegador";
        }
    });
    const beep = () => {
        if (!audio || audio.state !== "running") {
            return;
        }
        const tone = audio.createOscillator(),
            gain = audio.createGain();
        tone.frequency.value = 740;
        gain.gain.value = 0.04;
        tone.connect(gain);
        gain.connect(audio.destination);
        tone.start();
        tone.stop(audio.currentTime + 0.25);
    };
    const refresh = async () => {
        clearTimeout(timer);
        if (running) {
            return;
        }
        if (document.hidden) {
            timer = setTimeout(refresh, 5000);
            return;
        }
        running = true;
        try {
            const data = await readLiveJson(board.dataset.url);
            if (data.summary) {
                document.querySelectorAll('[data-summary]').forEach((element) => {
                    const value = data.summary[element.dataset.summary];
                    if (value !== undefined) {
                        element.textContent = element.dataset.format === 'money'
                            ? new Intl.NumberFormat('pt-BR', {style: 'currency', currency: 'BRL'}).format(value / 100)
                            : String(value);
                    }
                });
            }
            if (data.latest_id > latest) {
                beep();
                alert.textContent =
                    "Novo pedido recebido. Confira a fila e os filtros.";
            }
            latest = Math.max(latest, data.latest_id);
            const editing =
                board.contains(document.activeElement) ||
                board.querySelector("details[open]");
            if (!editing && signature !== data.signature) {
                board.innerHTML = data.html;
                signature = data.signature;
            }
            status.textContent = editing
                ? "Conectado · aguardando terminar a edição para atualizar a fila."
                : "Atualizado às " + new Date().toLocaleTimeString("pt-BR");
        } catch (error) {
            status.textContent =
                error.name === "AbortError"
                    ? "Conexão lenta. Tentaremos novamente."
                    : error.message;
        } finally {
            running = false;
            timer = setTimeout(refresh, 5000);
        }
    };
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) {
            refresh();
        }
    });
    timer = setTimeout(refresh, 5000);
});

document.querySelectorAll('[data-ifood-feed]').forEach((feed) => {
    const message = document.querySelector('[data-ifood-connection]');
    let running = false, signature = '';
    const refresh = async () => {
        if (running || document.hidden) {
            setTimeout(refresh, 5000);
            return;
        }
        running = true;
        try {
            const data = await readLiveJson(feed.dataset.url);
            if (signature !== data.signature && !feed.contains(document.activeElement) && !feed.querySelector('details[open]')) {
                feed.innerHTML = data.html;
                signature = data.signature;
            }
            message.textContent = 'Lista atualizada às ' + new Date().toLocaleTimeString('pt-BR');
        } catch {
            message.textContent = 'Lista indisponível no momento. Tentaremos novamente.';
        } finally {
            running = false;
            setTimeout(refresh, 5000);
        }
    };
    setTimeout(refresh, 5000);
});

document.querySelectorAll('[data-copy-link]').forEach((button) => {
    button.addEventListener('click', async () => {
        const card = button.closest('.share-card');
        const input = card.querySelector('input');
        const message = card.querySelector('[data-copy-status]');
        try {
            await navigator.clipboard.writeText(input.value);
            message.textContent = 'Link copiado! Pronto para compartilhar.';
        } catch {
            input.focus();
            input.select();
            message.textContent = 'Selecione e copie o link acima.';
        }
    });
});

document.querySelectorAll('[data-table-search]').forEach((input) => {
    input.addEventListener('input', () => {
        const term = input.value.trim().toLocaleLowerCase('pt-BR');
        let visible = 0;
        document.querySelectorAll('[data-search-row]').forEach((row) => {
            row.hidden = !row.textContent.toLocaleLowerCase('pt-BR').includes(term);
            if (!row.hidden) { visible++; }
        });
        document.querySelector('[data-search-result]').textContent = term
            ? visible + (visible === 1 ? ' empresa encontrada.' : ' empresas encontradas.')
            : '';
    });
});

const workspaceOverview = document.querySelector('[data-workspace-overview]');
if (workspaceOverview) {
    const panels = document.querySelectorAll('[data-workspace-panel]');
    const links = document.querySelectorAll('[data-nav-link]');
    const showWorkspace = () => {
        const hash = window.location.hash.slice(1);
        const selectedPanel = Array.from(panels).find((panel) => panel.id === hash);
        workspaceOverview.hidden = Boolean(selectedPanel);
        panels.forEach((panel) => { panel.hidden = panel !== selectedPanel; });
        links.forEach((link) => {
            const destination = new URL(link.href);
            const active = destination.pathname === window.location.pathname && destination.hash.slice(1) === hash;
            link.classList.toggle('is-active', active);
            if (active) { link.setAttribute('aria-current', 'page'); }
            else { link.removeAttribute('aria-current'); }
        });
        const activeLink = Array.from(links).find((link) => link.classList.contains('is-active'));
        document.querySelector('[data-page-label]').textContent = activeLink
            ? activeLink.querySelector('span').textContent : 'Visão geral';
    };
    window.addEventListener('hashchange', showWorkspace);
    showWorkspace();
} else {
    const matches = Array.from(document.querySelectorAll('[data-nav-link]')).filter((link) => {
        const destination = new URL(link.href);
        const path=window.location.pathname;
        if(destination.hash){
            return (destination.hash==='#lojas' && path.startsWith('/stores/'))
                || (destination.hash==='#pedidos' && path.startsWith('/orders/'))
                || (destination.hash==='#empresas' && path.startsWith('/admin/tenants/'));
        }
        return destination.pathname === path || path.startsWith(destination.pathname + '/') || (destination.pathname === '/catalog' && path.startsWith('/products/'));
    }).sort((a, b) => new URL(b.href).pathname.length - new URL(a.href).pathname.length);
    if (matches[0]) {
        matches[0].classList.add('is-active');
        matches[0].setAttribute('aria-current', 'page');
    }
}
document.querySelectorAll('.nav-accordion').forEach(nav=>{
    const sections=[...nav.querySelectorAll('[data-nav-section]')];
    const revealActive=()=>{
        const active=nav.querySelector('[aria-current="page"]')?.closest('[data-nav-section]');
        sections.forEach(section=>{
            section.classList.toggle('has-active-link',section===active);
            section.open=section===active;
        });
    };
    sections.forEach(section=>section.addEventListener('toggle',()=>{
        if(section.open)sections.forEach(other=>{if(other!==section)other.open=false;});
    }));
    window.addEventListener('hashchange',revealActive);
    revealActive();
});

document.querySelectorAll("[data-tracking-url]").forEach((panel) => {
    const labels = {
        pending: "Aguardando aceite",
        accepted: "Aceito",
        preparing: "Em preparo",
        ready: "Pronto",
        completed: "Concluído",
        cancelled: "Cancelado",
    };
    const rideLabels = {
        searching: "Buscando entregador",
        offered: "Oferecida na fila",
        broadcast: "Buscando na região",
        unassigned: "Aguardando entregador",
        assigned: "Entregador a caminho da loja",
        collected: "Pedido em entrega",
        returning: "Em retorno \u00e0 loja",
        returned: "Devolvido \u00e0 loja",
        completed: "Entregue",
        cancelled: "Corrida cancelada",
    };
    let timer,
        running = false;
    const refresh = async () => {
        clearTimeout(timer);
        if (running) {
            return;
        }
        if (document.hidden) {
            timer = setTimeout(refresh, 5000);
            return;
        }
        running = true;
        try {
            const data = await readLiveJson(panel.dataset.trackingUrl);
            const repeatOrder = panel.querySelector('[data-repeat-order]');
            if (repeatOrder) repeatOrder.hidden = data.status !== 'completed';
            panel.querySelector("[data-tracking-status]").textContent =
                labels[data.status] || data.status;
            panel.querySelector("[data-tracking-payment]").textContent =
                data.payment_status === "paid"
                    ? "Recebido"
                    : data.payment_status === "review" ? "Em conferência" : data.payment_online ? "Aguardando pagamento online" : "Na entrega ou retirada";
            const codePanel = panel.querySelector('[data-delivery-code-panel]');
            const code = panel.querySelector('[data-delivery-code]');
            if (codePanel && code) {
                codePanel.hidden = !data.delivery_code;
                code.textContent = data.delivery_code || '';
            }
            const onlineActions = panel.querySelector('[data-online-actions]');
            if (onlineActions) onlineActions.hidden = data.payment_status === 'paid' || data.status === 'cancelled';
            const onlinePay = panel.querySelector('[data-online-pay]');
            if (onlinePay) onlinePay.hidden = data.payment_status !== 'pending' || data.status === 'cancelled';
            const onlineMessage = panel.querySelector('[data-online-message]');
            if (onlineMessage) onlineMessage.textContent = data.payment_status === 'paid' ? 'Pagamento confirmado pelo provedor.' : data.payment_status === 'review' ? 'Pagamento exige conferência da loja.' : 'Aguardando confirmação do provedor; o preparo só será liberado após confirmação.';
            panel.querySelector("[data-tracking-ride]").textContent =
                rideLabels[data.ride_status] ||
                "Aguardando despacho ou retirada";
            panel.querySelector("[data-cancel-reason]").textContent =
                data.cancellation_reason || "";
            const feedbackForm = panel.querySelector('[data-feedback-form]');
            const feedbackSent = panel.querySelector('[data-feedback-sent]');
            if (feedbackForm) feedbackForm.hidden = !data.can_evaluate;
            if (feedbackSent) feedbackSent.hidden = !data.feedback_submitted;
            panel.querySelector("[data-tracking-connection]").textContent =
                "Atualizado às " + new Date().toLocaleTimeString("pt-BR");
        } catch {
            const codePanel = panel.querySelector('[data-delivery-code-panel]');
            const code = panel.querySelector('[data-delivery-code]');
            if (codePanel) codePanel.hidden = true;
            if (code) code.textContent = '';
            panel.querySelector("[data-tracking-connection]").textContent =
                "Não foi possível atualizar agora. Tentaremos novamente.";
        } finally {
            running = false;
            timer = setTimeout(refresh, 5000);
        }
    };
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) {
            refresh();
        }
    });
    timer = setTimeout(refresh, 5000);
});
