@extends('layouts.app')
@section('title', 'Detail Penjualan Harian • Marketplace')

@push('head')
<style>
    @include('marketplace.partials._sales_visuals')
    @include('marketplace.partials._analytics_select_styles')
    .daily-detail { display:grid; gap:.8rem; max-width:var(--gf-content-max,1280px); margin-inline:auto; color:var(--gf-color-content); }
    .daily-detail-head, .daily-detail-actions, .daily-detail-pager { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.65rem; }
    .daily-detail h1 { font-size:1.02rem; font-weight:850; letter-spacing:-.025em; margin:.2rem 0; }
    .daily-detail h2 { font-size:.92rem; font-weight:850; letter-spacing:-.025em; margin:0 0 .5rem; }
    .daily-detail-muted { color:var(--gf-color-muted); font-size:.82rem; }
    .daily-detail-card { min-width:0; padding:.9rem; border:1px solid var(--gf-color-line); border-radius:10px; background:var(--gf-color-surface); box-shadow:var(--gf-shadow-sm); }
    .daily-date-form { display:flex; align-items:end; gap:.5rem; flex-wrap:wrap; }
    .daily-date-field { position:relative; display:grid; gap:.25rem; color:var(--gf-color-muted); font-size:.72rem; font-weight:750; }
    .daily-date-field input { min-height:var(--gf-touch-target,44px); width:100%; min-width:165px; padding:.45rem 2rem .45rem .7rem; border:1px solid var(--gf-color-line); border-radius:var(--gf-radius-control,10px); color:var(--gf-color-content); background:var(--gf-color-surface); font:inherit; }
    .daily-date-field > i { position:absolute; right:.7rem; bottom:.9rem; color:var(--gf-color-brand); pointer-events:none; }
    .daily-date-field input:focus-visible, .daily-date-submit:focus-visible { outline:2px solid var(--gf-color-brand); outline-offset:2px; }
    .daily-date-submit { min-height:var(--gf-touch-target,44px); padding:.45rem .75rem; border:1px solid var(--gf-color-line); border-radius:var(--gf-radius-control,10px); color:var(--gf-color-content); background:var(--gf-color-surface); font-size:.8rem; font-weight:750; }
    .daily-date-submit:hover { background:var(--gf-color-surface-muted); }
    .daily-filter-form { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)) auto; align-items:end; gap:.65rem; max-width:760px; }
    .daily-filter-form .gf-select-field { min-width:0; }
    .daily-filter-form .ds-select-control select { font-size:.8rem; }
    .daily-kpi-grid { grid-template-columns:repeat(6,minmax(0,1fr)); gap:.65rem; }
    .daily-kpi-grid .an-sales-kpi { grid-column:span 2; grid-row:auto; grid-template-rows:auto auto 1fr; row-gap:0; margin:0; }
    .daily-kpi-grid .an-sales-kpi-note { grid-row:auto; display:flex; flex-direction:column; gap:.15rem; }
    .daily-kpi-grid .an-sales-kpi:nth-child(n+4) { grid-column:span 3; }
    .daily-kpi-grid .daily-kpi-net { border-color:var(--gf-color-success); border-top-width:3px; background:color-mix(in srgb,var(--gf-color-success) 5%,var(--gf-color-surface)); }
    .daily-kpi-margin { color:var(--gf-color-muted); font-size:.7rem; font-weight:700; }
    .daily-cost-breakdown { margin-top:.75rem; }
    .daily-cost-breakdown summary { cursor:pointer; color:var(--gf-color-muted); font-size:.8rem; font-weight:700; }
    .daily-cost-breakdown summary:focus-visible { outline:2px solid var(--gf-color-brand); outline-offset:2px; }
    .daily-detail-costs { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr)); gap:.55rem 1rem; }
    .daily-detail-costs div { display:flex; justify-content:space-between; gap:.5rem; padding:.45rem 0; border-bottom:1px solid var(--gf-color-line); font-size:.85rem; }
    .daily-detail-table-wrap { container-type:inline-size; }
    .daily-income-table { width:100%; border-collapse:collapse; font-size:.85rem; }
    .daily-income-table th, .daily-income-table td { text-align:left; vertical-align:top; padding:.85rem .65rem; border-bottom:1px solid var(--gf-color-line); }
    .daily-income-table th { color:var(--gf-color-muted); background:var(--gf-color-surface-muted); font-size:.75rem; font-weight:750; }
    .daily-income-table td small { display:block; color:var(--gf-color-muted); }
    .daily-income-table .daily-order-id { display:block; font-weight:800; overflow-wrap:anywhere; }
    .daily-income-table .daily-order-status { display:inline-block; margin-top:.3rem; padding:.2rem .45rem; border-radius:var(--gf-radius-control,10px); background:var(--gf-color-surface-muted); color:var(--gf-color-muted); font-size:.72rem; }
    .daily-detail a.daily-detail-btn { display:inline-flex; align-items:center; gap:.35rem; min-height:var(--gf-touch-target,44px); padding:.45rem .75rem; border:1px solid var(--gf-color-line); border-radius:var(--gf-radius-control,10px); color:inherit; text-decoration:none; font-size:.8rem; font-weight:700; }
    .daily-detail a.daily-detail-btn:hover { background:var(--gf-color-surface-muted); }
    .daily-detail a:focus-visible { outline:2px solid var(--gf-color-brand); outline-offset:2px; }
    .daily-income-table .daily-money-line { display:flex; justify-content:space-between; gap:.8rem; font-variant-numeric:tabular-nums; }
    .daily-income-table .daily-money-line + .daily-money-line { margin-top:.3rem; }
    .daily-income-table .daily-money-line span { color:var(--gf-color-muted); font-size:.78rem; }
    .daily-income-table .daily-money-line strong { text-align:right; font-weight:750; white-space:nowrap; }
    .daily-income-table .daily-money-line small { display:inline; }
    .daily-detail-pager { margin-top:1rem; }
    @container (max-width: 860px) {
        .daily-income-table, .daily-income-table tbody { display:block; }
        .daily-income-table thead { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); }
        .daily-income-table tbody { display:grid; gap:.75rem; }
        .daily-income-table tr { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); border:1px solid var(--gf-color-line); border-radius:var(--gf-radius-control,10px); overflow:hidden; }
        .daily-income-table tr.daily-empty-row { grid-template-columns:minmax(0,1fr); }
        .daily-income-table td { display:block; min-width:0; border:0; padding:.75rem; overflow-wrap:anywhere; }
        .daily-income-table td:nth-child(-n+2) { background:var(--gf-color-surface-muted); }
        .daily-income-table td:nth-child(n+3) { border-top:1px solid var(--gf-color-line); }
        .daily-income-table td[data-label]::before { content:attr(data-label); display:block; color:var(--gf-color-muted); font-size:.7rem; font-weight:800; margin-bottom:.4rem; }
    }
    @container (max-width: 540px) {
        .daily-income-table tr { grid-template-columns:minmax(0,1fr); }
    }
    @media(max-width:540px) {
        .daily-detail-actions { width:100%; }
        .daily-detail-actions a { flex:1; justify-content:center; }
        .daily-date-form { flex:1 1 100%; }
        .daily-date-field { flex:1; }
        .daily-filter-form { grid-template-columns:minmax(0,1fr); }
    }
    @media(max-width:900px) {
        .daily-kpi-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
        .daily-kpi-grid .an-sales-kpi, .daily-kpi-grid .an-sales-kpi:nth-child(n+4) { grid-column:span 1; }
        .daily-kpi-grid .an-sales-kpi.daily-kpi-net { grid-column:span 2; }
    }
</style>
@endpush

@section('content')
@php
    $snapshot = $data['snapshot'];
    $orders = $data['orders'];
    $adsComplete = (bool) ($snapshot['ads_data_quality']['is_complete'] ?? false);
    $profitQuality = $snapshot['sales_profit_quality'] ?? [];
    $money = fn ($value) => $value === null ? '—' : 'Rp '.number_format((float) $value, 0, ',', '.');
    $percent = fn ($value) => $value === null ? '—' : number_format((float) $value, 1, ',', '.').'%';
    $baseQuery = array_filter([
        'platform' => $filters['platform'] ?? null, 'store_id' => $filters['store_id'] ?? null,
        'compare_mode' => $filters['compare_mode'] ?? 'prev_month',
        'return_from' => $filters['return_from'] ?? $date, 'return_to' => $filters['return_to'] ?? $date,
    ], fn ($v) => $v !== null && $v !== '');
    $backQuery = array_merge(array_intersect_key($baseQuery, array_flip(['platform','store_id','compare_mode'])), [
        'view' => 'sales', 'date_from' => $baseQuery['return_from'], 'date_to' => $baseQuery['return_to'],
    ]);
    $dayUrl = fn ($day, $page = 1) => route('marketplace.analytics.daily', array_merge($baseQuery, ['date' => $day],
        $day === $date && !empty($filters['sales_snapshot']) ? ['sales_snapshot' => $filters['sales_snapshot']] : [],
        $page > 1 ? ['page' => $page] : []));
    $day = \Carbon\Carbon::parse($date);
    $salesBase = (float) ($snapshot['net_order_revenue'] ?? 0);
    $grossMargin = $salesBase > 0 && isset($snapshot['estimated_gross_profit'])
        ? ($snapshot['estimated_gross_profit'] / $salesBase) * 100 : null;
    $kpis = [
        ['Order & terjual', number_format((int) ($snapshot['order_count'] ?? 0), 0, ',', '.').' order', number_format((int) ($snapshot['product_qty'] ?? 0), 0, ',', '.').' unit', 'an-sales-kpi--primary', 'bi-bag-check', null],
        ['Net sales', $money($snapshot['net_order_revenue'] ?? null), 'Penjualan neto', '', 'bi-graph-up-arrow', null],
        ['Estimasi gross profit', $money($snapshot['estimated_gross_profit'] ?? null), 'Sebelum iklan', 'an-sales-kpi--success', 'bi-bar-chart', $grossMargin],
        ['Biaya iklan', ($snapshot['ads_available'] ?? $adsComplete) ? $money($snapshot['ad_cost'] ?? null) : 'Belum tersedia', $adsComplete ? 'Termasuk PPN jika tersedia' : 'Sinkronisasi belum lengkap', '', 'bi-megaphone', null],
        ['Estimasi net profit', $money($snapshot['estimated_net_profit'] ?? null), $adsComplete ? 'Setelah iklan' : 'Iklan belum lengkap', 'an-sales-kpi--success daily-kpi-net', 'bi-bar-chart-line', $adsComplete && $salesBase > 0 ? ($snapshot['margin_after_ads'] ?? null) : null],
    ];
@endphp
<div class="daily-detail">
    <header class="an-sales-head daily-detail-head">
        <div>
            <a class="daily-detail-btn" href="{{ route('marketplace.analytics', $backQuery) }}#anSalesDailyBody"><i class="bi bi-arrow-left" aria-hidden="true"></i> Kembali ke penjualan</a>
            <div class="an-section-kicker mt-2"><span class="an-section-kicker-dot"></span>Sales performance</div>
            <h1>Detail Penjualan Harian</h1>
            <div class="an-sales-sub">{{ $day->locale('id')->translatedFormat('l, d F Y') }} · {{ $storeName ?? 'Semua toko' }} · {{ $filters['platform'] ?? 'Semua platform' }}</div>
        </div>
        <nav class="daily-detail-actions" aria-label="Navigasi tanggal">
            <form class="daily-date-form" id="dailyDateForm" method="GET" action="{{ route('marketplace.analytics.daily', ['date' => $date]) }}">
                @foreach ($baseQuery as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}" data-gf-date="off">
                @endforeach
                <label class="daily-date-field" for="dailySelectedDate">
                    <input id="dailySelectedDate" name="selected_date" type="date" value="{{ $date }}" aria-label="Pilih tanggal" required data-gf-date="off">
                    <i class="bi bi-calendar3" aria-hidden="true"></i>
                </label>
                <button class="daily-date-submit" type="submit">Tampilkan</button>
                <span class="daily-detail-muted" data-date-loading hidden role="status">Memuat…</span>
            </form>
            <a class="daily-detail-btn" href="{{ $dayUrl($day->copy()->subDay()->toDateString()) }}"><i class="bi bi-chevron-left" aria-hidden="true"></i> Hari sebelumnya</a>
            <a class="daily-detail-btn" href="{{ $dayUrl($day->copy()->addDay()->toDateString()) }}">Hari berikutnya <i class="bi bi-chevron-right" aria-hidden="true"></i></a>
        </nav>
    </header>
    <section class="daily-detail-card" aria-labelledby="dailyFilterTitle">
        <h2 id="dailyFilterTitle">Filter penjualan</h2>
        <form class="daily-filter-form" id="dailyFilterForm" method="GET" action="{{ route('marketplace.analytics.daily', ['date' => $date]) }}">
            <input type="hidden" name="filter_form" value="1">
            @foreach (['compare_mode', 'return_from', 'return_to'] as $key)
                <input type="hidden" name="{{ $key }}" value="{{ $baseQuery[$key] }}" data-gf-date="off">
            @endforeach
            <x-gf.select-field id="dailyPlatform" name="platform" label="Platform" icon="bi-shop">
                <option value="" @selected(empty($filters['platform']))>Semua platform</option>
                <option value="shopee" @selected(($filters['platform'] ?? '') === 'shopee')>Shopee</option>
                <option value="tiktok" @selected(($filters['platform'] ?? '') === 'tiktok')>TikTok Shop</option>
            </x-gf.select-field>
            <x-gf.select-field id="dailyStore" name="store_id" label="Filter toko" icon="bi-shop-window">
                <option value="">Semua toko</option>
                @foreach ($storeOptions as $store)
                    <option value="{{ $store['id'] }}" data-platform="{{ $store['platform'] }}"
                        @selected((string) ($filters['store_id'] ?? '') === (string) $store['id'])
                        @if (!empty($filters['platform']) && $filters['platform'] !== $store['platform']) hidden disabled @endif>
                        {{ $store['name'] }} · {{ $store['platform'] === 'shopee' ? 'Shopee' : 'TikTok Shop' }}
                    </option>
                @endforeach
            </x-gf.select-field>
            <button class="daily-date-submit" type="submit">Terapkan filter</button>
            <span class="daily-detail-muted" data-filter-loading hidden role="status">Memuat…</span>
        </form>
    </section>
    @if (!empty($data['snapshot_expired']))
        <div class="daily-detail-card daily-detail-muted" role="status">Ringkasan sebelumnya sudah kedaluwarsa atau filternya berubah. Angka di bawah memakai data terbaru. Kembali ke penjualan untuk menyegarkan rincian harian.</div>
    @endif
    @if (!empty($data['snapshot_from_report']))
        <p class="daily-detail-muted" role="status">Ringkasan mengikuti angka pada rincian harian saat dibuka. Rincian per order menampilkan data terbaru.</p>
    @endif
    @if (($profitQuality['is_estimated'] ?? false) || ($snapshot['hpp_missing_order_count'] ?? 0) > 0 || !$adsComplete)
        <div class="daily-detail-card daily-detail-muted" role="status">
            <strong>Data estimasi</strong> ·
            @if (($snapshot['hpp_missing_order_count'] ?? 0) > 0)
                {{ number_format($snapshot['hpp_missing_order_count'], 0, ',', '.') }} order memiliki HPP belum lengkap.
            @endif
            @if (($profitQuality['estimated_cogs_count'] ?? 0) > 0) HPP sebagian order memakai biaya master saat ini. @endif
            @if (($profitQuality['estimated_payout_count'] ?? 0) > 0) Payout sebagian order belum cair dan masih diestimasi. @endif
            @if (($profitQuality['unresolved_return_count'] ?? 0) > 0 || ($profitQuality['return_cogs_pending_review'] ?? 0) > 0) HPP atau payout retur perlu ditinjau. <a href="{{ route('marketplace.return-review') }}">Buka peninjauan retur</a> @endif
            @if (!$adsComplete) Data iklan belum lengkap. @endif
        </div>
    @endif
    <section class="an-sales-kpi-grid daily-kpi-grid" aria-label="Ringkasan KPI">
        @foreach ($kpis as [$label, $value, $note, $tone, $icon, $margin])
            <article class="an-sales-kpi {{ $tone }}">
                <div class="an-sales-kpi-top">
                    <span class="an-sales-kpi-label">{{ $label }}</span>
                    <span class="an-sales-kpi-icon"><i class="bi {{ $icon }}" aria-hidden="true"></i></span>
                </div>
                <div class="an-sales-kpi-value">{{ $value }}</div>
                <div class="an-sales-kpi-note">
                    <span>{{ $note }}</span>
                    @if ($margin !== null)
                        <small class="daily-kpi-margin">Margin {{ $percent($margin) }}</small>
                    @endif
                </div>
            </article>
        @endforeach
    </section>
    <section class="daily-detail-card">
        <h2>Rincian biaya &amp; payout</h2>
        <div class="daily-detail-costs">
            @foreach (['Fee marketplace tercatat' => 'sales_marketplace_fee', 'Fee afiliasi tercatat' => 'sales_affiliate_fee', 'Estimasi payout' => 'estimated_payout', 'COGS / HPP' => 'hpp_total'] as $label => $key)
                <div><span>{{ $label }} @if ($key === 'hpp_total' && ($snapshot['hpp_missing_order_count'] ?? 0) > 0)<small>· belum lengkap</small>@endif</span><strong>{{ $money($snapshot[$key] ?? null) }}</strong></div>
            @endforeach
        </div>
        <details class="daily-cost-breakdown">
            <summary>Komponen fee tercatat</summary>
            <div class="daily-detail-costs">
                @foreach (['Administrasi' => 'cash_commission_fee', 'Layanan / program' => 'cash_service_fee', 'Transaksi' => 'cash_transaction_fee'] as $label => $key)
                    <div><span>{{ $label }}</span><strong>{{ $money($snapshot[$key] ?? null) }}</strong></div>
                @endforeach
            </div>
        </details>
        <p class="daily-detail-muted mb-0 mt-2">Komponen tercatat berasal dari settlement. Estimasi payout mencakup cair dan estimasi belum cair.</p>
    </section>
    <x-gf.panel class="daily-detail-card" :flush="true">
        <h2>Rincian per order</h2>
        <p class="daily-detail-muted">Pemasukan, potongan, dan hasil akhir mengikuti halaman Penghasilan.</p>
        <div class="daily-detail-table-wrap">
            <table class="daily-income-table">
                <thead><tr><th scope="col">Order / SKU marketplace</th><th scope="col">Toko / status</th><th scope="col">Pemasukan</th><th scope="col">Potongan &amp; promo</th><th scope="col">Hasil akhir</th></tr></thead>
                <tbody>
                @forelse ($orders['data'] as $order)
                    @php
                        $income = $order['income'] ?? [];
                        $gross = (float) ($income['gross_amount'] ?? 0);
                        $pctOfGross = fn ($value) => $gross > 0 ? $percent((float) $value / $gross * 100) : '—';
                        $feeBase = (float) ($income['gross_after_voucher_toko'] ?? 0);
                        $pctOfFeeBase = fn ($value) => $feeBase > 0 ? $percent((float) $value / $feeBase * 100) : '—';
                        $source = $income['income_estimation_source'] ?? null;
                        $sourceLabel = match ($source) {
                            'payout' => 'Payout aktual',
                            'estimated_escrow' => 'Est. platform',
                            'manual_24' => 'Est. manual 24%',
                            default => !empty($income['settlement_time']) ? 'Cair · final' : 'Estimasi belum tersedia',
                        };
                    @endphp
                    <tr>
                        <td><strong class="daily-order-id">{{ $order['channel_order_id'] }}</strong>
                            @forelse ($order['items'] as $item)
                                <small>{{ $item['sku'] ?: 'SKU belum tersedia' }} · {{ $item['qty'] }} unit</small>
                            @empty
                                <small>SKU belum tersedia</small>
                            @endforelse
                        </td>
                        <td>{{ $order['store_name'] }}<small class="daily-order-status">{{ $order['status_group_label'] }}</small></td>
                        <td data-label="Pemasukan">
                            @foreach (['Gross' => 'gross_amount', 'Net' => 'gross_after_voucher_toko', 'Pembayaran pembeli' => 'buyer_paid_amount'] as $label => $key)
                                <div class="daily-money-line"><span>{{ $label }}</span><strong>{{ $money($income[$key] ?? null) }} @if ($label !== 'Gross' && isset($income[$key]))<small>{{ $pctOfGross($income[$key]) }}</small>@endif</strong></div>
                            @endforeach
                        </td>
                        <td data-label="Potongan &amp; promo">
                            @foreach (['Voucher platform' => 'voucher_platform_total', 'Voucher toko' => 'voucher_toko_total', 'Afiliasi' => 'affiliate_display', 'Marketplace' => 'display_marketplace_fee', 'Biaya penjual' => 'display_seller_burden', 'Penyesuaian' => 'adjustment_total'] as $label => $key)
                                <div class="daily-money-line"><span>{{ $label }}</span><strong>{{ isset($income[$key]) && $income[$key] != 0 ? '−'.$money($income[$key]) : '—' }} @if (isset($income[$key]) && $income[$key] != 0 && in_array($key, ['affiliate_display', 'display_marketplace_fee', 'display_seller_burden'], true))<small>{{ $pctOfFeeBase($income[$key]) }}</small>@endif</strong></div>
                            @endforeach
                        </td>
                        <td data-label="Hasil akhir">
                            <small>{{ $sourceLabel }}</small>
                            <div class="daily-money-line"><span>Penghasilan</span><strong>{{ $money($income['final_income'] ?? null) }} <small>{{ $pctOfGross($income['final_income'] ?? 0) }}</small></strong></div>
                            <div class="daily-money-line"><span>COGS</span><strong>{{ $money($income['cogs'] ?? null) }} <small>{{ $pctOfGross($income['cogs'] ?? 0) }}</small></strong></div>
                            <div class="daily-money-line"><span>Profit</span><strong>{{ $money($income['gross_profit'] ?? null) }} <small>{{ $pctOfGross(abs((float) ($income['gross_profit'] ?? 0))) }}</small></strong></div>
                            @if (!$order['cogs_complete']) <small>HPP belum lengkap</small> @endif
                        </td>
                    </tr>
                @empty
                    <tr class="daily-empty-row"><td colspan="5" class="daily-detail-muted">Belum ada order pada tanggal dan filter ini.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="daily-detail-pager">
            @if ($orders['meta']['current_page'] > 1)
                <a class="daily-detail-btn" href="{{ $dayUrl($date, $orders['meta']['current_page'] - 1) }}">‹ Sebelumnya</a>
            @endif
            <span class="daily-detail-muted">Halaman {{ $orders['meta']['current_page'] }} / {{ $orders['meta']['last_page'] }} · {{ number_format($orders['meta']['total'], 0, ',', '.') }} order</span>
            @if ($orders['meta']['current_page'] < $orders['meta']['last_page'])
                <a class="daily-detail-btn" href="{{ $dayUrl($date, $orders['meta']['current_page'] + 1) }}">Berikutnya ›</a>
            @endif
        </div>
    </x-gf.panel>
</div>
@endsection

@push('scripts')
<script>
    (() => {
        const filterForm = document.getElementById('dailyFilterForm');
        const platform = document.getElementById('dailyPlatform');
        const store = document.getElementById('dailyStore');
        if (filterForm && platform && store) {
            const filterStores = () => {
                Array.from(store.options).forEach(option => {
                    const unavailable = !!option.value && !!platform.value && option.dataset.platform !== platform.value;
                    option.hidden = unavailable;
                    option.disabled = unavailable;
                });
                if (store.selectedOptions[0]?.disabled) store.value = '';
            };
            filterStores();
            filterForm.querySelector('button[type="submit"]').hidden = true;
            platform.addEventListener('change', () => {
                store.value = '';
                filterStores();
                filterForm.requestSubmit();
            });
            store.addEventListener('change', () => filterForm.requestSubmit());
            filterForm.addEventListener('submit', () => {
                filterForm.setAttribute('aria-busy', 'true');
                filterForm.querySelector('[data-filter-loading]').hidden = false;
            });
            window.addEventListener('pageshow', () => {
                filterForm.removeAttribute('aria-busy');
                filterForm.querySelector('[data-filter-loading]').hidden = true;
            });
        }
        const form = document.getElementById('dailyDateForm');
        const input = document.getElementById('dailySelectedDate');
        if (!form || !input) return;
        const button = form.querySelector('button[type="submit"]');
        const loading = form.querySelector('[data-date-loading]');
        const picker = window.GFID?.initDate(input, {
            allowInput: false,
            onChange: () => form.requestSubmit(),
        });
        if (picker) button.hidden = true;
        form.addEventListener('submit', () => {
            form.setAttribute('aria-busy', 'true');
            loading.hidden = false;
            button.disabled = true;
        });
        window.addEventListener('pageshow', () => {
            form.removeAttribute('aria-busy');
            loading.hidden = true;
            button.disabled = false;
        });
    })();
</script>
@endpush
