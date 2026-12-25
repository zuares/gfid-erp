<section class="an-sales-pane an-tab-pane is-hidden" data-an-pane="sales" aria-labelledby="analyticsSalesTitle">
    <div class="an-sales-head">
        <div>
            <div class="an-section-kicker"><span class="an-section-kicker-dot"></span>Sales performance</div>
            <div class="an-sales-title" id="analyticsSalesTitle">Penjualan marketplace</div>
            <div class="an-sales-sub">Ringkasan penjualan harian dari data analytics aktif, dengan pembanding periode yang sama.</div>
        </div>
        <div class="an-sales-period"><i class="bi bi-calendar3" aria-hidden="true"></i><span id="anSalesPeriod">Periode aktif</span></div>
    </div>

    <div class="an-hpp-audit-banner" id="anHppAuditBanner" hidden>
        <div><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <strong>HPP belum lengkap</strong> <span id="anHppAuditCount"></span></div>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="anHppAuditOpen">Lihat rincian HPP <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
    </div>
    <div class="an-sales-kpi-grid" role="region" aria-label="KPI penjualan" tabindex="0">
        <article class="an-sales-kpi an-sales-kpi--primary">
            <div class="an-sales-kpi-top"><span class="an-sales-kpi-label">Order &amp; terjual</span><span class="an-sales-kpi-icon"><i class="bi bi-bag-check" aria-hidden="true"></i></span></div>
            <div class="an-sales-kpi-value" id="anSalesOrders">—</div>
            <div class="an-sales-kpi-note" id="anSalesOrdersNote">Jumlah order dan unit terjual</div>
        </article>
        <article class="an-sales-kpi">
            <div class="an-sales-kpi-top"><span class="an-sales-kpi-label">Penjualan neto</span><span class="an-sales-kpi-icon"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i></span></div>
            <div class="an-sales-kpi-value" id="anSalesNetSales">—</div>
            <div class="an-sales-kpi-note" id="anSalesNetSalesNote">vs periode pembanding</div>
        </article>
        <article class="an-sales-kpi">
            <div class="an-sales-kpi-top"><span class="an-sales-kpi-label">Fee marketplace</span><span class="an-sales-kpi-icon"><i class="bi bi-receipt" aria-hidden="true"></i></span></div>
            <div class="an-sales-kpi-value" id="anSalesFee">—</div>
            <div class="an-sales-kpi-note" id="anSalesFeeNote">Estimasi fee marketplace</div>
        </article>
        <article class="an-sales-kpi">
            <div class="an-sales-kpi-top"><span class="an-sales-kpi-label">Fee afiliasi</span><span class="an-sales-kpi-icon"><i class="bi bi-people" aria-hidden="true"></i></span></div>
            <div class="an-sales-kpi-value" id="anSalesAffiliate">—</div>
            <div class="an-sales-kpi-note" id="anSalesAffiliateNote">Komisi afiliasi tercatat</div>
        </article>
        <article class="an-sales-kpi">
            <div class="an-sales-kpi-top"><span class="an-sales-kpi-label">Estimasi payout</span><span class="an-sales-kpi-icon"><i class="bi bi-wallet2" aria-hidden="true"></i></span></div>
            <div class="an-sales-kpi-value" id="anSalesPayout">—</div>
            <div class="an-sales-kpi-note" id="anSalesPayoutNote">Cair + estimasi belum cair</div>
        </article>
        <article class="an-sales-kpi an-sales-kpi--success">
            <div class="an-sales-kpi-top"><span class="an-sales-kpi-label">Estimasi gross profit</span><span class="an-sales-kpi-icon"><i class="bi bi-bar-chart" aria-hidden="true"></i></span></div>
            <div class="an-sales-kpi-value" id="anSalesGrossProfit">—</div>
            <div class="an-sales-kpi-note" id="anSalesGrossProfitNote">Payout − HPP</div>
        </article>
        <article class="an-sales-kpi an-sales-kpi--success">
            <div class="an-sales-kpi-top"><span class="an-sales-kpi-label">Estimasi net profit</span><span class="an-sales-kpi-icon"><i class="bi bi-bar-chart-line" aria-hidden="true"></i></span></div>
            <div class="an-sales-kpi-value" id="anSalesProfit">—</div>
            <div class="an-sales-kpi-note" id="anSalesProfitNote">Gross profit − iklan</div>
        </article>
        <article class="an-sales-kpi an-sales-kpi--warning">
            <div class="an-sales-kpi-top"><span class="an-sales-kpi-label">Return / refund</span><span class="an-sales-kpi-icon"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i></span></div>
            <div class="an-sales-kpi-value" id="anSalesRefund">—</div>
            <div class="an-sales-kpi-note" id="anSalesRefundNote">vs periode pembanding</div>
        </article>
    </div>

    <section class="an-sales-trend-section">
        <div class="an-sales-section-head">
            <div>
                <div class="an-section-kicker"><span class="an-section-kicker-dot"></span>Daily sales trend</div>
                <div class="an-sales-section-title">Tren penjualan</div>
                <div class="an-sales-section-sub">Omzet terverifikasi dan profit operasional dari baris harian analytics.</div>
            </div>
            <div class="an-sales-header-meta"><span class="an-sales-period" id="anSalesCompareLabel">vs periode pembanding</span></div>
        </div>
        <div class="an-sales-trend-body">
            <div class="an-sales-trend-summary" id="anSalesTrendSummary"><x-gf.state type="loading" title="Memuat ringkasan penjualan…" /></div>
            <div class="an-sales-trend-layout">
                <div class="an-sales-trend-panel">
                    <div class="an-sales-trend-toolbar"><span class="an-sales-trend-label">Penjualan harian</span><span class="an-sales-trend-total" id="anSalesTrendTotal">—</span></div>
                    <div class="an-sales-trend-chart" id="anSalesTrendChart"><x-gf.state type="loading" title="Memuat grafik…" /></div>
                    <div class="an-sales-trend-legend"><span><i></i>Periode aktif</span><span><i class="previous"></i>Periode pembanding</span></div>
                </div>
                <div class="an-sales-trend-insights" id="anSalesTrendInsights"><x-gf.state type="loading" title="Memuat insight…" /></div>
            </div>
        </div>
    </section>

    <section class="an-sales-table-section">
        <div class="an-sales-section-head">
            <div>
                <div class="an-sales-section-title">Rincian harian</div>
                <div class="an-sales-section-sub">Persentase Fee Marketplace, Afiliasi, Gross Profit, Iklan, dan Net Profit dihitung terhadap Net Sales.</div>
            </div>
        </div>
        <div class="an-table-wrap">
            <table class="an-table an-sales-table">
                <thead><tr><th scope="col">Tanggal</th><th scope="col">Pesanan</th><th scope="col">Terjual</th><th scope="col">Gross Sales</th><th scope="col">Net Sales</th><th scope="col">Net Pembeli</th><th scope="col">Fee Marketplace</th><th scope="col">Afiliasi</th><th scope="col">Est Revenue</th><th scope="col">COGS (HPP)</th><th scope="col">Gross Profit</th><th scope="col">Iklan</th><th scope="col">Net Profit</th></tr></thead>
                <tbody id="anSalesDailyBody"><tr><td colspan="13"><x-gf.state type="loading" title="Memuat rincian harian…" /></td></tr></tbody>
            </table>
        </div>
        <div class="an-sales-table-note" id="anSalesDailyNote"></div>
    </section>
</section>

<dialog id="anHppAuditDialog" class="an-hpp-audit-dialog" aria-labelledby="anHppAuditTitle">
    <div class="an-hpp-audit-head">
        <div>
            <h2 id="anHppAuditTitle">Audit HPP belum lengkap</h2>
            <p id="anHppAuditScope">Rincian mengikuti filter penjualan aktif.</p>
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="anHppAuditClose" aria-label="Tutup audit HPP"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>
    <div class="an-hpp-audit-body">
        <p class="an-hpp-audit-help" id="anHppAuditHelp">Periksa SKU dan HPP pada item yang terdampak. Profit masih berupa estimasi selama HPP belum lengkap.</p>
        <div class="an-table-wrap">
            <table class="an-table an-hpp-audit-table">
                <thead><tr><th>Order / tanggal</th><th>Toko</th><th>Produk / SKU</th><th>Qty</th><th>HPP / unit</th><th>Masalah</th><th>Tindakan</th></tr></thead>
                <tbody id="anHppAuditBody"></tbody>
            </table>
        </div>
    </div>
    <div class="an-hpp-audit-footer">
        <span id="anHppAuditPage" aria-live="polite"></span>
        <div><button type="button" class="btn btn-sm btn-outline-secondary" id="anHppAuditPrev">Sebelumnya</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="anHppAuditNext">Berikutnya</button></div>
    </div>
</dialog>
