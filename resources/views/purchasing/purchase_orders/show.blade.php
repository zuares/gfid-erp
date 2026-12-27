{{-- resources/views/purchasing/purchase_orders/show.blade.php --}}
@extends('layouts.app')

@section('title', 'PO ' . $order->code)

@push('head')
    <link rel="stylesheet" href="{{ asset('css/po-show.css') }}">
@endpush

@section('content')
    @php
        $user = auth()->user();
        $isAdmin = strtolower((string)($user->role ?? '')) === 'admin';
        $canSendWhatsapp = $user && ($user->isOwner() || $isAdmin || $user->isDeveloper());
        $supplierPhone = trim((string) ($order->supplier?->phone ?? ''));
        $canSeeMoney = $user?->canSeePurchasePrices() ?? false;
        $calculatedSubtotal = round((float) ($order->lines?->sum(fn ($line) => $line->calculatedLineTotal()) ?? 0), 2);
        $poDiscount = round(max(0, (float) ($order->discount ?? 0)), 2);
        $poTaxPercent = (float) ($order->tax_percent ?? 0);
        $poTaxBase = max(0, $calculatedSubtotal - $poDiscount);
        $calculatedTax = round($poTaxBase * $poTaxPercent / 100, 2);
        $calculatedGrandTotal = round($poTaxBase + $calculatedTax + (float) ($order->shipping_cost ?? 0), 2);

        // Status PO
        $status = (string) ($order->status ?? 'draft');
        $approvalEnabled = (bool) config('purchasing.po_approval_enabled', false);
        $statusClass = match ($status) {
            'approved' => 'tag tag-status-approved',
            'cancelled' => 'tag tag-status-cancelled',
            default => 'tag tag-status-draft',
        };

        // GRN list
        $grnList = $order->purchaseReceipts ?? collect();
        $grnCount = $grnList->count();
        $hasActivePayments = $order->activePayments()->exists();
        $canEditApprovedWithoutTransactions = $status === 'approved'
            && $grnCount === 0
            && !$hasActivePayments
            && !$order->isLocked()
            && $user
            && ($user->canSeePurchasePrices() || $user->isDeveloper());
        $canCancelApprovedWithoutTransactions = $status === 'approved'
            && $grnCount === 0
            && !$hasActivePayments
            && $user
            && ($user->isOwner() || $user->isDeveloper());
        // Payment yang sudah di-void tetap tersimpan sebagai audit trail di
        // relasi payments, tetapi tidak boleh tampil sebagai pembayaran aktif.
        $activePaymentRows = ($order->payments ?? collect())
            ->filter(fn ($payment) => is_null($payment->voided_at))
            ->values();

        // Payment method "preferensi" PO
        $pm = $order->paymentMethod ?? null;

        // Hutang real berbasis GRN posted (dari controller show)
        $grnPostedTotal = (float) ($grnPostedTotal ?? 0);
        $returnPostedTotal = (float) ($returnPostedTotal ?? 0);
        $apDebt = (float) ($apDebt ?? max(0, round($grnPostedTotal - $returnPostedTotal, 2)));
        $paidPaymentTotal = (float) ($paidPaymentTotal ?? 0); // type=payment
        $dpTotal = (float) ($dpTotal ?? 0); // type=dp
        // Total uang yang sudah dibayarkan ke supplier. dp_apply tidak
        // dihitung lagi karena hanya memindahkan pencatatan DP ke hutang.
        $loanAppliedTotal = (float) ($loanAppliedTotal ?? 0);
        $paidAmount = round($paidPaymentTotal + $dpTotal + $loanAppliedTotal, 2);

        // DP APPLY total (buat UI)
        $dpAppliedTotal =
            (float) ($dpAppliedTotal ?? ($order->activePayments()?->where('type', 'dp_apply')->sum('amount') ?? 0));
        $advanceTotal = round($dpTotal + $loanAppliedTotal, 2);
        $dpAvailable = \App\Models\PurchaseOrder::normalizePaymentRemainder($advanceTotal - $dpAppliedTotal);
        $advanceAvailable = \App\Models\PurchaseOrder::normalizePaymentRemainder($advanceTotal - $dpAppliedTotal);

        // outstanding hutang (should include dp_apply)
        $apOutstanding = \App\Models\PurchaseOrder::normalizePaymentRemainder(
            (float) ($apOutstanding ?? ($apDebt - $paidPaymentTotal - $dpAppliedTotal))
        );

        // Sisa sampai Rp1 dianggap selisih pembulatan dan ditampilkan sebagai nol.
        $formatPaymentMoney = static function ($value): string {
            $value = (float) $value;
            $decimals = abs($value - round($value)) > 0.0001 ? 2 : 0;
            return rupiah($value, $decimals);
        };

        // status bayar
        $payStatus = (string) ($order->payment_status ?? 'unpaid');
        $payBadgeClass = match ($payStatus) {
            'paid' => 'pay-badge pay-paid',
            'partial' => 'pay-badge pay-partial',
            'overpaid' => 'pay-badge pay-overpaid',
            default => 'pay-badge pay-unpaid',
        };
        $payStatusLabel = match ($payStatus) {
            'paid' => 'LUNAS',
            'partial' => 'SEBAGIAN BAYAR',
            'overpaid' => 'PIUTANG SUPPLIER',
            default => 'BELUM BAYAR',
        };

        $canPay = $status !== 'cancelled';
        $hasPayments = ($order->payments?->count() ?? 0) > 0;
        $canManagePayments = $user?->isOwner() ?? false;

        // strict cash/bank list
        $cashAccountsCol = collect($cashAccounts ?? []);
        $cash1101 = $cashAccountsCol->firstWhere('code', '1101');

        $transferBankCodes = ['1111', '1112', '1113', '1114'];
        $transferBanks = $cashAccountsCol
            ->filter(fn($a) => in_array((string) ($a->code ?? ''), $transferBankCodes, true))
            ->values();

        // guard: payment hanya boleh kalau hutang real sudah ada
        $hasAp = $grnPostedTotal > 0.0001;
        $poGrandTotal = (float) ($order->grand_total ?? 0);
        $dpRemaining = max(0, round($poGrandTotal - $advanceTotal, 2));
        $supplierReceivable = \App\Models\PurchaseOrder::normalizePaymentRemainder((float) ($order->paid_amount ?? 0) - $poGrandTotal);
        $canPaySettlement = $canPay && $hasAp && $apOutstanding > 0;
        // DP boleh melebihi nilai PO agar selisihnya tercatat sebagai piutang supplier.
        // Jika total pembayaran PO sudah berstatus LUNAS, jangan tawarkan
        // pembayaran baru dari halaman ini. Saldo DP yang masih tersisa tetap
        // ditampilkan sebagai uang muka supplier dan akan dipakai saat GRN
        // berikutnya, bukan melalui tombol Bayar Sekarang lagi.
        $canPayDp = $canPay
            && $poGrandTotal > 0.01
            && !in_array($payStatus, ['paid', 'overpaid'], true);
        $canOpenPayment = $canPaySettlement || $canPayDp;
        // Pertahankan label aksi utama agar konsisten dengan halaman purchasing;
        // konteks DP/pelunasan dijelaskan di dalam modal.
        $paymentButtonLabel = 'Bayar Sekarang';
        $paymentModalTitle = $canPaySettlement && $canPayDp
            ? 'Bayar Hutang / Tambah DP'
            : ($canPaySettlement ? 'Bayar Hutang Supplier' : 'Tambah DP Supplier');
        $modalPaymentMethods = collect($paymentMethods ?? [])
            ->filter(fn ($pmOpt) => ! in_array(strtoupper((string) ($pmOpt->code ?? '')), ['DP_APPLY', 'LOAN_APPLY'], true))
            ->values();
        $selectedModalPaymentMethodId = old('payment_method_id', $order->payment_method_id);
        $selectedModalPaymentMethod = $modalPaymentMethods->firstWhere('id', (int) $selectedModalPaymentMethodId);
        if (! $selectedModalPaymentMethod || strtolower((string) ($selectedModalPaymentMethod->mode ?? '')) === 'credit') {
            $selectedModalPaymentMethodId = $modalPaymentMethods
                ->first(fn ($pmOpt) => strtolower((string) ($pmOpt->mode ?? '')) === 'cash')?->id
                ?? $modalPaymentMethods
                    ->first(fn ($pmOpt) => strtolower((string) ($pmOpt->mode ?? '')) === 'transfer')?->id
                ?? $selectedModalPaymentMethodId;
        }

        // apply DP guard
        $canApplyDp = $canPay && $hasAp && $dpAvailable > 0 && $apOutstanding > 0;
        $canReceiveAction = $user && ($user->isOwner() || $isAdmin) && $order->isReceivableForGrn() && $status !== 'cancelled' && ($canCreateGrn ?? true);
        $maxApplyDp = max(0, round(min($dpAvailable, $apOutstanding), 2));

        // Status UI harus menjawab pertanyaan akuntansi yang benar: apakah
        // hutang AP sudah nol? Status paid saja tidak cukup karena DP juga
        // membuat payment_status menjadi paid.
        $apUiStatus = match (true) {
            $hasAp && $apOutstanding > 0.0001 && $advanceAvailable > 0.0001 => 'awaiting_offset',
            $hasAp && $apOutstanding > 0.0001 => 'ap_outstanding',
            $hasAp => 'ap_paid',
            $advanceTotal > 0.0001 => 'dp_recorded',
            default => $payStatus,
        };
        $payBadgeClass = match ($apUiStatus) {
            'ap_paid', 'paid' => 'pay-badge pay-paid',
            'awaiting_offset', 'ap_outstanding', 'partial', 'dp_recorded' => 'pay-badge pay-partial',
            'overpaid' => 'pay-badge pay-overpaid',
            default => 'pay-badge pay-unpaid',
        };
        $payStatusLabel = match ($apUiStatus) {
            'ap_paid' => 'HUTANG LUNAS',
            'awaiting_offset' => 'MENUNGGU OFFSET DP',
            'ap_outstanding' => 'HUTANG BELUM LUNAS',
            'dp_recorded' => 'DP TERCATAT',
            default => $payStatusLabel,
        };
        $receivedStatus = (string) ($order->received_status ?? 'not_received');
        $workflowCurrent = match (true) {
            $status === 'cancelled' => 0,
            $status === 'closed' => $approvalEnabled ? 4 : 3,
            $receivedStatus === 'fully_received' && $apUiStatus === 'ap_paid' => $approvalEnabled ? 3 : 2,
            $receivedStatus === 'fully_received' => $approvalEnabled ? 3 : 2,
            $receivedStatus === 'partial' => $approvalEnabled ? 2 : 1,
            $approvalEnabled && $status === 'approved' => 1,
            default => 0,
        };
        $workflowSteps = $approvalEnabled
            ? [
                ['label' => 'Draft', 'icon' => '1'],
                ['label' => 'Approved', 'icon' => '2'],
                ['label' => $receivedStatus === 'partial' ? 'GRN Sebagian' : ($receivedStatus === 'fully_received' ? 'GRN Selesai' : 'GRN'), 'icon' => '3'],
                ['label' => $apUiStatus === 'ap_paid' ? 'Lunas' : 'Bayar', 'icon' => '4'],
                ['label' => 'Closed', 'icon' => '5'],
            ]
            : [
                ['label' => 'Draft', 'icon' => '1'],
                ['label' => $receivedStatus === 'partial' ? 'GRN Sebagian' : ($receivedStatus === 'fully_received' ? 'GRN Selesai' : 'GRN'), 'icon' => '2'],
                ['label' => $apUiStatus === 'ap_paid' ? 'Lunas' : 'Bayar', 'icon' => '3'],
                ['label' => 'Closed', 'icon' => '4'],
            ];
        $draftGrns = $grnList
            ->filter(fn ($grn) => ($grn->status ?? 'draft') === 'draft')
            ->sortBy('created_at')
            ->values();
        $staleDraftDays = max(1, (int) config('purchasing.draft_grn_stale_days', 3));
        $staleDraftGrns = $draftGrns->filter(
            fn ($grn) => optional($grn->created_at)->lt(now()->subDays($staleDraftDays))
        )->values();
        $apSettledTotal = round($paidPaymentTotal + $dpAppliedTotal, 2);
        $paymentModalId = '#modalAddPayment';
        $linePurchaseUnits = ($order->lines ?? collect())
            ->map(fn ($line) => $line->effectivePurchaseUnit())
            ->filter()
            ->unique()
            ->values();
        $totalQty = $linePurchaseUnits->count() === 1
            ? (float) ($order->lines?->sum('qty') ?? 0)
            : null;
        $totalQtyUnit = $linePurchaseUnits->count() === 1
            ? $linePurchaseUnits->first()
            : ($linePurchaseUnits->isEmpty() ? null : 'beragam');
        $hasDiscount = (float) ($order->lines?->sum('discount') ?? 0) > 0.0001;

        // for JS/open modal routing
        $voidActionTemplate = route('purchasing.purchase_orders.payments.void', [
            'purchase_order' => $order->id,
            'payment' => '___PAYMENT___',
        ]);
    @endphp

    
<div class="po-page">
<header class="po-topbar">
    
    @php
       $statusBadgeClass = match($status) {
           'approved' => 'approved',
           'closed' => 'closed',
           'cancelled' => 'cancelled',
           default => 'draft'
       };
       $statusLabel = match($status) {
           'approved' => 'APPROVED',
           'closed' => 'CLOSED',
           'cancelled' => 'CANCELLED',
           default => 'DRAFT'
       };
    @endphp
    
    <div class="po-heading">
        <h1>{{ $order->code }}</h1>
        <div class="po-meta">
            <span>{{ optional($order->supplier)->name ?? 'Purchase Order' }}</span>
            <span aria-hidden="true">·</span>
            <time datetime="{{ $order->date?->toDateString() }}">{{ id_day($order->date) }}</time>
            <span class="po-pill po-status {{ $statusBadgeClass }}">{{ $statusLabel }}</span>
            @if ($canSeeMoney)
                <span class="po-pill {{ $payBadgeClass }}">{{ $payStatusLabel }}</span>
            @endif
        </div>
    </div>
    <a href="{{ route('purchasing.purchase_orders.index') }}" class="po-btn po-back" aria-label="Kembali ke daftar PO" title="Kembali ke daftar PO"><i class="bi bi-arrow-left" aria-hidden="true"></i><span>Kembali</span></a>
    <div class="po-actions">
    @if ($canManagePayments && ($canApplySupplierLoan ?? false))
        <button type="button" class="po-btn" data-bs-toggle="modal" data-bs-target="#modalApplySupplierLoan" title="Alokasikan saldo pinjaman supplier ke PO">
            <i class="bi bi-person-check" aria-hidden="true"></i><span>Alokasi</span>
        </button>
    @endif
    
    @if ($order->isLocked())
        <span class="po-pill" title="{{ $order->lock_reason }} ({{ optional($order->locked_at)->format('d/m/Y H:i') }})"><i class="bi bi-lock-fill" aria-hidden="true"></i> Terkunci</span>
    @endif
    
    {{-- PRIMARY ACTIONS --}}
    @if ($canManagePayments && $canOpenPayment)
        @if ($canApplyDp)
            <button type="button" class="po-btn" data-bs-toggle="modal" data-bs-target="#modalApplyDp" title="Offset DP ke Hutang AP">
                <i class="bi bi-arrow-left-right" aria-hidden="true"></i><span>Offset DP</span>
            </button>
        @endif
        <button type="button" class="po-btn {{ $canReceiveAction ? '' : 'po-primary po-action-primary' }}" data-payment-type="{{ $canPaySettlement ? 'payment' : 'dp' }}" data-bs-toggle="modal" data-bs-target="#modalAddPayment" title="{{ $canPaySettlement ? 'Bayar hutang supplier' : 'Tambah uang muka supplier' }}">
            <i class="bi bi-cash-coin" aria-hidden="true"></i><span>{{ $canPaySettlement ? 'Bayar' : 'Tambah DP' }}</span>
        </button>
    @endif
    
    {{-- Terima (buat GRN) --}}
    @if ($canReceiveAction)
         <a href="{{ route('purchasing.purchase_receipts.create_from_order', $order->id) }}" class="po-btn po-primary po-action-primary" title="Terima Barang"><i class="bi bi-box-seam" aria-hidden="true"></i><span>Terima barang</span></a>
    @endif

    @if ($canSendWhatsapp && $supplierPhone !== '')
        <a href="{{ route('whatsapp.messages.compose.purchase_order', $order->id) }}"
           class="po-btn"
           title="{{ $lastWhatsappMessage ? 'Sudah dikirim pada ' . optional($lastWhatsappMessage->sent_at)->format('d/m/Y H:i') . '. Klik untuk kirim ulang.' : 'Review dan kirim ke supplier via WhatsApp' }}">
            <i class="bi {{ $lastWhatsappMessage ? 'bi-check-circle-fill' : 'bi-whatsapp' }}"></i>
            <span>{{ $lastWhatsappMessage ? 'Terkirim' : 'WA Supplier' }}</span>
        </a>
    @elseif ($canSendWhatsapp)
        <button type="button" class="po-btn" disabled title="Nomor WhatsApp supplier belum diisi">
            <i class="bi bi-whatsapp"></i>
            <span>WA Supplier</span>
        </button>
    @endif

    {{-- Opsi Lainnya --}}
    <div class="dropdown d-inline-block">
        <button class="po-btn" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Opsi lainnya" title="Opsi lainnya"><i class="bi bi-three-dots-vertical" aria-hidden="true"></i></button>
        <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0" style="font-size: .85rem; border-radius: 12px; padding: .5rem 0;">
            @if ($canSeeMoney)
                <li>
                    <a class="dropdown-item py-2" href="{{ route('purchasing.purchase_orders.print_dot_matrix', $order->id) }}">
                        <i class="bi bi-printer me-2 text-muted"></i> Cetak (Dot Matrix)
                    </a>
                </li>
            @endif
            @if (($status === 'draft' || $canEditApprovedWithoutTransactions) && (!$order->isLocked() || ($user && $user->canSeePurchasePrices())))
                <li>
                    <a class="dropdown-item py-2" href="{{ route('purchasing.purchase_orders.edit', $order->id) }}">
                        <i class="bi bi-pencil me-2 text-muted"></i> Edit PO
                    </a>
                </li>
            @endif
            @if (config('purchasing.po_approval_enabled', false) && $status === 'draft' && $user && ($user->isOwner() || $user->isDeveloper() || in_array($user->role ?? '', ['admin'], true)) && $grnCount === 0)
                <li>
                    <form action="{{ route('purchasing.purchase_orders.approve', $order->id) }}" method="POST"
                          onsubmit="return confirm('Approve PO ini? Setelah approved, PO dapat diproses ke GRN.');">
                        @csrf
                        <button type="submit" class="dropdown-item py-2 text-success fw-semibold">
                            <i class="bi bi-check-circle me-2"></i> Approve PO
                        </button>
                    </form>
                </li>
            @endif
            @if ($canSeeMoney && $canPay && $hasAp)
                <li>
                    <button type="button" class="dropdown-item py-2" data-bs-toggle="modal" data-bs-target="#modalApplyDp" @if (!$canApplyDp) disabled @endif>
                        <i class="bi bi-arrow-left-right me-2 text-muted"></i> Offset DP
                    </button>
                </li>
            @endif
            @if ($hasAp && $user && ($user->isOwner() || in_array($user->role ?? '', ['accounting', 'developer'])))
                @if (\Illuminate\Support\Facades\Route::has('purchasing.supplier_invoices.create'))
                    <li>
                        <a class="dropdown-item py-2" href="{{ route('purchasing.supplier_invoices.create', ['purchase_order_id' => $order->id]) }}">
                            <i class="bi bi-receipt me-2 text-muted"></i> Buat Invoice Supplier
                        </a>
                    </li>
                @endif
            @endif
            @if ($status === 'draft' && $user && in_array($user->role, ['owner','admin']))
                <li><hr class="dropdown-divider"></li>
                <li>
                    <form action="{{ route('purchasing.purchase_orders.cancel', $order->id) }}" method="POST"
                          onsubmit="return confirm('Cancel PO ini?');">
                        @csrf
                        <button type="submit" class="dropdown-item py-2 text-danger">
                            <i class="bi bi-x-circle me-2"></i> Cancel PO
                        </button>
                    </form>
                </li>
            @endif
            @if ($canCancelApprovedWithoutTransactions)
                <li><hr class="dropdown-divider"></li>
                <li>
                    <form action="{{ route('purchasing.purchase_orders.cancel', $order->id) }}" method="POST"
                          onsubmit="return confirm('Cancel PO ini? Pastikan supplier tidak mengirim barang dan seluruh DP sudah di-void/refund.');">
                        @csrf
                        <button type="submit" class="dropdown-item py-2 text-danger fw-semibold">
                            <i class="bi bi-x-circle me-2"></i> Cancel PO
                        </button>
                    </form>
                </li>
            @endif
            @if (($status === 'approved' || (!$approvalEnabled && $order->isLocked())) && $user && $user->isOwner() && $grnCount > 0)
                <li><hr class="dropdown-divider"></li>
                <li>
                    <form action="{{ route('purchasing.purchase_orders.close', $order->id) }}" method="POST"
                          onsubmit="return confirm('Tutup Paksa (Short Close) PO ini? Pastikan semua tagihan telah lunas.');">
                        @csrf
                        <button type="submit" class="dropdown-item py-2 text-dark fw-semibold">
                            <i class="bi bi-check2-all me-2"></i> Tutup Paksa PO
                        </button>
                    </form>
                </li>
            @endif
        </ul>
    </div>
</div>
</header>

<div class="po-wrap">
    <nav class="po-workflow" aria-label="Tahapan Purchase Order">
        <ol class="po-workflow-list">
            @foreach ($workflowSteps as $stepIndex => $step)
                @php
                    $isCancelledStep = $status === 'cancelled' && $stepIndex === 0;
                    $stepClass = $isCancelledStep
                        ? 'is-cancelled'
                        : ($stepIndex < $workflowCurrent ? 'is-done' : ($stepIndex === $workflowCurrent ? 'is-current' : ''));
                @endphp
                <li class="po-workflow-step {{ $stepClass }}" aria-current="{{ $stepIndex === $workflowCurrent ? 'step' : 'false' }}">
                    <span class="po-workflow-dot" aria-hidden="true">{{ $isCancelledStep ? '!' : ($stepIndex < $workflowCurrent ? '✓' : $step['icon']) }}</span>
                    <span class="po-workflow-label">{{ $isCancelledStep ? 'Cancelled' : $step['label'] }}</span>
                </li>
            @endforeach
        </ol>
    </nav>

    @if (($status === 'draft' && $approvalEnabled) || $staleDraftGrns->isNotEmpty() || ($canSeeMoney && $hasAp && $dpAvailable > 0.0001 && $apOutstanding > 0.0001) || (($status === 'approved' || !$approvalEnabled) && ($order->received_status ?? 'not_received') === 'partial' && ($order->payment_status ?? 'unpaid') === 'paid'))
    <div class="po-notices" aria-live="polite">
        @if ($status === 'draft' && $approvalEnabled)
            <div class="po-notice"><i class="bi bi-shield-exclamation" aria-hidden="true"></i><span>Periksa PO, lalu pilih <strong>Approve PO</strong> pada Opsi lainnya sebelum menerima barang.</span></div>
        @endif
        @if ($staleDraftGrns->isNotEmpty())
            <div class="po-notice"><i class="bi bi-hourglass-split" aria-hidden="true"></i><span><strong>{{ $staleDraftGrns->count() }} draft GRN</strong> lebih dari {{ $staleDraftDays }} hari. Selesaikan dari tab Penerimaan.</span></div>
        @endif
        @if ($canSeeMoney && $hasAp && $dpAvailable > 0.0001 && $apOutstanding > 0.0001)
            <div class="po-notice"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i><span>DP {{ rupiah($dpAvailable) }} belum mengurangi hutang. Gunakan <strong>Offset DP</strong>.</span></div>
        @endif
        @if (($status === 'approved' || !$approvalEnabled) && ($order->received_status ?? 'not_received') === 'partial' && ($order->payment_status ?? 'unpaid') === 'paid')
            <div class="po-notice"><i class="bi bi-info-circle" aria-hidden="true"></i><span>Penerimaan masih sebagian dan tagihan sudah lunas. Jika tidak ada kiriman lanjutan, pilih <strong>Tutup Paksa PO</strong>.</span></div>
        @endif
    </div>
    @endif

    <div class="po-grid" aria-label="Ringkasan PO">
        <div class="po-card po-kpi">
            <div class="po-label">Barang</div>
            <div class="po-value">{{ $order->lines->count() }} item</div>
            @if ($totalQty !== null)
                <div class="po-muted">{{ decimal_id($totalQty, 2) }} {{ $totalQtyUnit }}</div>
            @elseif ($totalQtyUnit)
                <div class="po-muted">Satuan {{ $totalQtyUnit }}</div>
            @endif
        </div>
        @if ($canSeeMoney)
            <div class="po-card po-kpi"><div class="po-label">Total PO</div><div class="po-value">{{ rupiah($poGrandTotal) }}</div></div>
            <div class="po-card po-kpi"><div class="po-label">Diterima</div><div class="po-value">{{ rupiah($grnPostedTotal) }}</div></div>
            <div class="po-card po-kpi">
                <div class="po-label">Sisa hutang</div>
                <div class="po-value {{ $hasAp ? ($apOutstanding > 0.0001 ? 'po-value--danger' : 'po-value--success') : '' }}">{{ $hasAp ? $formatPaymentMoney($payStatus === 'overpaid' ? $supplierReceivable : $apOutstanding) : '—' }}</div>
                @unless ($hasAp)<div class="po-muted">Setelah GRN diposting</div>@endunless
            </div>
        @else
            <div class="po-card po-kpi"><div class="po-label">Status</div><div class="po-value">{{ $statusLabel }}</div></div>
        @endif
    </div>
    @if ($canSeeMoney)
        <details class="po-details">
            <summary>Rincian pembayaran</summary>
            <div class="po-details-grid">
                <div><span class="po-label">Dana dibayar</span><strong>{{ $formatPaymentMoney($paidAmount) }}</strong></div>
                <div><span class="po-label">DP belum dipakai</span><strong>{{ $formatPaymentMoney($dpAvailable) }}</strong></div>
                <div><span class="po-label">Status bayar</span><strong>{{ $payStatusLabel }}</strong></div>
            </div>
        </details>
    @endif

    <div class="po-tabs" role="tablist" aria-label="Detail PO">
        <button type="button" class="po-tab active" id="po-tab-button-item" role="tab" aria-controls="po-tab-item" aria-selected="true" tabindex="0" data-tab="item">Barang <span class="po-tab-count">{{ $order->lines->count() }}</span></button>
        @if ($user && ($user->isOwner() || $isAdmin))
        <button type="button" class="po-tab" id="po-tab-button-grn" role="tab" aria-controls="po-tab-grn" aria-selected="false" tabindex="-1" data-tab="grn">Penerimaan <span class="po-tab-count">{{ $grnCount }}</span></button>
        @endif
        @if ($canSeeMoney && $activePaymentRows->count() > 0)
        <button type="button" class="po-tab" id="po-tab-button-payments" role="tab" aria-controls="po-tab-payments" aria-selected="false" tabindex="-1" data-tab="payments">Pembayaran <span class="po-tab-count">{{ $activePaymentRows->count() }}</span></button>
        @endif
    </div>

    {{-- TAB ITEM BARANG --}}
    <div class="po-tabpane active" id="po-tab-item" role="tabpanel" aria-labelledby="po-tab-button-item" tabindex="0">
        <div class="po-card">
            <div class="po-head">
                <div>
                    <div class="po-title">Barang Dipesan</div>
                </div>
            </div>
            <div class="po-body">
                @if($order->lines->isEmpty())
                    <div class="po-empty">Belum ada item.</div>
                @else
                    <div class="po-table-wrap">
                        <table class="po-table">
                            <thead>
                                <tr>
                                    <th>Item</th>
                                    <th class="po-r">Qty</th>
                                    <th>Satuan Beli</th>
                                    <th>Konversi Stok</th>
                                    @if($canSeeMoney)
                                        <th class="po-r po-hide-mobile">@ Harga</th>
                                        <th class="po-r po-hide-mobile">Subtotal</th>
                                    @endif
                                    <th class="po-r">Progress</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($order->lines as $line)
                                    @php
                                        $hasDiscount = (float) $line->discount > 0.0001;
                                        $rcv = (float) ($receivedByLine[$line->id] ?? 0);
                                        $rej = (float) ($rejectedByLine[$line->id] ?? 0);
                                        $ret = (float) ($returnedByLine[$line->id] ?? 0);
                                        $qtyOut = max(0, (float) $line->qty - $rcv - $rej);
                                        // Selalu hitung dari snapshot baris agar detail
                                        // konsisten dengan qty, harga, dan konversi stok.
                                        $lineSubtotal = $line->calculatedLineTotal();
                                    @endphp
                                    <tr>
                                        <td class="item-cell">
                                            <div class="po-code-cell">{{ $line->item->code ?? '-' }}</div>
                                            <div class="po-name">{{ $line->item->name ?? '-' }}</div>
                                            @if($line->expenseAccount)
                                                <div class="text-muted mt-1" style="font-size: .7rem;"><i class="bi bi-wallet2"></i> {{ $line->expenseAccount->code }} - {{ $line->expenseAccount->name }}</div>
                                            @endif
                                            
                                            {{-- MOBILE EXTRA INFO --}}
                                            <div class="d-md-none mt-1">
                                                @if($canSeeMoney)
                                                    <div class="po-mobile-line-total">Subtotal <strong>{{ rupiah($lineSubtotal) }}</strong></div>
                                                @endif
                                            </div>
                                        </td>
                                        <td class="po-r" data-label="Qty">
                                            <div class="po-code-cell">{{ decimal_id($line->qty, 2) }}</div>
                                        </td>
                                        <td data-label="Satuan beli">
                                            <span class="po-unit-value">{{ $line->effectivePurchaseUnit() }}</span>
                                        </td>
                                        <td data-label="Konversi stok">
                                            @if($line->effectiveConversionFactor() != 1)
                                                <span class="po-unit-conversion"><strong>{{ decimal_id($line->effectiveConversionFactor(), 2) }}</strong> {{ $line->effectiveStockUnit() }} / {{ $line->effectivePurchaseUnit() }}</span>
                                            @else
                                                <span class="po-unit-conversion">{{ $line->effectiveStockUnit() }}</span>
                                            @endif
                                        </td>
                                        @if($canSeeMoney)
                                            <td class="po-r po-hide-mobile">
                                                {{ angka($line->unit_price) }}
                                                @if($hasDiscount)
                                                    <br><span class="text-danger" style="font-size:.7rem">Disc: -{{ angka($line->discount) }}</span>
                                                @endif
                                            </td>
                                            <td class="po-r po-hide-mobile">{{ angka($lineSubtotal) }}</td>
                                        @endif
                                        <td class="progress-cell" style="min-width: 140px; vertical-align: top;">
                                            @if ($rcv > 0)
                                                <div class="d-flex justify-content-between mb-1" style="font-size:.78rem;">
                                                    <span style="color:#64748b;">Terima</span>
                                                    <strong style="color:#15803d; font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;">{{ decimal_id($rcv, 2) }} {{ $line->effectivePurchaseUnit() }}</strong>
                                                </div>
                                            @endif
                                            @if ($ret > 0)
                                                <div class="d-flex justify-content-between mb-1" style="font-size:.78rem;">
                                                    <span style="color:#64748b;">Retur</span>
                                                    <strong style="color:#b91c1c; font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;">{{ decimal_id($ret, 2) }} {{ $line->effectivePurchaseUnit() }}</strong>
                                                </div>
                                            @endif
                                            @if ($rej > 0)
                                                <div class="d-flex justify-content-between mb-1" style="font-size:.78rem;">
                                                    <span style="color:#64748b;">Reject</span>
                                                    <strong style="color:#b45309; font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;">{{ decimal_id($rej, 2) }} {{ $line->effectivePurchaseUnit() }}</strong>
                                                </div>
                                            @endif
                                            @if ($qtyOut > 0)
                                                <div class="d-flex justify-content-between" style="font-size:.78rem;">
                                                    <span style="color:#64748b;">Sisa</span>
                                                    <strong style="color:#d97706; font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;">{{ decimal_id($qtyOut, 2) }} {{ $line->effectivePurchaseUnit() }}</strong>
                                                </div>
                                            @endif
                                            @if ($rcv == 0 && $rej == 0 && $ret == 0 && $qtyOut == 0)
                                                <div class="text-end text-muted">-</div>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @if ($canSeeMoney)
                    <div class="d-flex justify-content-end mt-3">
                        <div style="width:min(100%, 360px); border-top:1px solid var(--line); padding-top:.65rem;">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="po-muted">Subtotal Items</span>
                                <strong>{{ rupiah($calculatedSubtotal) }}</strong>
                            </div>
                            @if ($poDiscount > 0)
                                <div class="d-flex justify-content-between mb-1">
                                    <span class="po-muted">Diskon PO</span>
                                    <strong class="text-danger">-{{ rupiah($poDiscount) }}</strong>
                                </div>
                            @endif
                            @if ($poTaxPercent > 0)
                                <div class="d-flex justify-content-between mb-1">
                                    <span class="po-muted">PPN ({{ decimal_id($poTaxPercent, 2) }}%)</span>
                                    <strong>{{ rupiah($calculatedTax) }}</strong>
                                </div>
                            @endif
                            @if ((float) ($order->shipping_cost ?? 0) > 0)
                                <div class="d-flex justify-content-between mb-1">
                                    <span class="po-muted">Ongkir</span>
                                    <strong>{{ rupiah($order->shipping_cost) }}</strong>
                                </div>
                            @endif
                            <div class="d-flex justify-content-between pt-2 mt-2" style="border-top:1px dashed var(--line); font-size:1.05rem;">
                                <strong>Grand Total</strong>
                                <strong>{{ rupiah($calculatedGrandTotal) }}</strong>
                            </div>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>{{-- /po-tab-item --}}

    {{-- TAB GRN --}}
    @if ($user && ($user->isOwner() || $isAdmin))
    <div class="po-tabpane" id="po-tab-grn" role="tabpanel" aria-labelledby="po-tab-button-grn" tabindex="0" hidden>
        <div class="po-card">
            <div class="po-head">
                <div>
                    <div class="po-title">Penerimaan Barang (GRN)</div>
                </div>
            </div>
            <div class="po-body">
                @if ($grnCount === 0)
                    <div class="po-empty">Belum ada penerimaan.</div>
                @else
                    <div class="po-table-wrap">
                        <table class="po-table">
                            <thead>
                                <tr>
                                    <th>Tanggal</th>
                                    <th>Dokumen</th>
                                    <th>Gudang</th>
                                    @if ($canSeeMoney)
                                    <th class="po-r">Total</th>
                                    @endif
                                    <th style="text-align:center;">Status</th>
                                    <th class="po-r">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($grnList as $grn)
                                    @php
                                        $isPosted = ($grn->status ?? 'draft') === 'posted';
                                        $badgeStatusClass = $isPosted ? 'badge-posted' : 'badge-draft';
                                        $statusLabelGRN = $isPosted ? 'POSTED' : 'DRAFT';
                                        $wh = $grn->warehouse ?? null;
                                    @endphp
                                    <tr>
                                        <td class="po-code-cell" data-label="Tanggal">{{ $grn->date ? id_date($grn->date) : '-' }}</td>
                                        <td>
                                            <a href="{{ route('purchasing.purchase_receipts.show', $grn->id) }}" class="po-code-cell text-decoration-none" style="color:#0284c7;">{{ $grn->code ?? $grn->id }}</a>
                                            <div class="d-md-none mt-1">
                                                @if ($wh) <span style="font-size:.7rem; color:#64748b;">{{ $wh->name }}</span> @endif
                                            </div>
                                        </td>
                                        <td class="po-hide-mobile">
                                            @if ($wh)
                                                <div style="font-weight:700;">{{ $wh->code }}</div>
                                                <div class="po-muted" style="font-size:.7rem;">{{ $wh->name }}</div>
                                            @else
                                                <span class="po-muted">-</span>
                                            @endif
                                        </td>
                                        @if ($canSeeMoney)
                                        <td class="po-r" data-label="Total" style="font-weight:700;">{{ isset($grn->grand_total) ? rupiah($grn->grand_total) : '—' }}</td>
                                        @endif
                                        <td data-label="Status">
                                            <span class="{{ $badgeStatusClass }}">{{ $statusLabelGRN }}</span>
                                        </td>
                                        <td class="po-r">
                                            <div class="d-flex justify-content-end gap-1">
                                                <a href="{{ route('purchasing.purchase_receipts.show', $grn->id) }}" class="po-btn">Detail</a>
                                                @if (!$isPosted)
                                                    <form action="{{ route('purchasing.purchase_receipts.post', $grn->id) }}" method="POST" onsubmit="return confirm('Post GRN ini? Setelah di-post, stok akan ter-update.');">
                                                        @csrf
                                                        <button type="submit" class="po-btn po-primary">Post</button>
                                                    </form>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
    @endif

    {{-- TAB PEMBAYARAN --}}
    @if ($canSeeMoney && $activePaymentRows->count() > 0)
    <div class="po-tabpane" id="po-tab-payments" role="tabpanel" aria-labelledby="po-tab-button-payments" tabindex="0" hidden>
        <div class="po-card">
            <div class="po-head">
                <div>
                    <div class="po-title">Riwayat Pembayaran</div>
                </div>
            </div>
            <div class="po-body">
                <div class="po-table-wrap">
                    <table class="po-table">
                        <thead>
                            <tr>
                                <th>Tanggal</th>
                                <th>Tipe</th>
                                <th>Metode</th>
                                <th class="po-r">Nominal</th>
                                <th class="po-hide-mobile">Ref</th>
                                <th class="po-r">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($activePaymentRows as $p)
                                @php
                                    $type = (string) ($p->type ?? '');
                                    $typeLabel = match ($type) {
                                        'dp' => 'DP',
                                        'dp_apply' => 'Offset DP ke AP',
                                        'loan_apply' => 'Alokasi Pinjaman Supplier',
                                        'return_apply' => 'Retur',
                                        default => 'Pelunasan',
                                    };
                                    $mirror = $p->standaloneJournal;
                                    $mirrorSupported = in_array($type, config('accounting.standalone_dual_posting_types', []), true);
                                    $mirrorPosted = $mirror && $mirror->posted_at && ! $mirror->voided_at;
                                @endphp
                                <tr>
                                    <td class="po-code-cell" data-label="Tanggal">{{ $p->date ? id_date($p->date) : '-' }}</td>
                                    <td data-label="Tipe"><span class="po-pill">{{ $typeLabel }}</span></td>
                                    <td data-label="Metode">
                                        <div style="font-weight:700;">{{ $p->paymentMethod?->code ?? '-' }}</div>
                                        <div class="po-muted" style="font-size:.7rem;">{{ $p->paymentMethod?->name ?? '-' }}</div>
                                        <div class="accounting-sync-group" aria-label="Status posting akuntansi">
                                            @if ($mirrorPosted)
                                                <span class="accounting-sync is-posted"><i class="bi bi-check2-circle" aria-hidden="true"></i> Baru: Posted</span>
                                                <a class="accounting-sync-link" href="{{ route('standalone-accounting.journals.show', $mirror->id) }}">Lihat jurnal</a>
                                            @elseif (config('accounting.standalone_dual_posting_enabled', false) && $mirrorSupported)
                                                <span class="accounting-sync is-pending"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> Baru: Tertunda</span>
                                            @else
                                                <span class="accounting-sync is-neutral"><i class="bi bi-dash-circle" aria-hidden="true"></i> Baru: Nonaktif</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="po-r" data-label="Nominal" style="font-weight:700;">
                                        @if(in_array($type, ['dp_apply','loan_apply','return_apply']))
                                            <span style="color:#d97706;">{{ rupiah($p->amount) }}</span>
                                        @else
                                            <span style="color:#15803d;">{{ rupiah($p->amount) }}</span>
                                        @endif
                                    </td>
                                    <td class="po-hide-mobile"><span class="po-code-cell" style="font-weight:normal;">{{ $p->reference_number ?? '-' }}</span></td>
                                    <td class="po-r">
                                        <form action="{{ route('purchasing.purchase_orders.payments.void', [$order->id, $p->id]) }}" method="POST" onsubmit="return confirm('Hapus/Void pembayaran ini?');">
                                            @csrf
                                            <button type="submit" class="po-btn po-danger"><i class="bi bi-trash" aria-hidden="true"></i> Void</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    @endif
    
</div>
</div>{{-- /po-page --}}

<script>
(function(){
    var tabs = Array.from(document.querySelectorAll('.po-tab'));
    var panes = Array.from(document.querySelectorAll('.po-tabpane'));
    function activate(name, focus){
        if (!tabs.some(function(t){ return t.dataset.tab === name; })) return;
        tabs.forEach(function(t){
            var active = t.dataset.tab === name;
            t.classList.toggle('active', active);
            t.setAttribute('aria-selected', active ? 'true' : 'false');
            t.tabIndex = active ? 0 : -1;
            if (active && focus) t.focus();
        });
        panes.forEach(function(p){
            var active = p.id === 'po-tab-' + name;
            p.classList.toggle('active', active);
            p.hidden = !active;
        });
        try { history.replaceState(null, '', '#' + name); } catch(e){}
    }
    tabs.forEach(function(t){
        t.addEventListener('click', function(){ activate(t.dataset.tab, false); });
        t.addEventListener('keydown', function(event){
            var index = tabs.indexOf(t);
            var next = event.key === 'ArrowRight' ? (index + 1) % tabs.length
                : event.key === 'ArrowLeft' ? (index - 1 + tabs.length) % tabs.length
                : event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : -1;
            if (next < 0) return;
            event.preventDefault();
            activate(tabs[next].dataset.tab, true);
        });
    });
    var hash = (location.hash || '').replace('#','');
    if (hash) activate(hash, false);
})();
</script>


    @if ($canManagePayments)
    @push('modals')
    {{-- =========================================================
    MODAL: ADD PAYMENT / DP
========================================================= --}}
    <div class="modal fade" id="modalAddPayment" tabindex="-1" aria-labelledby="paymentModalTitle" aria-describedby="paymentModalSubtitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content payment-modal-content">
                <div class="modal-header payment-modal-header">
                    <span class="payment-modal-icon" aria-hidden="true"><i class="bi bi-wallet2"></i></span>
                    <div>
                        <div class="payment-modal-kicker">Pembayaran supplier</div>
                        <h2 class="modal-title" id="paymentModalTitle">{{ $paymentModalTitle }}</h2>
                        <p class="payment-modal-subtitle mb-0" id="paymentModalSubtitle">
                            {{ $canPaySettlement && $canPayDp
                                ? 'Pilih pelunasan atau DP.'
                                : ($canPaySettlement ? 'Kurangi sisa hutang supplier.' : 'Uang muka sebelum penerimaan.') }}
                        </p>
                        <div class="payment-modal-summary" aria-label="Ringkasan saldo pembayaran">
                            @if ($hasAp)
                                <div class="payment-modal-stat"><span class="payment-modal-stat-label">GRN posted</span><strong class="payment-modal-stat-value mono">{{ rupiah($grnPostedTotal) }}</strong></div>
                                @if ($returnPostedTotal > 0.0001)
                                    <div class="payment-modal-stat"><span class="payment-modal-stat-label">Retur</span><strong class="payment-modal-stat-value mono">{{ rupiah($returnPostedTotal) }}</strong></div>
                                @endif
                                <div class="payment-modal-stat"><span class="payment-modal-stat-label">Sisa hutang</span><strong class="payment-modal-stat-value mono">{{ $formatPaymentMoney($apOutstanding) }}</strong></div>
                            @else
                                <div class="payment-modal-stat"><span class="payment-modal-stat-label">Total PO</span><strong class="payment-modal-stat-value mono">{{ rupiah($poGrandTotal) }}</strong></div>
                                <div class="payment-modal-stat"><span class="payment-modal-stat-label">DP tercatat</span><strong class="payment-modal-stat-value mono">{{ rupiah($advanceTotal) }}</strong></div>
                                <div class="payment-modal-stat"><span class="payment-modal-stat-label">Sisa nilai PO</span><strong class="payment-modal-stat-value mono">{{ rupiah($dpRemaining) }}</strong></div>
                            @endif
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup modal pembayaran"></button>
                </div>

                <form method="POST" action="{{ route('purchasing.purchase_orders.payments.store', $order->id) }}"
                    id="paymentForm">
                    @csrf

                                <div class="modal-body payment-modal-body">
                                    <details class="payment-modal-note" id="paymentAccountingHint">
                                        <summary>Posting akuntansi</summary>
                                        <span class="payment-modal-note-copy" id="paymentAccountingHintText" aria-live="polite">{{ $canPaySettlement
                                            ? 'Dr Hutang Dagang / Cr Kas atau Bank.'
                                            : 'Dr Uang Muka Pembelian / Cr Kas atau Bank. Offset setelah GRN diposting.' }}</span>
                                    </details>
                                    <div class="payment-modal-form">
                            @if ($advanceTotal > 0.0001 && $dpRemaining <= \App\Models\PurchaseOrder::paymentRoundingTolerance())
                                <div class="payment-modal-alert payment-modal-alert-warning">
                                        DP sudah menutup total PO. Tambahan nominal tetap boleh dicatat, tetapi selisihnya akan menjadi piutang supplier.
                                </div>
                            @elseif (!$hasAp && $advanceTotal > 0.0001)
                                <div class="payment-modal-alert payment-modal-alert-info">
                                    DP sudah tercatat {{ rupiah($advanceTotal) }}. Tambahan nominal menambah uang muka.
                                </div>
                            @endif

                            <div class="row g-2">
                            <div class="col-6 col-md-4 payment-modal-field">
                                <label class="form-label" for="paymentDateModal">Tanggal</label>
                                <input type="text" name="date" id="paymentDateModal" class="form-control form-control-sm gf-date-input"
                                    value="{{ old('date', now()->toDateString()) }}" data-gf-date
                                    autocomplete="off" required>
                            </div>

                            <div class="col-6 col-md-8 payment-modal-field">
                                <label class="form-label" for="typeSelectModal">Tujuan pembayaran</label>
                                @php
                                    $defaultPaymentType = old('type', $canPaySettlement ? 'payment' : 'dp');
                                    if (! in_array($defaultPaymentType, ['payment', 'dp'], true)
                                        || ($defaultPaymentType === 'payment' && ! $canPaySettlement)) {
                                        $defaultPaymentType = $canPaySettlement ? 'payment' : 'dp';
                                    }
                                @endphp
                                <select name="type" class="form-select form-select-sm" required id="typeSelectModal">
                                    @if ($canPaySettlement)
                                        <option value="payment" @selected($defaultPaymentType === 'payment')>Pelunasan</option>
                                    @endif
                                    <option value="dp" @selected($defaultPaymentType === 'dp')>DP (Uang Muka)</option>
                                </select>
                                <div class="form-text small" id="paymentTypeHint">
                                    DP dapat di-offset setelah GRN diposting.
                                </div>
                            </div>

                            <div class="col-12 col-md-6 payment-modal-field">
                                <label class="form-label" for="pmSelectModal">Metode <span class="text-danger">*</span></label>
                                <select name="payment_method_id" class="form-select form-select-sm" required id="pmSelectModal">
                                    @foreach ($modalPaymentMethods as $pmOpt)
                                        <option value="{{ $pmOpt->id }}"
                                            data-mode="{{ strtolower($pmOpt->mode ?? '') }}"
                                            data-code="{{ strtoupper($pmOpt->code ?? '') }}"
                                            @selected((string) $selectedModalPaymentMethodId === (string) $pmOpt->id)>
                                            {{ $pmOpt->name }}
                                            @if (!empty($pmOpt->mode))— {{ strtoupper($pmOpt->mode) }}@endif
                                        </option>
                                    @endforeach
                                </select>
                                <div class="text-danger small mt-1 d-none" id="creditPayErrModal">
                                    TEMPO/CREDIT hanya untuk DP, bukan pelunasan.
                                </div>
                            </div>

                            <div class="col-12 col-md-6 payment-modal-field">
                                <label class="form-label" id="cashAccountLabel">Kas/Bank <span class="text-danger">*</span></label>

                                <div id="cashWrap" class="d-none">
                                    <select name="cash_account_id" class="form-select form-select-sm" id="cashSelectCash" aria-labelledby="cashAccountLabel">
                                        <option value="">— Pilih Kas —</option>
                                        @if ($cash1101)
                                            <option value="{{ $cash1101->id }}" data-code="1101"
                                                @selected(old('cash_account_id') == $cash1101->id)>
                                                1101 — {{ $cash1101->name }} (Saldo: {{ rupiah($cash1101->current_balance ?? 0) }})
                                            </option>
                                        @endif
                                    </select>
                                    <div class="text-danger small mt-1 d-none" id="cashErrModal">Wajib pilih akun 1101 (Kas).</div>
                                </div>

                                <div id="bankWrap" class="d-none">
                                    <select name="cash_account_id" class="form-select form-select-sm" id="cashSelectBank" aria-labelledby="cashAccountLabel">
                                        <option value="">— Pilih Bank/E-Wallet —</option>
                                        @foreach ($transferBanks as $acc)
                                            <option value="{{ $acc->id }}" data-code="{{ $acc->code }}"
                                                @selected(old('cash_account_id') == $acc->id)>
                                                {{ $acc->code }} — {{ $acc->name }} (Saldo: {{ rupiah($acc->current_balance ?? 0) }})
                                            </option>
                                        @endforeach
                                    </select>
                                    <div class="text-danger small mt-1 d-none" id="bankErrModal">Wajib pilih akun 1111–1114.</div>
                                </div>

                                <div id="creditWrap" class="d-none">
                                    <input type="text" class="form-control form-control-sm"
                                        value="Tidak perlu kas/bank (TEMPO/CREDIT)" disabled>
                                </div>
                            </div>

                            <div class="col-12 col-md-6 payment-modal-field">
                                <label class="form-label" for="amountInput">Nominal <span class="text-danger">*</span></label>
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text">Rp</span>
                                    <input type="text" name="amount" class="form-control mono" id="amountInput"
                                        placeholder="0" value="{{ old('amount') }}" required>
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnFillRemaining">Isi sisa</button>
                                </div>
                                <div class="form-text small" id="paymentAmountHint">Nominal akan dicek kembali terhadap saldo hutang/uang muka.</div>
                            </div>

                            <div class="col-6 col-md-3 payment-modal-field">
                                <label class="form-label" for="paymentRefModal">No. ref</label>
                                <input type="text" name="ref_no" id="paymentRefModal" class="form-control form-control-sm mono" placeholder="Opsional"
                                    value="{{ old('ref_no') }}">
                            </div>

                            <div class="col-6 col-md-9 payment-modal-field">
                                <label class="form-label" for="paymentNotesModal">Catatan</label>
                                <input type="text" name="notes" id="paymentNotesModal" class="form-control form-control-sm" placeholder="Opsional"
                                    value="{{ old('notes') }}">
                            </div>

                            @php $unpaidInvList = $unpaidInvoices ?? collect(); @endphp
                            @if ($unpaidInvList->isNotEmpty())
                            <div class="col-12 payment-modal-field" id="supplierInvoiceWrapModal">
                                <label class="form-label" for="supplierInvoiceSelectModal">Faktur supplier <span class="text-muted fw-normal">(opsional)</span></label>
                                <select name="supplier_invoice_id" id="supplierInvoiceSelectModal" class="form-select form-select-sm">
                                    <option value="">— Tidak dikaitkan ke faktur —</option>
                                    @foreach ($unpaidInvList as $inv)
                                        <option value="{{ $inv->id }}"
                                            {{ old('supplier_invoice_id') == $inv->id ? 'selected' : '' }}>
                                            {{ $inv->invoice_no }}
                                            @if ($inv->supplier_invoice_ref) [{{ $inv->supplier_invoice_ref }}] @endif
                                            — {{ rupiah($inv->outstanding()) }} outstanding
                                            ({{ strtoupper($inv->status) }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            @endif
                            </div>

                        @if ($errors->any())
                            <div class="payment-modal-alert alert alert-danger mt-0 mb-0 py-2 small">
                                <div class="fw-semibold mb-1">Gagal:</div>
                                <ul class="mb-0">
                                    @foreach ($errors->all() as $e)
                                        <li>{{ $e }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>
                </div>

                    <div class="modal-footer payment-modal-footer">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                        <button class="btn btn-sm btn-primary" id="btnSavePayment"><i class="bi bi-check2" aria-hidden="true"></i> <span id="btnSavePaymentText">Simpan</span></button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- =========================================================
    MODAL: APPLY DP (OFFSET)
========================================================= --}}
    <div class="modal fade" id="modalApplyDp" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="{{ route('purchasing.purchase_orders.payments.apply_dp', $order->id) }}"
                class="modal-content gf-modal" id="applyDpForm">
                @csrf

                <div class="modal-header">
                    <div>
                        <h6 class="modal-title fw-semibold mb-0">Offset DP</h6>
                        <div class="d-flex gap-1 flex-wrap mt-2">
                            <span class="modal-kpi">Uang muka <strong class="mono">{{ rupiah($dpAvailable) }}</strong></span>
                            <span class="modal-kpi">AP sudah diselesaikan <strong class="mono">{{ rupiah($apSettledTotal) }}</strong></span>
                            @if ($returnPostedTotal > 0.0001)
                                <span class="modal-kpi">Retur <strong class="mono">{{ rupiah($returnPostedTotal) }}</strong></span>
                            @endif
                            <span class="modal-kpi">Sisa <strong class="mono">{{ $formatPaymentMoney($apOutstanding) }}</strong></span>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body">
                    <div class="alert alert-info py-2 px-3 mb-3 small">
                        <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
                        Offset DP hanya memindahkan saldo dari <b>Uang Muka Pembelian</b> ke
                        <b>Hutang Dagang</b>; tidak ada uang baru yang keluar.
                    </div>
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Tanggal</label>
                            <input type="text" name="date" class="form-control form-control-sm gf-date-input"
                                value="{{ old('date', $order->date?->toDateString() ?? now()->toDateString()) }}" data-gf-date
                                autocomplete="off" required>
                            @error('date')
                                <div class="text-danger small mt-1">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-6">
                            <label class="form-label small fw-semibold">Nominal Offset</label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text">Rp</span>
                                <input type="text" name="amount" class="form-control mono" id="applyDpAmount"
                                    placeholder="0" value="{{ old('amount') }}" required>
                                <button type="button" class="btn btn-outline-secondary btn-sm"
                                    id="btnFillMaxApplyDp">Max</button>
                            </div>
                            @error('amount')
                                <div class="text-danger small mt-1">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-12">
                            <label class="form-label small fw-semibold">Catatan <span class="text-muted fw-normal">(opsional)</span></label>
                            <input type="text" name="notes" class="form-control form-control-sm" maxlength="255"
                                value="{{ old('notes') }}">
                            @error('notes')
                                <div class="text-danger small mt-1">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-sm btn-primary"
                        @if (!$canApplyDp) disabled @endif>Proses Offset</button>
                </div>
            </form>
        </div>
    </div>

    {{-- =========================================================
    MODAL: ALOKASI PINJAMAN SUPPLIER
========================================================= --}}
    @if ($canApplySupplierLoan ?? false)
    <div class="modal fade" id="modalApplySupplierLoan" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="{{ route('purchasing.purchase_orders.payments.apply_supplier_loan', $order->id) }}"
                class="modal-content gf-modal" id="applySupplierLoanForm">
                @csrf
                <div class="modal-header">
                    <div>
                        <h6 class="modal-title fw-semibold mb-0">Alokasi Pinjaman Supplier</h6>
                        <div class="d-flex gap-1 flex-wrap mt-2">
                            <span class="modal-kpi">Sisa PO <strong class="mono">{{ rupiah($poAllocationRemaining) }}</strong></span>
                            <span class="modal-kpi">Maks. alokasi <strong class="mono">{{ rupiah($maxSupplierLoanApply) }}</strong></span>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info py-2 px-3 mb-3 small">
                        <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
                        Alokasi ini tidak mengeluarkan uang baru. Jurnalnya memindahkan
                        <b>Piutang Pinjaman Supplier</b> menjadi <b>Uang Muka Pembelian</b>.
                    </div>
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Tanggal</label>
                            <input type="text" name="date" class="form-control form-control-sm gf-date-input"
                                value="{{ old('date', $order->date?->toDateString() ?? now()->toDateString()) }}" data-gf-date
                                autocomplete="off" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Nominal Alokasi</label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text">Rp</span>
                                <input type="text" name="amount" class="form-control mono" id="applySupplierLoanAmount"
                                    placeholder="0" value="{{ old('amount') }}" required>
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="btnFillMaxSupplierLoan">Max</button>
                            </div>
                            <div class="form-text small" id="supplierLoanMaxHint">Pilih pinjaman terlebih dahulu.</div>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Saldo Pinjaman</label>
                            <select name="supplier_loan_id" id="supplierLoanSelect" class="form-select form-select-sm" required>
                                <option value="">— Pilih pinjaman supplier —</option>
                                @foreach ($supplierLoanOptions as $loanOption)
                                    <option value="{{ $loanOption->id }}" data-available="{{ (float) $loanOption->allocation_available }}"
                                        @selected(old('supplier_loan_id') == $loanOption->id)>
                                        {{ optional($loanOption->date)->format('d/m/Y') }}
                                        @if($loanOption->reference) · {{ $loanOption->reference }} @endif
                                        — tersedia {{ rupiah($loanOption->allocation_available) }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Catatan <span class="text-muted fw-normal">(opsional)</span></label>
                            <input type="text" name="notes" class="form-control form-control-sm" maxlength="255"
                                value="{{ old('notes') }}" placeholder="Contoh: Alokasi sebagian pinjaman ke PO ini">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-sm btn-info text-white">Alokasikan</button>
                </div>
            </form>
        </div>
    </div>
    @endif

    {{-- =========================================================
    MODAL: VOID PAYMENT + REASON
========================================================= --}}
    <div class="modal fade" id="modalVoidPayment" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="" class="modal-content gf-modal" id="voidPaymentForm">
                @csrf

                <div class="modal-header">
                    <div>
                        <h6 class="modal-title fw-semibold mb-0">Void Pembayaran</h6>
                        <div class="text-muted small mono mt-1" id="voidInfo">—</div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body">
                    <label class="form-label small fw-semibold">Alasan Void</label>
                    <input type="text" name="reason" class="form-control form-control-sm" maxlength="255"
                        placeholder="contoh: salah nominal / duplikat / salah metode" value="{{ old('reason') }}"
                        required>
                    @error('reason')
                        <div class="text-danger small mt-1">{{ $message }}</div>
                    @enderror
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-sm btn-danger">Void</button>
                </div>
            </form>
        </div>
    </div>

    @endpush


    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                // =========================================================
                // ADD PAYMENT (existing logic kamu)
                // =========================================================
                const pm = document.getElementById('pmSelectModal');
                const btnSave = document.getElementById('btnSavePayment');
                const cashWrap = document.getElementById('cashWrap');
                const bankWrap = document.getElementById('bankWrap');
                const creditWrap = document.getElementById('creditWrap');

                const cashSelectCash = document.getElementById('cashSelectCash');
                const cashSelectBank = document.getElementById('cashSelectBank');

                const bankErr = document.getElementById('bankErrModal');
                const cashErr = document.getElementById('cashErrModal');
                const creditPayErr = document.getElementById('creditPayErrModal');

                const amountInput = document.getElementById('amountInput');
                const btnFill = document.getElementById('btnFillRemaining');
                const paymentForm = document.getElementById('paymentForm');
                const paymentModal = document.getElementById('modalAddPayment');
                const paymentModalTitle = document.getElementById('paymentModalTitle');
                const paymentModalSubtitle = document.getElementById('paymentModalSubtitle');
                const paymentAccountingHintText = document.getElementById('paymentAccountingHintText');
                const paymentAmountHint = document.getElementById('paymentAmountHint');
                const btnSavePaymentText = document.getElementById('btnSavePaymentText');

                const remaining = {{ (float) $apOutstanding }};
                const dpRemaining = {{ (float) $dpRemaining }};
                const paymentTolerance = {{ (float) \App\Models\PurchaseOrder::paymentRoundingTolerance() }};
                const typeSelect = document.getElementById('typeSelectModal');
                const paymentTypeHint = document.getElementById('paymentTypeHint');
                const supplierInvoiceWrap = document.getElementById('supplierInvoiceWrapModal');
                const supplierInvoiceSelect = document.getElementById('supplierInvoiceSelectModal');

                function fmtMoneyInput(n) {
                    const value = Number(n || 0);
                    const hasFraction = Math.abs(value - Math.round(value)) > 0.0001;

                    return new Intl.NumberFormat('id-ID', {
                        minimumFractionDigits: hasFraction ? 2 : 0,
                        maximumFractionDigits: 2
                    }).format(value);
                }

                function detectMode() {
                    const opt = pm?.selectedOptions?.[0];
                    const mode = (opt?.dataset?.mode || '').toLowerCase();
                    const code = (opt?.dataset?.code || '').toUpperCase();

                    if (mode) return mode;
                    if (code.includes('CASH')) return 'cash';
                    if (code.includes('TRF') || code.includes('TRANSFER') || code.includes('BANK')) return 'transfer';
                    if (code.includes('TEMPO') || code.includes('CREDIT')) return 'credit';
                    return '';
                }

                function showOnly(which) {
                    cashWrap?.classList.toggle('d-none', which !== 'cash');
                    bankWrap?.classList.toggle('d-none', which !== 'bank');
                    creditWrap?.classList.toggle('d-none', which !== 'credit');
                    if (cashSelectCash) cashSelectCash.disabled = which !== 'cash';
                    if (cashSelectBank) cashSelectBank.disabled = which !== 'bank';
                }

                function setBankError(show) {
                    if (bankErr) bankErr.classList.toggle('d-none', !show);
                }

                function setCashError(show) {
                    if (cashErr) cashErr.classList.toggle('d-none', !show);
                }

                function setCreditPayError(show) {
                    if (creditPayErr) creditPayErr.classList.toggle('d-none', !show);
                }

                function syncPaymentMethodOptions() {
                    const isPayment = (typeSelect?.value || 'payment') === 'payment';
                    const options = pm ? Array.from(pm.options) : [];

                    options.forEach(option => {
                        option.disabled = isPayment && option.dataset.mode === 'credit';
                    });

                    if (isPayment && detectMode() === 'credit') {
                        const fallback = options.find(option => !option.disabled && option.value);
                        if (fallback) pm.value = fallback.value;
                    }
                }

                function autoPickCash() {
                    if (!cashSelectCash) return;
                    if (!cashSelectCash.value && cashSelectCash.options.length > 1) cashSelectCash.selectedIndex = 1;
                }

                function validateCashBank() {
                    const mode = detectMode();
                    if (mode === 'credit') {
                        setBankError(false);
                        setCashError(false);
                        return true;
                    }
                    if (mode === 'transfer') {
                        const ok = !!(cashSelectBank && cashSelectBank.value);
                        setBankError(!ok);
                        setCashError(false);
                        return ok;
                    }
                    const ok = !!(cashSelectCash && cashSelectCash.value);
                    setCashError(!ok);
                    setBankError(false);
                    return ok;
                }

                function validateTypeVsMode() {
                    const mode = detectMode();
                    const type = (typeSelect?.value || 'payment');
                    if (type === 'payment' && mode === 'credit') {
                        setCreditPayError(true);
                        if (btnSave) btnSave.disabled = true;
                        return false;
                    }
                    setCreditPayError(false);
                    return true;
                }

                function applyAllValidations() {
                    const okCashBank = validateCashBank();
                    const okTypeMode = validateTypeVsMode();
                    if (btnSave) btnSave.disabled = !(okCashBank && okTypeMode);
                }

                function syncAccountingHint() {
                    const isPayment = (typeSelect?.value || 'payment') === 'payment';
                    const mode = detectMode();
                    const methodLabel = mode === 'transfer' ? 'Bank' : (mode === 'cash' ? 'Kas' : 'Kas/Bank');

                    if (paymentModalTitle) {
                        paymentModalTitle.textContent = isPayment ? 'Bayar Hutang Supplier' : 'Tambah DP Supplier';
                    }
                    if (paymentModalSubtitle) {
                        paymentModalSubtitle.textContent = isPayment
                            ? 'Kurangi sisa hutang supplier.'
                            : (mode === 'credit'
                                ? 'Uang muka tanpa kas atau bank keluar.'
                                : 'Uang muka sebelum penerimaan.');
                    }
                    if (paymentAccountingHintText) {
                        paymentAccountingHintText.textContent = isPayment
                            ? `Dr Hutang Dagang / Cr ${methodLabel}.`
                            : (mode === 'credit'
                                ? 'DP tempo dicatat sebagai uang muka tanpa kas atau bank keluar.'
                                : `Dr Uang Muka Pembelian / Cr ${methodLabel}. Offset setelah GRN diposting.`);
                    }
                }

                function syncModeUI() {
                    const mode = detectMode();

                    if (mode === 'credit') {
                        showOnly('credit');
                        if (cashSelectCash) cashSelectCash.value = '';
                        if (cashSelectBank) cashSelectBank.value = '';
                        setBankError(false);
                        setCashError(false);
                        syncAccountingHint();
                        applyAllValidations();
                        return;
                    }

                    if (mode === 'transfer') {
                        showOnly('bank');
                        syncAccountingHint();
                        applyAllValidations();
                        return;
                    }

                    showOnly('cash');
                    autoPickCash();
                    syncAccountingHint();
                    applyAllValidations();
                }

                function syncTypeRules() {
                    const isPayment = (typeSelect?.value || 'payment') === 'payment';
                    syncPaymentMethodOptions();
                    supplierInvoiceWrap?.classList.toggle('d-none', !isPayment);
                    if (supplierInvoiceSelect) {
                        supplierInvoiceSelect.disabled = !isPayment;
                        if (!isPayment) supplierInvoiceSelect.value = '';
                    }
                    if (paymentTypeHint) {
                        paymentTypeHint.textContent = isPayment
                            ? 'Maksimal sebesar sisa hutang.'
                            : 'DP dapat di-offset setelah GRN diposting.';
                    }
                    if (paymentAmountHint) {
                        const maxAmount = isPayment ? remaining : dpRemaining;
                        paymentAmountHint.textContent = maxAmount > paymentTolerance
                            ? `Maksimal saat ini: Rp ${fmtMoneyInput(maxAmount)}.`
                            : (isPayment ? 'Tidak ada sisa hutang yang dapat dibayar.' : 'Sisa nilai PO sudah tidak tersedia untuk DP.');
                    }
                    syncAccountingHint();
                    if (btnFill) {
                        const maxAmount = isPayment ? remaining : dpRemaining;
                        const canFill = maxAmount > paymentTolerance;
                        btnFill.textContent = isPayment
                            ? (canFill ? 'Isi sisa tagihan' : 'Sisa tagihan sudah 0')
                            : (canFill ? 'Isi sisa PO' : 'Sisa PO sudah 0');
                        btnFill.disabled = !canFill;
                    }
                    applyAllValidations();
                }

                btnFill?.addEventListener('click', function() {
                    if (!amountInput) return;
                    const maxAmount = (typeSelect?.value || 'payment') === 'dp' ? dpRemaining : remaining;
                    amountInput.value = fmtMoneyInput(maxAmount);
                    amountInput.focus();
                    amountInput.select?.();
                });

                amountInput?.addEventListener('focusout', function() {
                    const raw = (amountInput.value || '').toString().trim();
                    if (raw === '') return;
                    const n = Number(raw.replace(/\./g, '').replace(/,/g, '.'));
                    if (!isNaN(n)) amountInput.value = fmtMoneyInput(n);
                });

                typeSelect?.addEventListener('change', syncTypeRules);
                pm?.addEventListener('change', syncModeUI);
                cashSelectBank?.addEventListener('change', applyAllValidations);
                cashSelectCash?.addEventListener('change', applyAllValidations);

                let paymentModalTrigger = null;
                paymentModal?.addEventListener('show.bs.modal', function(event) {
                    paymentModalTrigger = event.relatedTarget || null;
                    const requestedType = event.relatedTarget?.dataset?.paymentType;
                    if (requestedType && typeSelect?.querySelector(`option[value="${requestedType}"]`)) {
                        typeSelect.value = requestedType;
                    }
                    if (paymentForm) delete paymentForm.dataset.confirmed;
                    syncTypeRules();
                    syncModeUI();
                });
                paymentModal?.addEventListener('hidden.bs.modal', function() {
                    if (paymentModalTrigger?.isConnected) paymentModalTrigger.focus();
                });

                paymentForm?.addEventListener('submit', function(event) {
                    if (paymentForm.dataset.confirmed === '1') return;

                    const type = typeSelect?.value || 'payment';
                    const rawAmount = (amountInput?.value || '').toString().trim();
                    const amount = Number(rawAmount.replace(/\./g, '').replace(/,/g, '.'));
                    const maxAmount = type === 'payment' ? remaining : dpRemaining;

                    if (!Number.isFinite(amount) || amount <= 0 || amount > maxAmount + paymentTolerance) {
                        event.preventDefault();
                        window.alert(type === 'payment'
                            ? 'Nominal melebihi sisa hutang atau belum diisi.'
                            : 'Nominal melebihi sisa nilai PO atau belum diisi.');
                        return;
                    }

                    const mode = detectMode();
                    const creditLine = type === 'payment'
                        ? 'Jurnal: Dr Hutang Dagang / Cr Kas atau Bank.'
                        : (mode === 'credit'
                            ? 'DP tempo dicatat sebagai uang muka supplier.'
                            : 'Jurnal: Dr Uang Muka Pembelian / Cr Kas atau Bank.');
                    const confirmed = window.confirm(
                        `${type === 'payment' ? 'Catat pelunasan hutang' : 'Catat DP'} sebesar Rp ${fmtMoneyInput(amount)}?\n\n` +
                        `${creditLine}\n` +
                        `Tanggal dan referensi akan masuk ke riwayat pembayaran.`
                    );

                    if (!confirmed) {
                        event.preventDefault();
                        return;
                    }

                    paymentForm.dataset.confirmed = '1';
                    if (btnSave) {
                        btnSave.disabled = true;
                        if (btnSavePaymentText) {
                            btnSavePaymentText.textContent = 'Menyimpan...';
                        } else {
                            btnSave.textContent = 'Menyimpan...';
                        }
                    }
                });

                // init
                syncTypeRules();
                syncModeUI();

                // =========================================================
                // APPLY DP modal helpers
                // =========================================================
                const applyDpAmount = document.getElementById('applyDpAmount');
                const btnFillMaxApplyDp = document.getElementById('btnFillMaxApplyDp');
                const applyDpForm = document.getElementById('applyDpForm');
                const maxApplyDp = {{ (float) $maxApplyDp }};

                btnFillMaxApplyDp?.addEventListener('click', function() {
                    if (!applyDpAmount) return;
                    applyDpAmount.value = fmtMoneyInput(maxApplyDp);
                    applyDpAmount.focus();
                    applyDpAmount.select?.();
                });

                applyDpAmount?.addEventListener('focusout', function() {
                    const raw = (applyDpAmount.value || '').toString().trim();
                    if (raw === '') return;
                    const n = Number(raw.replace(/\./g, '').replace(/,/g, '.'));
                    if (!isNaN(n)) applyDpAmount.value = fmtMoneyInput(n);
                });

                applyDpForm?.addEventListener('submit', function(event) {
                    if (applyDpForm.dataset.confirmed === '1') return;

                    const raw = (applyDpAmount?.value || '').toString().trim();
                    const amount = Number(raw.replace(/\./g, '').replace(/,/g, '.'));
                    if (!Number.isFinite(amount) || amount <= 0) return;

                    if (amount > maxApplyDp + paymentTolerance) {
                        event.preventDefault();
                        window.alert(`Nominal melebihi maksimum offset ${fmtMoneyInput(maxApplyDp)}.`);
                        return;
                    }

                    const confirmed = window.confirm(
                        `Offset DP ${fmtMoneyInput(amount)} ke hutang AP?\n\n` +
                        `Jurnal: Dr Hutang Dagang / Cr Uang Muka Pembelian.\n` +
                        `Tidak ada uang baru yang keluar.`
                    );
                    if (!confirmed) {
                        event.preventDefault();
                        return;
                    }

                    applyDpForm.dataset.confirmed = '1';
                });

                // =========================================================
                // APPLY SUPPLIER LOAN modal helpers
                // =========================================================
                const supplierLoanSelect = document.getElementById('supplierLoanSelect');
                const applySupplierLoanAmount = document.getElementById('applySupplierLoanAmount');
                const btnFillMaxSupplierLoan = document.getElementById('btnFillMaxSupplierLoan');
                const supplierLoanMaxHint = document.getElementById('supplierLoanMaxHint');
                const applySupplierLoanForm = document.getElementById('applySupplierLoanForm');
                const poAllocationRemaining = {{ (float) ($poAllocationRemaining ?? 0) }};

                function selectedSupplierLoanMax() {
                    const opt = supplierLoanSelect?.selectedOptions?.[0];
                    const available = Number(opt?.dataset?.available || 0);
                    return Math.min(available, poAllocationRemaining);
                }

                function syncSupplierLoanMax() {
                    const max = selectedSupplierLoanMax();
                    if (supplierLoanMaxHint) {
                        supplierLoanMaxHint.textContent = max > paymentTolerance
                            ? 'Maksimal alokasi: Rp ' + fmtMoneyInput(max)
                            : 'Saldo pinjaman atau sisa PO sudah 0.';
                    }
                    if (btnFillMaxSupplierLoan) btnFillMaxSupplierLoan.disabled = max <= paymentTolerance;
                }

                supplierLoanSelect?.addEventListener('change', syncSupplierLoanMax);
                syncSupplierLoanMax();

                btnFillMaxSupplierLoan?.addEventListener('click', function() {
                    if (!applySupplierLoanAmount) return;
                    applySupplierLoanAmount.value = fmtMoneyInput(selectedSupplierLoanMax());
                    applySupplierLoanAmount.focus();
                    applySupplierLoanAmount.select?.();
                });

                applySupplierLoanAmount?.addEventListener('focusout', function() {
                    const raw = (applySupplierLoanAmount.value || '').toString().trim();
                    if (raw === '') return;
                    const n = Number(raw.replace(/\./g, '').replace(/,/g, '.'));
                    if (!isNaN(n)) applySupplierLoanAmount.value = fmtMoneyInput(n);
                });

                applySupplierLoanForm?.addEventListener('submit', function(event) {
                    const raw = (applySupplierLoanAmount?.value || '').toString().trim();
                    const amount = Number(raw.replace(/\./g, '').replace(/,/g, '.'));
                    const max = selectedSupplierLoanMax();
                    if (!Number.isFinite(amount) || amount <= 0 || amount > max + paymentTolerance) {
                        event.preventDefault();
                        window.alert('Nominal melebihi maksimum alokasi Rp ' + fmtMoneyInput(max) + '.');
                        return;
                    }
                    if (!window.confirm(
                        'Alokasikan Rp ' + fmtMoneyInput(amount) + ' dari saldo pinjaman supplier ke PO ini?\n\n' +
                        'Tidak ada uang baru yang keluar.'
                    )) {
                        event.preventDefault();
                    }
                });

                // =========================================================
                // VOID modal wiring
                // =========================================================
                const modalVoidEl = document.getElementById('modalVoidPayment');
                const voidForm = document.getElementById('voidPaymentForm');
                const voidInfo = document.getElementById('voidInfo');
                const actionTpl = @json($voidActionTemplate);

                modalVoidEl?.addEventListener('show.bs.modal', function(event) {
                    const btn = event.relatedTarget;
                    if (!btn) return;

                    const pid = btn.getAttribute('data-payment-id');
                    const ptype = btn.getAttribute('data-payment-type') || '-';
                    const pamt = btn.getAttribute('data-payment-amount') || '-';
                    const pdate = btn.getAttribute('data-payment-date') || '-';

                    if (voidForm) voidForm.action = actionTpl.replace('___PAYMENT___', pid);
                    if (voidInfo) voidInfo.textContent = `${ptype} • ${pamt} • ${pdate}`;

                    const reasonInput = voidForm?.querySelector('input[name="reason"]');
                    if (reasonInput) reasonInput.value = '';
                });

                // =========================================================
                // Auto open modal if validation errors (best-effort)
                // =========================================================
                const hasErrors = {{ $errors->any() ? 'true' : 'false' }};

                if (hasErrors && window.bootstrap) {
                    // Heuristic:
                    // - if reason error exists -> open void modal and expand history
                    // - else if amount/date/notes and request came from apply dp -> open apply dp modal
                    // - else open add payment modal
                    const reasonErr = {!! json_encode($errors->has('reason')) !!};
                    const amountErr = {!! json_encode($errors->has('amount')) !!};
                    const dateErr = {!! json_encode($errors->has('date')) !!};

                    const hist = document.getElementById('paymentHistoryCollapse');
                    if (hist) new bootstrap.Collapse(hist, {
                        toggle: true
                    });

                    if (reasonErr) {
                        const el = document.getElementById('modalVoidPayment');
                        if (el) new bootstrap.Modal(el).show();
                        return;
                    }

                    // apply dp biasanya error amount/date juga, tapi add payment juga.
                    // trigger jika user terakhir tekan tombol offset dp (kita pakai session flash flag kalau ada)
                    const fromApplyDp = {!! json_encode((bool) session('from_apply_dp')) !!};

                    if (fromApplyDp) {
                        const el = document.getElementById('modalApplyDp');
                        if (el) new bootstrap.Modal(el).show();
                        return;
                    }

                    // default: add payment
                    const addModalEl = document.getElementById('modalAddPayment');
                    if (addModalEl) new bootstrap.Modal(addModalEl).show();
                }
            });
        </script>


    @endpush
    @endif
@endsection
