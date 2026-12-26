@extends('layouts.app')

@section('title', 'Peninjauan Retur Marketplace')

@push('head')
<style>
    .return-review { max-width: 1280px; margin: 0 auto; padding: 1rem .75rem 4rem; }
    .return-review .review-summary { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .75rem; }
    .return-review .review-box, .return-review .review-order { border: 1px solid var(--shp-border, #cbd5e1); border-radius: 10px; padding: .9rem; background: var(--card, var(--bs-body-bg, #fff)); }
    .return-review .review-label { font-size: .76rem; color: var(--shp-muted, #64748b); }
    .return-review .review-value { font-size: 1.2rem; font-weight: 800; overflow-wrap: anywhere; }
    .return-review .review-orders { display: grid; gap: .8rem; }
    .return-review .review-metrics { display: flex; flex-wrap: wrap; gap: .6rem 1.4rem; margin: .75rem 0; }
    .return-review .review-receipt { border-top: 1px solid var(--shp-border, #cbd5e1); padding: .75rem 0; }
    .return-review .review-form { display: flex; flex-wrap: wrap; align-items: end; gap: .5rem; }
    .return-review .review-form label { font-size: .8rem; }
    @media (max-width: 700px) { .return-review .review-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>
@endpush

@section('content')
@php
    $rupiah = fn ($value) => 'Rp'.number_format((float) $value, 0, ',', '.');
    $canReviewWarehouse = auth()->user()?->canAccessModule('sales') ?? false;
@endphp
<div class="return-review">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
        <div>
            <h1 class="h4 mb-1">Peninjauan Retur & Refund</h1>
            <p class="text-muted mb-0">Periksa HPP barang, kondisi penerimaan gudang, dan settlement yang masih tertunda.</p>
        </div>
        <a class="btn btn-outline-secondary btn-sm" href="{{ route('marketplace.returns') }}">Retur Marketplace</a>
    </div>

    @if (session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    <div class="review-summary mb-3">
        @foreach ([
            ['Perlu ditinjau', number_format($totals['pending_count'], 0, ',', '.')],
            ['Sudah ditinjau', number_format($totals['reviewed_count'], 0, ',', '.')],
            ['HPP menunggu pemeriksaan', $rupiah($totals['pending_cogs'])],
            ['Kerugian HPP tercatat', $rupiah($totals['loss'])],
        ] as [$label, $value])
            <div class="review-box">
                <div class="review-label">{{ $label }}</div>
                <div class="review-value">{{ $value }}</div>
            </div>
        @endforeach
    </div>

    <form method="GET" class="review-box mb-3">
        <div class="row g-2 align-items-end">
            <label class="col-6 col-md-2">Status
                <select name="status" class="form-select form-select-sm">
                    @foreach (['pending' => 'Perlu ditinjau', 'reviewed' => 'Sudah ditinjau', 'all' => 'Semua'] as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="col-6 col-md-3">Toko
                <select name="store_id" class="form-select form-select-sm">
                    <option value="">Semua toko</option>
                    @foreach ($stores as $store)
                        <option value="{{ $store->id }}" @selected((string) ($filters['store_id'] ?? '') === (string) $store->id)>{{ $store->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="col-12 col-md-3">Nomor order
                <input name="search" class="form-control form-control-sm" value="{{ $filters['search'] ?? '' }}" placeholder="Cari nomor order">
            </label>
            <label class="col-6 col-md-2">Tanggal order dari
                <input type="date" name="date_from" class="form-control form-control-sm" value="{{ $filters['date_from'] ?? '' }}">
            </label>
            <label class="col-6 col-md-2">Sampai
                <input type="date" name="date_to" class="form-control form-control-sm" value="{{ $filters['date_to'] ?? '' }}">
            </label>
        </div>
        <div class="d-flex gap-2 mt-3">
            <button class="btn btn-primary btn-sm">Terapkan</button>
            <a class="btn btn-outline-secondary btn-sm" href="{{ route('marketplace.return-review') }}">Reset</a>
        </div>
    </form>

    <div class="review-orders">
        @forelse ($paginator as $row)
            @php($order = $row['order'])
            <article class="review-order">
                <div class="d-flex justify-content-between flex-wrap gap-2">
                    <div>
                        <strong>{{ $order->channel_order_id ?: $order->external_order_id }}</strong>
                        <div class="review-label">{{ $order->store?->name ?? '-' }} · {{ $order->ordered_at?->format('d M Y') ?? $order->order_date?->format('d M Y') ?? '-' }} · {{ $order->order_status }}</div>
                    </div>
                    <span class="badge align-self-start {{ $row['state'] === 'pending' ? 'bg-warning text-dark' : 'bg-success' }}">
                        {{ $row['state'] === 'pending' ? 'Perlu ditinjau' : 'Sudah ditinjau' }}
                    </span>
                </div>
                <div class="review-metrics">
                    <div><div class="review-label">HPP awal</div><strong>{{ $rupiah($row['cost']) }}</strong></div>
                    <div><div class="review-label">HPP dipulihkan</div><strong>{{ $rupiah($row['recovery']['recovered']) }}</strong></div>
                    <div><div class="review-label">HPP masih ditinjau</div><strong>{{ $rupiah($row['recovery']['pending']) }}</strong></div>
                    <div><div class="review-label">Kerugian HPP tercatat</div><strong>{{ $rupiah($row['recovery']['loss']) }}</strong></div>
                    <div><div class="review-label">Refund tercatat</div><strong>{{ $rupiah(abs((float) $order->settlement?->drc_adjustable_refund)) }}</strong></div>
                    <div><div class="review-label">Payout settlement</div><strong>{{ $order->settlement?->settlement_time ? $rupiah($order->settlement->final_income) : 'Belum tersedia' }}</strong></div>
                </div>
                @if ($row['items']->isNotEmpty())
                    <details class="mb-2">
                        <summary>Rincian item order ({{ $row['items']->count() }})</summary>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <thead><tr><th>Item</th><th>Qty</th><th>HPP awal</th></tr></thead>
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
                    </details>
                @endif
                @if (! $row['payout_confirmed'])
                    <div class="alert alert-warning py-2 small">Refund atau penyesuaian settlement belum terkonfirmasi. Profit masih sementara.</div>
                @endif
                @if ($row['missing_cost'])
                    <div class="alert alert-warning py-2 small">HPP sebagian atau seluruh item belum tersedia. Periksa pemetaan dan HPP order.</div>
                @endif

                @if ($row['receipts'])
                    <div class="review-label fw-bold mb-1">Penerimaan gudang</div>
                    @foreach ($row['receipts'] as $itemId => $entries)
                        @foreach ($entries as $entry)
                            <div class="review-receipt">
                                <div class="d-flex flex-wrap justify-content-between gap-2">
                                    <span>Item #{{ $itemId }} · Qty {{ $entry['qty'] }} · {{ ['pending' => 'Belum diperiksa', 'sellable' => 'Layak jual', 'damaged' => 'Rusak'][$entry['status']] ?? $entry['status'] }}</span>
                                    @if ($canReviewWarehouse)
                                        <a class="btn btn-outline-secondary btn-sm" href="{{ route('sales.shipment_returns.show', $entry['return_id']) }}">Buka retur gudang</a>
                                    @endif
                                </div>
                                @if ($canReviewWarehouse)
                                    <form method="POST" action="{{ route('sales.shipment_returns.profit_disposition', [$entry['return_id'], $entry['line_id']]) }}" class="review-form mt-2">
                                        @csrf
                                        @method('PATCH')
                                        <label>Kondisi
                                            <select name="profit_disposition" class="form-select form-select-sm">
                                                @foreach (['pending' => 'Belum diperiksa', 'sellable' => 'Layak jual', 'damaged' => 'Rusak'] as $value => $label)
                                                    <option value="{{ $value }}" @selected($entry['status'] === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label>Nilai pulih/unit jika rusak
                                            <input type="number" name="recoverable_unit_cost" min="0" step="0.0001" value="{{ $entry['unit'] }}" class="form-control form-control-sm">
                                        </label>
                                        <button class="btn btn-outline-primary btn-sm">Simpan kondisi</button>
                                    </form>
                                @endif
                            </div>
                        @endforeach
                    @endforeach
                @else
                    <p class="review-label">Belum ada penerimaan gudang yang terhubung ke order ini.</p>
                @endif

                <form method="POST" action="{{ route('marketplace.return-review.update', $order) }}" class="review-form border-top pt-3 mt-2">
                    @csrf
                    @method('PATCH')
                    <label>Sisa barang tanpa penerimaan gudang
                        <select name="outcome" class="form-select form-select-sm">
                            @foreach (['pending' => 'Belum diperiksa', 'retained' => 'Tetap di pembeli', 'lost' => 'Hilang', 'mixed' => 'Campuran'] as $value => $label)
                                <option value="{{ $value }}" @selected(($order->return_remainder_outcome ?: 'pending') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="btn btn-primary btn-sm">Simpan pemeriksaan</button>
                </form>
                <div class="review-label mt-1">Simpan setelah memastikan kondisi sisa barang. HPP barang yang belum diterima tetap dibebankan.</div>
            </article>
        @empty
            <div class="review-box text-muted">Tidak ada retur sesuai filter.</div>
        @endforelse
    </div>
    <div class="mt-3">{{ $paginator->links() }}</div>
</div>
@endsection
