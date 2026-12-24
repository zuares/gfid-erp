@push('head')
<style>
    .an-revenue-workspace [hidden] { display:none !important; }
    .an-revenue-overview-grid { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:var(--gf-space-card,16px); margin:1rem 0; }
    .an-revenue-stat { min-width:0; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:var(--gf-radius-card,16px); padding:1rem; background:var(--gf-color-surface,var(--card,#fff)); display:grid; gap:.35rem; align-content:start; }
    .an-revenue-stat-label { color:var(--gf-color-muted,#667085); font-size:.78rem; font-weight:650; }
    .an-revenue-stat strong { color:var(--gf-color-content,var(--text,#101828)); font-size:clamp(1rem,2vw,1.4rem); font-variant-numeric:tabular-nums; overflow-wrap:anywhere; }
    .an-revenue-stat small, .an-revenue-note { color:var(--gf-color-muted,#667085); font-size:.75rem; }
    .an-revenue-stat.is-paid { border-inline-start:3px solid var(--gf-color-success,#147a4b); }
    .an-revenue-stat.is-pending { border-inline-start:3px solid var(--gf-color-warning,#a16207); }
    .an-revenue-content { border:1px solid var(--gf-color-line,#e4e7ec); border-radius:var(--gf-radius-card,16px); background:var(--gf-color-surface,var(--card,#fff)); padding:1rem; min-width:0; }
    .an-revenue-content h3 { font-size:1rem; font-weight:750; margin:0 0 .3rem; }
    .an-revenue-daily-wrap { overflow-x:auto; margin-top:.75rem; }
    .an-revenue-daily-wrap .an-table { min-width:620px; }
    .an-revenue-date-button { border:0; background:transparent; color:var(--gf-color-brand-strong,#4142bb); font-weight:750; text-align:left; padding:.55rem .2rem; cursor:pointer; }
    .an-revenue-date-button:focus-visible, .an-revenue-content button:focus-visible, .an-revenue-content select:focus-visible { outline:2px solid var(--gf-color-brand,#5b5ce2); outline-offset:2px; }
    .an-revenue-pager { display:flex; gap:.6rem; align-items:center; justify-content:space-between; flex-wrap:wrap; margin-top:.8rem; }
    .an-revenue-breakdown { display:grid; gap:0; max-width:720px; margin-top:.8rem; }
    .an-revenue-breakdown-row { display:flex; justify-content:space-between; gap:1rem; align-items:baseline; padding:.7rem 0; border-bottom:1px solid var(--gf-color-line,#e4e7ec); }
    .an-revenue-breakdown-row strong { text-align:right; font-variant-numeric:tabular-nums; }
    .an-revenue-breakdown-row.is-total { font-weight:750; }
    .an-revenue-breakdown-row.is-detail { color:var(--gf-color-muted,#667085); font-size:.8rem; padding-inline-start:.75rem; }
    .an-revenue-breakdown-row.is-result { color:var(--gf-color-brand-strong,#4142bb); font-weight:750; }
    .an-revenue-negative { color:var(--gf-color-danger,#b42318) !important; }
    .an-revenue-case-links, .an-revenue-case-filters { display:flex; flex-wrap:wrap; gap:.5rem; margin:.75rem 0; }
    .an-revenue-case-links button { flex:1 1 150px; display:grid; gap:.2rem; text-align:left; padding:.7rem; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:var(--gf-radius-control,10px); background:var(--gf-color-surface,#fff); color:var(--gf-color-content,#101828); cursor:pointer; }
    .an-revenue-case-links button small { color:var(--gf-color-muted,#667085); }
    .an-revenue-case-filters button[aria-pressed="true"] { color:var(--gf-color-brand-strong,#4142bb); border-color:var(--gf-color-brand,#5b5ce2); }
    .an-revenue-case-links button:focus-visible, .an-revenue-case-filters button:focus-visible, #revenueCasesBody summary:focus-visible { outline:2px solid var(--gf-color-brand,#5b5ce2); outline-offset:2px; }
    #revenueCasesBody details { margin-top:.35rem; font-size:.75rem; }
    #revenueCasesBody summary { cursor:pointer; color:var(--gf-color-brand-strong,#4142bb); }
    @media(max-width:900px) { .an-revenue-overview-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
    @media(max-width:480px) {
        .an-revenue-overview-grid { gap:.5rem; }
        .an-revenue-stat, .an-revenue-content { padding:.7rem; }
        .an-revenue-daily-wrap .an-table { min-width:0; width:100%; }
        .an-revenue-daily-wrap thead { display:none; }
        .an-revenue-daily-wrap tbody tr { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.25rem; padding:.55rem 0; border-bottom:1px solid var(--gf-color-line,#e4e7ec); }
        .an-revenue-daily-wrap td { display:block; border:0; text-align:left !important; overflow-wrap:anywhere; }
        .an-revenue-daily-wrap td::before { display:block; content:attr(data-label); color:var(--gf-color-muted,#667085); font-size:.65rem; }
        .an-revenue-daily-wrap td:first-child { grid-column:1/-1; }
    }
</style>
@endpush
<section class="an-revenue-workspace an-tab-pane is-hidden" data-an-pane="revenue" role="tabpanel" tabindex="-1" aria-labelledby="revenueWorkspaceTitle">
    <div class="an-revenue-head">
        <div class="an-revenue-head-copy">
            <span class="an-revenue-head-icon" aria-hidden="true"><i class="bi bi-wallet2"></i></span>
            <div>
                <div class="an-enterprise-title" id="revenueWorkspaceTitle">Penjualan &amp; Dana Cair</div>
                <div class="an-enterprise-sub">Pantau penjualan, dana cair, dan estimasi keuntungan.</div>
            </div>
        </div>
        <span class="an-revenue-period"><i class="bi bi-calendar3" aria-hidden="true"></i><span id="revenueWorkspacePeriod">Periode aktif</span></span>
    </div>
    <div class="an-revenue-overview-grid" id="revenueOverviewCards" aria-live="polite"></div>
    <p class="an-revenue-note" id="revenueQualityNote" role="status"></p>
    <div class="an-revenue-case-links" id="revenueCaseLinks" aria-live="polite"></div>
    <section class="an-revenue-content" data-revenue-panel="daily" aria-label="Ringkasan harian">
        <h3>Ringkasan harian</h3>
        <p class="an-revenue-note">Berdasarkan tanggal order. Pilih tanggal untuk melihat rincian profit.</p>
        <div class="an-revenue-daily-wrap">
            <table class="an-table">
                <thead><tr><th>Tanggal order</th><th>Penjualan bersih</th><th>Sudah cair</th><th>Est. belum cair</th><th>Est. profit</th></tr></thead>
                <tbody id="revenueDailyBody"><tr><td colspan="5">Memuat ringkasan…</td></tr></tbody>
            </table>
        </div>
        <div class="an-revenue-pager"><small class="an-revenue-note" id="revenueDailyPageNote" aria-live="polite"></small><div><button class="an-btn" type="button" id="revenueDailyPrev">Sebelumnya</button> <button class="an-btn" type="button" id="revenueDailyNext">Berikutnya</button></div></div>
    </section>
    <section class="an-revenue-content" data-revenue-panel="profit" hidden aria-label="Rincian profit">
        <h3>Rincian profit</h3>
        <label class="an-revenue-note" for="revenueProfitDate">Periode rincian</label>
        <select class="an-btn" id="revenueProfitDate"><option value="">Seluruh periode</option></select>
        <div class="an-revenue-breakdown" id="revenueProfitBreakdown"></div>
        <p class="an-revenue-note" id="revenueProfitNote"></p>
    </section>
    <div data-revenue-panel="orders" hidden>
    <span id="revenueOrdersSubtitle" hidden></span>
    <div class="an-revenue-panel" id="revenueOrdersPanel" role="tabpanel" tabindex="-1" aria-labelledby="revenueOrdersTabs">
        <div class="an-modal-tabs an-revenue-tabs" id="revenueOrdersTabs" role="tablist" aria-label="Filter status omzet dan pencairan">
            <button class="an-modal-tab active" type="button" role="tab" aria-selected="true" aria-controls="revenueOrdersPanel" tabindex="0" data-revenue-settlement="all"><span class="an-revenue-tab-label"><i class="bi bi-grid-1x2" aria-hidden="true"></i><span>Pesanan</span></span><small data-revenue-tab-kpi>—</small></button>
            <button class="an-modal-tab" type="button" role="tab" aria-selected="false" aria-controls="revenueOrdersPanel" tabindex="-1" data-revenue-settlement="settled"><span class="an-revenue-tab-label"><i class="bi bi-check2-circle" aria-hidden="true"></i><span>Sudah cair</span></span><small data-revenue-tab-kpi>—</small></button>
            <button class="an-modal-tab" type="button" role="tab" aria-selected="false" aria-controls="revenueOrdersPanel" tabindex="-1" data-revenue-settlement="shipped"><span class="an-revenue-tab-label"><i class="bi bi-truck" aria-hidden="true"></i><span>Masih dikirim</span></span><small data-revenue-tab-kpi>—</small></button>
            <button class="an-modal-tab" type="button" role="tab" aria-selected="false" aria-controls="revenueOrdersPanel" tabindex="-1" data-revenue-settlement="warehouse"><span class="an-revenue-tab-label"><i class="bi bi-box-seam" aria-hidden="true"></i><span>Disimpan di Gudang Shopee</span></span><small data-revenue-tab-kpi>—</small></button>
            <button class="an-modal-tab" type="button" role="tab" aria-selected="false" aria-controls="revenueOrdersPanel" tabindex="-1" data-revenue-settlement="confirm"><span class="an-revenue-tab-label"><i class="bi bi-hourglass-split" aria-hidden="true"></i><span>Menunggu konfirmasi</span></span><small data-revenue-tab-kpi>—</small></button>
            <button class="an-modal-tab" type="button" role="tab" aria-selected="false" aria-controls="revenueOrdersPanel" tabindex="-1" data-revenue-settlement="cancelled"><span class="an-revenue-tab-label"><i class="bi bi-x-circle" aria-hidden="true"></i><span>Dibatalkan</span></span><small data-revenue-tab-kpi>—</small></button>
            <button class="an-modal-tab" type="button" role="tab" aria-selected="false" aria-controls="revenueOrdersPanel" tabindex="-1" data-revenue-settlement="return_refund"><span class="an-revenue-tab-label"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i><span>Return / Refund</span></span><small data-revenue-tab-kpi>—</small></button>
            <button class="an-modal-tab" type="button" role="tab" aria-selected="false" aria-controls="revenueOrdersPanel" tabindex="-1" data-revenue-settlement="unsettled"><span class="an-revenue-tab-label"><i class="bi bi-clock-history" aria-hidden="true"></i><span>Dana belum cair</span></span><small data-revenue-tab-kpi>—</small></button>
        </div>
        <section class="an-revenue-section" aria-label="Ringkasan omzet dan biaya">
            <div class="an-modal-summary an-revenue-summary ds-grid ds-grid-4" id="revenueOrdersSummary"><x-gf.state type="loading" title="Memuat ringkasan…" /></div>
        </section>
        <section class="an-revenue-section an-revenue-detail-section" aria-label="Detail transaksi per order">
            <div class="an-modal-body an-revenue-body" id="revenueOrdersBody" aria-live="polite"><x-gf.state type="loading" title="Memuat data omzet…" /></div>
        </section>
        <div class="an-modal-foot"><button class="an-btn" id="revenueOrdersPrev" type="button" aria-label="Halaman sebelumnya">‹ Sebelumnya</button><div class="an-modal-pagination" aria-live="polite"><div><strong class="an-modal-page" id="revenueOrdersPage">—</strong><small class="an-modal-page-meta" id="revenueOrdersPageMeta">—</small></div></div><button class="an-btn" id="revenueOrdersNext" type="button" aria-label="Halaman berikutnya">Berikutnya ›</button></div>
    </div>
    </div>
    <section class="an-revenue-content" data-revenue-panel="cases" hidden aria-label="Kasus pengiriman dan retur">
        <h3 id="revenueCasesTitle">Retur &amp; Kendala</h3>
        <p class="an-revenue-note">Kasus dapat memiliki lebih dari satu jenis. Refund tercatat berasal dari settlement finance. Nilai kasus belum tentu kerugian aktual.</p>
        <div class="an-revenue-case-filters" role="group" aria-label="Filter jenis kasus">
            <button type="button" class="an-btn" data-revenue-case-filter="all" aria-pressed="true">Semua</button>
            <button type="button" class="an-btn" data-revenue-case-filter="failed" aria-pressed="false">Pengiriman gagal</button>
            <button type="button" class="an-btn" data-revenue-case-filter="return" aria-pressed="false">Retur</button>
            <button type="button" class="an-btn" data-revenue-case-filter="refund" aria-pressed="false">Refund</button>
        </div>
        <div class="an-modal-body" id="revenueCasesBody" aria-live="polite"></div>
        <div class="an-revenue-pager">
            <small class="an-revenue-note" id="revenueCasesPage" aria-live="polite"></small>
            <div><button class="an-btn" type="button" id="revenueCasesPrev">Sebelumnya</button> <button class="an-btn" type="button" id="revenueCasesNext">Berikutnya</button></div>
        </div>
    </section>
</section>
