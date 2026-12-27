{{-- resources/views/purchasing/purchase_receipts/show.blade.php --}}
@extends('layouts.app')

@section('title', 'GRN ' . $receipt->code)

@push('head')
<link rel="stylesheet" href="{{ asset('css/gf-blade-ui.css') }}">
<style>
  .grn-page { max-width:var(--gf-content-max,1280px); margin-inline:auto; padding:var(--gf-space-section,24px) .75rem 4rem; }

  .grn-page .mono {
    font-variant-numeric: tabular-nums;
    font-family: ui-monospace,SFMono-Regular,Menlo,Consolas,"Liberation Mono";
  }

  .grn-header{
    position:sticky; top:0; z-index:300;
    display:flex; justify-content:space-between; align-items:center;
    gap:.75rem; flex-wrap:wrap;
    padding:.75rem; margin-inline:-.75rem; margin-bottom:var(--gf-space-section,24px);
    background:var(--gf-color-surface,var(--card)); border-bottom:1px solid var(--gf-color-line,var(--line));
  }
  .grn-title { margin:0; color:var(--gf-color-content,var(--text)); font-size:clamp(1.2rem,2vw,1.5rem); font-weight:750; line-height:1.2; }
  .grn-code { color:var(--gf-color-muted,var(--muted)); font-size:.8rem; margin-top:.2rem; }
  .grn-actions { display:flex; align-items:center; gap:.5rem; flex-wrap:wrap; }
  .grn-action-menu .dropdown-menu { min-width:210px; border-radius:var(--gf-radius-control,10px); padding:.35rem 0; }
  .grn-action-menu .dropdown-item { min-height:var(--gf-touch-target,44px); display:flex; align-items:center; padding:.55rem .75rem; font-size:.85rem; }
  .grn-action-menu .dropdown-item:focus-visible { outline:2px solid var(--gf-color-brand); outline-offset:-2px; }

  .grn-section-title { margin:0; font-size:1rem; font-weight:700; }
  .grn-data-panel { overflow:hidden; }

  /* Info label/value */
  .grn-page .info-label {
    font-size:.72rem;
    text-transform:uppercase;
    letter-spacing:.06em;
    color:var(--gf-color-muted,var(--muted));
    font-weight:600;
    margin-bottom:.2rem;
  }

  .grn-overview-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:1rem; margin:0; }
  .grn-overview-grid dt { color:var(--gf-color-muted,var(--muted)); font-size:.75rem; font-weight:650; }
  .grn-overview-grid dd { margin:.25rem 0 0; font-size:.95rem; font-weight:650; overflow-wrap:anywhere; }
  .grn-qc-state { margin-top:1rem; padding:1rem; border:1px solid var(--gf-color-line,var(--line)); border-radius:var(--gf-radius-control,10px); }
  .grn-qc-state--success { border-color:color-mix(in srgb,var(--gf-color-success) 35%,var(--gf-color-line)); background:color-mix(in srgb,var(--gf-color-success) 6%,var(--gf-color-surface)); }
  .grn-qc-state--warning { border-color:color-mix(in srgb,var(--gf-color-warning) 35%,var(--gf-color-line)); background:color-mix(in srgb,var(--gf-color-warning) 6%,var(--gf-color-surface)); }

  /* Detail table */
  .grn-detail-wrapper { overflow-x:auto; }
  .grn-detail-wrapper table { min-width:760px; }
  .grn-detail-wrapper:focus-visible { outline:2px solid var(--gf-color-brand); outline-offset:-2px; }
  @media (min-width:992px){
    .grn-detail-wrapper { max-height:55vh; overflow-y:auto; }
    .grn-detail-wrapper::-webkit-scrollbar { width:5px; }
    .grn-detail-wrapper::-webkit-scrollbar-thumb { background:color-mix(in srgb,var(--muted) 50%,transparent); border-radius:999px; }
  }

  .grn-detail-wrapper table thead th {
    background:color-mix(in srgb,var(--card) 90%,var(--bg) 10%);
    border-bottom-color:var(--line);
    font-size:.72rem;
    text-transform:uppercase;
    letter-spacing:.05em;
    padding:.5rem .75rem;
    white-space:nowrap;
  }
  .grn-detail-wrapper table tbody td {
    border-bottom-color:var(--line);
    vertical-align:middle;
    padding:.45rem .75rem;
    font-size:.82rem;
  }
  .grn-detail-wrapper table tfoot td {
    border-top:2px solid var(--line);
    padding:.5rem .75rem;
    font-size:.83rem;
  }
  .grn-page .lot-extra  { font-size:.72rem; }
  .grn-page .th-full    { display:inline; }
  .grn-page .th-abbr    { display:none; }
  .grn-page .val-full   { display:inline; }
  .grn-page .val-mobile { display:none; }

  @media (max-width:767.98px){
    .grn-page { padding-inline:.75rem; }
    .grn-header { align-items:flex-start; }
    .grn-actions { width:100%; }
    .grn-overview-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
    .grn-detail-wrapper table thead th { font-size:.67rem; }
    .grn-detail-wrapper table tbody td { font-size:.76rem; }
    .grn-page .th-full { display:none; }
    .grn-page .th-abbr { display:inline; }
    .grn-page .val-full { display:none; }
    .grn-page .val-mobile { display:inline; }
    .grn-page .cell-item-name { display:none; }
    .grn-page .cell-item-code { font-size:.8rem; color:var(--gf-color-content,var(--text)); font-weight:600; }
    .grn-page .lot-extra { display:none; }
  }
</style>
@endpush

@section('content')
@php
  $user = auth()->user();
  $role = strtolower((string)($user->role ?? ''));

  $isOwner = $user?->isOwner() ?? false;
  $isAdmin = $role === 'admin';
  $canSeeMoney = $isOwner;          // hanya owner
  $canManage = $isOwner || $isAdmin;

  // ===== ROUTE SAFE CHECK =====
  $router = app('router');

  $isDraft = $receipt->status === 'draft';
  $isPosted = $receipt->status === 'posted';
  $canCreateSupplierInvoice = $isPosted
      && ($isOwner || in_array($role, ['accounting', 'developer'], true))
      && !$receipt->is_replacement
      && $receipt->order
      && $router->has('purchasing.supplier_invoices.create');
  $canPayReceipt = $isPosted
      && $canSeeMoney
      && !$receipt->is_replacement
      && (float) ($receiptPaymentOutstanding ?? 0) > \App\Models\PurchaseOrder::paymentRoundingTolerance();

  $returnCreateRouteName = null;
  foreach ([
    'purchasing.grn.returns.create',
    'purchasing.purchasing.grn.returns.create',
  ] as $nm) {
    if ($router->has($nm)) { $returnCreateRouteName = $nm; break; }
  }

  $returnShowRouteName = $router->has('purchasing.purchase_returns.show')
    ? 'purchasing.purchase_returns.show'
    : null;

  // ===== RETURNS LIST (robust) =====
  $returns = collect();
  if (isset($receipt->purchaseReturns)) $returns = $receipt->purchaseReturns;
  elseif (isset($receipt->returns)) $returns = $receipt->returns;

  $returns = $returns instanceof \Illuminate\Support\Collection ? $returns : collect($returns);

  $hasAnyReturn = $returns->count() > 0;
  $postedReturns = $returns->where('status','posted')->where('voided_at', null);
  $draftReturns  = $returns->where('status','draft')->where('voided_at', null);
  $activeReturns = $postedReturns->merge($draftReturns); // non-voided only

  // ✅ rule aman: unpost hanya jika belum pernah return
  $canUnpostSafely = $isPosted && $canManage && !$hasAnyReturn;

  // Cek apakah harga sudah ada (untuk warning admin)
  // Cek: grand_total GRN > 0, atau minimal 1 PO line punya harga > 0
  $grnHasPrice = (float) ($receipt->grand_total ?? 0) > 0;
  if (!$grnHasPrice && $isDraft && $isAdmin) {
      $poId = $receipt->purchase_order_id ?? null;
      if ($poId) {
          $grnHasPrice = \Illuminate\Support\Facades\DB::table('purchase_order_lines')
              ->where('purchase_order_id', $poId)
              ->where('unit_price', '>', 0)
              ->exists();
      }
  }

  // Return yang “utama” untuk CTA:
  $primaryDraftReturn = $draftReturns->sortByDesc('id')->first();
  $primaryAnyReturn = $activeReturns->sortByDesc('id')->first(); // hanya non-voided
  $hasDocumentDetails = ($receipt->purchase_order_id && $receipt->purchaseOrder)
      || ($receipt->is_replacement && $receipt->purchase_return_id && $receipt->returnOrigin)
      || filled($receipt->surat_jalan_no)
      || filled($receipt->notes)
      || ($isPosted && $hasAnyReturn);
@endphp

<div class="page-wrap grn-page">

    <header class="grn-header">
      {{-- Kiri --}}
      <div style="min-width:0;">
        <div class="d-flex align-items-center gap-2 flex-wrap">
          <h1 class="grn-title">Penerimaan Barang</h1>
          @if ($isPosted)
            <x-gf.badge tone="success">Posted</x-gf.badge>
          @elseif ($isDraft)
            <x-gf.badge>Draft</x-gf.badge>
          @else
            <x-gf.badge>{{ ucfirst($receipt->status) }}</x-gf.badge>
          @endif
          @if($receipt->is_replacement)
            <x-gf.badge>Pengganti</x-gf.badge>
          @endif
        </div>
        <div class="grn-code mono">{{ $receipt->code }}</div>
      </div>

      <div class="grn-actions">
        <x-gf.button variant="ghost" size="small" :href="route('purchasing.purchase_receipts.index')">
          <i class="bi bi-arrow-left" aria-hidden="true"></i>Kembali
        </x-gf.button>

        @if ($canManage)
          <x-gf.button size="small" :href="route('purchasing.purchase_orders.create', ['supplier_id' => $receipt->supplier_id])">
            <i class="bi bi-plus-lg" aria-hidden="true"></i>PO Baru
          </x-gf.button>
        @endif

        @if (($isDraft && $canManage) || $isPosted)
          <div class="dropdown grn-action-menu d-inline-block">
            <x-gf.button variant="ghost" size="small" class="dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
              <i class="bi bi-three-dots-vertical" aria-hidden="true"></i>Lainnya
            </x-gf.button>
            <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0">
              @if ($isDraft && $canManage)
                <li>
                  <a href="{{ route('purchasing.purchase_receipts.edit', $receipt->id) }}" class="dropdown-item">
                    <i class="bi bi-pencil me-2"></i>Edit GRN
                  </a>
                </li>
                <li>
                  @if ($isAdmin && !$grnHasPrice)
                    <button type="button" class="dropdown-item disabled" disabled
                            title="Harga belum diisi di PO. Hubungi owner.">
                      <i class="bi bi-check-lg me-2"></i>Post GRN
                    </button>
                  @else
                    <form action="{{ route('purchasing.purchase_receipts.post', $receipt->id) }}" method="POST"
                          onsubmit="if(confirm('Post GRN ini?\n\n• Stok akan bertambah\n• Jurnal akan tercatat')){ this.querySelector('button[type=submit]').disabled = true; return true; } return false;">
                      @csrf
                      <button type="submit" class="dropdown-item text-success">
                        <i class="bi bi-check-lg me-2"></i>Post GRN
                      </button>
                    </form>
                  @endif
                </li>
              @endif
              @if ($canCreateSupplierInvoice)
                <li>
                  <a href="{{ route('purchasing.supplier_invoices.create', ['purchase_order_id' => $receipt->order->id]) }}"
                     class="dropdown-item" title="Buat draft invoice dari GRN Posted">
                    <i class="bi bi-receipt me-2"></i>Buat Invoice Supplier
                  </a>
                </li>
              @endif
              @if ($isPosted && $canManage)
                @if ($primaryDraftReturn && $returnShowRouteName)
                  <li>
                    <a href="{{ route($returnShowRouteName, $primaryDraftReturn->id) }}" class="dropdown-item"
                       onclick="return confirm('Sudah ada RETURN draft untuk GRN ini. Buka draft return?');">
                      <i class="bi bi-arrow-return-left me-2"></i>Lanjut Return
                    </a>
                  </li>
                @elseif ($primaryAnyReturn && $returnShowRouteName)
                  <li>
                    <a href="{{ route($returnShowRouteName, $primaryAnyReturn->id) }}" class="dropdown-item">
                      <i class="bi bi-eye me-2"></i>Lihat Return
                    </a>
                  </li>
                @elseif ($returnCreateRouteName)
                  <li>
                    <form action="{{ route($returnCreateRouteName, $receipt->id) }}" method="POST"
                          onsubmit="return confirm('Buat draft RETURN dari GRN ini?');">
                      @csrf
                      <button type="submit" class="dropdown-item">
                        <i class="bi bi-arrow-return-left me-2"></i>Return
                      </button>
                    </form>
                  </li>
                @endif
              @endif
              @if ($canPayReceipt)
                <li>
                  <button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#modalGrnPayment">
                    <i class="bi bi-cash-coin me-2"></i>Bayar GRN
                  </button>
                </li>
              @endif
              @if ($receipt->order)
                <li>
                  <a href="{{ route('purchasing.purchase_orders.show', $receipt->order->id) }}" class="dropdown-item">
                    <i class="bi bi-file-earmark-text me-2"></i>Kembali ke PO
                  </a>
                </li>
              @endif
              <li>
                <a href="{{ route('purchasing.purchase_receipts.barcode', $receipt->id) }}"
                   class="dropdown-item" target="_blank">
                  <i class="bi bi-upc-scan me-2"></i>Cetak Barcode
                </a>
              </li>
              @if (($isDraft && $canManage) || $canUnpostSafely)
                <li><hr class="dropdown-divider"></li>
              @endif
              @if ($isDraft && $canManage)
                <li>
                  <form action="{{ route('purchasing.purchase_receipts.destroy', $receipt->id) }}" method="POST"
                        onsubmit="return confirm('Hapus dokumen Draft Penerimaan Barang ini?');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="dropdown-item text-danger">
                      <i class="bi bi-trash me-2"></i>Hapus Draft
                    </button>
                  </form>
                </li>
              @endif
              @if ($canUnpostSafely)
                <li>
                  <form action="{{ route('purchasing.purchase_receipts.unpost', $receipt->id) }}" method="POST"
                        onsubmit="if(confirm('UNPOST GRN ini? Stok akan dibalik dan jurnal di-void.')){ this.querySelector('button[type=submit]').disabled = true; return true; } return false;">
                    @csrf
                    <button type="submit" class="dropdown-item text-danger">
                      <i class="bi bi-x-circle me-2"></i>Unpost GRN
                    </button>
                  </form>
                </li>
              @endif
            </ul>
          </div>
        @endif
      </div>
    </header>

    {{-- ALERTS --}}
    @if (session('success'))
      <div class="alert alert-success py-2 mb-3" role="status">{{ session('success') }}</div>
    @endif
    @if (session('error'))
      <div class="alert alert-danger py-2 mb-3" role="alert">{{ session('error') }}</div>
    @endif

    @if ($isDraft && $isAdmin && !$grnHasPrice)
      <div class="alert alert-warning py-2 mb-3" role="alert">
        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Belum bisa post. Hubungi owner.
      </div>
    @elseif ($isDraft && $isOwner && (float)($receipt->grand_total ?? 0) <= 0)
      <div class="alert alert-warning py-2 mb-3" role="alert">
        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Harga belum diisi. Lengkapi di GRN atau PO sebelum posting.
      </div>
    @elseif ($isDraft)
      <div class="alert alert-info py-2 mb-3" role="status">
        <i class="bi bi-info-circle me-1" aria-hidden="true"></i>Stok dan jurnal tercatat setelah GRN di-post.
      </div>
    @endif

    <x-gf.panel class="mb-3" aria-label="Ringkasan penerimaan">
      <dl class="grn-overview-grid">
        <div>
          <dt>Supplier</dt>
          <dd>{{ $receipt->supplier->name ?? '—' }}</dd>
        </div>
        <div>
          <dt>Gudang</dt>
          <dd>{{ $receipt->warehouse->name ?? '—' }}</dd>
        </div>
        <div>
          <dt>Tanggal</dt>
          <dd class="mono">{{ $receipt->date?->format('d/m/Y') ?? '—' }}</dd>
        </div>
        @if ($canSeeMoney)
          <div>
            <dt>Total</dt>
            <dd class="mono">{{ rupiah($receipt->grand_total ?? 0) }}</dd>
          </div>
        @endif
      </dl>
    </x-gf.panel>

    @if ($canSeeMoney)
      <x-gf.panel class="mb-3">
        <div class="d-flex align-items-start justify-content-between gap-3 flex-wrap">
          <div>
            <h2 class="grn-section-title">Pembayaran</h2>
          </div>
          <div class="text-end">
            <div class="text-muted" style="font-size:.72rem;">Sudah dibayar</div>
            <div class="mono fw-semibold">{{ rupiah($receiptPaymentTotal ?? 0) }}</div>
          </div>
          <div class="text-end">
            <div class="text-muted" style="font-size:.72rem;">Sisa GRN</div>
            @if ($isPosted)
              <div class="mono fw-bold {{ ($receiptPaymentOutstanding ?? 0) > 0.0001 ? 'text-danger' : 'text-success' }}">
                {{ rupiah($receiptPaymentOutstanding ?? 0) }}
              </div>
            @else
              <div class="mono fw-bold text-muted">—</div>
            @endif
          </div>
        </div>

        @if ($receipt->payments->whereNull('voided_at')->where('type', 'payment')->isNotEmpty())
          <div class="table-responsive mt-3">
            <table class="table table-sm align-middle mb-0" style="font-size:.8rem;">
              <thead>
                <tr>
                  <th>Tanggal</th>
                  <th>Metode</th>
                  <th>Referensi</th>
                  <th class="text-end">Nominal</th>
                  <th class="text-end">Aksi</th>
                </tr>
              </thead>
              <tbody>
                @foreach ($receipt->payments->whereNull('voided_at')->where('type', 'payment') as $grnPayment)
                  <tr>
                    <td class="mono">{{ $grnPayment->date?->format('d/m/Y') ?? '-' }}</td>
                    <td>{{ $grnPayment->paymentMethod?->name ?? '-' }}</td>
                    <td class="mono">{{ $grnPayment->ref_no ?: '-' }}</td>
                    <td class="text-end mono">{{ rupiah($grnPayment->amount) }}</td>
                    <td class="text-end">
                      @if ($isOwner && $receipt->purchase_order_id)
                        <form method="POST" class="d-inline"
                              action="{{ route('purchasing.purchase_orders.payments.void', [$receipt->purchase_order_id, $grnPayment->id]) }}"
                              onsubmit="return confirm('VOID pembayaran GRN ini? Jurnal pembayaran akan direversal.');">
                          @csrf
                          <x-gf.button variant="danger" size="small" type="submit">Void</x-gf.button>
                        </form>
                      @endif
                    </td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        @endif
      </x-gf.panel>
    @endif

    <div class="row g-3 mb-3">

      @if ($hasDocumentDetails)
      <div class="col-12 col-lg-6 order-1">
        <x-gf.panel title="Dokumen" class="h-100">

            <dl class="row mb-0 small">
              @if ($receipt->purchase_order_id && $receipt->purchaseOrder)
                <dt class="col-sm-4">PO</dt>
                <dd class="col-sm-8">
                  <a href="{{ route('purchasing.purchase_orders.show', $receipt->purchase_order_id) }}" class="text-decoration-none">
                    {{ $receipt->purchaseOrder->code }}
                  </a>
                </dd>
              @endif

              @if ($receipt->is_replacement && $receipt->purchase_return_id && $receipt->returnOrigin)
                <dt class="col-sm-4">Retur asal</dt>
                <dd class="col-sm-8">
                  <a href="{{ route('purchasing.purchase_returns.show', $receipt->purchase_return_id) }}" class="text-decoration-none">
                    {{ $receipt->returnOrigin->code }}
                  </a>
                </dd>
              @endif

              @if ($receipt->surat_jalan_no)
              <dt class="col-sm-4">Surat jalan</dt>
              <dd class="col-sm-8 mono">{{ $receipt->surat_jalan_no }}</dd>
              @endif

              @if ($receipt->notes)
                <dt class="col-sm-4">Catatan</dt>
                <dd class="col-sm-8">{{ $receipt->notes }}</dd>
              @endif
            </dl>

            @if($isPosted && $hasAnyReturn)
              <hr class="my-3" style="border-color:var(--line);">

              <div class="small">
                <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                  <div class="fw-semibold">Return</div>
                  <x-gf.badge>{{ $returns->count() }}</x-gf.badge>
                </div>

                  <div class="d-flex flex-column gap-1">
                    @foreach($returns->sortByDesc('id')->take(8) as $r)
                      @php
                        $st = strtoupper($r->status ?? '-');
                        $isVoid = !empty($r->voided_at);
                      @endphp

                      <div class="d-flex justify-content-between align-items-center gap-2">
                        <div class="mono">
                          {{ $r->code ?? ('RET#'.$r->id) }}
                          <span class="text-muted">•</span>
                          <span class="text-muted">{{ $st }}</span>
                          @if($isVoid) <span class="text-danger ms-1">VOID</span> @endif
                        </div>

                        @if($returnShowRouteName)
                          <x-gf.button variant="ghost" size="small" :href="route($returnShowRouteName, $r->id)">Buka</x-gf.button>
                        @endif
                      </div>
                    @endforeach
                  </div>

                  @if($returns->count() > 8)
                    <div class="text-muted mt-2">8 terbaru</div>
                  @endif
              </div>
            @endif
        </x-gf.panel>
      </div>{{-- /col --}}
      @endif

      @if ($canSeeMoney)
        <div class="col-12 {{ $hasDocumentDetails ? 'col-lg-6' : '' }} order-2">
          <x-gf.panel title="Rincian nilai" class="h-100">

            <dl class="row mb-0" style="font-size:.84rem;">
              <dt class="col-sm-5 info-label mb-1">Subtotal</dt>
              <dd class="col-sm-7 text-end mono mb-1">{{ rupiah($receipt->subtotal ?? 0) }}</dd>

              <dt class="col-sm-5 info-label mb-1">Diskon</dt>
              <dd class="col-sm-7 text-end mono mb-1">{{ rupiah($receipt->discount ?? 0) }}</dd>

              <dt class="col-sm-5 info-label mb-1">PPN ({{ decimal_id($receipt->tax_percent ?? 0, 2) }}%)</dt>
              <dd class="col-sm-7 text-end mono mb-1">{{ rupiah($receipt->tax_amount ?? 0) }}</dd>

              <dt class="col-sm-5 info-label mb-2">Ongkir</dt>
              <dd class="col-sm-7 text-end mono mb-2">{{ rupiah($receipt->shipping_cost ?? 0) }}</dd>
            </dl>

          </x-gf.panel>
        </div>
      @endif

      {{-- 3) DETAIL BARANG DITERIMA --}}
      <div class="col-12 order-3">
        <x-gf.panel title="Barang diterima" :flush="true" class="grn-data-panel">
          <x-slot:actions><span class="text-muted small">{{ $receipt->lines->count() }} baris</span></x-slot:actions>

          <div>
            @php
              $receivedByStockUnit = $receipt->lines
                ->groupBy(fn ($line) => $line->effectiveStockUnit())
                ->map(fn ($lines) => $lines->sum(fn ($line) => $line->stockQtyReceived()));
              $rejectByStockUnit = $receipt->lines
                ->groupBy(fn ($line) => $line->effectiveStockUnit())
                ->map(fn ($lines) => $lines->sum(fn ($line) => $line->stockQtyReject()));
            @endphp
            <div class="grn-detail-wrapper" role="region" tabindex="0" aria-label="Daftar barang diterima, gulir untuk melihat kolom lain">
              <table class="table table-sm mb-0 align-middle">
                <caption class="visually-hidden">Barang diterima pada {{ $receipt->code }}</caption>
                <thead class="table-light sticky-top">
                  <tr>
                    <th scope="col" style="width:4%;" class="text-center"><span class="th-full">No</span><span class="th-abbr">#</span></th>
                    <th scope="col" style="width:22%"><span class="th-full">Item</span><span class="th-abbr">Item</span></th>
                    <th scope="col" style="width:16%"><span class="th-full">LOT</span><span class="th-abbr">LOT</span></th>
                    <th scope="col" style="width:9%" class="text-end"><span class="th-full">Masuk stok</span><span class="th-abbr">Qty</span></th>
                    <th scope="col" style="width:9%" class="text-end"><span class="th-full">Reject stok</span><span class="th-abbr">Rej</span></th>
                    @if ($canSeeMoney)
                      <th scope="col" style="width:12%" class="text-end"><span class="th-full">Harga/Unit</span><span class="th-abbr">Harga</span></th>
                      <th scope="col" style="width:12%" class="text-end"><span class="th-full">Total</span><span class="th-abbr">Total</span></th>
                    @endif
                    <th scope="col" style="width:8%"><span class="th-full">Unit</span><span class="th-abbr">U</span></th>
                    <th scope="col" style="width:8%"><span class="th-full">Catatan</span><span class="th-abbr">Cat</span></th>
                  </tr>
                </thead>

                <tbody class="small">
                  @forelse ($receipt->lines as $line)
                    <tr>
                      <td class="text-center align-middle">{{ $loop->iteration }}</td>

                      <td>
                        @if ($line->item)
                          <div class="cell-item-name fw-semibold">{{ $line->item->name }}</div>
                          <div class="cell-item-code mono">{{ $line->item->code }}</div>
                        @else
                          <span class="text-muted">-</span>
                        @endif
                      </td>

                      <td>
                        @if ($line->lot)
                          <x-gf.badge class="mono">{{ $line->lot->code }}</x-gf.badge>
                          <div class="lot-extra text-muted mt-1">
                            Saldo LOT: {{ decimal_id($line->lot->qty_onhand, 2) }}
                            @if ($canSeeMoney && !is_null($line->lot->avg_cost))
                              • Avg: {{ rupiah($line->lot->avg_cost) }}
                            @endif
                          </div>
                        @else
                          <span class="text-muted small">-</span>
                        @endif
                      </td>

                      <td class="text-end mono">
                        <span class="val-full">{{ decimal_id($line->stockQtyReceived(), 2) }} {{ $line->effectiveStockUnit() }}</span>
                        <span class="val-mobile">{{ decimal_id($line->stockQtyReceived(), 0) }}</span>
                        @if ($line->effectiveConversionFactor() != 1 || $line->effectivePurchaseUnit() !== $line->effectiveStockUnit())
                          <small class="d-block text-muted">Beli: {{ decimal_id($line->qty_received, 4) }} {{ $line->effectivePurchaseUnit() }}</small>
                        @endif
                      </td>

                      <td class="text-end mono">
                        <span class="val-full">{{ decimal_id($line->stockQtyReject(), 2) }} {{ $line->effectiveStockUnit() }}</span>
                        <span class="val-mobile">{{ decimal_id($line->stockQtyReject(), 0) }}</span>
                        @if ($line->effectiveConversionFactor() != 1 || $line->effectivePurchaseUnit() !== $line->effectiveStockUnit())
                          <small class="d-block text-muted">Beli: {{ decimal_id($line->qty_reject, 4) }} {{ $line->effectivePurchaseUnit() }}</small>
                        @endif
                      </td>

                      @if ($canSeeMoney)
                        <td class="text-end mono">
                          <span class="val-full">{{ rupiah($line->unit_price) }}</span>
                          <span class="val-mobile">{{ number_format($line->unit_price ?? 0, 0, ',', '.') }}</span>
                        </td>

                        <td class="text-end mono">
                          <span class="val-full">{{ rupiah($line->line_total) }}</span>
                          <span class="val-mobile">{{ number_format($line->line_total ?? 0, 0, ',', '.') }}</span>
                        </td>
                      @endif

                      <td class="mono">
                        {{ $line->effectiveStockUnit() }}
                        @if ($line->effectiveConversionFactor() != 1)
                          <small class="d-block text-muted">{{ decimal_id($line->effectiveConversionFactor(), 2) }} / {{ $line->effectivePurchaseUnit() }}</small>
                        @endif
                      </td>
                      <td>{{ $line->notes ?: '-' }}</td>
                    </tr>
                  @empty
                    <tr>
                      <td colspan="{{ $canSeeMoney ? 9 : 7 }}" class="text-center text-muted py-3">Tidak ada detail barang.</td>
                    </tr>
                  @endforelse
                </tbody>

                @if ($receipt->lines->count())
                  <tfoot class="table-light">
                    <tr class="fw-semibold">
                      <td colspan="3" class="text-end">Total stok</td>
                      <td class="text-end mono">
                        <span class="val-full">
                          @foreach ($receivedByStockUnit as $unit => $qty)
                            {{ decimal_id($qty, 2) }} {{ $unit }}@if (!$loop->last) · @endif
                          @endforeach
                        </span>
                        <span class="val-mobile">
                          @foreach ($receivedByStockUnit as $unit => $qty)
                            {{ decimal_id($qty, 0) }} {{ $unit }}@if (!$loop->last) · @endif
                          @endforeach
                        </span>
                      </td>
                      <td class="text-end mono">
                        <span class="val-full">
                          @foreach ($rejectByStockUnit as $unit => $qty)
                            {{ decimal_id($qty, 2) }} {{ $unit }}@if (!$loop->last) · @endif
                          @endforeach
                        </span>
                        <span class="val-mobile">
                          @foreach ($rejectByStockUnit as $unit => $qty)
                            {{ decimal_id($qty, 0) }} {{ $unit }}@if (!$loop->last) · @endif
                          @endforeach
                        </span>
                      </td>
                      @if ($canSeeMoney)
                        <td class="text-end"></td>
                        <td class="text-end mono">
                          <span class="val-full">{{ rupiah($receipt->lines->sum('line_total')) }}</span>
                          <span class="val-mobile">{{ number_format($receipt->lines->sum('line_total') ?? 0, 0, ',', '.') }}</span>
                        </td>
                      @endif
                      <td colspan="2"></td>
                    </tr>
                  </tfoot>
                @endif
              </table>
            </div>{{-- /grn-detail-wrapper --}}
          </div>{{-- /padding wrapper --}}
        </x-gf.panel>
      </div>{{-- /col --}}

    </div>{{-- /row --}}

    {{-- ══════════════════════════════════════════════
         Tahap 6: QC / Pemeriksaan Barang
         Hanya tampil jika GRN sudah posted
         QC optional — GRN tetap bisa jalan tanpa QC
    ══════════════════════════════════════════════ --}}
    @if ($isPosted && \Illuminate\Support\Facades\Schema::hasTable('purchase_receipt_qcs'))
      @php
        $qc = $receipt->qc ?? null;
        $canInputQc = $isOwner
            || $isAdmin
            || in_array($role, ['gudang', 'warehouse'], true);
        $qcCreateRoute = 'purchasing.purchase_receipts.qc.create';
        $qcEditRoute   = 'purchasing.purchase_receipts.qc.edit';
        $qcCancelRoute = 'purchasing.purchase_receipts.qc.cancel';
        $hasQcRoutes   = app('router')->has($qcCreateRoute);
      @endphp

      @if ($hasQcRoutes)
      <div class="mt-3">
        <x-gf.panel title="QC">

            @if (!$qc || $qc->isCancelled())
              {{-- Belum ada QC atau sudah dibatalkan --}}
              <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap">
                <div class="text-muted">{{ $qc && $qc->isCancelled() ? 'QC dibatalkan' : 'Belum ada QC' }}</div>
                @if ($canInputQc)
                  <x-gf.button variant="ghost" size="small" :href="route($qcCreateRoute, $receipt->id)">
                    <i class="bi bi-clipboard-check" aria-hidden="true"></i>Input QC
                  </x-gf.button>
                @endif
              </div>

            @else
              {{-- Ada QC --}}
              @php
                $qcBadgeTone = match ($qc->status) {
                  'passed' => 'success',
                  'issue' => 'warning',
                  'rejected' => 'danger',
                  default => 'neutral',
                };
              @endphp

              {{-- Detail QC --}}
              <div class="row g-2 mb-3 small">
                <div class="col-6 col-sm-3">
                  <div class="text-muted" style="font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;">Status</div>
                  <div class="mt-1">
                    <x-gf.badge :tone="$qcBadgeTone">
                      {{ \App\Models\PurchaseReceiptQc::statusLabel($qc->status) }}
                    </x-gf.badge>
                  </div>
                </div>
                <div class="col-6 col-sm-3">
                  <div class="text-muted" style="font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;">Qty Diperiksa</div>
                  <div class="fw-semibold mono mt-1">{{ number_format($qc->qty_checked, 2, ',', '.') }}</div>
                </div>
                <div class="col-6 col-sm-3">
                  <div class="text-muted" style="font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;">Qty OK</div>
                  <div class="fw-semibold mono mt-1" style="color:var(--gf-color-success);">
                    {{ number_format($qc->qty_ok, 2, ',', '.') }}
                  </div>
                </div>
                <div class="col-6 col-sm-3">
                  <div class="text-muted" style="font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;">Qty Masalah</div>
                  <div class="fw-semibold mono mt-1" style="{{ $qc->qty_issue > 0 ? 'color:var(--gf-color-danger);' : '' }}">
                    {{ number_format($qc->qty_issue, 2, ',', '.') }}
                  </div>
                </div>

                @if ($qc->issue_type)
                  <div class="col-12 col-sm-6">
                    <div class="text-muted" style="font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;">Jenis Masalah</div>
                    <div class="mt-1">{{ \App\Models\PurchaseReceiptQc::issueTypeLabel($qc->issue_type) }}</div>
                  </div>
                @endif

                @if ($qc->notes)
                  <div class="col-12">
                    <div class="text-muted" style="font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;">Catatan</div>
                    <div class="mt-1" style="white-space:pre-line;">{{ $qc->notes }}</div>
                  </div>
                @endif

                <div class="col-12 col-sm-6">
                  <div class="text-muted" style="font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;">Diperiksa Oleh</div>
                  <div class="mt-1">
                    {{ $qc->checkedBy?->name ?? '—' }}
                    @if ($qc->checked_at)
                      <span class="text-muted ms-1">· {{ $qc->checked_at->format('d/m/Y H:i') }}</span>
                    @endif
                  </div>
                </div>
              </div>

              {{-- Aksi: edit / cancel --}}
              @if ($canInputQc && !$qc->isCancelled())
                <div class="d-flex gap-2 flex-wrap">
                  <x-gf.button variant="ghost" size="small" :href="route($qcEditRoute, $receipt->id)">
                    <i class="bi bi-pencil" aria-hidden="true"></i>Edit QC
                  </x-gf.button>
                  @if ($canManage)
                    <form method="POST"
                          action="{{ route($qcCancelRoute, $receipt->id) }}"
                          onsubmit="return confirm('Batalkan QC ini?\n\nData QC akan ditandai dibatalkan tapi tidak dihapus.');">
                      @csrf
                      @method('DELETE')
                      <x-gf.button variant="danger" size="small" type="submit">Batalkan QC</x-gf.button>
                    </form>
                  @endif
                </div>
              @endif

              {{-- ═══════════════════════════════════════════════════
                   Tahap 9 — RESOLUSI QC (hanya jika issue/rejected)
              ═══════════════════════════════════════════════════ --}}
              @if ($qc->hasIssue() && !$qc->isCancelled() && app('router')->has('purchasing.purchase_receipt_qcs.resolve'))

                @if ($qc->isResolved())
                  {{-- Sudah resolved: tampilkan ringkasan --}}
                  <div class="grn-qc-state grn-qc-state--success">
                    <div class="d-flex align-items-center gap-2 mb-2">
                      <i class="bi bi-check-circle" aria-hidden="true"></i>
                      <strong style="font-size:.85rem;">Penyelesaian QC</strong>
                    </div>
                    <div class="row g-2" style="font-size:.82rem;">
                      <div class="col-12 col-sm-4">
                        <div style="font-size:.70rem;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);">Tindakan</div>
                        <div class="mt-1 fw-semibold">
                          {{ \App\Models\PurchaseReceiptQc::resolutionLabel($qc->resolution_type) }}
                        </div>
                      </div>
                      <div class="col-12 col-sm-4">
                        <div style="font-size:.70rem;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);">Diselesaikan</div>
                        <div class="mt-1">{{ $qc->resolved_at?->format('d/m/Y H:i') ?? '—' }}</div>
                      </div>
                      @if ($qc->resolution_notes)
                      <div class="col-12">
                        <div style="font-size:.70rem;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);">Catatan</div>
                        <div class="mt-1" style="white-space:pre-line;">{{ $qc->resolution_notes }}</div>
                      </div>
                      @endif
                      @if ($qc->purchaseReturn && !$qc->purchaseReturn->voided_at)
                      <div class="col-12">
                        <div style="font-size:.70rem;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);">Purchase Return</div>
                        <div class="mt-1">
                          @if (app('router')->has('purchasing.purchase_returns.show'))
                          <a href="{{ route('purchasing.purchase_returns.show', $qc->purchase_return_id) }}"
                             style="font-size:.82rem;font-weight:600;">
                            {{ $qc->purchaseReturn->code }}
                          </a>
                          <span class="ms-1" style="font-size:.72rem;color:var(--muted);">
                            — {{ ucfirst($qc->purchaseReturn->status) }}
                            @if ($qc->purchaseReturn->voided_at) (VOID) @endif
                          </span>
                          @else
                          {{ $qc->purchaseReturn->code }}
                          @endif
                        </div>
                      </div>
                      @elseif ($qc->resolution_notes && str_contains($qc->resolution_notes, 'di-VOID'))
                      <div class="col-12">
                        <div class="text-warning" style="font-size:.78rem;">
                          ⚠ Return sebelumnya sudah di-VOID. Bisa dibuat return baru jika diperlukan.
                        </div>
                      </div>
                      @endif
                    </div>
                  </div>

                @elseif ($canManage)
                  {{-- Belum resolved: tampilkan form resolusi --}}
                  <div class="grn-qc-state grn-qc-state--warning">
                    <div class="d-flex align-items-center gap-2 mb-3">
                      <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
                      <strong style="font-size:.85rem;">Tindak lanjuti QC</strong>
                    </div>
                    <form method="POST"
                          action="{{ route('purchasing.purchase_receipt_qcs.resolve', $qc->id) }}"
                          onsubmit="return confirm('Simpan penyelesaian QC ini?\nPilihan retur tidak bisa dibatalkan dari halaman ini.');">
                      @csrf
                      <div class="row g-3">
                        <div class="col-12 col-sm-6">
                          <label for="grn-qc-resolution" class="form-label">Tindakan penyelesaian *</label>
                          <select id="grn-qc-resolution" name="resolution_type" class="form-select" required>
                            <option value="">— Pilih tindakan —</option>
                            @foreach (\App\Models\PurchaseReceiptQc::resolutionTypes() as $val => $label)
                              <option value="{{ $val }}">{{ $label }}</option>
                            @endforeach
                          </select>
                          <div class="form-text">Retur membuat draft; klaim membuka faktur.</div>
                        </div>
                        <div class="col-12">
                          <label for="grn-qc-notes" class="form-label">Catatan penyelesaian</label>
                          <textarea id="grn-qc-notes" name="resolution_notes" rows="2"
                                    class="form-control" placeholder="Opsional"></textarea>
                        </div>
                        <div class="col-12">
                          <x-gf.button type="submit">Simpan penyelesaian</x-gf.button>
                        </div>
                      </div>
                    </form>
                  </div>

                @else
                  {{-- Punya issue tapi bukan canManage: tampilkan info saja --}}
                  <div class="mt-3" style="font-size:.80rem;color:var(--muted);">
                    ⚠ QC ini perlu ditindaklanjuti oleh owner atau admin.
                  </div>
                @endif

              @endif
            @endif

        </x-gf.panel>
      </div>{{-- /mt-3 --}}
      @endif
    @endif

    @if ($canPayReceipt)
      <div class="modal fade" id="modalGrnPayment" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
          <form method="POST" action="{{ route('purchasing.purchase_receipts.payments.store', $receipt->id) }}" class="modal-content">
            @csrf
            <div class="modal-header">
              <div>
                <h2 class="modal-title fs-6 fw-semibold mb-1">Bayar GRN {{ $receipt->code }}</h2>
                <div class="text-muted small">Sisa {{ rupiah($receiptPaymentOutstanding) }}</div>
              </div>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
              <div class="row g-3">
                <div class="col-6">
                  <label for="grn-payment-date" class="form-label small fw-semibold">Tanggal</label>
                  <input id="grn-payment-date" type="date" name="date" class="form-control"
                         value="{{ old('date', now()->toDateString()) }}" required>
                </div>
                <div class="col-6">
                  <label for="grn-payment-amount" class="form-label small fw-semibold">Nominal</label>
                  <input id="grn-payment-amount" type="text" name="amount" class="form-control mono"
                         value="{{ number_format($receiptPaymentOutstanding, 0, ',', '.') }}" required>
                </div>
                <div class="col-12">
                  <label for="grnPaymentMethod" class="form-label small fw-semibold">Metode pembayaran</label>
                  <select name="payment_method_id" id="grnPaymentMethod" class="form-select" required>
                    @foreach ($paymentMethods as $pmOpt)
                      <option value="{{ $pmOpt->id }}" data-mode="{{ strtolower($pmOpt->mode ?? '') }}">
                        {{ $pmOpt->name }}{{ $pmOpt->mode ? ' — ' . strtoupper($pmOpt->mode) : '' }}
                      </option>
                    @endforeach
                  </select>
                </div>
                <div class="col-12">
                  <label for="grnCashAccount" class="form-label small fw-semibold">Kas/Bank</label>
                  <select name="cash_account_id" id="grnCashAccount" class="form-select" required>
                    <option value="">— Pilih akun kas/bank —</option>
                    @foreach ($cashAccounts as $cashAccount)
                      <option value="{{ $cashAccount->id }}" data-code="{{ $cashAccount->code }}">
                        {{ $cashAccount->code }} — {{ $cashAccount->name }}
                      </option>
                    @endforeach
                  </select>
                  <div class="form-text">Cash: 1101 · Transfer: 1111–1114</div>
                </div>
                <div class="col-6">
                  <label for="grn-payment-ref" class="form-label small fw-semibold">No. referensi</label>
                  <input id="grn-payment-ref" type="text" name="ref_no" class="form-control mono" maxlength="100">
                </div>
                <div class="col-6">
                  <label for="grn-payment-notes" class="form-label small fw-semibold">Catatan</label>
                  <input id="grn-payment-notes" type="text" name="notes" class="form-control" maxlength="255">
                </div>
              </div>
            </div>
            <div class="modal-footer">
              <x-gf.button variant="ghost" size="small" data-bs-dismiss="modal">Batal</x-gf.button>
              <x-gf.button size="small" type="submit">Simpan pembayaran</x-gf.button>
            </div>
          </form>
        </div>
      </div>
    @endif

</div>{{-- /page-wrap --}}
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const method = document.getElementById('grnPaymentMethod');
    const account = document.getElementById('grnCashAccount');
    if (!method || !account) return;

    function selectDefaultAccount() {
        const mode = method.selectedOptions[0]?.dataset.mode || '';
        const code = mode === 'cash' ? '1101' : account.querySelector('option[data-code^="111"]')?.dataset.code;
        if (!code) return;
        const option = account.querySelector(`option[data-code="${code}"]`);
        if (option) account.value = option.value;
    }

    method.addEventListener('change', selectDefaultAccount);
    selectDefaultAccount();
});
</script>
@endpush
