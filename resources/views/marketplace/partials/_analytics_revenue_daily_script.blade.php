    let revenueDailyState = 'loading';
    let revenueSelectedDate = '';
    const revenueDateLabel = date => dateShort(date + ' 12:00:00');
    const revenueMargin = value => value == null ? '—' : Number(value).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + '%';
    const revenueProfit = value => signedMoney(Number(value || 0));
    const revenueNetPayout = item => item.net_payout_order_count > 0 ? money(item.net_payout) : '—';
    const revenueMarketplaceFee = item => item.marketplace_fee_order_count > 0
        ? money(item.marketplace_fees_settled) + (item.missing_marketplace_fee_count > 0 ? '*' : '') : '—';
    const revenueCalculation = item => {
        const quality = item.ads_data_quality;
        const steps = [
            ['Net payout cair', revenueNetPayout(item), 'Pencairan bersih tercatat'],
            ['Payout belum cair', money(item.estimated_unsettled_payout), 'Estimasi'],
            ['Total payout estimasi', money(item.estimated_payout), 'Net payout cair + estimasi belum cair', true],
            ['COGS', money(item.cogs), 'HPP order pada periode'],
            ['Profit before ads', revenueProfit(item.profit_before_ads), 'Total payout estimasi − COGS', true],
            ['Biaya iklan', adsMoney(item.ad_cost, quality), adsQualityLabel(quality)],
            ['Profit after ads', adsMoney(item.profit_after_ads, quality, revenueProfit), 'Profit before ads − biaya iklan', true],
            ['Margin after ads', adsMargin(item.margin_after_ads, quality), 'Profit after ads ÷ Net Sales × 100%', true],
        ];
        const rows = steps.map(([label, value, detail, emphasis]) =>
            '<div class="an-profit-calculation-row' + (emphasis ? ' is-result' : '') + '"><div><span>' + esc(label)
            + '</span><small>' + esc(detail) + '</small></div><strong>' + esc(value) + '</strong></div>'
        ).join('');
        return '<section aria-label="Rumus perhitungan profit"><h4>Perhitungan profit</h4><p>Net Sales untuk margin '
            + esc(money(item.net_sales)) + '. Fee marketplace cair ' + esc(revenueMarketplaceFee(item))
            + ' sudah tercermin dalam payout cair.</p><div class="an-profit-calculation-rows">' + rows + '</div></section>';
    };
    const revenueTable = (headers, rows, total = '') => `<div class="an-table-wrap an-revenue-daily-table"><table class="an-table"><thead><tr>${headers.map(label => `<th scope="col">${esc(label)}</th>`).join('')}</tr></thead><tbody>${rows.join('')}</tbody>${total ? `<tfoot>${total}</tfoot>` : ''}</table></div>`;
    const revenueRow = (headers, cells, className = '') => `<tr class="${className}">${cells.map((cell, index) => `<td data-label="${esc(headers[index])}">${cell}</td>`).join('')}</tr>`;
    function renderRevenueDaily() {
        const dailyTarget = $('revenueDailyTable');
        if (!dailyTarget) return;
        $('revenueOrdersSubtitle').textContent = from() + ' — ' + (to() || '…');
        const targets = [dailyTarget, $('revenueProfitTable'), $('revenueReturnsTable')];
        if (revenueDailyState !== 'ready' || !Array.isArray(summary?.daily)) {
            const loading = revenueDailyState === 'loading';
            $('revenueDailyKpis').innerHTML = '';
            $('revenueProfitKpis').innerHTML = '';
            $('revenueProfitCalculation').innerHTML = '';
            targets.forEach(target => { target.innerHTML = stateMarkup(loading ? 'loading' : 'error', loading ? 'Memuat ringkasan harian…' : 'Ringkasan harian gagal dimuat', loading ? '' : 'Gunakan Refresh data untuk mencoba lagi.'); });
            return;
        }
        const ledger = summary.current?.profit_ledger;
        const rows = summary.daily.filter(row => row.profit_ledger).sort((a, b) => b.date.localeCompare(a.date));
        if (!ledger || !rows.length) {
            $('revenueDailyKpis').innerHTML = '';
            $('revenueProfitKpis').innerHTML = '';
            $('revenueProfitCalculation').innerHTML = '';
            targets.forEach(target => { target.innerHTML = stateMarkup('empty', 'Belum ada data pada periode ini'); });
            return;
        }
        const quality = ledger.ads_data_quality;
        const kpi = (label, value, note, tone) => `<article class="an-revenue-daily-kpi ${tone}"><span>${esc(label)}</span><strong>${esc(value)}</strong><small>${esc(note)}</small></article>`;
        $('revenueDailyKpis').innerHTML = [
            kpi('Net payout cair', revenueNetPayout(ledger), 'Payout bersih tercatat', 'is-success'),
            kpi('Fee marketplace cair', revenueMarketplaceFee(ledger), 'Fee tercatat pada order cair', ''),
            kpi('Belum cair', money(ledger.estimated_unsettled_payout), 'Estimasi payout', 'is-warning'),
            kpi('Profit before ads', revenueProfit(ledger.profit_before_ads), revenueMargin(ledger.margin_before_ads) + ' margin', ''),
            kpi('Profit after ads', adsMoney(ledger.profit_after_ads, quality, revenueProfit), adsMargin(ledger.margin_after_ads, quality) + ' margin · ' + adsQualityLabel(quality), quality?.has_data ? (ledger.profit_after_ads < 0 ? 'is-danger' : 'is-success') : ''),
        ].join('');
        const notice = ledger.is_incomplete ? '<p class="an-revenue-daily-note" role="note"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> Data iklan atau komponen profit perlu diperiksa. Profit setelah iklan masih sementara. Periksa HPP, payout, dan retur.</p>' : '';
        const headers = ['Tanggal order', 'Fee marketplace cair', 'Net payout cair', 'Belum cair (estimasi)', 'Est. profit after ads'];
        const cells = (date, item, link) => [
            link ? `<button class="an-revenue-date-link" type="button" data-revenue-date="${esc(date)}" aria-label="Lihat breakdown ${esc(revenueDateLabel(date))}">${esc(revenueDateLabel(date))} <i class="bi bi-chevron-right" aria-hidden="true"></i></button>` : '<strong>Total</strong>',
            esc(revenueMarketplaceFee(item)), esc(revenueNetPayout(item)), esc(money(item.estimated_unsettled_payout)),
            `<strong class="${item.ads_data_quality?.has_data ? (item.profit_after_ads < 0 ? 'an-revenue-loss' : 'an-revenue-profit') : ''}">${esc(adsMoney(item.profit_after_ads, item.ads_data_quality, revenueProfit))}</strong><small class="an-revenue-cell-note">${esc(adsMargin(item.margin_after_ads, item.ads_data_quality))} · ${esc(adsQualityLabel(item.ads_data_quality))}</small>`,
        ];
        dailyTarget.innerHTML = notice + revenueTable(headers,
            rows.map(row => revenueRow(headers, cells(row.date, row.profit_ledger, true))),
            revenueRow(headers, cells('', ledger, false))) + '<p class="an-revenue-daily-note">Fee marketplace mencakup order cair dengan rincian tersedia. * menandai fee yang belum lengkap. Net payout sudah memperhitungkan potongan platform. Klik tanggal untuk breakdown profit.</p>';
        const selected = revenueSelectedDate ? rows.filter(row => row.date === revenueSelectedDate) : rows;
        const selectedLedger = revenueSelectedDate ? selected[0]?.profit_ledger : ledger;
        $('revenueProfitKpis').innerHTML = selectedLedger ? [
            kpi('Fee marketplace cair', revenueMarketplaceFee(selectedLedger), 'Fee tercatat pada order cair', ''),
            kpi('Net payout cair', revenueNetPayout(selectedLedger), 'Payout bersih tercatat', 'is-success'),
        ].join('') : '';
        $('revenueProfitCalculation').innerHTML = selectedLedger ? revenueCalculation(selectedLedger) : '';
        $('revenueProfitClearDate').hidden = !revenueSelectedDate;
        const profitHeaders = ['Tanggal', 'Net Sales', 'Fee marketplace cair', 'Net payout cair', 'COGS', 'Iklan', 'Profit before ads', 'Margin before', 'Profit after ads', 'Margin after'];
        const profitCells = (label, item) => [label, esc(money(item.net_sales)), esc(revenueMarketplaceFee(item)), esc(revenueNetPayout(item)), esc(money(item.cogs)), esc(adsMoney(item.ad_cost, item.ads_data_quality)) + `<small class="an-revenue-cell-note">${esc(adsQualityLabel(item.ads_data_quality))}</small>`, esc(revenueProfit(item.profit_before_ads)), esc(revenueMargin(item.margin_before_ads)), esc(adsMoney(item.profit_after_ads, item.ads_data_quality, revenueProfit)), esc(adsMargin(item.margin_after_ads, item.ads_data_quality))];
        $('revenueProfitTable').innerHTML = selected.length ? notice + revenueTable(profitHeaders,
            selected.map(row => revenueRow(profitHeaders, profitCells(esc(revenueDateLabel(row.date)), row.profit_ledger))),
            revenueSelectedDate ? '' : revenueRow(profitHeaders, profitCells('<strong>Total</strong>', ledger))) : stateMarkup('empty', 'Tanggal tidak tersedia');
        const returnHeaders = ['Tanggal order', 'Order retur', 'Refund tercatat', 'COGS perlu review'];
        const returnRows = rows.filter(row => row.profit_ledger.return_order_count > 0);
        const returnCells = (label, item) => [label, esc(Number(item.return_order_count).toLocaleString('id-ID')), esc(money(item.recorded_refund)), esc(money(item.return_cogs_pending_review))];
        $('revenueReturnsTable').innerHTML = returnRows.length ? revenueTable(returnHeaders,
            returnRows.map(row => revenueRow(returnHeaders, returnCells(esc(revenueDateLabel(row.date)), row.profit_ledger))),
            revenueRow(returnHeaders, returnCells('<strong>Total</strong>', ledger))) : stateMarkup('empty', 'Belum ada retur pada tanggal order ini');
    }
    $('revenueDailyTable').addEventListener('click', event => {
        const button = event.target.closest('[data-revenue-date]');
        if (!button) return;
        revenueSelectedDate = button.dataset.revenueDate;
        renderRevenueDaily();
        activateSubtab('profit', { scroll: true });
    });
    $('revenueProfitClearDate').addEventListener('click', () => { revenueSelectedDate = ''; renderRevenueDaily(); });
    $('revenueReturnCases').addEventListener('click', openReturnOrders);
