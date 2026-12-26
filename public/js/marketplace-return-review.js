(function () {
    'use strict';

    const modal = document.getElementById('rr-tracking-modal');
    const body = document.getElementById('rr-tracking-body');
    if (!modal || !body) return;
    let request;

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        if (className) node.className = className;
        return node;
    }

    function formatTime(value) {
        if (!value) return '';
        const date = new Date(typeof value === 'number' || /^\d+$/.test(String(value)) ? Number(value) * 1000 : value);
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleString('id-ID', {
            day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'
        });
    }

    async function loadTracking(url, order, awb, returnBase, isReturn = false) {
        request?.abort();
        request = new AbortController();
        const current = request;
        body.replaceChildren(element('p', 'Memuat riwayat paket…', 'text-muted mb-0'));
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, signal: current.signal });
            const data = await response.json();
            if (!response.ok || data.error) throw new Error(data.message || (typeof data.error === 'string' && data.error) || 'Pelacakan tidak tersedia.');
            const payload = data.response || data;
            const events = Array.isArray(payload.tracking_info) ? payload.tracking_info : [];
            body.replaceChildren();
            body.append(element('p', 'Order ' + order, 'fw-semibold mb-1'));
            const returnShipment = payload.return_shipment;
            const number = payload.tracking_number || awb;
            if (number) body.append(element('p', 'Nomor resi: ' + number, 'text-muted mb-2'));
            if (events.length) {
                const list = element('ol', '', 'rr-tracking-timeline');
                events.forEach(event => {
                    const item = element('li');
                    item.append(element('strong', event.tracking_description || event.description || event.logistics_status || 'Status diperbarui'));
                    const time = formatTime(event.update_time);
                    if (time) item.append(element('small', time, 'text-muted'));
                    list.append(item);
                });
                body.append(list);
            } else {
                body.append(element('p', data.message || 'Belum ada riwayat pelacakan paket.', 'text-muted'));
            }
            if (!isReturn && returnShipment?.return_sn && returnBase) {
                const section = element('div', '', 'rr-tracking-return');
                section.append(element('strong', 'Pengiriman balik'));
                section.append(element('p', returnShipment.tracking_number ? 'Resi retur: ' + returnShipment.tracking_number : 'Resi retur belum tersedia.', 'text-muted mb-2'));
                const button = element('button', 'Lacak resi retur', 'gf-button gf-button--ghost');
                button.type = 'button';
                button.addEventListener('click', () => loadTracking(returnBase + '/' + encodeURIComponent(returnShipment.return_sn) + '/tracking', order, returnShipment.tracking_number || '', returnBase, true));
                section.append(button);
                body.append(section);
            }
            if (isReturn && modal.dataset.url) {
                const back = element('button', 'Kembali ke pelacakan order', 'gf-button gf-button--ghost mt-2');
                back.type = 'button';
                back.addEventListener('click', () => loadTracking(modal.dataset.url, order, modal.dataset.awb, returnBase));
                body.append(back);
            }
        } catch (error) {
            if (error.name === 'AbortError') return;
            body.replaceChildren(element('p', error.message || 'Gagal memuat pelacakan.', 'alert alert-warning mb-0'));
        }
    }

    modal.addEventListener('show.bs.modal', event => {
        const button = event.relatedTarget;
        if (!button?.dataset.trackingUrl && !button?.dataset.returnTrackingUrl) return;
        modal.dataset.url = button.dataset.trackingUrl || '';
        modal.dataset.awb = button.dataset.awb || '';
        loadTracking(button.dataset.returnTrackingUrl || button.dataset.trackingUrl, button.dataset.order, button.dataset.awb, button.dataset.returnBase, Boolean(button.dataset.returnTrackingUrl));
    });
    modal.addEventListener('hidden.bs.modal', () => {
        request?.abort();
        body.replaceChildren();
    });
})();
