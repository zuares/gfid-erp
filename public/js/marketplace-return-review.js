(function () {
    'use strict';

    const range = document.getElementById('rr-date-range');
    const from = document.getElementById('rr-date-from');
    const to = document.getElementById('rr-date-to');
    const clear = document.getElementById('rr-clear-date');

    if (range && from && to && clear) {
        const updateClear = () => { clear.disabled = !from.value && !to.value; };
        updateClear();
        if (window.GFID && window.flatpickr) {
            const picker = window.GFID.initDateRange(range, {
                allowInput: false,
                altFormat: 'j M Y',
                defaultDate: [from.value, to.value].filter(Boolean),
                onChange(dates, text, instance) {
                    from.value = dates[0] ? instance.formatDate(dates[0], 'Y-m-d') : '';
                    to.value = dates[1] ? instance.formatDate(dates[1], 'Y-m-d') : from.value;
                    updateClear();
                }
            });
            clear.addEventListener('click', () => {
                picker.clear();
                from.value = '';
                to.value = '';
                updateClear();
                (picker.altInput || range).focus();
            });
        } else {
            // Keep filtering available if the calendar script cannot load.
            const fallback = document.createElement('div');
            fallback.className = 'rr-date-fallback';
            [from, to].forEach((hidden, index) => {
                const label = document.createElement('label');
                label.textContent = index ? 'Sampai' : 'Dari';
                const input = document.createElement('input');
                input.type = 'date';
                input.className = 'form-control';
                input.value = hidden.value;
                input.addEventListener('change', () => { hidden.value = input.value; updateClear(); });
                label.append(input);
                fallback.append(label);
            });
            range.hidden = true;
            range.parentElement.prepend(fallback);
            clear.addEventListener('click', () => {
                from.value = to.value = '';
                fallback.querySelectorAll('input').forEach(input => { input.value = ''; });
                updateClear();
            });
        }
    }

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
            if (!response.ok || data.error) throw new Error(data.message || 'Pelacakan tidak tersedia.');
            const payload = data.response || data;
            const events = Array.isArray(payload.tracking_info) ? payload.tracking_info : [];
            body.replaceChildren();
            body.append(element('p', 'Order ' + order, 'fw-semibold mb-1'));
            const returnShipment = payload.return_shipment;
            const number = isReturn ? payload.tracking_number : (payload.tracking_number || awb);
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
                const button = element('button', 'Lacak resi retur', 'btn btn-outline-primary');
                button.type = 'button';
                button.addEventListener('click', () => loadTracking(returnBase + '/' + encodeURIComponent(returnShipment.return_sn) + '/tracking', order, '', returnBase, true));
                section.append(button);
                body.append(section);
            }
            if (isReturn) {
                const back = element('button', 'Kembali ke pelacakan order', 'btn btn-outline-secondary mt-2');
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
        if (!button?.dataset.trackingUrl) return;
        modal.dataset.url = button.dataset.trackingUrl;
        modal.dataset.awb = button.dataset.awb || '';
        loadTracking(button.dataset.trackingUrl, button.dataset.order, button.dataset.awb, button.dataset.returnBase);
    });
    modal.addEventListener('hidden.bs.modal', () => {
        request?.abort();
        body.replaceChildren();
    });
})();
