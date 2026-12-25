@extends('layouts.app')
@section('title', 'Detail Penjualan Harian • Marketplace')

@push('head')
<style>
    .daily-detail { display:grid; gap:1rem; max-width:1280px; margin-inline:auto; color:var(--gf-color-content,#101828); }
    .daily-detail-head, .daily-detail-actions, .daily-detail-pager { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.65rem; }
    .daily-detail h1 { font-size:clamp(1.35rem,3vw,2rem); font-weight:800; margin:.2rem 0; }
    .daily-detail h2 { font-size:1rem; font-weight:800; margin:0 0 .6rem; }
    .daily-detail-muted { color:var(--gf-color-muted,#667085); font-size:.78rem; }
    .daily-detail-card { min-width:0; padding:1rem; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:14px; background:var(--gf-color-surface,#fff); box-shadow:0 2px 5px rgba(16,24,40,.04); }
    .daily-detail-kpis { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:.65rem; }
    .daily-detail-kpi { display:grid; align-content:start; gap:.35rem; }
    .daily-detail-kpi strong { font-size:clamp(.95rem,1.6vw,1.35rem); font-weight:800; font-variant-numeric:tabular-nums; overflow-wrap:anywhere; }
    .daily-detail-kpi span { color:var(--gf-color-muted,#667085); font-size:.75rem; font-weight:700; }
    .daily-detail-kpi.is-profit { border-top:3px solid var(--gf-color-success,#14945a); }
    .daily-detail-costs { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:.55rem 1rem; }
    .daily-detail-costs div { display:flex; justify-content:space-between; gap:.5rem; padding:.45rem 0; border-bottom:1px solid var(--gf-color-line,#e4e7ec); font-size:.8rem; }
    .daily-detail-table-wrap { overflow-x:auto; }
    .daily-detail table { width:100%; border-collapse:collapse; font-size:.78rem; white-space:nowrap; }
    .daily-detail th, .daily-detail td { text-align:left; vertical-align:top; padding:.6rem .5rem; border-bottom:1px solid var(--gf-color-line,#e4e7ec); }
    .daily-detail th { color:var(--gf-color-muted,#667085); font-weight:750; }
    .daily-detail td small { display:block; color:var(--gf-color-muted,#667085); }
    .daily-detail .amount { text-align:right; font-variant-numeric:tabular-nums; }
    .daily-detail a.daily-detail-btn { display:inline-flex; align-items:center; gap:.35rem; padding:.45rem .7rem; border:1px solid var(--gf-color-line,#d0d5dd); border-radius:9px; color:inherit; text-decoration:none; font-size:.78rem; font-weight:700; }
    .daily-detail a.daily-detail-btn:hover { background:var(--gf-color-surface-muted,#f2f4f7); }
    .daily-detail a:focus-visible { outline:2px solid var(--gf-color-brand,#5b5ce2); outline-offset:2px; }
    .daily-income-table .daily-money-line { display:flex; justify-content:space-between; gap:.7rem; font-variant-numeric:tabular-nums; }
    .daily-income-table .daily-money-line span { color:var(--gf-color-muted,#667085); font-size:.72rem; }
    .daily-income-table .daily-money-line strong { font-weight:750; }
    .daily-income-table .daily-money-line small { display:inline; }
    .daily-detail-pager { margin-top:.75rem; }
    @media(max-width:850px) { .daily-detail-kpis { grid-template-columns:repeat(2,minmax(0,1fr)); } .daily-detail-costs { grid-template-columns:1fr; } }
</style>
@endpush

@section('content')
@php
    $snapshot = $data['snapshot'];
    $orders = $data['orders'];
    $ledger = $snapshot['profit_ledger'] ?? [];
    $adsComplete = (bool) ($snapshot['ads_data_quality']['is_complete'] ?? false);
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
    $dayUrl = fn ($day, $page = 1) => route('marketplace.analytics.daily', array_merge($baseQuery, ['date' => $day], $page > 1 ? ['page' => $page] : []));
    $day = \Carbon\Carbon::parse($date);
    $kpis = [
        ['Order & terjual', number_format((int) ($snapshot['order_count'] ?? 0), 0, ',', '.').' order', number_format((int) ($snapshot['product_qty'] ?? 0), 0, ',', '.').' unit', ''],
        ['Net sales', $money($snapshot['net_order_revenue'] ?? null), 'Penjualan neto', ''],
        ['Fee marketplace', $money($snapshot['marketplace_fee_estimate'] ?? null), 'Estimasi', ''],
        ['Fee afiliasi', $money($snapshot['cash_affiliate_fees'] ?? null), 'Tercatat', ''],
        ['Estimasi payout', $money($snapshot['estimated_payout'] ?? null), 'Cair + estimasi belum cair', ''],
        ['COGS / HPP', $money($snapshot['hpp_total'] ?? null), ($snapshot['hpp_missing_order_count'] ?? 0) > 0 ? 'HPP belum lengkap' : 'HPP order', ''],
        ['Estimasi gross profit', $money($snapshot['estimated_gross_profit'] ?? null), 'Sebelum iklan', 'is-profit'],
        ['Biaya iklan', $adsComplete ? $money($snapshot['ad_cost'] ?? 0) : 'Belum lengkap', 'Termasuk PPN jika tersedia', ''],
        ['Estimasi net profit', $money($snapshot['estimated_net_profit'] ?? null), $adsComplete ? 'Setelah iklan' : 'Estimasi · iklan belum lengkap', 'is-profit'],
        ['Margin sebelum iklan', $percent($ledger['margin_before_ads'] ?? null), 'Terhadap net sales', ''],
        ['Margin setelah iklan', $adsComplete ? $percent($snapshot['margin_after_ads'] ?? null) : '—', 'Terhadap net sales', ''],
    ];
@endphp
<div class="daily-detail">
    <header class="daily-detail-head">
        <div>
            <a class="daily-detail-btn" href="{{ route('marketplace.analytics', $backQuery) }}#anSalesDailyBody"><i class="bi bi-arrow-left" aria-hidden="true"></i> Kembali ke penjualan</a>
            <h1>Detail Penjualan Harian</h1>
            <div class="daily-detail-muted">{{ $day->locale('id')->translatedFormat('l, d F Y') }} · {{ $storeName ?? 'Semua toko' }} · {{ $filters['platform'] ?? 'Semua platform' }}</div>
        </div>
        <nav class="daily-detail-actions" aria-label="Navigasi tanggal">
            <a class="daily-detail-btn" href="{{ $dayUrl($day->copy()->subDay()->toDateString()) }}"><i class="bi bi-chevron-left" aria-hidden="true"></i> Hari sebelumnya</a>
            <a class="daily-detail-btn" href="{{ $dayUrl($day->copy()->addDay()->toDateString()) }}">Hari berikutnya <i class="bi bi-chevron-right" aria-hidden="true"></i></a>
        </nav>
    </header>
    @if (($snapshot['hpp_missing_order_count'] ?? 0) > 0 || !$adsComplete)
        <div class="daily-detail-card daily-detail-muted" role="status">
            <strong>Data estimasi</strong> ·
            @if (($snapshot['hpp_missing_order_count'] ?? 0) > 0)
                {{ number_format($snapshot['hpp_missing_order_count'], 0, ',', '.') }} order memiliki HPP belum lengkap.
            @endif
            @if (!$adsComplete) Data iklan belum lengkap. @endif
        </div>
    @endif
    <section class="daily-detail-kpis" aria-label="Ringkasan KPI">
        @foreach ($kpis as [$label, $value, $note, $tone])
            <article class="daily-detail-card daily-detail-kpi {{ $tone }}">
                <span>{{ $label }}</span><strong>{{ $value }}</strong><small class="daily-detail-muted">{{ $note }}</small>
            </article>
        @endforeach
    </section>
    <section class="daily-detail-card">
        <h2>Rincian biaya tercatat</h2>
        <div class="daily-detail-costs">
            @foreach (['Administrasi' => 'cash_commission_fee', 'Layanan / program' => 'cash_service_fee', 'Transaksi' => 'cash_transaction_fee', 'Afiliasi' => 'cash_affiliate_fees'] as $label => $key)
                <div><span>{{ $label }}</span><strong>{{ $money($snapshot[$key] ?? null) }}</strong></div>
            @endforeach
        </div>
        <p class="daily-detail-muted mb-0 mt-2">Komponen tercatat berasal dari settlement. Estimasi payout dapat mencakup order yang belum cair.</p>
    </section>
    <section class="daily-detail-card">
        <h2>Rincian per order</h2>
        <p class="daily-detail-muted">Angka pemasukan, potongan, dan hasil akhir mengikuti halaman Penghasilan. Estimasi net profit mengalokasikan iklan secara proporsional terhadap penjualan harian.</p>
        <div class="daily-detail-table-wrap">
            <table class="daily-income-table">
                <thead><tr><th>Order / SKU marketplace</th><th>Toko / status</th><th>Pemasukan</th><th>Potongan &amp; promo</th><th>Hasil akhir</th><th class="amount">Est. net profit</th></tr></thead>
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
                        <td><strong>{{ $order['channel_order_id'] }}</strong>
                            @forelse ($order['items'] as $item)
                                <small>{{ $item['sku'] ?: 'SKU belum tersedia' }} · {{ $item['qty'] }} unit</small>
                            @empty
                                <small>SKU belum tersedia</small>
                            @endforelse
                        </td>
                        <td>{{ $order['store_name'] }}<small>{{ $order['status_group_label'] }}</small></td>
                        <td>
                            @foreach (['Gross' => 'gross_amount', 'Net' => 'gross_after_voucher_toko', 'Pembayaran pembeli' => 'buyer_paid_amount'] as $label => $key)
                                <div class="daily-money-line"><span>{{ $label }}</span><strong>{{ $money($income[$key] ?? null) }} @if ($label !== 'Gross' && isset($income[$key]))<small>{{ $pctOfGross($income[$key]) }}</small>@endif</strong></div>
                            @endforeach
                        </td>
                        <td>
                            @foreach (['Voucher platform' => 'voucher_platform_total', 'Voucher toko' => 'voucher_toko_total', 'Afiliasi' => 'affiliate_display', 'Marketplace' => 'display_marketplace_fee', 'Biaya penjual' => 'display_seller_burden', 'Penyesuaian' => 'adjustment_total'] as $label => $key)
                                <div class="daily-money-line"><span>{{ $label }}</span><strong>{{ isset($income[$key]) && $income[$key] != 0 ? '−'.$money($income[$key]) : '—' }} @if (isset($income[$key]) && $income[$key] != 0 && in_array($key, ['affiliate_display', 'display_marketplace_fee', 'display_seller_burden'], true))<small>{{ $pctOfFeeBase($income[$key]) }}</small>@endif</strong></div>
                            @endforeach
                        </td>
                        <td>
                            <small>{{ $sourceLabel }}</small>
                            <div class="daily-money-line"><span>Penghasilan</span><strong>{{ $money($income['final_income'] ?? null) }} <small>{{ $pctOfGross($income['final_income'] ?? 0) }}</small></strong></div>
                            <div class="daily-money-line"><span>COGS</span><strong>{{ $money($income['cogs'] ?? null) }} <small>{{ $pctOfGross($income['cogs'] ?? 0) }}</small></strong></div>
                            <div class="daily-money-line"><span>Profit</span><strong>{{ $money($income['gross_profit'] ?? null) }} <small>{{ $pctOfGross(abs((float) ($income['gross_profit'] ?? 0))) }}</small></strong></div>
                            @if (!$order['cogs_complete']) <small>HPP belum lengkap</small> @endif
                        </td>
                        <td class="amount">{{ $money($order['estimated_net_profit']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="daily-detail-muted">Belum ada order pada tanggal dan filter ini.</td></tr>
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
    </section>
</div>
@endsection
