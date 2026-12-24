    let revenueDailyPage = 1;
    let revenueProfitDate = '';
    let revenueCaseType = '';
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

    function showRevenuePane(key) {
        const orderPanel = document.querySelector('[data-revenue-panel="orders"]');
        if (!orderPanel) return;
        document.querySelectorAll('[data-revenue-panel]').forEach(panel => {
            const panelKey = ['returns', 'failed'].includes(key) ? 'cases' : key;
            panel.hidden = panel.dataset.revenuePanel !== panelKey;
        });
        if (['returns', 'failed'].includes(key)) {
            loadRevenueCases(key === 'failed' ? 'failed_delivery' : 'return_refund');
            return;
        }
        const orderTabs = $('revenueOrdersTabs');
        if (orderTabs) orderTabs.hidden = key === 'returns';
        if (key !== 'orders') return;
        const settlement = 'all';
        const needsReload = cashFocus !== 'combined' || cashSettlement !== settlement || !cashPayload;
        cashFocus = 'combined';
        setCashSettlementTab(settlement);
        if (needsReload && dateRangeReady()) {
            cashPage = 1;
            cashPayload = null;
            loadCashOrders();
        }
        if (key === 'orders' && dateRangeReady()) loadCashTabSummaries(cashSettlementTabs);
    }

    function resetRevenueCases() {
        revenueCaseAbort?.abort();
        revenueCaseAbort = null;
        revenueCaseKey = '';
        revenueCasePage = 1;
    }

    async function loadRevenueCases(type, page = 1) {
        if (!dateRangeReady()) return;
        const params = new URLSearchParams({ date_from: from(), date_to: to(), type, page: String(page), per_page: '50' });
        if (selectedPlatform()) params.set('platform', selectedPlatform());
        if (selectedStore()) params.set('store_id', selectedStore());
        const key = params.toString();
        if (revenueCaseKey === key) return;
        resetRevenueCases();
        revenueCaseKey = key;
        revenueCaseType = type;
        revenueCasePage = page;
        const controller = new AbortController();
        revenueCaseAbort = controller;
        const failed = type === 'failed_delivery';
        $('revenueCasesTitle').textContent = failed ? 'Pengiriman gagal' : 'Retur & Refund';
        $('revenueCasesDescription').textContent = failed
            ? 'Kasus RTS dan status pengiriman gagal yang tercatat. Periode mengikuti waktu kasus atau tanggal order pada sumber order.'
            : 'Kasus retur, refund, dan reversal yang tercatat. Periode mengikuti waktu kasus atau pencairan finance.';
        $('revenueCasesSummary').innerHTML = '';
        $('revenueCasesBody').innerHTML = stateMarkup('loading', 'Memuat kasus…');
        $('revenueCasesPage').textContent = '';
        $('revenueCasesPrev').disabled = true;
        $('revenueCasesNext').disabled = true;
        try {
            const payload = await api('/api/marketplace/analytics-return-orders?' + key, { cache: 'no-store', signal: controller.signal });
            if (revenueCaseAbort !== controller) return;
            const content = returnCaseMarkup(payload, type);
            const meta = payload.meta || {};
            $('revenueCasesSummary').innerHTML = content.summaryMarkup;
            $('revenueCasesBody').innerHTML = content.bodyMarkup;
            const current = Number(meta.current_page || page);
            const last = Number(meta.last_page || 1);
            $('revenueCasesPage').textContent = `Halaman ${current} / ${last}`;
            $('revenueCasesPrev').disabled = current <= 1;
            $('revenueCasesNext').disabled = current >= last;
        } catch (error) {
            if (revenueCaseAbort !== controller || isAbortError(error)) return;
            revenueCaseKey = '';
            $('revenueCasesBody').innerHTML = stateMarkup('error', 'Kasus gagal dimuat', 'Buka kembali tab untuk mencoba lagi.');
        }
    }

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
