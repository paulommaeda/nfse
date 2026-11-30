/* global portalNFSe */
(() => {
    'use strict';

    async function request(params) {
        const res = await fetch(portalNFSe.url, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            body: new URLSearchParams({ action: portalNFSe.action, nonce: portalNFSe.nonce, ...params }),
        });
        const result = await res.json();
        if (typeof result?.success !== 'boolean') {
            throw new Error('Sessão indisponível. Recarregue o painel para conferir os movimentos.');
        }
        return result;
    }

    for (const form of document.querySelectorAll('.nfse-wrap form[data-confirm]')) {
        form.addEventListener('submit', (event) => {
            const production = form.dataset.env === 'producao';
            const cancel = form.dataset.confirm === 'cancelar';
            const action = cancel ? 'solicitar o cancelamento desta NFS-e' : 'transmitir esta DPS à SEFIN';
            if ((production || cancel) && !window.confirm(`Confirma ${action} em ${production ? 'produção' : 'homologação'}?`)) {
                event.preventDefault();
            }
        });
    }

    const tokenButton = document.getElementById('nfse-token');
    if (tokenButton) {
        const label = document.getElementById('nfse-token-value');
        const input = label.querySelector('input');
        const status = document.getElementById('nfse-token-status');
        tokenButton.addEventListener('click', async () => {
            if (tokenButton.dataset.active === '1' && !window.confirm('Gerar uma nova chave e desativar a chave que o ERP usa agora?')) {
                return;
            }
            tokenButton.disabled = true;
            status.textContent = 'Gerando chave de integração…';
            try {
                const result = await request({ op: 'token' });
                if (!result.success) {
                    throw new Error(result.data.mensagem);
                }
                input.value = result.data.token;
                label.hidden = false;
                tokenButton.dataset.active = '1';
                tokenButton.textContent = 'Gerar nova chave';
                status.textContent = 'Chave gerada. Guarde-a antes de fechar esta página.';
                input.focus();
                input.select();
            } catch (error) {
                status.textContent = error.message;
            } finally {
                tokenButton.disabled = false;
            }
        });
    }

    const batch = document.getElementById('nfse-batch');
    const send = document.getElementById('nfse-batch-send');
    if (!batch || !send) {
        return;
    }
    const selectAll = document.getElementById('nfse-check-all');
    const controls = [...batch.querySelectorAll('input.nfse-check')];
    const status = document.getElementById('nfse-batch-status');
    const selected = () => controls.filter((input) => !input.disabled && input.checked);
    function updateSelection() {
        const count = selected().length;
        const available = controls.filter((input) => !input.disabled).length;
        send.disabled = count === 0;
        selectAll.checked = available > 0 && count === available;
        selectAll.indeterminate = count > 0 && count < available;
    }

    selectAll.addEventListener('change', () => {
        controls.filter((input) => !input.disabled).forEach((input) => { input.checked = selectAll.checked; });
        updateSelection();
    });
    controls.forEach((input) => input.addEventListener('change', updateSelection));
    updateSelection();
    send.addEventListener('click', async () => {
        const items = selected();
        const ambiente = batch.dataset.ambiente;
        const label = ambiente === 'producao' ? 'produção' : 'homologação';
        if (!items.length || !window.confirm(`Transmitir ${items.length} movimento(s) em ${label}?`)) {
            return;
        }
        send.disabled = true;
        selectAll.disabled = true;
        const enabled = controls.filter((item) => !item.disabled);
        enabled.forEach((item) => { item.disabled = true; });
        let sent = 0;
        let issued = 0;
        let failed = 0;
        let interrupted = '';
        for (const input of items) {
            status.textContent = `Processando movimento ${sent + 1} de ${items.length}…`;
            try {
                const result = await request({ op: 'emitir', id: input.value, ambiente });
                const span = input.closest('tr').querySelector('.nfse-badge');
                if (result.success) {
                    span.textContent = result.data.label;
                    span.className = `nfse-badge nfse-${result.data.estado}`;
                    input.dataset.attempted = '1';
                    if (result.data.estado === 'emitido') {
                        issued++;
                    } else {
                        failed++;
                    }
                } else {
                    failed++;
                }
                span.title = result.data.mensagem ?? '';
                input.checked = false;
                sent++;
            } catch (error) {
                interrupted = ' A comunicação foi interrompida. Recarregue a fila para conferir o último envio.';
                input.dataset.attempted = '1';
                break;
            }
        }
        status.textContent = `${issued} emitido(s), ${failed} com retorno para conferência, ${items.length - sent} sem retorno.${interrupted}`;
        enabled.forEach((item) => { item.disabled = item.dataset.attempted === '1'; });
        selectAll.disabled = false;
        updateSelection();
    });
})();
