    function renderProfitability(current, state = 'loading') {
        const grid = $('monthlyProfitability');
        const note = $('monthlyProfitQuality');
        if (!grid || !note) return;
        if (!current?.profit_ledger) {
            grid.innerHTML = '<p class="an-enterprise-sub" role="status">' +
                (state === 'error' || current ? 'Profitabilitas belum dapat dimuat. Gunakan Muat ulang untuk mencoba lagi.' : 'Memuat profitabilitas…') + '</p>';
            note.textContent = '';
            return;
        }
        const ledger = current.profit_ledger;
        const ads = current.ads_data_quality;
        const formatRate = value => value == null ? '—' : Number(value).toLocaleString('id-ID', {maximumFractionDigits:1}) + '%';
        const amount = value => value == null ? '—' : money(value);
        const metrics = [
            ['COGS / HPP', amount(ledger.cogs), 'Harga pokok barang', 'bi-box-seam'],
            ['Gross profit', amount(ledger.profit_before_ads), 'Payout estimasi − COGS', 'bi-cash-coin'],
            ['Margin before ads', formatRate(ledger.margin_before_ads), 'Gross profit ÷ penjualan neto', 'bi-percent'],
            ['Ads / iklan', amount(ads?.has_data ? ledger.ad_cost : null), 'Biaya iklan periode', 'bi-megaphone'],
            ['Profit setelah iklan', amount(ads?.has_data ? ledger.profit_after_ads : null), 'Gross profit − iklan', 'bi-graph-up'],
            ['Margin after ads', formatRate(ads?.has_data ? ledger.margin_after_ads : null), 'Profit setelah iklan ÷ penjualan neto', 'bi-percent'],
        ];
        grid.innerHTML = metrics.map(([label,value,description,icon]) =>
            '<article class="an-pulse"><div class="an-pulse-label"><i class="bi ' + icon + ' me-1" aria-hidden="true"></i>' + label +
            '</div><div class="an-pulse-value">' + value + '</div><div class="an-pulse-note">' + description + '</div></article>'
        ).join('');
        note.textContent = ledger.is_incomplete || !ads?.is_complete
            ? 'Angka profit bersifat sementara. Sebagian data ledger atau iklan belum lengkap.'
            : 'Margin menggunakan penjualan neto ledger sebagai dasar.';
    }
