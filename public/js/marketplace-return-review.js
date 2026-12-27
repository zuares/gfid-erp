(function () {
    'use strict';

    const search = document.getElementById('rr-search');
    const clearSearch = document.querySelector('.rr-search-clear');
    const filterForm = document.getElementById('rr-filter-form');
    if (filterForm) {
        const reset = filterForm.querySelector('.rr-reset-link');
        const feedback = document.getElementById('rr-filter-feedback');
        let debounce, pending;
        const updateReset = () => {
            if (reset) reset.hidden = !['store_id', 'search', 'date_from', 'date_to'].some(name => filterForm.elements[name]?.value.trim());
        };
        const setBusy = busy => {
            document.querySelector('.rr-list')?.setAttribute('aria-busy', String(busy));
            document.querySelector('.rr-summary')?.setAttribute('aria-busy', String(busy));
        };
        async function refreshFilters(preservePage = false) {
            clearTimeout(debounce);
            pending?.abort();
            const current = new AbortController();
            pending = current;
            const url = new URL(filterForm.action, location.href);
            for (const [key, value] of new FormData(filterForm)) {
                if (String(value).trim()) url.searchParams.set(key, String(value).trim());
            }
            if (preservePage) {
                const page = new URL(location.href).searchParams.get('page');
                if (page) url.searchParams.set('page', page);
            }
            updateReset();
            setBusy(true);
            if (feedback) feedback.hidden = true;
            try {
                const response = await fetch(url, { signal: current.signal, headers: { Accept: 'text/html' } });
                if (!response.ok) throw new Error('Filter gagal dimuat');
                const html = await response.text();
                if (current.signal.aborted) return;
                const page = new DOMParser().parseFromString(html, 'text/html');
                const list = page.querySelector('.rr-list');
                const summary = page.querySelector('.rr-summary');
                if (!list || !summary) throw new Error('Halaman tidak tersedia');
                if (preservePage) {
                    document.querySelectorAll('.rr-list .collapse.show[id]').forEach(open => {
                        const replacement = list.querySelector('#' + CSS.escape(open.id));
                        if (!replacement) return;
                        replacement.classList.add('show');
                        list.querySelector('[aria-controls="' + CSS.escape(open.id) + '"]')?.setAttribute('aria-expanded', 'true');
                        list.querySelector('[aria-controls="' + CSS.escape(open.id) + '"]')?.classList.remove('collapsed');
                    });
                }
                document.querySelector('.rr-list')?.replaceWith(list);
                document.querySelector('.rr-summary')?.replaceWith(summary);
                loadTrackingSummaries();
                history.replaceState(null, '', url);
            } catch (error) {
                if (error.name !== 'AbortError' && feedback) {
                    feedback.hidden = false;
                }
            } finally {
                if (pending === current) setBusy(false);
            }
        }
        filterForm.addEventListener('submit', event => {
            event.preventDefault();
            refreshFilters();
        });
        filterForm.addEventListener('change', event => {
            updateReset();
            if (event.target.name === 'store_id') refreshFilters();
        });
        search?.addEventListener('input', () => {
            clearTimeout(debounce);
            pending?.abort();
            setBusy(false);
            updateReset();
            debounce = setTimeout(refreshFilters, 400);
        });
        const refreshWarehouseStatus = () => {
            if (document.hidden || document.querySelector('.modal.show')) return;
            refreshFilters(true);
        };
        window.addEventListener('focus', refreshWarehouseStatus);
        window.addEventListener('pageshow', event => {
            if (event.persisted) refreshWarehouseStatus();
        });
        updateReset();
    }
    if (search && clearSearch) {
        const updateClear = () => { clearSearch.hidden = !search.value.trim(); };
        search.addEventListener('input', updateClear);
        clearSearch.addEventListener('click', () => {
            search.value = '';
            updateClear();
            search.focus();
            search.form?.requestSubmit();
        });
        updateClear();
    }

    const copyTimers = new WeakMap();
    async function copyValue(value) {
        try {
            if (navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(value);
                return;
            }
        } catch (_) {
            // Fallback for browsers that deny clipboard access.
        }
        const previous = document.activeElement;
        const field = document.createElement('textarea');
        field.value = value;
        field.setAttribute('readonly', '');
        field.style.cssText = 'position:fixed;left:-9999px;top:0';
        document.body.append(field);
        try {
            field.select();
            if (!document.execCommand('copy')) throw new Error('Gagal menyalin');
        } finally {
            field.remove();
            previous?.focus();
        }
    }

    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-rr-copy]');
        if (!button || !button.dataset.rrCopy) return;
        const group = button.closest('.rr-copy');
        const icon = group?.querySelector('.rr-copy-button i');
        const status = document.getElementById('rr-copy-status');
        if (!group || !icon) return;
        clearTimeout(copyTimers.get(group));
        group.classList.remove('is-copied', 'is-copy-error');
        try {
            await copyValue(button.dataset.rrCopy);
            group.classList.add('is-copied');
            icon.className = 'bi bi-check-lg';
            if (status) status.textContent = (button.dataset.copyLabel || 'Nomor') + ' tersalin.';
        } catch (_) {
            group.classList.add('is-copy-error');
            icon.className = 'bi bi-exclamation-circle';
            if (status) status.textContent = 'Gagal menyalin. Silakan coba lagi.';
        }
        copyTimers.set(group, setTimeout(() => {
            group.classList.remove('is-copied', 'is-copy-error');
            icon.className = 'bi bi-clipboard';
        }, 2000));
    });

    const trackingQueue = [];
    const trackingCache = new Map();
    let trackingWorkers = 0;

    function trackingSummary(payload) {
        const postStatus = payload.post_return_logistics_status;
        const reverseStatus = payload.reverse_logistics_status;
        const events = Array.isArray(payload.tracking_info) ? payload.tracking_info.filter(e => e && typeof e === 'object') : [];
        const latest = [...events].sort((a, b) => Number(b.update_time || 0) - Number(a.update_time || 0))[0];
        const status = postStatus || reverseStatus || latest?.logistics_status || latest?.status;
        if (!status && !latest) return null;
        const compactLabels = {
            LOGISTICS_NOT_STARTED: 'Belum dikirim',
            LOGISTICS_REQUEST_CREATED: 'Menunggu penjemputan',
            LOGISTICS_PICKUP_DONE: 'Sudah dijemput',
            LOGISTICS_IN_TRANSIT: 'Dalam perjalanan',
            LOGISTICS_DELIVERY_DONE: 'Sudah diterima',
            LOGISTICS_DELIVERY_FAILED: 'Pengiriman gagal',
            REVERSE_LOGISTICS_NOT_START: 'Belum dikirim',
            REVERSE_LOGISTICS_IN_PROGRESS: 'Dalam perjalanan',
            REVERSE_LOGISTICS_COMPLETED: 'Retur selesai',
            REVERSE_LOGISTICS_CANCELLED: 'Retur dibatalkan',
            RETURN_TO_SELLER: 'Menuju penjual',
            RETURNED_TO_SELLER: 'Sudah kembali',
            IN_TRANSIT: 'Dalam perjalanan',
            RETURN_INITIATED: 'Retur dimulai',
            AWAITING_BUYER_SHIP: 'Menunggu dikirim',
            BUYER_SHIPPED_ITEM: 'Sedang dikirim',
            RETURN_OR_REFUND_REQUEST_PENDING: 'Menunggu proses',
            REQUEST_REJECTED: 'Retur ditolak',
            RECEIVE_REJECTED: 'Barang ditolak',
            REQUEST_SUCCESS: 'Retur disetujui',
            RETURN_OR_REFUND_REQUEST_COMPLETE: 'Retur selesai',
            RETURN_OR_REFUND_CANCEL: 'Retur dibatalkan',
            COMPLETED: 'Retur selesai'
        };
        const code = String(status || '').toUpperCase();
        const fallback = latest?.tracking_description || latest?.description || statusLabel(code);
        const tone = /FAILED|CANCELLED|CANCELED/.test(code) ? 'danger'
            : /DELIVERY_DONE|COMPLETED|RETURNED_TO_SELLER|REQUEST_SUCCESS/.test(code) ? 'success'
            : /NOT_START|REQUEST_CREATED|INITIATED|AWAITING_BUYER_SHIP|REQUEST_PENDING|REJECTED/.test(code) ? 'warning'
            : /TRANSIT|IN_PROGRESS|PICKUP|RETURN_TO_SELLER|BUYER_SHIPPED/.test(code) ? 'info' : 'neutral';
        return { label: compactLabels[code] || (fallback ? String(fallback).slice(0, 36) : 'Status tersedia'), tone };
    }

    function pumpTrackingQueue() {
        while (trackingWorkers < 3 && trackingQueue.length) {
            const node = trackingQueue.shift();
            if (!node.isConnected) continue;
            trackingWorkers++;
            (async () => {
                try {
                    const url = node.dataset.rrTrackingUrl;
                    let cached = trackingCache.get(url);
                    if (!cached || cached.expires < Date.now()) {
                        const response = await fetch(url, { headers: { Accept: 'application/json' } });
                        const data = await response.json();
                        if (!response.ok || data.error) throw new Error('Pelacakan gagal');
                        cached = { summary: trackingSummary(data.response || data), expires: Date.now() + 300000 };
                        trackingCache.set(url, cached);
                    }
                    const tone = cached.summary?.tone || 'neutral';
                    node.className = 'gf-badge gf-badge--' + tone + ' rr-live-tracking';
                    node.textContent = cached.summary?.label || 'Status belum tersedia';
                } catch (_) {
                    node.className = 'gf-badge gf-badge--warning rr-live-tracking';
                    node.textContent = 'Tracking gagal dimuat ';
                    const retry = document.createElement('button');
                    retry.type = 'button';
                    retry.className = 'rr-tracking-retry';
                    retry.textContent = 'Coba lagi';
                    retry.addEventListener('click', () => {
                        node.className = 'gf-badge gf-badge--neutral rr-live-tracking';
                        node.textContent = 'Memuat status…';
                        trackingQueue.push(node);
                        pumpTrackingQueue();
                    }, { once: true });
                    node.append(retry);
                } finally {
                    trackingWorkers--;
                    pumpTrackingQueue();
                }
            })();
        }
    }

    function loadTrackingSummaries() {
        document.querySelectorAll('[data-rr-tracking-url]').forEach(node => trackingQueue.push(node));
        pumpTrackingQueue();
    }
    loadTrackingSummaries();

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

    function statusLabel(status) {
        const labels = {
            LOGISTICS_NOT_STARTED: 'Pengiriman belum dimulai',
            LOGISTICS_REQUEST_CREATED: 'Permintaan pengiriman dibuat',
            LOGISTICS_PICKUP_DONE: 'Paket sudah dijemput',
            LOGISTICS_DELIVERY_DONE: 'Paket sudah diterima',
            LOGISTICS_DELIVERY_FAILED: 'Pengiriman gagal',
            LOGISTICS_IN_TRANSIT: 'Paket dalam perjalanan',
            REQUESTED: 'Retur diajukan',
            ACCEPTED: 'Retur disetujui',
            IN_TRANSIT: 'Paket dalam perjalanan',
            RETURN_INITIATED: 'Pengembalian dimulai',
            RETURN_TO_SELLER: 'Kembali ke penjual',
            RETURNED_TO_SELLER: 'Sudah kembali ke penjual',
            REVERSE_LOGISTICS_NOT_START: 'Pengiriman retur belum dimulai',
            REVERSE_LOGISTICS_IN_PROGRESS: 'Paket retur dalam perjalanan',
            REVERSE_LOGISTICS_COMPLETED: 'Pengiriman retur selesai',
            REVERSE_LOGISTICS_CANCELLED: 'Pengiriman retur dibatalkan',
            AWAITING_BUYER_SHIP: 'Menunggu pembeli mengirim',
            BUYER_SHIPPED_ITEM: 'Pembeli sudah mengirim',
            RETURN_OR_REFUND_REQUEST_PENDING: 'Menunggu proses retur',
            REQUEST_REJECTED: 'Retur ditolak',
            RECEIVE_REJECTED: 'Barang retur ditolak',
            REQUEST_SUCCESS: 'Retur disetujui',
            RETURN_OR_REFUND_REQUEST_COMPLETE: 'Retur selesai',
            RETURN_OR_REFUND_CANCEL: 'Retur dibatalkan',
            RETURNED: 'Paket dikembalikan',
            COMPLETED: 'Retur selesai'
        };
        return labels[status] || String(status || '').replace(/^LOGISTICS_/, '').replace(/_/g, ' ');
    }

    function appendTimeline(events, status, updatedAt) {
        if (events.length) {
            const list = element('ol', '', 'rr-tracking-timeline');
            events.forEach(event => {
                const item = element('li');
                item.append(element('strong', event.tracking_description || event.description || statusLabel(event.logistics_status) || 'Status diperbarui'));
                const time = formatTime(event.update_time);
                if (time) item.append(element('small', time, 'text-muted'));
                list.append(item);
            });
            body.append(list);
            return true;
        }
        if (status) {
            body.append(element('p', statusLabel(status), 'fw-semibold mb-1'));
            const time = formatTime(updatedAt);
            if (time) body.append(element('p', time, 'text-muted'));
            return true;
        }
        return false;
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
            if (current.signal.aborted) return;
            const events = Array.isArray(payload.tracking_info) ? payload.tracking_info : [];
            body.replaceChildren();
            body.append(element('p', 'Order ' + order, 'fw-semibold mb-1'));
            const returnShipment = payload.return_shipment;
            const number = payload.tracking_number || awb;
            if (number) body.append(element('p', 'Nomor resi: ' + number, 'text-muted mb-2'));
            const hasReverse = appendTimeline(events, isReturn && payload.reverse_logistics_status, payload.reverse_logistics_update_time);
            const postEvents = Array.isArray(payload.post_return_logistics_tracking_info) ? payload.post_return_logistics_tracking_info : [];
            const hasPost = isReturn && (postEvents.length || payload.post_return_logistics_status || payload.rts_tracking_number);
            if (hasPost) {
                body.append(element('h3', 'Pengiriman dari gudang', 'fs-6 mt-3'));
                if (payload.rts_tracking_number) body.append(element('p', 'Nomor resi: ' + payload.rts_tracking_number, 'text-muted mb-2'));
                appendTimeline(postEvents, payload.post_return_logistics_status, payload.post_return_logistics_update_time);
            }
            if (!hasReverse && !hasPost) {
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
            if (error.name === 'AbortError' || current.signal.aborted) return;
            body.replaceChildren(element('p', error.message || 'Gagal memuat pelacakan.', 'alert alert-warning mb-0'));
            const retry = element('button', 'Coba lagi', 'gf-button gf-button--ghost mt-2');
            retry.type = 'button';
            retry.addEventListener('click', () => loadTracking(url, order, awb, returnBase, isReturn));
            body.append(retry);
        }
    }

    modal.addEventListener('show.bs.modal', event => {
        const button = event.relatedTarget;
        if (!button?.dataset.trackingUrl && !button?.dataset.returnTrackingUrl) return;
        modal.dataset.url = button.dataset.returnTrackingUrl ? '' : (button.dataset.trackingUrl || '');
        modal.dataset.awb = button.dataset.awb || '';
        loadTracking(button.dataset.returnTrackingUrl || button.dataset.trackingUrl, button.dataset.order, button.dataset.awb, button.dataset.returnBase, Boolean(button.dataset.returnTrackingUrl));
    });
    modal.addEventListener('hidden.bs.modal', () => {
        request?.abort();
        body.replaceChildren();
    });
})();
