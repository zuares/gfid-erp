@extends('layouts.app')

@section('title', 'Peninjauan Retur Marketplace')

@push('head')
<link rel="stylesheet" href="{{ asset('css/marketplace-return-review.css') }}">
@endpush

@section('content')
@php
    $rupiah = fn ($value) => 'Rp'.number_format((float) $value, 0, ',', '.');
    $canReviewWarehouse = auth()->user()?->canAccessModule('sales') ?? false;
    $tabs = ['pending' => 'Perlu ditinjau', 'reviewed' => 'Sudah ditinjau', 'all' => 'Semua'];
    $tabQuery = request()->except(['status', 'page']);
    $statusLabels = [
        'TO_RETURN' => 'Akan diretur', 'RETURNING' => 'Retur berjalan', 'RETURNED' => 'Retur selesai',
        'REFUND' => 'Refund', 'REFUNDED' => 'Refund selesai', 'CANCELLED' => 'Dibatalkan · pengiriman gagal',
        'CANCELED' => 'Dibatalkan · pengiriman gagal', 'SHIPPED' => 'Dalam pengiriman',
        'DIKIRIM' => 'Dalam pengiriman', 'TO_CONFIRM_RECEIVE' => 'Menunggu penerimaan',
        'DELIVERY_FAILED' => 'Pengiriman gagal', 'FAILED_DELIVERY' => 'Pengiriman gagal',
        'LOGISTICS_DELIVERY_FAILED' => 'Pengiriman gagal', 'GAGAL_KIRIM' => 'Pengiriman gagal',
        'RETURN_TO_SELLER' => 'Kembali ke penjual', 'RETURNED_TO_SELLER' => 'Kembali ke penjual',
        'UNDELIVERED' => 'Pengiriman gagal',
    ];
@endphp
<x-gf.page class="return-review" eyebrow="Marketplace" title="Peninjauan Retur & Refund"
    description="Periksa kondisi barang dan pencatatan biaya untuk pengiriman gagal, retur, atau refund.">
    <x-slot:actions>
        <a class="btn btn-outline-secondary" href="{{ route('marketplace.returns') }}"><i class="bi bi-arrow-left" aria-hidden="true"></i> Retur Marketplace</a>
    </x-slot:actions>

    @if (session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
    @endif

    <section class="rr-summary" aria-label="Ringkasan peninjauan">
        @foreach ([
            ['Perlu ditinjau', number_format($totals['pending_count'], 0, ',', '.'), 'Order menunggu pemeriksaan', 'warning', 'bi-clock-history'],
            ['Sudah ditinjau', number_format($totals['reviewed_count'], 0, ',', '.'), 'Order selesai diperiksa', 'success', 'bi-check-circle'],
            ['HPP menunggu', $rupiah($totals['pending_cogs']), 'Biaya barang belum dipastikan', 'brand', 'bi-box-seam'],
            ['Kerugian HPP tercatat', $rupiah($totals['loss']), 'Kerugian yang sudah dicatat', 'danger', 'bi-graph-down'],
        ] as [$label, $value, $note, $tone, $icon])
            <div class="rr-stat rr-stat--{{ $tone }}">
                <div class="rr-stat-top"><span>{{ $label }}</span><i class="bi {{ $icon }}" aria-hidden="true"></i></div>
                <strong>{{ $value }}</strong>
                <small>{{ $note }}</small>
            </div>
        @endforeach
    </section>

    <x-gf.panel class="rr-filter" title="Filter order" subtitle="Ringkasan mengikuti toko, pencarian, dan tanggal order yang dipilih.">
        <form method="GET" action="{{ route('marketplace.return-review') }}">
            <input type="hidden" name="status" value="{{ $status }}">
            <div class="rr-filter-grid">
                <label>Toko
                    <select name="store_id" class="form-select">
                        <option value="">Semua toko</option>
                        @foreach ($stores as $store)
                            <option value="{{ $store->id }}" @selected((string) ($filters['store_id'] ?? '') === (string) $store->id)>{{ $store->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Nomor order atau resi
                    <input type="search" name="search" class="form-control" value="{{ $filters['search'] ?? '' }}" placeholder="Cari nomor order / resi">
                </label>
                <div class="rr-date-field">
                    <label for="rr-date-range">Rentang tanggal order</label>
                    <div class="rr-date-control">
                        <input id="rr-date-range" type="text" class="form-control" placeholder="Semua tanggal" autocomplete="off" data-gf-date="off" aria-describedby="rr-date-help">
                        <button type="button" class="btn btn-outline-secondary" id="rr-clear-date" aria-label="Hapus rentang tanggal" title="Hapus rentang tanggal"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                    </div>
                    <input type="hidden" name="date_from" id="rr-date-from" value="{{ $filters['date_from'] ?? '' }}">
                    <input type="hidden" name="date_to" id="rr-date-to" value="{{ $filters['date_to'] ?? '' }}">
                    <small id="rr-date-help" class="rr-help">Pilih tanggal awal dan akhir.</small>
                    <noscript>
                        <style>.rr-date-control { display: none !important; }</style>
                        <label>Dari <input type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}" class="form-control"></label>
                        <label>Sampai <input type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}" class="form-control"></label>
                    </noscript>
                </div>
            </div>
            <div class="rr-filter-actions">
                <button class="btn btn-primary" type="submit"><i class="bi bi-funnel" aria-hidden="true"></i> Terapkan filter</button>
                <a class="btn btn-outline-secondary" href="{{ route('marketplace.return-review', ['status' => $status]) }}">Reset filter</a>
            </div>
        </form>
    </x-gf.panel>

    <section class="rr-list" aria-labelledby="rr-list-title">
        <div class="rr-list-heading">
            <div>
                <h2 id="rr-list-title">Daftar order</h2>
                <p>Pilih status untuk melihat order yang perlu ditangani atau riwayatnya.</p>
            </div>
            <span class="rr-result-count">{{ number_format($paginator->total(), 0, ',', '.') }} order</span>
        </div>
        <nav class="rr-tabs" aria-label="Status peninjauan">
            @foreach ($tabs as $value => $label)
                <a href="{{ route('marketplace.return-review', array_merge($tabQuery, ['status' => $value])) }}"
                   class="{{ $status === $value ? 'is-active' : '' }}" @if ($status === $value) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>

        <div class="rr-order-table">
            <div class="rr-table-head" aria-hidden="true">
                <span>Toko / tanggal</span><span>No. order</span><span>Produk</span><span>HPP ditinjau</span><span>Status</span><span>Aksi</span>
            </div>
            <div class="rr-orders">
            @forelse ($paginator as $row)
                @php
                    $order = $row['order'];
                    $orderStatus = strtoupper((string) ($order->order_status ?: $order->status));
                @endphp
                <article class="rr-order">
                    <header class="rr-order-row">
                        <div class="rr-cell">
                            <span class="rr-mobile-label">Toko</span>
                            <strong>{{ $order->store?->name ?? '-' }}</strong>
                            <small>{{ $order->ordered_at?->format('d M Y') ?? $order->order_date?->format('d M Y') ?? '-' }}</small>
                        </div>
                        <div class="rr-cell">
                            <span class="rr-mobile-label">Order</span>
                            <h3>{{ $order->channel_order_id ?: $order->external_order_id }}</h3>
                            <small>{{ $order->delivery_failed && in_array($orderStatus, ['SHIPPED', 'DIKIRIM', 'TO_CONFIRM_RECEIVE'], true) ? 'Pengiriman gagal' : ($statusLabels[$orderStatus] ?? $orderStatus) }}</small>
                        </div>
                        <div class="rr-cell">
                            <span class="rr-mobile-label">Produk</span>
                            @if ($row['items']->isNotEmpty())
                                @php($firstItem = $row['items']->first())
                                <strong>{{ $firstItem->item_name ?: ($firstItem->model_sku ?: ($firstItem->item_sku ?: '-')) }}</strong>
                                <small>{{ $row['items']->sum('qty') }} pcs @if ($row['items']->count() > 1) · {{ $row['items']->count() }} item @endif</small>
                            @else
                                <small>—</small>
                            @endif
                        </div>
                        <div class="rr-cell">
                            <span class="rr-mobile-label">HPP ditinjau</span>
                            <strong>{{ $rupiah($row['recovery']['pending']) }}</strong>
                        </div>
                        <div class="rr-cell">
                            <span class="rr-mobile-label">Status</span>
                            <span class="rr-badge {{ $row['state'] === 'pending' ? 'rr-badge--warning' : 'rr-badge--success' }}">
                                {{ $row['state'] === 'pending' ? 'Perlu ditinjau' : 'Sudah ditinjau' }}
                            </span>
                        </div>
                        <div class="rr-order-actions">
                            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#rr-detail-{{ $order->id }}" aria-expanded="false" aria-controls="rr-detail-{{ $order->id }}">
                                {{ $row['state'] === 'pending' ? 'Periksa' : 'Detail' }}
                            </button>
                            @if ($order->channel_order_id)
                                <button type="button" class="btn btn-outline-secondary btn-sm" aria-label="Lacak paket" data-bs-toggle="modal" data-bs-target="#rr-tracking-modal"
                                    data-tracking-url="{{ url('/api/marketplace/stores/'.$order->store_id.'/orders/'.rawurlencode($order->channel_order_id).'/tracking') }}"
                                    data-return-base="{{ url('/api/marketplace/stores/'.$order->store_id.'/returns') }}"
                                    data-order="{{ $order->channel_order_id }}" data-awb="{{ $order->shipping_awb_no }}">
                                    <i class="bi bi-truck" aria-hidden="true"></i> Lacak
                                </button>
                            @endif
                        </div>
                    </header>
                    <div class="collapse" id="rr-detail-{{ $order->id }}">
                    <div class="rr-order-detail">

                    <div class="rr-money-grid">
                        <div class="rr-money-highlight"><span>HPP masih ditinjau</span><strong>{{ $rupiah($row['recovery']['pending']) }}</strong></div>
                        <div><span>HPP awal</span><strong>{{ $rupiah($row['cost']) }}</strong></div>
                        <div><span>HPP dipulihkan</span><strong>{{ $rupiah($row['recovery']['recovered']) }}</strong></div>
                    </div>

                    @if (! $row['payout_confirmed'] || $row['missing_cost'])
                        <div class="rr-notices">
                            <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                            {{ collect([! $row['payout_confirmed'] ? 'Settlement belum terkonfirmasi' : null, $row['missing_cost'] ? 'HPP item belum lengkap' : null])->filter()->implode(' · ') }}
                        </div>
                    @endif

                    <details class="rr-details">
                        <summary>Rincian biaya & item <span>({{ $row['items']->count() }})</span></summary>
                        <div class="rr-money-grid rr-extra-money">
                            <div><span>Kerugian HPP</span><strong>{{ $rupiah($row['recovery']['loss']) }}</strong></div>
                            <div><span>Refund tercatat</span><strong>{{ $rupiah(abs((float) $order->settlement?->drc_adjustable_refund)) }}</strong></div>
                            <div><span>Payout settlement</span><strong>{{ $order->settlement?->settlement_time ? $rupiah($order->settlement->final_income) : 'Belum tersedia' }}</strong></div>
                        </div>
                        @if ($row['items']->isNotEmpty())
                            <div class="table-responsive">
                                <table class="table table-sm mb-0">
                                    <thead><tr><th scope="col">Item</th><th scope="col">Qty</th><th scope="col">HPP awal</th></tr></thead>
                                    <tbody>
                                        @foreach ($row['items'] as $item)
                                            <tr>
                                                <td>{{ $item->item_name ?: ($item->model_sku ?: ($item->item_sku ?: '-')) }}</td>
                                                <td>{{ $item->qty }}</td>
                                                <td>{{ $rupiah(app(\App\Services\Marketplace\MarketplaceReturnProfitService::class)->itemCost($item)) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </details>

                    @if ($row['receipts'])
                        <details class="rr-details rr-warehouse">
                            <summary>Penerimaan gudang</summary>
                            @foreach ($row['receipts'] as $itemId => $entries)
                                @foreach ($entries as $entry)
                                    <div class="rr-receipt">
                                        <div class="rr-receipt-head">
                                            <strong>Item #{{ $itemId }} · Qty {{ $entry['qty'] }}</strong>
                                            <span>{{ ['pending' => 'Belum diperiksa', 'sellable' => 'Layak jual', 'damaged' => 'Rusak'][$entry['status']] ?? $entry['status'] }}</span>
                                            @if ($canReviewWarehouse)
                                                <a class="btn btn-outline-secondary btn-sm" href="{{ route('sales.shipment_returns.show', $entry['return_id']) }}">Buka retur gudang</a>
                                            @endif
                                        </div>
                                        @if ($canReviewWarehouse)
                                            <form method="POST" action="{{ route('sales.shipment_returns.profit_disposition', [$entry['return_id'], $entry['line_id']]) }}" class="rr-form">
                                                @csrf
                                                @method('PATCH')
                                                <label>Kondisi barang
                                                    <select name="profit_disposition" class="form-select">
                                                        @foreach (['pending' => 'Belum diperiksa', 'sellable' => 'Layak jual', 'damaged' => 'Rusak'] as $value => $label)
                                                            <option value="{{ $value }}" @selected($entry['status'] === $value)>{{ $label }}</option>
                                                        @endforeach
                                                    </select>
                                                </label>
                                                <label>Nilai pulih per unit jika rusak
                                                    <input type="number" name="recoverable_unit_cost" min="0" step="0.0001" value="{{ $entry['unit'] }}" class="form-control">
                                                </label>
                                                <button class="btn btn-outline-primary" type="submit">Simpan kondisi</button>
                                            </form>
                                        @endif
                                    </div>
                                @endforeach
                            @endforeach
                        </details>
                    @endif

                    <section class="rr-review-section" aria-label="Pemeriksaan sisa barang">
                        <form method="POST" action="{{ route('marketplace.return-review.update', $order) }}" class="rr-form">
                            @csrf
                            @method('PATCH')
                            <label>Sisa barang
                                <select name="outcome" class="form-select">
                                    @foreach (['pending' => 'Belum diperiksa', 'retained' => 'Tetap di pembeli', 'lost' => 'Hilang', 'mixed' => 'Campuran'] as $value => $label)
                                        <option value="{{ $value }}" @selected(($order->return_remainder_outcome ?: 'pending') === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <button class="btn btn-primary" type="submit">Simpan</button>
                        </form>
                    </section>
                    </div>
                    </div>
                </article>
            @empty
                <div class="rr-empty">
                    <i class="bi bi-inbox" aria-hidden="true"></i>
                    <h3>Tidak ada order untuk ditampilkan</h3>
                    <p>Coba ubah filter atau pilih status lain.</p>
                    <a class="btn btn-outline-secondary" href="{{ route('marketplace.return-review', ['status' => $status]) }}">Reset filter</a>
                </div>
            @endforelse
            </div>
        </div>
        @if ($paginator->hasPages())
            <div class="mt-3">{{ $paginator->links() }}</div>
        @endif
    </section>
</x-gf.page>
@endsection

@push('modals')
<div class="modal fade" id="rr-tracking-modal" tabindex="-1" aria-labelledby="rr-tracking-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="rr-tracking-title">Pelacakan paket</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup pelacakan"></button>
            </div>
            <div class="modal-body" id="rr-tracking-body" aria-live="polite"></div>
        </div>
    </div>
</div>
@endpush

@push('scripts')
<script src="{{ asset('js/marketplace-return-review.js') }}" defer></script>
@endpush
