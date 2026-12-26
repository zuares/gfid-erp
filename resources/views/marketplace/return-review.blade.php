@extends('layouts.app')

@section('title', 'Peninjauan Retur Marketplace')

@push('head')
<link rel="stylesheet" href="{{ asset('css/gf-blade-ui.css') }}">
<link rel="stylesheet" href="{{ asset('css/marketplace-return-review.css') }}?v={{ filemtime(public_path('css/marketplace-return-review.css')) }}">
<style>@include('marketplace.partials._analytics_select_styles')</style>
@endpush

@section('content')
@php
    $rupiah = fn ($value) => 'Rp'.number_format((float) $value, 0, ',', '.');
    $canReviewWarehouse = auth()->user()?->canAccessModule('sales') ?? false;
    $tabs = ['pending' => 'Perlu ditinjau', 'reviewed' => 'Sudah ditinjau', 'all' => 'Semua status'];
    $typeTabs = ['all' => 'Semua', 'failed' => 'Pengiriman gagal', 'return' => 'Retur'];
    $tabQuery = array_merge(request()->except(['status', 'page']), ['type' => $type]);
    $typeQuery = request()->except(['type', 'page']);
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
        <x-gf.button variant="ghost" :href="route('marketplace.returns')"><i class="bi bi-arrow-left" aria-hidden="true"></i> Retur Marketplace</x-gf.button>
    </x-slot:actions>

    @if (session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
    @endif

    <section class="rr-summary" aria-label="Ringkasan peninjauan">
        @foreach ([
            ['HPP menunggu penerimaan', $rupiah($totals['pending_cogs']), 'Barang belum diterima atau hasilnya belum ditetapkan', 'warning', 'bi-clock-history'],
            ['HPP dipulihkan', $rupiah($totals['recovered_cogs']), 'Nilai barang yang dapat dipulihkan', 'success', 'bi-check-circle'],
            ['Kerugian HPP retur', $rupiah($totals['loss']), 'Barang hilang atau penurunan nilai', 'danger', 'bi-graph-down'],
            ['Total refund', $rupiah($totals['refund']), 'Refund tercatat pada settlement marketplace', 'info', 'bi-currency-dollar'],
            ['Retur belum ditinjau', number_format($totals['pending_count'], 0, ',', '.'), 'Jumlah order yang perlu ditindaklanjuti', 'brand', 'bi-box-seam'],
        ] as [$label, $value, $note, $tone, $icon])
            <div class="rr-stat rr-stat--{{ $tone }}">
                <div class="rr-stat-top"><span>{{ $label }}</span><i class="bi {{ $icon }}" aria-hidden="true"></i></div>
                <strong>{{ $value }}</strong>
                <small>{{ $note }}</small>
            </div>
        @endforeach
    </section>

    <x-gf.panel class="rr-filter">
        <form id="rr-filter-form" method="GET" action="{{ route('marketplace.return-review') }}">
            <input type="hidden" name="status" value="{{ $status }}">
            <input type="hidden" name="type" value="{{ $type }}">
            <div class="rr-filter-grid">
                <x-gf.select-field id="rr-store" label="Toko" name="store_id" icon="bi-shop">
                        <option value="">Semua toko</option>
                        @foreach ($stores as $store)
                            <option value="{{ $store->id }}" @selected((string) ($filters['store_id'] ?? '') === (string) $store->id)>{{ $store->name }}</option>
                        @endforeach
                </x-gf.select-field>
                <div class="gf-field">
                    <label for="rr-search">Nomor retur / order / resi</label>
                    <div class="rr-search-control">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <input id="rr-search" type="search" name="search" class="form-control" value="{{ $filters['search'] ?? '' }}"
                            placeholder="Ketik sebagian nomor…" aria-describedby="rr-search-hint" maxlength="100">
                        <button type="button" class="rr-search-clear" aria-label="Hapus pencarian" title="Hapus pencarian" @if (! filled($filters['search'] ?? null)) hidden @endif>
                            <i class="bi bi-x-lg" aria-hidden="true"></i>
                        </button>
                    </div>
                    <span id="rr-search-hint" class="visually-hidden">Bisa mencari dengan sebagian nomor.</span>
                </div>
                <div class="rr-date-field gf-field" role="group" aria-label="Tanggal order">
                    <span class="gf-field-label">Tanggal order</span>
                    <x-gf.period-picker id="rr-period" input-id-prefix="rr-period-date" label=""
                        :date-from="$filters['date_from'] ?? ''" :date-to="$filters['date_to'] ?? ''"
                        :active-preset-label="! empty($filters['date_from']) ? 'Rentang tanggal' : 'Semua tanggal'"
                        :summary="! empty($filters['date_from']) ? $filters['date_from'].(! empty($filters['date_to']) ? ' – '.$filters['date_to'] : '') : 'Pilih periode'" />
                    <noscript>
                        <style>#rr-period { display: none; }</style>
                        <label>Dari <input type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}" class="form-control"></label>
                        <label>Sampai <input type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}" class="form-control"></label>
                    </noscript>
                </div>
            </div>
            <div class="rr-filter-actions">
                <a class="rr-reset-link" href="{{ route('marketplace.return-review', ['status' => $status, 'type' => $type]) }}"
                    @if (! request()->filled('store_id') && ! request()->filled('search') && ! request()->filled('date_from') && ! request()->filled('date_to')) hidden @endif>Reset filter</a>
                <span id="rr-filter-feedback" role="status" aria-live="polite" hidden>Filter gagal dimuat. <button type="submit" class="rr-reset-link">Coba lagi</button></span>
                <noscript><x-gf.button type="submit">Terapkan filter</x-gf.button></noscript>
            </div>
        </form>
    </x-gf.panel>

    <section class="rr-list" aria-labelledby="rr-list-title">
        <div class="rr-list-heading">
            <div>
                <h2 id="rr-list-title">Daftar order</h2>
            </div>
            <span class="rr-result-count">{{ number_format($paginator->total(), 0, ',', '.') }} order</span>
        </div>
        <nav class="rr-tabs rr-case-tabs" aria-label="Jenis kasus">
            @foreach ($typeTabs as $value => $label)
                <a href="{{ route('marketplace.return-review', array_merge($typeQuery, ['type' => $value])) }}"
                   class="{{ $type === $value ? 'is-active' : '' }}" @if ($type === $value) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <nav class="rr-tabs" aria-label="Status peninjauan">
            @foreach ($tabs as $value => $label)
                <a href="{{ route('marketplace.return-review', array_merge($tabQuery, ['status' => $value])) }}"
                   class="{{ $status === $value ? 'is-active' : '' }}" @if ($status === $value) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>

        <div class="rr-order-table">
            <div class="rr-table-head" aria-hidden="true">
                <span>Toko / tanggal</span><span>Nomor / Resi</span><span>Produk</span><span>HPP ditinjau</span><span>Status</span><span>Aksi</span>
            </div>
            <div class="rr-orders">
            @forelse ($paginator as $row)
                @php
                    $order = $row['order'];
                    $orderStatus = strtoupper((string) ($order->order_status ?: $order->status));
                    $failedDelivery = (bool) $order->review_failed_delivery;
                    $warehouseReceipt = $row['warehouse_receipt'] ?? null;
                    $hasReturnNumber = $row['returns']->contains(fn ($return) => filled($return->return_sn));
                    $orderNumber = $order->channel_order_id ?: $order->external_order_id;
                    $firstItem = $row['items']->first();
                    $received = $warehouseReceipt['received_qty'] ?? 0;
                    $expected = $warehouseReceipt['expected_qty'] ?? 0;
                    $complete = $received > 0 && $received >= $expected;
                @endphp
                <article class="rr-order">
                    <header class="rr-order-row">
                        <div class="rr-cell">
                            <span class="rr-mobile-label">Toko</span>
                            <div class="rr-store-detail">
                                <button type="button" class="rr-expand collapsed" data-bs-toggle="collapse" data-bs-target="#rr-detail-{{ $order->id }}"
                                    aria-expanded="false" aria-controls="rr-detail-{{ $order->id }}" aria-label="Buka atau tutup detail pesanan {{ $order->channel_order_id ?: $order->external_order_id }}">
                                    <i class="bi bi-chevron-down" aria-hidden="true"></i>
                                </button>
                                <div>
                                    <strong>{{ $order->store?->name ?? '-' }}</strong>
                                    <small>{{ $order->ordered_at?->format('d M Y') ?? $order->order_date?->format('d M Y') ?? '-' }}</small>
                                </div>
                            </div>
                        </div>
                        <div class="rr-cell">
                            <span class="rr-mobile-label">Nomor / Resi</span>
                            @foreach ($row['returns'] as $return)
                                @if (filled($return->return_sn))
                                    <h3>@include('marketplace.partials.return-review-copy', ['value' => $return->return_sn, 'label' => 'nomor retur'])</h3>
                                @endif
                            @endforeach
                            @if (filled($orderNumber))
                                @if ($hasReturnNumber)<small>@else<h3>@endif
                                    @include('marketplace.partials.return-review-copy', ['value' => $orderNumber, 'label' => 'nomor pesanan'])
                                @if ($hasReturnNumber)</small>@else</h3>@endif
                            @endif
                            <small class="rr-identifier-label">{{ $failedDelivery ? 'Resi pengiriman' : 'Resi pengembalian' }}</small>
                            @if ($failedDelivery)
                                @if (filled($order->shipping_awb_no))
                                    <strong>@include('marketplace.partials.return-review-copy', ['value' => $order->shipping_awb_no, 'label' => 'resi pengiriman'])</strong>
                                @else
                                    <small>—</small>
                                @endif
                            @elseif ($row['returns']->isEmpty())
                                <small>—</small>
                            @else
                                @foreach ($row['returns'] as $return)
                                    <div class="rr-return-tracking">
                                        @if (filled($return->tracking_number))
                                            <strong>@include('marketplace.partials.return-review-copy', ['value' => $return->tracking_number, 'label' => 'resi pengembalian'])</strong>
                                        @else
                                            <strong>—</strong>
                                        @endif
                                    </div>
                                @endforeach
                            @endif
                        </div>
                        <div class="rr-cell">
                            <span class="rr-mobile-label">Produk</span>
                            @if ($row['items']->isNotEmpty())
                                @include('marketplace.partials.return-review-product', ['item' => $firstItem])
                                @if ($row['items']->count() > 1)
                                    <small>+{{ $row['items']->count() - 1 }} produk</small>
                                @endif
                            @else
                                <small>—</small>
                            @endif
                        </div>
                        <div class="rr-cell">
                            <span class="rr-mobile-label">HPP ditinjau</span>
                            <strong>{{ $rupiah($row['recovery']['pending']) }}</strong>
                        </div>
                        <div class="rr-cell rr-status-cell">
                            <span class="rr-mobile-label">Status</span>
                            @if (! $failedDelivery)
                                @foreach ($row['returns']->filter(fn ($return) => filled($return->return_sn)) as $return)
                                    <span class="gf-badge gf-badge--neutral rr-live-tracking" data-rr-tracking-url="{{ url('/api/marketplace/stores/'.$order->store_id.'/returns/'.rawurlencode($return->return_sn).'/tracking') }}" aria-live="polite">Memuat status…</span>
                                @endforeach
                            @else
                                <x-gf.badge tone="danger" class="rr-live-tracking">Pengiriman gagal</x-gf.badge>
                            @endif
                            @if ($warehouseReceipt)
                                <div class="rr-status-stack">
                                    <x-gf.badge class="rr-status-badge" :tone="$complete ? 'success' : 'warning'">
                                        <i class="bi {{ $complete ? 'bi-check-circle' : ($received > 0 ? 'bi-box-seam' : 'bi-clock') }}" aria-hidden="true"></i>
                                        {{ $complete ? 'Diterima WH-RTS' : ($received > 0 ? 'Sebagian diterima' : 'Menunggu posting') }}
                                    </x-gf.badge>
                                    <small class="rr-status-meta">
                                        @if ($received > 0)
                                            {{ $received }}/{{ $expected }} item · WH-RTS
                                        @else
                                            {{ $warehouseReceipt['pending_qty'] }} item discan · WH-RTS
                                        @endif
                                    </small>
                                    @if ($received > 0 && $warehouseReceipt['pending_qty'] > 0)
                                        <small class="rr-status-meta">{{ $warehouseReceipt['pending_qty'] }} item menunggu posting</small>
                                    @endif
                                    @if ($row['state'] === 'pending')
                                        <small class="rr-status-meta">Keuangan perlu ditinjau</small>
                                    @endif
                                </div>
                            @else
                                <x-gf.badge class="rr-status-badge" :tone="$row['state'] === 'pending' ? 'warning' : 'success'">
                                    <i class="bi {{ $row['state'] === 'pending' ? 'bi-clock' : 'bi-check-circle' }}" aria-hidden="true"></i>
                                    {{ $row['state'] === 'pending' ? 'Perlu ditinjau' : 'Sudah ditinjau' }}
                                </x-gf.badge>
                            @endif
                        </div>
                        <div class="rr-order-actions">
                            @if ($failedDelivery)
                                @if (filled($order->channel_order_id))
                                    <x-gf.button variant="ghost" data-bs-toggle="modal" data-bs-target="#rr-tracking-modal"
                                        data-tracking-url="{{ url('/api/marketplace/stores/'.$order->store_id.'/orders/'.rawurlencode($order->channel_order_id).'/tracking') }}"
                                        data-order="{{ $order->channel_order_id }}" data-awb="{{ $order->shipping_awb_no }}">
                                        <i class="bi bi-truck" aria-hidden="true"></i> Lacak pengiriman
                                    </x-gf.button>
                                @else
                                    <x-gf.button variant="ghost" disabled>Lacak pengiriman</x-gf.button>
                                @endif
                            @else
                                @forelse ($row['returns']->filter(fn ($return) => filled($return->return_sn)) as $return)
                                    @php($returnTrackingUrl = url('/api/marketplace/stores/'.$order->store_id.'/returns/'.rawurlencode($return->return_sn).'/tracking'))
                                    <x-gf.button variant="ghost" data-bs-toggle="modal" data-bs-target="#rr-tracking-modal"
                                        aria-label="Lacak retur {{ $return->return_sn }}"
                                        data-tracking-url="{{ $returnTrackingUrl }}" data-return-tracking-url="{{ $returnTrackingUrl }}"
                                        data-order="{{ $order->channel_order_id ?: $order->external_order_id }}" data-awb="{{ $return->tracking_number }}">
                                        <i class="bi bi-truck" aria-hidden="true"></i> Lacak retur
                                    </x-gf.button>
                                @empty
                                    <x-gf.button variant="ghost" disabled title="Nomor retur belum tersedia">Lacak retur</x-gf.button>
                                @endforelse
                            @endif
                            @if ($canReviewWarehouse && $warehouseReceipt)
                                @foreach ($warehouseReceipt['documents'] as $document)
                                    <x-gf.button variant="ghost" :href="route('sales.shipment_returns.edit', $document['id'])"
                                        :aria-label="'Buka retur gudang '.($document['code'] ?: '#'.$document['id'])">
                                        <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Buka retur gudang
                                    </x-gf.button>
                                @endforeach
                            @endif
                        </div>
                    </header>
                    <div class="collapse" id="rr-detail-{{ $order->id }}">
                    <div class="rr-order-detail">

                    <div class="rr-money-grid">
                        <div class="rr-money-highlight"><span>HPP masih ditinjau</span><strong>{{ $rupiah($row['recovery']['pending']) }}</strong></div>
                        <div><span>HPP awal</span><strong>{{ $rupiah($row['cost']) }}</strong></div>
                        <div><span>HPP dipulihkan</span><strong>{{ $rupiah($row['recovery']['recovered']) }}</strong></div>
                        <div><span>Kerugian HPP</span><strong>{{ $rupiah($row['recovery']['loss']) }}</strong></div>
                        <div><span>Refund tercatat</span><strong>{{ $rupiah(abs((float) $order->settlement?->drc_adjustable_refund)) }}</strong></div>
                        <div><span>Payout settlement</span><strong>{{ $order->settlement?->settlement_time ? $rupiah($order->settlement->final_income) : 'Belum tersedia' }}</strong></div>
                    </div>

                    @if (! $row['payout_confirmed'] || $row['missing_cost'])
                        <div class="rr-notices">
                            <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                            {{ collect([! $row['payout_confirmed'] ? 'Settlement belum terkonfirmasi' : null, $row['missing_cost'] ? 'HPP item belum lengkap' : null])->filter()->implode(' · ') }}
                        </div>
                    @endif

                    <details class="rr-details">
                        <summary>Rincian biaya & item <span>({{ $row['items']->count() }})</span></summary>
                        @if ($row['items']->isNotEmpty())
                            <div class="table-responsive">
                                <table class="table table-sm mb-0">
                                    <thead><tr><th scope="col">Item</th><th scope="col">Qty</th><th scope="col">HPP awal</th></tr></thead>
                                    <tbody>
                                        @foreach ($row['items'] as $item)
                                            <tr>
                                                <td>@include('marketplace.partials.return-review-product', ['item' => $item])</td>
                                                <td>{{ $item->qty }}</td>
                                                <td>{{ $rupiah(app(\App\Services\Marketplace\MarketplaceReturnProfitService::class)->itemCost($item)) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </details>

                    @if ($warehouseReceipt)
                        <details class="rr-details rr-warehouse" open>
                            <summary>Dokumen retur gudang</summary>
                            @foreach ($warehouseReceipt['documents'] as $document)
                                <div class="rr-receipt-head rr-receipt">
                                    <strong>{{ $document['code'] ?: '#'.$document['id'] }}</strong>
                                    <span>{{ $document['status'] === 'posted' ? 'Stok sudah diposting' : 'Stok belum diposting' }}</span>
                                    @if ($canReviewWarehouse)
                                        <x-gf.button variant="ghost" :href="route($document['status'] === 'posted' ? 'sales.shipment_returns.show' : 'sales.shipment_returns.edit', $document['id'])">Buka retur gudang</x-gf.button>
                                    @endif
                                </div>
                            @endforeach
                        </details>
                    @endif

                    @if ($row['receipts'])
                        <details class="rr-details rr-warehouse">
                            <summary>Penerimaan gudang</summary>
                            @foreach ($row['receipts'] as $itemId => $entries)
                                @foreach ($entries as $entry)
                                    <div class="rr-receipt">
                                        <div class="rr-receipt-head">
                                            <strong>Item #{{ $itemId }} · Qty {{ $entry['qty'] }}</strong>
                                            <span>{{ ['pending' => 'Belum diperiksa', 'sellable' => 'Layak jual', 'damaged' => 'Rusak'][$entry['status']] ?? $entry['status'] }}</span>
                                        </div>
                                        @if ($canReviewWarehouse)
                                            <form method="POST" action="{{ route('sales.shipment_returns.profit_disposition', [$entry['return_id'], $entry['line_id']]) }}" class="rr-form">
                                                @csrf
                                                @method('PATCH')
                                                <x-gf.select-field :id="'rr-condition-'.$entry['line_id']" label="Kondisi barang" name="profit_disposition" icon="bi-box-seam">
                                                        @foreach (['sellable' => 'Layak jual', 'damaged' => 'Rusak'] as $value => $label)
                                                            <option value="{{ $value }}" @selected($entry['status'] === $value)>{{ $label }}</option>
                                                        @endforeach
                                                </x-gf.select-field>
                                                <label class="gf-field">Nilai pulih per unit jika rusak
                                                    <input type="number" name="recoverable_unit_cost" min="0" step="0.0001" value="{{ $entry['unit'] }}" class="form-control">
                                                </label>
                                                <x-gf.button variant="ghost" type="submit">Simpan kondisi</x-gf.button>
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
                            <x-gf.select-field :id="'rr-outcome-'.$order->id" label="Sisa barang" name="outcome" icon="bi-box-seam">
                                    @foreach (['pending' => 'Belum diperiksa', 'retained' => 'Tetap di pembeli', 'lost' => 'Hilang', 'mixed' => 'Campuran'] as $value => $label)
                                        <option value="{{ $value }}" @selected(($order->return_remainder_outcome ?: 'pending') === $value)>{{ $label }}</option>
                                    @endforeach
                            </x-gf.select-field>
                            <x-gf.button type="submit">Simpan</x-gf.button>
                        </form>
                    </section>
                    </div>
                    </div>
                </article>
            @empty
                <div class="rr-empty">
                    @if (filled($filters['search'] ?? null))
                        <x-gf.state title="Nomor tidak ditemukan" message="Coba potongan nomor lain atau hapus pencarian." />
                        <x-gf.button variant="ghost" :href="route('marketplace.return-review', request()->except(['search', 'page']))">Hapus pencarian</x-gf.button>
                    @else
                        <x-gf.state title="Tidak ada order" message="Coba ubah filter atau pilih status lain." />
                        <x-gf.button variant="ghost" :href="route('marketplace.return-review', ['status' => $status, 'type' => $type])">Reset filter</x-gf.button>
                    @endif
                </div>
            @endforelse
            </div>
        </div>
        @if ($paginator->hasPages())
            <div class="mt-3">{{ $paginator->links() }}</div>
        @endif
    </section>
</x-gf.page>
<div id="rr-copy-status" class="visually-hidden" role="status" aria-live="polite"></div>
@endsection

@push('modals')
<div class="modal fade" id="rr-tracking-modal" tabindex="-1" aria-labelledby="rr-tracking-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="rr-tracking-title">Pelacakan paket</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup pelacakan"></button>
            </div>
            <div class="modal-body" id="rr-tracking-body" aria-live="polite">
                <p class="text-muted mb-0">Memuat riwayat paket…</p>
            </div>
        </div>
    </div>
</div>
@endpush

@push('scripts')
<script src="{{ asset('js/marketplace-return-review.js') }}?v={{ filemtime(public_path('js/marketplace-return-review.js')) }}" defer></script>
@endpush
