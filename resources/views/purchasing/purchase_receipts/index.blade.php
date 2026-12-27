@extends('layouts.app')

@section('title', 'Goods Receipt')

@push('head')
<link rel="stylesheet" href="{{ asset('css/gf-blade-ui.css') }}">
<link rel="stylesheet" href="{{ asset('css/grn-index.css') }}">
@endpush

@section('content')
@php
    $startIndex = $receipts->firstItem() ?? 1;
    $hasFilters = request()->filled('q') || request()->filled('supplier_id') || request()->filled('warehouse_id')
        || request()->filled('status') || request()->filled('from_date') || request()->filled('to_date');
    $advancedCount = (int) request()->filled('supplier_id') + (int) request()->filled('warehouse_id');
    $months = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    $rangeDisplay = '';
    if (request('from_date')) {
        try {
            $from = \Carbon\Carbon::parse(request('from_date'));
            $rangeDisplay = $from->day.' '.$months[$from->month - 1].' '.$from->year;
            if (request('to_date')) {
                $to = \Carbon\Carbon::parse(request('to_date'));
                $rangeDisplay = $from->day.' '.$months[$from->month - 1].($from->year !== $to->year ? ' '.$from->year : '').' – '.$to->day.' '.$months[$to->month - 1].' '.$to->year;
            }
        } catch (\Exception $e) {
            $rangeDisplay = request('from_date').(request('to_date') ? ' – '.request('to_date') : '');
        }
    }
@endphp

<div class="grn-index page-wrap">
    <x-gf.page title="Goods Receipt">
        <x-slot:actions>
            <x-gf.button :href="route('purchasing.purchase_receipts.create')">
                <i class="bi bi-plus-lg" aria-hidden="true"></i> GRN Baru
            </x-gf.button>
        </x-slot:actions>

        @if (session('success'))
            <div class="alert alert-success mb-0" role="status">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger mb-0" role="alert">{{ session('error') }}</div>
        @endif

        <section class="grn-overview" aria-label="Ringkasan Goods Receipt">
            <div class="grn-metrics">
                <div class="grn-metric"><span>Total GRN</span><strong>{{ number_format($summary->total_receipts ?? 0, 0, ',', '.') }}</strong></div>
                <div class="grn-metric"><span>Draft</span><strong>{{ number_format($summary->draft_count ?? 0, 0, ',', '.') }}</strong></div>
                <div class="grn-metric"><span>Posted</span><strong>{{ number_format($summary->posted_count ?? 0, 0, ',', '.') }}</strong></div>
                <div class="grn-metric"><span>Nilai</span><strong>Rp {{ number_format($summary->grand_total_sum ?? 0, 0, ',', '.') }}</strong></div>
            </div>
            <details class="grn-summary-more">
                <summary>Ringkasan stok <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
                <div class="grn-summary-details">
                    <span>Diterima <strong>{{ rtrim(rtrim(number_format($summary->total_qty_sum ?? 0, 2, ',', '.'), '0'), ',') }}</strong></span>
                    <span>Reject <strong>{{ rtrim(rtrim(number_format($summary->total_reject_sum ?? 0, 2, ',', '.'), '0'), ',') }}</strong></span>
                    <span>Nilai reject <strong>Rp {{ number_format($summary->total_reject_rp_sum ?? 0, 0, ',', '.') }}</strong></span>
                    @if (($summary->closed_count ?? 0) > 0)<span>Closed <strong>{{ $summary->closed_count }}</strong></span>@endif
                </div>
            </details>
        </section>

        <x-gf.panel class="grn-filter-panel">
            <form id="grn-filter-form" method="GET" action="{{ route('purchasing.purchase_receipts.index') }}" role="search">
                <input type="hidden" name="from_date" id="grn-from-date" value="{{ request('from_date') }}">
                <input type="hidden" name="to_date" id="grn-to-date" value="{{ request('to_date') }}">
                <div class="grn-filter-main">
                    <div class="gf-field grn-search-field">
                        <label for="grn-search">Cari GRN</label>
                        <div class="grn-search-control">
                            <i class="bi bi-search" aria-hidden="true"></i>
                            <input type="search" name="q" id="grn-search" value="{{ request('q') }}" placeholder="GRN, PO, item, SJ" class="form-control" autocomplete="off">
                            <button type="button" id="grn-search-clear" aria-label="Hapus pencarian" title="Hapus pencarian" @if (!request()->filled('q')) hidden @endif><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                        </div>
                    </div>
                    <div class="gf-field grn-date-field">
                        <label for="grn-date-range">Tanggal</label>
                        <input type="text" id="grn-date-range" value="{{ $rangeDisplay }}" placeholder="Semua tanggal" autocomplete="off" data-gf-date="off" class="form-control" readonly>
                    </div>
                    <div class="gf-field grn-status-field">
                        <label for="grn-status">Status</label>
                        <select name="status" id="grn-status" class="form-select grn-filter-auto">
                            <option value="">Semua</option>
                            <option value="draft" @selected(request('status') === 'draft')>Draft</option>
                            <option value="posted" @selected(request('status') === 'posted')>Posted</option>
                            <option value="closed" @selected(request('status') === 'closed')>Closed</option>
                        </select>
                    </div>
                    <button type="submit" class="gf-button gf-button--ghost grn-submit">Terapkan</button>
                </div>
                <details class="grn-extra-filters" @if ($advancedCount) open @endif>
                    <summary>Filter lainnya @if ($advancedCount)<span class="grn-filter-count">{{ $advancedCount }}</span>@endif <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
                    <div class="grn-filter-extra-grid">
                        <div class="gf-field">
                            <label for="grn-supplier">Supplier</label>
                            <select name="supplier_id" id="grn-supplier" class="form-select grn-filter-auto">
                                <option value="">Semua supplier</option>
                                @foreach ($suppliers as $supplier)
                                    <option value="{{ $supplier->id }}" @selected((string) request('supplier_id') === (string) $supplier->id)>{{ $supplier->code }} — {{ $supplier->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="gf-field">
                            <label for="grn-warehouse">Gudang</label>
                            <select name="warehouse_id" id="grn-warehouse" class="form-select grn-filter-auto">
                                <option value="">Semua gudang</option>
                                @foreach ($warehouses as $warehouse)
                                    <option value="{{ $warehouse->id }}" @selected((string) request('warehouse_id') === (string) $warehouse->id)>{{ $warehouse->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </details>
                <div class="grn-filter-footer">
                    <span class="grn-result-count" role="status">{{ number_format($receipts->total(), 0, ',', '.') }} hasil</span>
                    @if ($hasFilters)
                        <x-gf.button variant="ghost" size="small" :href="route('purchasing.purchase_receipts.index')">Reset</x-gf.button>
                    @endif
                    <div class="grn-export-controls">
                        <label for="grn-pdf-group-by">Format PDF</label>
                        <select name="group_by" id="grn-pdf-group-by" class="form-select" aria-label="Format PDF">
                            <option value="">Detail</option>
                            <option value="po" @selected(request('group_by') === 'po')>Per PO</option>
                            <option value="item" @selected(request('group_by') === 'item')>Per item</option>
                        </select>
                        <x-gf.button type="button" variant="ghost" id="btnPreviewGrnPdf" :data-export-url="route('purchasing.purchase_receipts.export')"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Preview PDF</x-gf.button>
                    </div>
                </div>
            </form>
        </x-gf.panel>

        <x-gf.panel title="Daftar penerimaan" :flush="true" class="grn-list-panel">
            @if (isset($summary) && $summary->last_date)
                <x-slot:actions><span class="grn-last-date">Terakhir {{ id_date($summary->last_date) }}</span></x-slot:actions>
            @endif
            <div class="grn-table-scroll">
                <table class="table grn-table mb-0">
                    <thead><tr>
                        <th scope="col">GRN / Tanggal</th>
                        <th scope="col">Supplier / Gudang</th>
                        <th scope="col" class="text-end">Total</th>
                        <th scope="col" class="text-end">Reject</th>
                        <th scope="col">Pembayaran</th>
                        <th scope="col">Status</th>
                        <th scope="col" aria-label="Aksi"></th>
                    </tr></thead>
                    <tbody>
                        @include('purchasing.purchase_receipts._rows', ['receipts' => $receipts, 'startIndex' => $startIndex])
                    </tbody>
                </table>
            </div>
            @if ($receipts->hasPages())
                <div class="grn-pagination">{{ $receipts->links() }}</div>
            @endif
        </x-gf.panel>
    </x-gf.page>
</div>

<div class="modal fade grn-pdf-modal" id="grnPdfPreviewModal" tabindex="-1" aria-labelledby="grnPdfPreviewTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-fullscreen-sm-down modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header"><h2 class="modal-title fs-6" id="grnPdfPreviewTitle">Preview laporan GRN</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
            <div class="modal-body p-0"><iframe id="grnPdfPreviewFrame" class="grn-pdf-preview-frame" title="Preview laporan GRN"></iframe></div>
            <div class="modal-footer">
                <x-gf.button type="button" variant="ghost" data-bs-dismiss="modal">Tutup</x-gf.button>
                <x-gf.button id="btnDownloadGrnPdf" href="#"><i class="bi bi-download" aria-hidden="true"></i> Unduh PDF</x-gf.button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('grn-filter-form');
    if (!form) return;
    const previewButton = document.getElementById('btnPreviewGrnPdf');
    const previewFrame = document.getElementById('grnPdfPreviewFrame');
    const downloadButton = document.getElementById('btnDownloadGrnPdf');
    const previewModal = document.getElementById('grnPdfPreviewModal');
    function buildPdfUrl(preview) {
        const exportUrl = new URL(previewButton.dataset.exportUrl, window.location.origin);
        const params = new URLSearchParams(new FormData(form));
        if (preview) params.set('preview', '1');
        exportUrl.search = params.toString();
        return exportUrl.toString();
    }
    previewButton?.addEventListener('click', function () {
        if (!window.bootstrap || !previewFrame || !previewModal) return;
        previewFrame.src = buildPdfUrl(true);
        downloadButton.href = buildPdfUrl(false);
        bootstrap.Modal.getOrCreateInstance(previewModal).show();
    });
    previewModal?.addEventListener('hidden.bs.modal', function () { previewFrame.src = 'about:blank'; });

    form.querySelectorAll('.grn-filter-auto').forEach(function (select) {
        select.addEventListener('change', function () { form.requestSubmit(); });
    });
    const search = document.getElementById('grn-search');
    const clear = document.getElementById('grn-search-clear');
    let searchTimer;
    search?.addEventListener('input', function () {
        clear.hidden = !search.value;
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () { form.requestSubmit(); }, 500);
    });
    clear?.addEventListener('click', function () {
        clearTimeout(searchTimer);
        search.value = '';
        clear.hidden = true;
        search.focus();
        form.requestSubmit();
    });

    const rangeInput = document.getElementById('grn-date-range');
    const fromHidden = document.getElementById('grn-from-date');
    const toHidden = document.getElementById('grn-to-date');
    if (rangeInput && window.flatpickr) {
        const months = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
        const fmt = (date, year) => date.getDate() + ' ' + months[date.getMonth()] + (year ? ' ' + date.getFullYear() : '');
        flatpickr(rangeInput, {
            mode: 'range', dateFormat: 'Y-m-d', locale: { firstDayOfWeek: 1 }, allowInput: false,
            defaultDate: [fromHidden.value, toHidden.value].filter(Boolean),
            onChange: function (dates, dateStr, fp) {
                if (dates.length === 1) {
                    fromHidden.value = flatpickr.formatDate(dates[0], 'Y-m-d');
                    toHidden.value = '';
                    fp.input.value = fmt(dates[0], true) + ' …';
                } else if (dates.length === 2) {
                    fromHidden.value = flatpickr.formatDate(dates[0], 'Y-m-d');
                    toHidden.value = flatpickr.formatDate(dates[1], 'Y-m-d');
                    fp.input.value = fmt(dates[0], dates[0].getFullYear() !== dates[1].getFullYear()) + ' – ' + fmt(dates[1], true);
                    form.requestSubmit();
                }
            },
        });
    }
});
</script>
@endpush
