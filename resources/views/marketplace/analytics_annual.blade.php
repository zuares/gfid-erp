@extends('layouts.app')
@section('title', 'Marketplace • Laporan Tahunan')
@include('marketplace._shared')

@section('content')
@php
    $today = now();
    $detailMonth = $year === $today->year ? $today->copy()->startOfMonth() : $today->copy()->setDate($year, 1, 1)->startOfDay();
    $monthlyUrl = route('marketplace.analytics', array_filter([
        'date_from' => $detailMonth->toDateString(),
        'date_to' => $year === $today->year ? $today->toDateString() : $detailMonth->copy()->endOfMonth()->toDateString(),
        'platform' => $scope['platform'] ?? null,
        'store_id' => $scope['store_id'] ?? null,
        'compare_mode' => 'prev_year',
        'view' => 'sales',
    ]));
@endphp
<div class="dash py-3">
    <main class="page-wrap ads-shell annual-report">
        <header class="annual-heading">
            <div class="annual-mark"><i class="bi bi-bar-chart-line" aria-hidden="true"></i></div>
            <div><small>Marketplace analytics</small><h1>Performance Analytics</h1><p>Omzet, payout, fee, dan performa operasional.</p></div>
        </header>
        @include('marketplace.partials._analytics_report_switch', ['annualActive' => true, 'annualYear' => $year, 'monthlyUrl' => $monthlyUrl])
        <form class="annual-filters" method="GET" action="{{ route('marketplace.analytics') }}">
            <input type="hidden" name="report" value="annual">
            <x-gf.select-field name="year" id="annualYear" label="Tahun" icon="bi-calendar3">
                @for($y = now()->year; $y >= 2000; $y--)
                    <option value="{{ $y }}" @selected($year === $y)>{{ $y }}</option>
                @endfor
            </x-gf.select-field>
            <x-gf.select-field name="platform" id="annualPlatform" label="Platform" icon="bi-shop">
                <option value="">Semua platform</option>
                <option value="shopee" @selected(($scope['platform'] ?? '') === 'shopee')>Shopee</option>
                <option value="tiktok" @selected(($scope['platform'] ?? '') === 'tiktok')>TikTok Shop</option>
            </x-gf.select-field>
            <x-gf.select-field name="store_id" id="annualStore" label="Filter toko" icon="bi-shop-window">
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
            <button class="ds-btn ds-btn-primary" type="submit"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Terapkan</button>
        </form>
        <section aria-labelledby="annualSummaryTitle">
            <h2 id="annualSummaryTitle">Ringkasan tahun {{ $year }}</h2>
            <p class="annual-note">Tahun berjalan dihitung sampai {{ $today->translatedFormat('j F Y') }}. Payout dan fee marketplace + affiliate memakai data pencairan tercatat.</p>
            <div class="annual-kpis" id="annualKpis" aria-live="polite"></div>
        </section>
        <section class="annual-panel" aria-labelledby="annualChartTitle">
            <div class="annual-panel-head">
                <h2 id="annualChartTitle">Tren bulanan</h2>
                <div class="annual-chart-controls">
                    <label for="annualMetric">Metrik</label>
                    <select id="annualMetric" class="form-select">
                        <option value="gmv">Omzet</option><option value="orders">Order</option>
                        <option value="payout">Payout</option><option value="fees">Fee</option><option value="profit">Laba operasional</option>
                    </select>
                    <label class="annual-check"><input type="checkbox" id="annualCompare" checked> Tahun lalu</label>
                </div>
            </div>
            <div class="annual-legend"><span><i></i> {{ $year }}</span><span id="annualPreviousLegend"><i></i> {{ $year - 1 }}</span></div>
            <div id="annualChart" class="annual-chart" role="img" aria-label="Grafik tren bulanan"></div>
            <p class="annual-note annual-mobile-hint">Geser grafik untuk melihat semua bulan.</p>
        </section>
        <section class="annual-panel" aria-labelledby="annualTableTitle">
            <div class="annual-panel-head">
                <div><h2 id="annualTableTitle">Rincian bulanan</h2><p class="annual-note" id="annualProgress" role="status">Menyiapkan laporan…</p></div>
                <form method="POST" action="{{ route('marketplace.analytics.annual-export') }}" id="annualExport">
                    @csrf
                    <input type="hidden" name="year" value="{{ $year }}">
                    <input type="hidden" name="rows" id="annualExportRows">
                    <button class="ds-btn ds-btn-primary" id="annualExportButton" disabled><i class="bi bi-download" aria-hidden="true"></i> Export Excel</button>
                </form>
            </div>
            <button type="button" class="ds-btn" id="annualRetry" hidden>Coba lagi</button>
            <div class="annual-table-scroll">
                <table class="table annual-table">
                    <thead><tr><th>Bulan</th><th>Omzet</th><th>Order</th><th>Payout</th><th>Fee</th><th>MoM</th><th>YoY</th><th>Detail</th></tr></thead>
                    <tbody id="annualRows"></tbody>
                    <tfoot id="annualTotals"></tfoot>
                </table>
            </div>
            <p class="annual-note">MoM dan YoY bulan berjalan memakai rentang tanggal setara pada periode pembanding.</p>
            <p class="annual-note annual-mobile-hint">Geser tabel untuk melihat semua kolom.</p>
        </section>
    </main>
</div>
@endsection

@push('head')
<style>
    .annual-report { width:100%; min-width:0; max-width:1280px; margin-inline:auto; display:grid; grid-template-columns:minmax(0,1fr); gap:1rem; }
    .annual-report > * { min-width:0; }
    .annual-heading, .annual-panel-head, .annual-chart-controls, .annual-legend { display:flex; align-items:center; gap:.8rem; flex-wrap:wrap; }
    .annual-heading h1 { font-size:clamp(1.4rem,3vw,2rem); margin:0; font-weight:800; }
    .annual-heading { flex-wrap:nowrap; }
    .annual-heading > div:last-child { min-width:0; }
    .annual-heading small, .annual-note, .annual-heading p { color:var(--gf-color-muted,#64748b); margin:0; }
    .annual-mark { display:grid; place-items:center; flex:0 0 48px; width:48px; height:48px; border-radius:15px; background:#e8e9ff; color:#4142bb; font-size:1.4rem; }
    .annual-filters, .annual-panel, .annual-kpi { background:var(--gf-color-surface,#fff); border:1px solid var(--gf-color-line,#e2e8f0); border-radius:16px; padding:1rem; }
    .annual-filters { display:flex; flex-wrap:wrap; align-items:end; gap:.8rem; }
    .annual-filters > * { min-width:140px; }
    .annual-report .gf-select-field { display:grid; gap:.3rem; }
    .annual-report .gf-select-field > label { color:var(--gf-color-muted,#667085); font-size:.75rem; font-weight:700; }
    .annual-report .ds-select-control { position:relative; display:flex; align-items:center; min-height:44px; border:1px solid var(--gf-color-line,#d0d5dd); border-radius:10px; background:var(--gf-color-surface,#fff); }
    .annual-report .ds-select-control select { width:100%; min-width:0; min-height:42px; padding:.5rem 2rem; border:0; border-radius:9px; appearance:none; color:var(--gf-color-content,#101828); background:transparent; font:inherit; font-size:.8rem; font-weight:700; cursor:pointer; }
    .annual-report .ds-select-leading-icon, .annual-report .ds-select-chevron { position:absolute; pointer-events:none; color:var(--gf-color-muted,#667085); }
    .annual-report .ds-select-leading-icon { left:.7rem; }
    .annual-report .ds-select-chevron { right:.7rem; }
    .annual-report .ds-btn { display:inline-flex; justify-content:center; align-items:center; gap:.4rem; min-height:44px; padding:.5rem 1rem; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:10px; color:var(--gf-color-content,#101828); background:var(--gf-color-surface,#fff); font:inherit; font-weight:700; cursor:pointer; }
    .annual-report .ds-btn-primary { border-color:var(--gf-color-brand,#5b5ce2); color:#fff; background:var(--gf-color-brand,#5b5ce2); }
    .annual-report .ds-btn:disabled { opacity:.55; cursor:wait; }
    .annual-report h2 { font-size:1.1rem; font-weight:750; margin:0 0 .3rem; }
    .annual-note { font-size:.8rem; }
    .annual-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(155px,1fr)); gap:.7rem; margin-top:.75rem; }
    .annual-kpi { display:grid; gap:.35rem; min-width:0; }
    .annual-kpi strong { font-size:clamp(1.1rem,2vw,1.55rem); }
    .annual-kpi:first-child { border-color:var(--gf-color-brand,#5b5ce2); }
    .annual-positive { color:#15803d; } .annual-negative { color:#b42318; }
    .annual-panel-head { justify-content:space-between; margin-bottom:.8rem; }
    .annual-chart-controls .form-select { width:auto; }
    .annual-check { display:flex; gap:.35rem; align-items:center; }
    .annual-legend { font-size:.75rem; color:var(--gf-color-muted,#64748b); }
    .annual-legend i { display:inline-block; width:10px; height:10px; background:#5b5ce2; border-radius:3px; }
    #annualPreviousLegend i { background:#a5b4fc; }
    .annual-chart { display:grid; width:100%; min-width:0; grid-template-columns:repeat(12,minmax(32px,1fr)); gap:.4rem; overflow-x:auto; padding:.5rem 0; }
    .annual-bar-group { display:grid; grid-template-rows:150px auto; gap:.35rem; text-align:center; font-size:.73rem; }
    .annual-bars { position:relative; display:flex; justify-content:center; gap:3px; }
    .annual-bars::after { content:''; position:absolute; bottom:var(--zero-line,0%); width:100%; border-top:1px solid var(--gf-color-line,#e2e8f0); }
    .annual-bar { position:absolute; width:min(20px,35%); background:#5b5ce2; border-radius:5px 5px 0 0; }
    .annual-bar.previous { background:#a5b4fc; }
    .annual-table-scroll { overflow-x:auto; }
    .annual-table { width:100%; border-collapse:collapse; margin:0; white-space:nowrap; font-variant-numeric:tabular-nums; }
    .annual-table th, .annual-table td { padding:.7rem .6rem; border-bottom:1px solid var(--gf-color-line,#e4e7ec); text-align:left; }
    .annual-table tfoot { font-weight:750; }
    .annual-report [hidden] { display:none !important; }
    .annual-mobile-hint { display:none; }
    .annual-report :focus-visible { outline:2px solid var(--gf-color-brand,#5b5ce2); outline-offset:2px; }
    @media(max-width:600px) {
        .annual-filters { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); }
        .annual-filters > * { min-width:0; }
        .annual-filters > :has(#annualPlatform) { grid-column:span 2; }
        .annual-filters > button { grid-column:span 2; }
        .annual-kpis { grid-template-columns:repeat(2,minmax(0,1fr)); }
        .annual-panel, .annual-filters, .annual-kpi { padding:.75rem; }
        .annual-chart { grid-template-columns:repeat(12,minmax(35px,1fr)); }
        .annual-mobile-hint { display:block; }
    }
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
    const metricLabels = {gmv:'Total omzet', orders:'Total order', payout:'Total payout', fees:'Total fee', profit:'Laba operasional'};
    const ready = () => rows.every(r => ['complete','partial','future'].includes(r.status));
    function totals() {
        const current = {gmv:0,orders:0,payout:0,fees:0,profit:0}, previous = {...current};
        rows.forEach(r => { if (r.current) Object.keys(current).forEach(k => { current[k] += Number(r.current[k] || 0); previous[k] += Number(r.previous?.[k] || 0); }); });
        return {current, previous};
    }
    function detailUrl(row) {
        const q = new URLSearchParams({date_from:row.date_from,date_to:row.date_to,compare_mode:'prev_year',view:'sales'});
        if (scope.platform) q.set('platform',scope.platform);
        if (scope.store_id) q.set('store_id',scope.store_id);
        return @json(route('marketplace.analytics')) + '?' + q.toString();
    }
    function render() {
        const complete = ready();
        const failed = rows.filter(r => r.status === 'error').length;
        const loaded = rows.filter(r => !['loading','error'].includes(r.status)).length;
        const {current, previous} = totals();
        el('annualKpis').innerHTML = Object.entries(metricLabels).map(([key,label]) =>
            '<div class="annual-kpi"><span class="annual-note">' + label + '</span><strong title="' +
            (complete ? (key === 'orders' ? number(current[key]) : money(current[key])) : '') + '">' +
            (complete ? (key === 'orders' ? number(current[key]) : compactMoney(current[key])) : '—') +
            '</strong><small class="annual-note">' + (complete ? growthCell(growth(current[key], previous[key])) + ' YoY' : 'Menunggu data lengkap') + '</small></div>'
        ).join('');
        el('annualRows').innerHTML = rows.map((r,i) => {
            const c = r.current;
            const prior = r.previous_month_gmv ?? (i > 0 ? rows[i-1].current?.gmv : null);
            const status = {partial:'Berjalan',future:'Belum mulai',loading:'Memuat…',error:'Gagal memuat'}[r.status];
            return '<tr><th scope="row">' + months[i] + (status ? '<small class="annual-note d-block">' + status + '</small>' : '') + '</th>' +
                ['gmv','orders','payout','fees'].map(k => '<td>' + (c ? (k === 'orders' ? number(c[k]) : money(c[k])) : '—') + '</td>').join('') +
                '<td>' + growthCell(c ? growth(c.gmv,prior) : null) + '</td><td>' + growthCell(c ? growth(c.gmv,r.previous?.gmv) : null) +
                '</td><td>' + (c ? '<a href="' + detailUrl(r) + '" aria-label="Detail ' + months[i] + '">Detail →</a>' : '—') + '</td></tr>';
        }).join('');
        el('annualTotals').innerHTML = complete ? '<tr><th>Total</th><td>' + money(current.gmv) + '</td><td>' + number(current.orders) +
            '</td><td>' + money(current.payout) + '</td><td>' + money(current.fees) + '</td><td>—</td><td>' + growthCell(growth(current.gmv,previous.gmv)) + '</td><td></td></tr>' : '';
        el('annualProgress').textContent = complete ? 'Laporan siap · ' + year : failed ? loaded + '/12 bulan siap. ' + failed + ' bulan gagal dimuat.' : 'Memuat ' + loaded + '/12 bulan…';
        el('annualRetry').hidden = !failed;
        el('annualExportButton').disabled = !complete;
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
    async function loadRows() {
        const queue = rows.filter(r => r.status === 'loading' || r.status === 'error');
        el('annualRetry').disabled = true;
        queue.forEach(r => r.status = 'loading');
        render();
        async function worker() {
            while (queue.length) {
                const row = queue.shift();
                const params = new URLSearchParams({year,month:row.month});
                if (scope.platform) params.set('platform',scope.platform);
                if (scope.store_id) params.set('store_id',scope.store_id);
                try {
                    const response = await fetch('/api/marketplace/analytics-annual-month?' + params, {headers:{Accept:'application/json'},credentials:'same-origin'});
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    const payload = await response.json();
                    if (!['complete','partial','future'].includes(payload.status)) throw new Error('Invalid report');
                    Object.assign(row,payload);
                } catch (error) {
                    console.error('Annual report month failed', row.month, error);
                    row.status = 'error';
                }
                render();
            }
        }
        await Promise.all([worker(),worker()]);
        el('annualRetry').disabled = false;
    }
    el('annualPlatform').addEventListener('change', () => { el('annualStore').value = ''; });
    el('annualMetric').addEventListener('change',renderChart);
    el('annualCompare').addEventListener('change',renderChart);
    el('annualExport').addEventListener('submit', event => {
        if (!ready()) { event.preventDefault(); return; }
        el('annualExportRows').value = JSON.stringify(rows);
    });
    loadRows();
})();
</script>
@endpush
