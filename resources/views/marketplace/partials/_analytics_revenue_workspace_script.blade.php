    let revenueDailyPage = 1;
    let revenueProfitDate = '';
    let revenueCaseType = 'all';
    let revenueCaseSummaryKey = '';
    let revenueCaseSummaryAbort = null;
    let revenueCasePage = 1;
    let revenueCaseKey = '';
    let revenueCaseAbort = null;
    const revenuePageSize = 15;
    const revenueDateLabel = date => {
        const parsed = new Date(date + 'T00:00:00');
        return Number.isNaN(parsed.getTime()) ? date : parsed.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
    };
    const revenueProfitValue = (ledger, field) => ledger?.ads_data_quality?.has_data ? money(ledger[field]) : '—';

    function renderRevenueProfit() {
        const target = $('revenueProfitBreakdown');
        const note = $('revenueProfitNote');
        if (!target || !note) return;
        const ledger = revenueProfitDate
            ? (summary?.revenue_daily || []).find(row => row.date === revenueProfitDate)
            : summary?.current?.profit_ledger;
        if (!ledger) {
            target.innerHTML = '';
            note.textContent = 'Rincian profit belum tersedia.';
            return;
        }
        const deductions = Number(ledger.net_sales || 0) - Number(ledger.estimated_payout || 0);
        const margin = value => value == null ? '—' : `${Number(value).toLocaleString('id-ID', { maximumFractionDigits: 2 })}%`;
        const rows = [
            ['Penjualan bersih', money(ledger.net_sales), ''],
            ['Potongan & penyesuaian', money(-deductions), ''],
            ...(ledger.marketplace_fee_order_count > 0 ? [['Fee marketplace tercatat · termasuk potongan', money(ledger.marketplace_fees_settled), 'is-detail']] : []),
            ['Est. total dana cair', money(ledger.estimated_payout), 'is-total'],
            ['Sudah cair', money(ledger.cash_payout), ''],
            ['Est. belum cair', money(ledger.estimated_unsettled_payout), ''],
            ['COGS / HPP', money(-Number(ledger.cogs || 0)), ''],
            ['Profit sebelum iklan', money(ledger.profit_before_ads), 'is-total'],
            ['Margin sebelum iklan', margin(ledger.margin_before_ads), 'is-detail'],
            ['Biaya iklan', ledger.ads_data_quality?.has_data ? money(-Number(ledger.ad_cost || 0)) : '—', ''],
            ['Est. profit setelah iklan', revenueProfitValue(ledger, 'profit_after_ads'), 'is-result'],
            ['Margin setelah iklan', ledger.ads_data_quality?.has_data ? margin(ledger.margin_after_ads) : '—', 'is-detail'],
        ];
        target.innerHTML = rows.map(([label, value, cls]) => `<div class="an-revenue-breakdown-row ${cls}"><span>${esc(label)}</span><strong>${esc(value)}</strong></div>`).join('');
        note.textContent = ledger.is_incomplete || !ledger.ads_data_quality?.is_complete
            ? 'Angka sementara. Periksa kelengkapan HPP, retur, dan data iklan.'
            : 'Dana belum cair masih berupa estimasi. Profit belum mencakup biaya operasional lain.';
    }

    function renderRevenueWorkspace(failed = false) {
        const cards = $('revenueOverviewCards');
        if (!cards) return;
        $('revenueWorkspacePeriod').textContent = dateRangeReady() ? `${from()} — ${to()}` : 'Periode aktif';
        const ledger = summary?.current?.profit_ledger;
        if (!ledger) {
            cards.innerHTML = `<p class="an-revenue-note">${failed ? 'Ringkasan gagal dimuat. Gunakan Muat ulang untuk mencoba lagi.' : 'Memuat ringkasan…'}</p>`;
        } else {
            const stats = [
                ['Penjualan bersih', money(ledger.net_sales), 'Setelah penyesuaian retur', ''],
                ['Sudah cair', money(ledger.cash_payout), 'Payout tercatat', 'is-paid'],
                ['Est. belum cair', money(ledger.estimated_unsettled_payout), 'Menunggu pencairan', 'is-pending'],
                ['Est. profit setelah iklan', revenueProfitValue(ledger, 'profit_after_ads'), ledger.is_incomplete ? 'Angka sementara' : 'Setelah COGS dan iklan', ''],
            ];
            cards.innerHTML = stats.map(([label, value, caption, cls]) => `<article class="an-revenue-stat ${cls}"><span class="an-revenue-stat-label">${esc(label)}</span><strong>${esc(value)}</strong><small>${esc(caption)}</small></article>`).join('');
        }
        const qualityNote = $('revenueQualityNote');
        if (qualityNote) qualityNote.textContent = ledger?.is_incomplete
            ? 'Sebagian data HPP, retur, atau iklan perlu diperiksa. Profit masih sementara.' : '';
        const rows = Array.isArray(summary?.revenue_daily) ? summary.revenue_daily.slice().reverse() : [];
        const body = $('revenueDailyBody');
        if (!body) return;
        const pages = Math.max(1, Math.ceil(rows.length / revenuePageSize));
        revenueDailyPage = Math.min(revenueDailyPage, pages);
        const displayed = rows.slice((revenueDailyPage - 1) * revenuePageSize, revenueDailyPage * revenuePageSize);
        body.innerHTML = displayed.length ? displayed.map(row => `<tr>
            <td data-label="Tanggal order"><button type="button" class="an-revenue-date-button" data-revenue-date="${esc(row.date)}">${esc(revenueDateLabel(row.date))}</button></td>
            <td data-label="Penjualan bersih">${esc(money(row.net_sales))}</td>
            <td data-label="Sudah cair">${esc(money(row.cash_payout))}</td>
            <td data-label="Est. belum cair">${esc(money(row.estimated_unsettled_payout))}</td>
            <td data-label="Est. profit" class="${row.profit_after_ads < 0 ? 'an-revenue-negative' : ''}">${esc(revenueProfitValue(row, 'profit_after_ads'))}</td>
        </tr>`).join('') : `<tr><td colspan="5">${failed ? 'Ringkasan harian gagal dimuat.' : Array.isArray(summary?.revenue_daily) ? 'Belum ada data pada periode ini.' : 'Memuat ringkasan harian…'}</td></tr>`;
        $('revenueDailyPageNote').textContent = rows.length ? `Halaman ${revenueDailyPage} dari ${pages}` : '';
        $('revenueDailyPrev').disabled = revenueDailyPage <= 1;
        $('revenueDailyNext').disabled = revenueDailyPage >= pages;
        const select = $('revenueProfitDate');
        if (!rows.some(row => row.date === revenueProfitDate)) revenueProfitDate = '';
        select.innerHTML = '<option value="">Seluruh periode</option>' + rows.map(row => `<option value="${esc(row.date)}">${esc(revenueDateLabel(row.date))}</option>`).join('');
        select.value = revenueProfitDate;
        renderRevenueProfit();
    }

    function revenueCaseParams(type, page = 1) {
        const params = new URLSearchParams({ date_from: from(), date_to: to(), type, page: String(page), per_page: '25' });
        if (selectedPlatform()) params.set('platform', selectedPlatform());
        if (selectedStore()) params.set('store_id', selectedStore());
        return params.toString();
    }

    function showRevenuePane(key) {
        document.querySelectorAll('[data-revenue-panel]').forEach(panel => {
            panel.hidden = panel.dataset.revenuePanel !== key;
        });
        loadRevenueCaseSummary();
        if (key === 'cases') {
            loadRevenueCases(revenueCaseType);
            return;
        }
        if (key !== 'orders') return;
        const needsReload = cashFocus !== 'combined' || cashSettlement !== 'all' || !cashPayload;
        cashFocus = 'combined';
        setCashSettlementTab('all');
        if (needsReload && dateRangeReady()) {
            cashPage = 1;
            cashPayload = null;
            loadCashOrders();
        }
        if (dateRangeReady()) loadCashTabSummaries(cashSettlementTabs);
    }

    function resetRevenueCases() {
        revenueCaseAbort?.abort();
        revenueCaseSummaryAbort?.abort();
        revenueCaseAbort = null;
        revenueCaseSummaryAbort = null;
        revenueCaseSummaryKey = '';
        revenueCaseKey = '';
        revenueCasePage = 1;
        $('revenueCaseLinks').innerHTML = '';
    }

    async function loadRevenueCaseSummary() {
        const target = $('revenueCaseLinks');
        if (!target || !dateRangeReady()) return;
        const params = new URLSearchParams(revenueCaseParams('all'));
        params.set('summary_only', '1');
        const key = params.toString();
        if (revenueCaseSummaryKey === key) return;
        revenueCaseSummaryAbort?.abort();
        const controller = new AbortController();
        revenueCaseSummaryAbort = controller;
        revenueCaseSummaryKey = key;
        target.innerHTML = '<small class="an-revenue-note">Memuat ringkasan kendala…</small>';
        try {
            const payload = await api('/api/marketplace/analytics-revenue-cases?' + key, { cache: 'no-store', signal: controller.signal });
            if (revenueCaseSummaryAbort !== controller) return;
            const stats = payload.summary || {};
            const count = value => Number(value || 0).toLocaleString('id-ID');
            target.innerHTML = [
                ['failed', 'Pengiriman gagal', count(stats.failed_count) + ' order'],
                ['return', 'Retur', count(stats.return_count) + ' order'],
                ['refund', 'Refund tercatat', money(stats.refund_amount)],
            ].map(([type, label, value]) => `<button type="button" data-revenue-case-open="${type}"><small>${esc(label)}</small><strong>${esc(value)}</strong></button>`).join('');
        } catch (error) {
            if (revenueCaseSummaryAbort !== controller || isAbortError(error)) return;
            revenueCaseSummaryKey = '';
            target.innerHTML = '<button type="button" data-revenue-case-retry>Ringkasan kendala gagal dimuat · Coba lagi</button>';
        }
    }

    function revenueCaseRows(rows) {
        if (!rows.length) return stateMarkup('empty', 'Belum ada kasus', 'Tidak ada kasus yang cocok dengan filter ini.');
        const labels = { failed: 'Pengiriman gagal', return: 'Retur', refund: 'Refund', reversal: 'Payout reversal' };
        return `<div class="an-table-wrap"><table class="an-table an-cash-table an-exception-table" aria-label="Daftar kasus">
            <thead><tr><th>Order</th><th>Jenis</th><th>Status</th><th>Nilai</th><th>Tanggal</th></tr></thead>
            <tbody>${rows.map(row => {
                const types = [...new Set([Number(row.is_failed) ? 'Pengiriman gagal' : '', labels[row.kind] || 'Kasus'].filter(Boolean))].join(' · ');
                const value = Number(row.refund_amount) > 0 ? money(row.refund_amount) : row.source === 'finance' ? '—' : money(row.case_amount);
                const basis = Number(row.refund_amount) > 0 ? 'Refund tercatat' : row.source === 'finance' ? 'Finance' : 'Nilai kasus';
                const dateBasis = { return_feed: 'Tanggal kasus', finance: 'Tanggal finance / order', order: 'Tanggal order' }[row.source] || 'Tanggal';
                return `<tr>
                    <td data-label="Order"><strong>${esc(row.order_sn || '—')}</strong><details><summary>Detail</summary>
                        <div>${esc(row.store_name || '—')}</div><div>Referensi: ${esc(row.reference || '—')}</div>
                        <div>Alasan: ${esc(row.reason || '—')}</div>${row.tracking_number ? `<div>Resi: ${esc(row.tracking_number)}</div>` : ''}
                        <div>COGS / HPP: ${row.cogs == null || (row.cogs_incomplete && Number(row.cogs) <= 0) ? '—' : esc(money(row.cogs))}${row.cogs_incomplete ? ' · belum lengkap' : ''}</div>
                    </details></td>
                    <td data-label="Jenis">${esc(types)}</td>
                    <td data-label="Status">${esc(cashStatus(row.status))}</td>
                    <td data-label="Nilai">${esc(value)}<span class="an-cash-meta">${esc(basis)}</span></td>
                    <td data-label="Tanggal">${esc(dateTime(row.event_time))}<span class="an-cash-meta">${esc(dateBasis)}</span></td>
                </tr>`;
            }).join('')}</tbody></table></div>`;
    }

    async function loadRevenueCases(type = 'all', page = 1) {
        if (!dateRangeReady()) return;
        revenueCaseType = type;
        document.querySelectorAll('[data-revenue-case-filter]').forEach(button => {
            button.setAttribute('aria-pressed', button.dataset.revenueCaseFilter === type ? 'true' : 'false');
        });
        const key = revenueCaseParams(type, page);
        if (revenueCaseKey === key) return;
        revenueCaseAbort?.abort();
        revenueCaseKey = key;
        revenueCasePage = page;
        const controller = new AbortController();
        revenueCaseAbort = controller;
        $('revenueCasesBody').innerHTML = stateMarkup('loading', 'Memuat kasus…');
        $('revenueCasesPage').textContent = '';
        $('revenueCasesPrev').disabled = true;
        $('revenueCasesNext').disabled = true;
        try {
            const payload = await api('/api/marketplace/analytics-revenue-cases?' + key, { cache: 'no-store', signal: controller.signal });
            if (revenueCaseAbort !== controller) return;
            const meta = payload.meta || {};
            $('revenueCasesBody').innerHTML = revenueCaseRows(Array.isArray(payload.data) ? payload.data : []);
            const current = Number(meta.current_page || page);
            const last = Number(meta.last_page || 1);
            $('revenueCasesPage').textContent = `Halaman ${current} / ${last} · ${Number(meta.total || 0).toLocaleString('id-ID')} catatan`;
            $('revenueCasesPrev').disabled = current <= 1;
            $('revenueCasesNext').disabled = current >= last;
        } catch (error) {
            if (revenueCaseAbort !== controller || isAbortError(error)) return;
            revenueCaseKey = '';
            $('revenueCasesBody').innerHTML = stateMarkup('error', 'Kasus gagal dimuat', 'Pilih filter untuk mencoba lagi.');
        }
    }

    document.querySelectorAll('[data-revenue-case-filter]').forEach(button => {
        button.addEventListener('click', () => loadRevenueCases(button.dataset.revenueCaseFilter));
    });
    $('revenueCaseLinks')?.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button.hasAttribute('data-revenue-case-retry')) { loadRevenueCaseSummary(); return; }
        if (!button.dataset.revenueCaseOpen) return;
        revenueCaseType = button.dataset.revenueCaseOpen;
        activateSubtab('cases', { scroll: true });
        loadRevenueCases(revenueCaseType);
    });
    $('revenueCasesPrev')?.addEventListener('click', () => { if (revenueCasePage > 1) loadRevenueCases(revenueCaseType, revenueCasePage - 1); });
    $('revenueCasesNext')?.addEventListener('click', () => loadRevenueCases(revenueCaseType, revenueCasePage + 1));

    $('revenueDailyPrev')?.addEventListener('click', () => { if (revenueDailyPage > 1) { revenueDailyPage--; renderRevenueWorkspace(); } });
    $('revenueDailyNext')?.addEventListener('click', () => { revenueDailyPage++; renderRevenueWorkspace(); });
    $('revenueProfitDate')?.addEventListener('change', event => { revenueProfitDate = event.target.value; renderRevenueProfit(); });
    document.querySelector('.an-revenue-workspace')?.addEventListener('click', event => {
        const button = event.target.closest('[data-revenue-date]');
        if (!button) return;
        revenueProfitDate = button.dataset.revenueDate;
        activateSubtab('profit');
        renderRevenueWorkspace();
        $('revenueProfitDate')?.focus();
    });
