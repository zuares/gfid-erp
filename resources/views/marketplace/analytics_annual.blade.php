@extends('layouts.app')
@section('title', 'Marketplace • Laporan Tahunan')
@include('marketplace._shared')

@section('content')
@php
    $today = now();
@endphp
<div class="dash py-3">
    <div class="page-wrap ads-shell an-page annual-report">
        <header class="an-hero">
            <div class="an-hero-copy">
                <div class="an-hero-heading">
                    <span class="an-hero-mark" aria-hidden="true"><i class="bi bi-bar-chart-line"></i></span>
                    <div>
                        <div class="an-hero-eyebrow"><span class="an-hero-eyebrow-dot"></span>Marketplace analytics</div>
                        <h1 class="an-hero-title">Performance Analytics</h1>
                        <p class="an-hero-sub">Omzet, payout, fee, dan operasional.</p>
                    </div>
                </div>
            </div>
            <div class="an-hero-meta"><span class="an-hero-chip"><i class="bi bi-calendar3" aria-hidden="true"></i>Tahunan</span></div>
        </header>
        <div class="an-hero-controls">
        <div class="an-filter-intro">
            <span class="an-filter-icon"><i class="bi bi-sliders2" aria-hidden="true"></i></span>
            <div><strong>Filter laporan</strong><small>Atur platform, toko, dan periode.</small></div>
        </div>
        <form class="an-filter-fields annual-filters" method="GET" action="{{ route('marketplace.analytics') }}">
            <input type="hidden" name="report" value="annual">
            <input type="hidden" name="year" value="{{ $year }}">
            <x-gf.select-field name="platform" id="annualPlatform" label="Platform" icon="bi-shop" wrapper-class="an-field">
                <option value="">Semua platform</option>
                <option value="shopee" @selected(($scope['platform'] ?? '') === 'shopee')>Shopee</option>
                <option value="tiktok" @selected(($scope['platform'] ?? '') === 'tiktok')>TikTok Shop</option>
            </x-gf.select-field>
            <x-gf.select-field name="store_id" id="annualStore" label="Filter toko" icon="bi-shop-window" wrapper-class="an-field">
                <option value="">Semua toko</option>
                @foreach($stores as $store)
                    @php
                        $code = strtolower($store->channel->code ?? '');
                        $platform = in_array($code, ['shopee', 'shp'], true) ? 'shopee' : (in_array($code, ['tiktok', 'ttk', 'tkt', 'tt'], true) ? 'tiktok' : '');
                    @endphp
                    @if($platform && (empty($scope['platform']) || $scope['platform'] === $platform))
                        <option value="{{ $store->id }}" @selected((string) ($scope['store_id'] ?? '') === (string) $store->id)>{{ $store->name }}</option>
                    @endif
                @endforeach
            </x-gf.select-field>
            @include('marketplace.partials._analytics_period_picker', ['annualActive' => true, 'annualYear' => $year])
            <button class="an-btn an-btn-dark ds-btn ds-btn-primary" type="submit"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Terapkan filter</button>
        </form>
        </div>
        <section aria-labelledby="annualSummaryTitle">
            <div class="annual-section-head">
                <h2 id="annualSummaryTitle">Ringkasan tahun {{ $year }}</h2>
            </div>
            <p class="annual-note">Tahun berjalan dihitung sampai {{ $today->translatedFormat('j F Y') }}. Payout dan fee marketplace + affiliate memakai data pencairan tercatat.</p>
            <div class="an-pulse-grid annual-kpis" id="annualKpis" aria-live="polite"></div>
        </section>
        <section aria-labelledby="annualCostTitle">
            <div class="annual-section-head">
                <h2 id="annualCostTitle">Biaya &amp; profitabilitas</h2>
                <button type="button" class="an-btn" id="annualProfitLoad" disabled><i class="bi bi-calculator" aria-hidden="true"></i> Muat rincian biaya &amp; laba</button>
            </div>
            <p class="annual-note" id="annualCostHint">COGS, iklan, dan margin dihitung dari ledger periode terpilih.</p>
            <p class="annual-note" id="annualProfitStatus" role="status"></p>
            <div class="an-pulse-grid annual-cost-kpis an-profitability-grid" id="annualCostKpis"></div>
        </section>
        <section class="an-enterprise-card annual-panel" aria-labelledby="annualChartTitle">
            <div class="an-enterprise-head annual-panel-head">
                <div><div class="an-section-kicker"><span class="an-section-kicker-dot"></span>Performance trend</div><div class="an-enterprise-title" id="annualChartTitle">Tren bulanan</div></div>
                <div class="annual-chart-controls">
                    <label for="annualMetric">Metrik</label>
                    <select id="annualMetric" class="form-select">
                        <option value="gmv">Omzet</option><option value="orders">Order</option>
                        <option value="payout">Payout</option><option value="fees">Fee</option><option id="annualChartProfitOption" value="profit" disabled>Profit setelah iklan</option>
                    </select>
                    <label class="annual-check"><input type="checkbox" id="annualCompare" checked> Tahun lalu</label>
                </div>
            </div>
            <div class="an-enterprise-body">
            <div class="annual-legend"><span><i></i> {{ $year }}</span><span id="annualPreviousLegend"><i></i> {{ $year - 1 }}</span></div>
            <div id="annualChart" class="annual-chart" role="img" aria-label="Grafik tren bulanan"></div>
            <p class="annual-note annual-mobile-hint">Geser grafik untuk melihat semua bulan.</p>
            </div>
        </section>
        <section class="an-enterprise-card annual-panel" aria-labelledby="annualTableTitle">
            <div class="an-enterprise-head annual-panel-head">
                <div><div class="an-section-kicker"><span class="an-section-kicker-dot"></span>Monthly ledger</div><div class="an-enterprise-title" id="annualTableTitle">Rincian bulanan</div><p class="annual-note">Pilih bulan untuk melihat rincian per tanggal. Fee memakai omzet sebagai dasar persentase. COGS, iklan, dan profit memakai penjualan neto ledger.</p><p class="annual-note" id="annualProgress" role="status">Menyiapkan laporan…</p></div>
                <form method="POST" action="{{ route('marketplace.analytics.annual-export') }}" id="annualExport">
                    @csrf
                    <input type="hidden" name="year" value="{{ $year }}">
                    <input type="hidden" name="rows" id="annualExportRows">
                    <button class="ds-btn ds-btn-primary" id="annualExportButton" disabled><i class="bi bi-download" aria-hidden="true"></i> Export Excel</button>
                </form>
            </div>
            <div class="an-enterprise-body">
            <button type="button" class="ds-btn" id="annualRetry" hidden>Coba lagi</button>
            <div class="an-table-wrap annual-table-scroll">
                <table class="an-table annual-table annual-month-table">
                    <thead><tr><th scope="col">Bulan</th><th scope="col">Order</th><th scope="col">Terjual</th><th scope="col">Omzet</th><th scope="col">Payout</th><th scope="col">Fee (Rp / %)</th><th scope="col">COGS (Rp / %)</th><th scope="col">Gross profit (Rp / %)</th><th scope="col">Iklan (Rp / %)</th><th scope="col">Profit (Rp / %)</th><th scope="col">MoM</th><th scope="col">YoY</th></tr></thead>
                    <tbody id="annualRows"></tbody>
                    <tfoot id="annualTotals"></tfoot>
                </table>
            </div>

            <p class="annual-note">MoM membandingkan bulan sebelumnya. YoY membandingkan tahun sebelumnya. Bulan berjalan memakai rentang tanggal setara.</p>
            </div>
        </section>
    </div>
</div>
@endsection

@push('head')
@include('dashboard.partials._styles')
<style>
    @include('marketplace.partials._analytics_header_styles')
    @include('marketplace.partials._analytics_select_styles')
    @include('marketplace.partials._analytics_kpi_styles')
    .annual-report { display:grid; grid-template-columns:minmax(0,1fr); gap:var(--gf-space-card,16px); }
    .annual-report > * { min-width:0; }
    .annual-report .an-hero { margin:0; display:flex; justify-content:space-between; gap:1rem; }
    .annual-report .an-filter-fields { grid-template-columns:repeat(3,minmax(0,1fr)) auto; }
    .annual-report .an-btn { min-height:44px; padding:.5rem .85rem; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:10px; color:var(--gf-color-content,#101828); background:var(--gf-color-surface,#fff); font:inherit; font-size:.75rem; font-weight:700; cursor:pointer; }
    .annual-report .an-btn-dark { color:#fff; background:var(--gf-color-brand,#5b5ce2); }
    .annual-report .an-btn:disabled { opacity:.6; cursor:wait; }
    .annual-section-head, .annual-panel-head, .annual-chart-controls, .annual-legend { display:flex; align-items:center; gap:.7rem; flex-wrap:wrap; }
    .annual-section-head, .annual-panel-head { justify-content:space-between; }
    .annual-report h2 { font-size:1.05rem; font-weight:800; margin:0; }
    .annual-note { color:var(--gf-color-muted,#667085); font-size:.75rem; margin:.35rem 0; }
    .annual-kpis, .annual-cost-kpis { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:.65rem; margin-top:.75rem; }
    .annual-kpis .ds-comparison-kpi-main, .annual-cost-kpis .ds-comparison-kpi-main { display:flex; justify-content:space-between; gap:.4rem; }
    .annual-report .ds-comparison-kpi-icon { display:grid; place-items:center; }
    .annual-report .ds-comparison-kpi-main strong { overflow-wrap:anywhere; }
    .annual-report .ds-comparison-kpi-row, .annual-report .ds-comparison-kpi-result { display:flex; align-items:center; justify-content:space-between; gap:.3rem; flex-wrap:wrap; }
    .annual-report .ds-comparison-kpi-row small { display:block; }
    .annual-report .ds-comparison-kpi-change { padding:.15rem .3rem; border-radius:6px; }
    .annual-report .an-enterprise-card { min-width:0; overflow:hidden; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:14px; background:var(--gf-color-surface,#fff); box-shadow:var(--gf-shadow-sm,0 1px 2px #0001); }
    .annual-report .an-enterprise-head { padding:.8rem .95rem; border-bottom:1px solid var(--gf-color-line,#e4e7ec); }
    .annual-report .an-enterprise-title { font-size:.9rem; font-weight:800; }
    .annual-report .an-enterprise-body { padding:.85rem .95rem; }
    .annual-report .an-section-kicker { display:flex; align-items:center; gap:.35rem; color:var(--gf-color-brand-strong,#4142bb); font-size:.6rem; font-weight:800; letter-spacing:.08em; text-transform:uppercase; }
    .annual-report .an-section-kicker-dot { width:6px; height:6px; border-radius:50%; background:var(--gf-color-accent,#13b8c4); }
    .annual-chart-controls select { width:auto; min-height:36px; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:9px; padding:.35rem .55rem; color:var(--gf-color-content,#101828); background:var(--gf-color-surface,#fff); }
    .annual-check { display:flex; align-items:center; gap:.3rem; font-size:.75rem; }
    .annual-legend { font-size:.75rem; color:var(--gf-color-muted,#667085); }
    .annual-legend i { display:inline-block; width:10px; height:10px; background:#5b5ce2; border-radius:3px; }
    #annualPreviousLegend i { background:#a5b4fc; }
    .annual-chart { display:grid; width:100%; min-width:0; grid-template-columns:repeat(12,minmax(32px,1fr)); gap:.4rem; overflow-x:auto; padding:.5rem 0; }
    .annual-bar-group { display:grid; grid-template-rows:150px auto; gap:.35rem; text-align:center; font-size:.73rem; }
    .annual-bars { position:relative; display:flex; justify-content:center; }
    .annual-bars::after { content:''; position:absolute; bottom:var(--zero-line,0%); width:100%; border-top:1px solid var(--gf-color-line,#e4e7ec); }
    .annual-bar { position:absolute; width:min(20px,35%); background:#5b5ce2; border-radius:5px 5px 0 0; }
    .annual-bar.previous { background:#a5b4fc; }
    .annual-table-scroll { overflow-x:auto; container-type:inline-size; }
    .annual-report .annual-table { width:100%; border-collapse:collapse; margin:0; white-space:nowrap; font-family:inherit; font-variant-numeric:tabular-nums; }
    .annual-report .annual-table :is(th,td) { padding:.7rem .65rem; border-bottom:1px solid var(--gf-color-line,#e4e7ec); text-align:right; line-height:1.45; }
    .annual-report .annual-table :is(th,td):first-child { text-align:left; }
    .annual-report .annual-table thead th { background:var(--gf-color-surface-muted,#f2f4f7); color:var(--gf-color-muted,#667085); font-size:.75rem; font-weight:650; }
    .annual-report .annual-table tbody :is(th,td), .annual-report .annual-table tfoot :is(th,td) { color:var(--gf-color-content,#101828); font-size:.85rem; font-weight:550; }
    .annual-report .annual-table tfoot :is(th,td) { font-weight:750; }
    .annual-cell-value { font-variant-numeric:tabular-nums; }
    .annual-cell-status { display:block; color:var(--gf-color-muted,#667085); font-size:.68rem; font-weight:500; }
    .annual-cell-label { display:none; }
    .annual-cell-rate { display:block; color:var(--gf-color-muted,#667085); font-size:.68rem; font-weight:500; }
    @container (min-width: 761px) {
        .annual-month-table > thead > tr > th:first-child,
        .annual-month-table > tbody > tr:not(.annual-detail-row) > th:first-child,
        .annual-month-table > tfoot > tr > th:first-child {
            position:sticky; left:0; z-index:1; background:var(--gf-color-surface,#fff);
        }
    }
    .annual-month-toggle { display:inline-flex; align-items:center; gap:.4rem; min-height:36px; padding:.25rem .4rem; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:8px; background:var(--gf-color-surface,#fff); color:var(--gf-color-brand-strong,#4142bb); font:inherit; font-weight:750; cursor:pointer; }
    .annual-month-toggle[aria-expanded="true"] i { transform:rotate(180deg); }
    .annual-table .annual-detail-row > td { padding:0; white-space:normal; background:var(--gf-color-surface-muted,#f8fafc); }
    .annual-detail-panel { position:sticky; left:0; width:min(100%,calc(100vw - 3rem)); width:min(100%,100cqw); padding:1rem; }
    .annual-detail-head { display:flex; justify-content:space-between; align-items:center; gap:.6rem; flex-wrap:wrap; }
    .annual-detail-head strong { font-size:.9rem; }
    .annual-detail-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(145px,100%),1fr)); gap:.5rem; margin-top:.7rem; }
    .annual-detail-metric { display:grid; align-content:start; gap:.2rem; padding:.65rem; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:9px; background:var(--gf-color-surface,#fff); }
    .annual-detail-metric span, .annual-detail-metric small { color:var(--gf-color-muted,#667085); font-size:.7rem; }
    .annual-detail-metric strong { font-size:.9rem; overflow-wrap:anywhere; }
    .annual-daily-wrap { overflow-x:auto; margin-top:.75rem; }
    .annual-daily-table .annual-cell-label { display:none; }
    .annual-report .annual-daily-table tbody th { font-weight:700; }
    @media(max-width:760px) {
        .annual-daily-table, .annual-daily-table tbody { display:block; width:100%; }
        .annual-daily-table thead { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); }
        .annual-daily-table tbody tr { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:.25rem .6rem; padding:.65rem; margin-bottom:.5rem; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:10px; background:var(--gf-color-surface,#fff); }
        .annual-daily-table tbody th { grid-column:1 / -1; }
        .annual-report .annual-daily-table tbody :is(th,td) { display:block; padding:.2rem; border:0; text-align:left; white-space:normal; overflow-wrap:anywhere; }
        .annual-daily-table .annual-cell-label { display:block; font-size:.68rem; color:var(--gf-color-muted,#667085); }
    }
    .annual-positive { color:var(--gf-color-success,#15803d); } .annual-negative { color:var(--gf-color-danger,#b42318); }
    .annual-report [hidden], .annual-mobile-hint { display:none !important; }
    .annual-report :focus-visible { outline:2px solid var(--gf-color-brand,#5b5ce2); outline-offset:2px; }
    @media(max-width:1120px) { .annual-report .an-hero-controls { grid-template-columns:1fr; } .annual-kpis, .annual-cost-kpis { grid-template-columns:repeat(3,minmax(0,1fr)); } }
    @media(max-width:760px) {
        .annual-report .an-filter-fields, .annual-kpis, .annual-cost-kpis { grid-template-columns:repeat(2,minmax(0,1fr)); }
        .annual-report .an-filter-fields .an-btn { width:100%; }
        .annual-chart { grid-template-columns:repeat(12,minmax(35px,1fr)); }
        .annual-mobile-hint { display:block !important; }
        .annual-month-toggle { min-height:44px; }
    }
    @container (max-width: 760px) {
        .annual-month-table, .annual-month-table > tbody, .annual-month-table > tfoot { display:block; width:100%; }
        .annual-month-table > thead { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); }
        .annual-month-table > tbody > tr:not(.annual-detail-row), .annual-month-table > tfoot > tr {
            display:grid;
            grid-template-columns:repeat(2,minmax(0,1fr));
            gap:.45rem .7rem;
            padding:.75rem;
            margin-bottom:.55rem;
            border:1px solid var(--gf-color-line,#e4e7ec);
            border-radius:var(--gf-radius-control,10px);
            background:var(--gf-color-surface,#fff);
        }
        .annual-month-table > tbody > tr > th, .annual-month-table > tfoot > tr > th { grid-column:1 / -1; }
        .annual-report .annual-month-table > tbody > tr > th, .annual-report .annual-month-table > tbody > tr > td,
        .annual-report .annual-month-table > tfoot > tr > th, .annual-report .annual-month-table > tfoot > tr > td {
            padding:0;
            border:0;
            min-width:0;
            text-align:left;
            white-space:normal;
            overflow-wrap:anywhere;
        }
        .annual-month-table > tbody > tr > td > .annual-cell-label, .annual-month-table > tfoot > tr > td > .annual-cell-label { display:block; color:var(--gf-color-muted,#667085); font-size:.68rem; font-weight:500; }
        .annual-month-table .annual-detail-row, .annual-month-table .annual-detail-row > td { display:block; width:100%; }
        .annual-month-table .annual-detail-row > td { margin-bottom:.55rem; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:var(--gf-radius-control,10px); }
        .annual-month-table .annual-detail-panel { position:static; width:100%; padding:.75rem; }
    }
    @include('marketplace.partials._analytics_layout_styles')
</style>
@endpush

@push('scripts')
<script>
(() => {
    const el = id => document.getElementById(id);
    const year = @json($year);
    const scope = @json($scope);
    const months = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
    const rows = Array.from({length:12}, (_, i) => ({month:i+1, status:'loading'}));
    const number = v => Number(v || 0).toLocaleString('id-ID', {maximumFractionDigits:0});
    const money = v => 'Rp' + number(v);
    const compactMoney = v => 'Rp' + Number(v || 0).toLocaleString('id-ID', {notation:'compact',maximumFractionDigits:2});
    const growth = (v, base) => base == null || Number(base) === 0 ? null : (Number(v)-Number(base))/Math.abs(Number(base))*100;
    const percent = v => v == null ? '—' : (v > 0 ? '+' : '') + v.toLocaleString('id-ID',{maximumFractionDigits:1}) + '%';
    const growthCell = v => '<span class="' + (v == null || v === 0 ? '' : v > 0 ? 'annual-positive' : 'annual-negative') + '">' + percent(v) + '</span>';
    const monthCell = (label, value) => '<td><span class="annual-cell-label">' + label + '</span><span class="annual-cell-value">' + value + '</span></td>';
    const metricLabels = {gmv:'Total omzet', orders:'Total order', payout:'Total payout', fees:'Total fee', profit:'Profit setelah iklan'};
    const icons = {gmv:'bi-graph-up-arrow', orders:'bi-bag', payout:'bi-cash-stack', fees:'bi-receipt', profit:'bi-bar-chart'};
    const costLabels = {cogs:'COGS / HPP', gross_profit:'Gross profit', margin_before_ads:'Margin before ads', ads:'Ads / iklan', profit:'Profit setelah iklan', margin_after_ads:'Margin after ads'};
    const costIcons = {cogs:'bi-box-seam', gross_profit:'bi-cash-coin', margin_before_ads:'bi-percent', ads:'bi-megaphone', profit:'bi-graph-up', margin_after_ads:'bi-percent'};
    let profitState = 'idle';
    let currentFinancials = null, previousFinancials = null;
    let openMonth = null;
    const monthDetails = new Map();
    const escapeHtml = value => String(value).replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
    const ready = () => rows.every(r => ['complete','partial','future'].includes(r.status));
    const ratio = (value, base) => Number(base) > 0 ? Number(value) / Number(base) * 100 : null;
    const rate = v => v == null ? '—' : Number(v).toLocaleString('id-ID',{maximumFractionDigits:1}) + '%';
    function kpi(label, value, icon, description, comparison = '') {
        return '<article class="ds-comparison-kpi an-kpi"><div class="ds-comparison-kpi-main"><div>' +
            '<span class="ds-comparison-kpi-label">' + label + '</span><strong>' + value + '</strong>' +
            '<span class="ds-comparison-kpi-description">' + description + '</span></div>' +
            '<span class="ds-comparison-kpi-icon" aria-hidden="true"><i class="bi ' + icon + '"></i></span></div>' +
            (comparison ? '<div class="ds-comparison-kpi-comparisons"><div class="ds-comparison-kpi-row">' + comparison + '</div></div>' : '') + '</article>';
    }
    function financialTotals(months) {
        const t = {net_sales:0,cogs:0,gross_profit:0,ads:0,profit:0,incomplete:false};
        Object.values(months || {}).forEach(m => {
            ['net_sales','cogs','gross_profit','ads','profit'].forEach(k => t[k] += Number(m[k] || 0));
            t.incomplete = t.incomplete || m.incomplete;
        });
        return t;
    }
    function financialValues(m) {
        return {...m, margin_before_ads:ratio(m.gross_profit,m.net_sales), margin_after_ads:ratio(m.profit,m.net_sales)};
    }
    function renderFinancials() {
        const loaded = profitState === 'ready';
        el('annualCostKpis').hidden = !loaded;
        el('annualCostHint').hidden = loaded;
        if (!loaded) return;
        const total = loaded ? financialValues(financialTotals(currentFinancials)) : null;
        const previous = previousFinancials ? financialValues(financialTotals(previousFinancials)) : null;
        el('annualCostKpis').innerHTML = Object.entries(costLabels).map(([key,label]) => {
            const isRate = key.startsWith('margin_');
            const value = !total ? '—' : isRate ? rate(total[key]) : compactMoney(total[key]);
            const description = !loaded ? 'Muat rincian biaya &amp; laba' : isRate ? 'Dari penjualan neto ledger' :
                (key === 'cogs' || key === 'ads') ? rate(ratio(total[key],total.net_sales)) + ' dari penjualan neto' : 'Ledger periode terpilih';
            const delta = previous && !isRate ? growth(total[key],previous[key]) : null;
            const comparison = previous ? '<div><span>Vs periode</span><small>Tahun lalu</small></div><div class="ds-comparison-kpi-result"><strong>' +
                (isRate ? rate(previous[key]) : compactMoney(previous[key])) + '</strong>' +
                (isRate ? '' : '<span class="ds-comparison-kpi-change ' + (delta == null ? 'is-neutral' : delta >= 0 ? 'is-up' : 'is-down') + '">' + percent(delta) + '</span>') + '</div>' : '';
            return kpi(label,value,costIcons[key],description,comparison);
        }).join('');

    }
    function totals() {
        const current = {gmv:0,orders:0,sold:0,payout:0,fees:0,marketplace_fees:0,affiliate_fees:0,net_sales:0,cogs:0,gross_profit:0,ads:0,profit:0}, previous = {...current};
        rows.forEach(r => { if (r.current) Object.keys(current).forEach(k => { current[k] += Number(r.current[k] || 0); previous[k] += Number(r.previous?.[k] || 0); }); });
        return {current, previous};
    }
    function financialCell(value, base, baseLabel) {
        if (value == null) return '—';
        const percentage = rate(ratio(value,base));
        return money(value) + '<small class="annual-cell-rate" title="Persentase dari ' + baseLabel + '">(' + percentage + ')</small>';
    }
    function reportCells(c, financialReady) {
        const available = c && financialReady;
        const amount = key => c ? money(c[key]) : '—';
        return monthCell('Order',c ? number(c.orders) : '—') +
            monthCell('Terjual',c ? number(c.sold) : '—') +
            monthCell('Omzet',amount('gmv')) + monthCell('Payout',amount('payout')) +
            monthCell('Fee',c ? financialCell(c.fees,c.gmv,'omzet') : '—') +
            monthCell('COGS',available ? financialCell(c.cogs,c.net_sales,'penjualan neto') : '—') +
            monthCell('Gross profit',available ? financialCell(c.gross_profit,c.net_sales,'penjualan neto') : '—') +
            monthCell('Iklan',available ? financialCell(c.ads,c.net_sales,'penjualan neto') : '—') +
            monthCell('Profit',available ? financialCell(c.profit,c.net_sales,'penjualan neto') : '—');
    }
    function detailUrl(row) {
        const q = new URLSearchParams({date_from:row.date_from,date_to:row.date_to,compare_mode:'prev_year',view:'sales'});
        if (scope.platform) q.set('platform',scope.platform);
        if (scope.store_id) q.set('store_id',scope.store_id);
        return @json(route('marketplace.analytics')) + '?' + q.toString();
    }
    function monthPanel(row) {
        const detail = monthDetails.get(row.month);
        const heading = '<div class="annual-detail-head"><strong>Rincian per tanggal · ' + months[row.month - 1] + ' ' + year +
            '</strong><a href="' + escapeHtml(detailUrl(row)) + '">Buka laporan lengkap <span aria-hidden="true">→</span></a></div>';
        if (!detail || detail.state === 'loading') {
            return heading + '<p class="annual-note" role="status">Memuat rincian per tanggal…</p>';
        }
        if (detail.state === 'error') {
            return heading + '<p class="annual-note" role="status">Rincian gagal dimuat.</p><button type="button" class="an-btn" data-month-retry="' + row.month + '">Coba lagi</button>';
        }
        const byDate = new Map(detail.days.map(day => [day.date, day]));
        const columns = [
            ['gmv','Omzet'], ['orders','Order'], ['payout','Payout'], ['fees','Fee'],
            ['fee_rate','Fee %'], ['cogs','COGS / HPP'], ['gross_profit','Gross profit'],
            ['margin_before_ads','Margin before ads'], ['ads','Iklan (Rp / %)'],
            ['profit','Profit setelah iklan'], ['margin_after_ads','Margin after ads']
        ];
        const dailyRows = [];
        const end = new Date(row.date_to + 'T00:00:00Z');
        for (let date = new Date(row.date_from + 'T00:00:00Z'); date <= end; date.setUTCDate(date.getUTCDate() + 1)) {
            const key = date.toISOString().slice(0,10);
            const day = byDate.get(key);
            const label = date.toLocaleDateString('id-ID',{day:'numeric',month:'short',year:'numeric',timeZone:'UTC'});
            const values = day ? {...day,fee_rate:ratio(day.fees,day.gmv)} : {profit:0,margin_after_ads:null};
            const provisional = !day || day.profit_estimated || day.incomplete || !day.ads_complete;
            dailyRows.push('<tr><th scope="row">' + label + (day?.incomplete ? '<small class="d-block annual-note">Ledger sementara</small>' : '') + '</th>' +
                columns.map(([key,label]) => {
                    const value = values[key];
                    let formatted = value == null ? '—' : key === 'orders' ? number(value) :
                        key === 'fee_rate' || key.startsWith('margin_') ? rate(value) : money(value);
                    if (key === 'ads' && value != null) {
                        formatted = financialCell(value,day.net_sales,'penjualan neto');
                        if (day.ads_estimated || !day.ads_complete) formatted += '<small class="annual-cell-status">Sementara</small>';
                    }
                    if (key === 'ads' && value == null) formatted = '<span class="annual-note">Belum tersedia</span>';
                    if (key === 'margin_after_ads' && value == null) formatted = '<span class="annual-note">Tanpa penjualan</span>';
                    if ((key === 'profit' || key === 'margin_after_ads') && provisional && value != null) {
                        formatted += '<small class="annual-cell-status">Estimasi</small>';
                    }
                    return monthCell(label,formatted);
                }).join('') + '</tr>');
        }
        const warning = detail.days.some(day => day.incomplete || !day.ads_complete)
            ? '<p class="annual-note" role="status">Profit bertanda Estimasi memakai fee pesanan yang sudah cair pada bulan ini. Iklan yang belum tersinkron dapat mengubah hasil.</p>' : '';
        return heading + '<p class="annual-note">Order berdasarkan tanggal order, iklan berdasarkan tanggal biaya · ' + row.date_from + ' sampai ' + row.date_to + '</p>' +
            '<div class="annual-daily-wrap"><table class="annual-table annual-daily-table"><thead><tr><th scope="col">Tanggal</th>' +
            columns.map(([,label]) => '<th scope="col">' + label + '</th>').join('') +
            '</tr></thead><tbody>' + dailyRows.join('') + '</tbody></table></div>' + warning;
    }
    function updateMonthPanels(changedMonth = null) {
        rows.forEach(row => {
            const toggle = el('annualMonthToggle' + row.month);
            const panel = el('annualMonthPanel' + row.month);
            if (!toggle || !panel) return;
            const expanded = openMonth === row.month;
            toggle.setAttribute('aria-expanded', String(expanded));
            panel.hidden = !expanded;
            if (expanded && (changedMonth === null || changedMonth === row.month)) {
                panel.querySelector('.annual-detail-panel').innerHTML = monthPanel(row);
            }
        });
    }
    async function loadMonthDetail(month) {
        const row = rows.find(r => r.month === month);
        if (!row?.current || ['loading','ready'].includes(monthDetails.get(month)?.state)) return;
        monthDetails.set(month,{state:'loading'});
        updateMonthPanels(month);
        try {
            const payload = await requestReport(@json('/api/marketplace/analytics-annual-month-detail'),{month});
            if (!Array.isArray(payload.days)) throw new Error('Invalid daily report');
            monthDetails.set(month,{state:'ready',days:payload.days});
        } catch (error) {
            console.error('Monthly detail failed',error);
            monthDetails.set(month,{state:'error'});
        }
        updateMonthPanels(month);
    }
    function render() {
        const complete = ready();
        const failed = rows.filter(r => r.status === 'error').length;
        const loaded = rows.filter(r => !['loading','error'].includes(r.status)).length;
        const {current, previous} = totals();
        el('annualKpis').innerHTML = ['gmv','orders','payout','fees'].map(key => {
            const value = !complete ? '—' : key === 'orders' ? number(current[key]) : compactMoney(current[key]);
            const description = key === 'fees' ? rate(complete ? ratio(current.fees,current.gmv) : null) + ' dari GMV · Marketplace ' +
                rate(complete ? ratio(current.marketplace_fees,current.gmv) : null) + ' · Affiliate ' +
                rate(complete ? ratio(current.affiliate_fees,current.gmv) : null) : 'Periode terpilih';
            const change = complete ? growth(current[key],previous[key]) : null;
            const comparison = '<div><span>Vs periode</span><small>Tahun lalu</small></div><div class="ds-comparison-kpi-result">' +
                '<strong>' + (complete ? (key === 'orders' ? number(previous[key]) : compactMoney(previous[key])) : '—') + '</strong>' +
                '<span class="ds-comparison-kpi-change ' + (change == null ? 'is-neutral' : change >= 0 ? 'is-up' : 'is-down') + '">' + percent(change) + '</span></div>';
            return kpi(metricLabels[key],value,icons[key],description,comparison);
        }).join('');
        el('annualRows').innerHTML = rows.map((r,i) => {
            const c = r.current;
            const prior = r.previous_month_gmv ?? (i > 0 ? rows[i-1].current?.gmv : null);
            const status = {partial:'Berjalan',future:'Belum mulai',loading:'Memuat…',error:'Gagal memuat'}[r.status];
            const monthLabel = c
                ? '<button type="button" class="annual-month-toggle" id="annualMonthToggle' + r.month + '" data-month-toggle="' + r.month + '" aria-expanded="' + (openMonth === r.month) + '" aria-controls="annualMonthPanel' + r.month + '"><i class="bi bi-chevron-down" aria-hidden="true"></i>' + months[i] + '</button>'
                : months[i];
            return '<tr data-report-month="' + r.month + '"><th scope="row">' + monthLabel + (status ? '<small class="annual-note d-block">' + status + '</small>' : '') +
                (c?.incomplete && profitState === 'ready' ? '<small class="annual-note d-block">Ledger sementara</small>' : '') + '</th>' +
                reportCells(c,profitState === 'ready' || c?.net_sales != null) + monthCell('MoM', growthCell(c ? growth(c.gmv,prior) : null)) +
                monthCell('YoY', growthCell(c ? growth(c.gmv,r.previous?.gmv) : null)) +
                '</tr>' + (c ? '<tr class="annual-detail-row" id="annualMonthPanel' + r.month + '" hidden><td colspan="12"><div class="annual-detail-panel" role="region" aria-labelledby="annualMonthToggle' + r.month + '"></div></td></tr>' : '');
        }).join('');
        el('annualTotals').innerHTML = complete ? '<tr><th scope="row">Total</th>' +
            reportCells(current,profitState === 'ready') + monthCell('MoM','—') +
            monthCell('YoY',growthCell(growth(current.gmv,previous.gmv))) + '</tr>' : '';
        updateMonthPanels();
        el('annualProgress').textContent = complete ? 'Laporan siap · ' + year : failed ? loaded + '/12 bulan siap. ' + failed + ' bulan gagal dimuat.' : 'Memuat ' + loaded + '/12 bulan…';
        el('annualRetry').hidden = !failed;
        el('annualExportButton').disabled = !complete || profitState === 'loading';
        el('annualProfitLoad').disabled = !complete || ['loading','ready'].includes(profitState);
        el('annualProfitLoad').hidden = profitState === 'ready';
        el('annualProfitLoad').innerHTML = '<i class="bi bi-calculator" aria-hidden="true"></i> ' +
            (profitState === 'ready' ? 'Rincian dimuat' : profitState === 'loading' ? 'Memuat rincian…' : 'Muat rincian biaya &amp; laba');
        renderFinancials();
        renderChart();
    }
    function renderChart() {
        const key = el('annualMetric').value;
        const compare = el('annualCompare').checked;
        el('annualPreviousLegend').hidden = !compare;
        const values = rows.flatMap(r => [r.current?.[key] || 0, compare ? r.previous?.[key] || 0 : 0]);
        const min = Math.min(0, ...values), max = Math.max(0, ...values);
        const span = Math.max(1, max - min), zero = -min / span * 100;
        const bar = (v, previous) => v == null ? '' : '<span class="annual-bar' + (previous ? ' previous' : '') +
            '" style="left:' + (compare ? (previous ? 52 : 15) : 32) + '%;bottom:' + (zero + Math.min(0, Number(v) / span * 100)) + '%;height:' + Math.abs(Number(v) / span * 100) + '%" title="' +
            (key === 'orders' ? number(v) : money(v)) + '"></span>';
        el('annualChart').innerHTML = rows.map((r,i) => '<div class="annual-bar-group"><div class="annual-bars" style="--zero-line:' + zero + '%">' +
            bar(r.current?.[key],false) + (compare ? bar(r.previous?.[key],true) : '') + '</div><span>' + months[i].slice(0,3) + '</span></div>').join('');
        el('annualChart').setAttribute('aria-label', 'Grafik ' + metricLabels[key] + ' per bulan. Angka tersedia pada rincian bulanan.');
    }
    async function requestReport(endpoint, extra = {}) {
        const params = new URLSearchParams({year,...extra});
        if (scope.platform) params.set('platform',scope.platform);
        if (scope.store_id) params.set('store_id',scope.store_id);
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 60000);
        try {
            const response = await fetch(endpoint + '?' + params, {
                headers:{Accept:'application/json'}, credentials:'same-origin', signal:controller.signal
            });
            if (!response.ok) throw new Error('HTTP ' + response.status);
            if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
                throw new Error('Sesi berakhir atau respons laporan tidak valid');
            }
            return await response.json();
        } finally {
            clearTimeout(timeout);
        }
    }
    async function loadRows() {
        el('annualRetry').disabled = true;
        rows.forEach(r => r.status = 'loading');
        render();
        try {
            const payload = await requestReport(@json('/api/marketplace/analytics-annual-year'));
            if (!Array.isArray(payload.rows) || payload.rows.length !== 12) throw new Error('Invalid report');
            payload.rows.forEach((r,i) => Object.assign(rows[i],r));
        } catch (error) {
            console.error('Annual overview failed',error);
            rows.forEach(r => r.status = 'error');
        }
        el('annualRetry').disabled = false;
        render();
        if (ready() && profitState === 'idle') loadFinancials();
    }
    const loadedFinancialMonths = new Set();
    const loadedPreviousMonths = new Set();
    let previousLoading = false;
    function updateFinancialRow(row) {
        const target = el('annualRows').querySelector('[data-report-month="' + row.month + '"]');
        if (!target) return;
        const holder = document.createElement('tr');
        holder.innerHTML = reportCells(row.current,true);
        const cells = target.querySelectorAll(':scope > td');
        for (let index = 5; index <= 8; index++) {
            if (cells[index] && holder.children[index]) cells[index].replaceWith(holder.children[index].cloneNode(true));
        }
    }
    async function fetchFinancialMonths(previous = false) {
        const loaded = previous ? loadedPreviousMonths : loadedFinancialMonths;
        const pending = rows.filter(r => r.current && !loaded.has(r.month));
        let index = 0;
        let failures = 0;
        const worker = async () => {
            while (index < pending.length) {
                const row = pending[index++];
                try {
                    const payload = await requestReport(@json('/api/marketplace/analytics-annual-financials'),
                        {month:row.month,...(previous ? {previous:1} : {})});
                    if (!payload.months || typeof payload.months !== 'object') throw new Error('Invalid financial report');
                    const key = String(year - (previous ? 1 : 0)) + row.date_from.slice(4,7);
                    const empty = {net_sales:0,cogs:0,gross_profit:0,ads:0,profit:0};
                    const value = payload.months[key] || empty;
                    if (previous) {
                        Object.assign(row.previous,value);
                        previousFinancials[key] = value;
                    } else {
                        Object.assign(row.current,value);
                        currentFinancials[key] = value;
                        updateFinancialRow(row);
                    }
                    loaded.add(row.month);
                } catch (error) {
                    failures++;
                    console.error('Annual financial month failed',row.month,error);
                }
                if (!previous) {
                    el('annualProfitStatus').textContent = 'Memuat ledger ' + loaded.size + '/' + rows.filter(r => r.current).length + ' bulan…';
                }
            }
        };
        await Promise.all([worker(),worker()]);
        return failures;
    }
    async function loadFinancials() {
        if (!ready() || profitState === 'loading' || profitState === 'ready') return;
        profitState = 'loading';
        currentFinancials = currentFinancials || {};
        render();
        const failures = await fetchFinancialMonths();
        profitState = failures ? 'error' : 'ready';
        el('annualChartProfitOption').disabled = profitState !== 'ready';
        el('annualProfitStatus').textContent = failures
            ? 'Sebagian ledger gagal dimuat. Tekan tombol untuk mencoba lagi.'
            : financialTotals(currentFinancials).incomplete
                ? 'Ledger dimuat. Sebagian data COGS, pencairan, retur, atau iklan masih perlu ditinjau.'
                : 'Ledger dimuat. Margin memakai penjualan neto ledger sebagai dasar.';
        render();
        if (profitState === 'ready') loadPreviousIfNeeded();
    }
    async function loadPreviousIfNeeded() {
        if (profitState !== 'ready' || previousLoading || !el('annualCompare').checked || el('annualMetric').value !== 'profit') return;
        if (loadedPreviousMonths.size === rows.filter(r => r.current).length) return;
        previousLoading = true;
        previousFinancials = previousFinancials || {};
        const failures = await fetchFinancialMonths(true);
        previousLoading = false;
        if (failures) el('annualProfitStatus').textContent += ' Pembanding profit belum lengkap.';
        renderFinancials();
        renderChart();
    }
    el('annualPlatform').addEventListener('change', () => { el('annualStore').value = ''; });
    el('annualMetric').addEventListener('change', () => { renderChart(); loadPreviousIfNeeded(); });
    el('annualCompare').addEventListener('change', () => { renderChart(); loadPreviousIfNeeded(); });
    el('annualRetry').addEventListener('click',loadRows);
    el('annualProfitLoad').addEventListener('click',loadFinancials);
    el('annualRows').addEventListener('click', event => {
        const toggle = event.target.closest('[data-month-toggle]');
        const retry = event.target.closest('[data-month-retry]');
        if (toggle) {
            const month = Number(toggle.dataset.monthToggle);
            openMonth = openMonth === month ? null : month;
            updateMonthPanels();
            if (openMonth !== null) loadMonthDetail(openMonth);
        } else if (retry) {
            loadMonthDetail(Number(retry.dataset.monthRetry));
        }
    });
    el('annualExport').addEventListener('submit', event => {
        if (!ready()) { event.preventDefault(); return; }
        el('annualExportRows').value = JSON.stringify(rows);
    });
    loadRows();
})();
</script>
@endpush
