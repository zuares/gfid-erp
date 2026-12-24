<div class="an-revenue-views">
    <section data-revenue-pane="daily" aria-label="Ringkasan harian revenue">
        <div id="revenueDailyKpis" class="an-revenue-daily-kpis" aria-live="polite"></div>
        <div class="an-revenue-daily-head">
            <div><h3>Ringkasan harian</h3><p>Kelompok tanggal order. Pencairan dapat terjadi pada hari berikutnya.</p></div>
        </div>
        <div id="revenueDailyTable" aria-live="polite"><x-gf.state type="loading" title="Memuat ringkasan harian…" /></div>
    </section>
    <section data-revenue-pane="profit" aria-label="Breakdown profit" hidden>
        <div class="an-revenue-daily-head">
            <div><h3>Breakdown profit</h3><p>Net payout cair sudah memperhitungkan potongan platform. Margin menggunakan Net Sales.</p></div>
            <button class="an-btn" type="button" id="revenueProfitClearDate" hidden>Tampilkan semua tanggal</button>
        </div>
        <div id="revenueProfitKpis" class="an-revenue-daily-kpis an-revenue-profit-kpis" aria-live="polite"></div>
        <div id="revenueProfitCalculation" class="an-profit-calculation" aria-live="polite"></div>
        <div id="revenueProfitTable" aria-live="polite"></div>
    </section>
    <section data-revenue-pane="returns" aria-label="Retur dan refund" hidden>
        <div class="an-revenue-daily-head">
            <div><h3>Return &amp; Refund</h3><p>Ringkasan berdasarkan tanggal order. COGS retur menunggu verifikasi kondisi stok. Daftar kasus memakai tanggal kejadian retur.</p></div>
            <button class="an-btn" type="button" id="revenueReturnCases">Lihat kasus retur</button>
        </div>
        <div id="revenueReturnsTable" aria-live="polite"></div>
    </section>
</div>
