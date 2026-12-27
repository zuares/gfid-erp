@forelse ($receipts as $receipt)
    @php
        $returnCount = (int) ($receipt->return_count ?? 0);
        $hasReturn = $returnCount > 0 || (float) ($receipt->return_total_sum ?? 0) > 0;
        $status = (string) $receipt->status;
        $statusTone = $status === 'posted' ? 'success' : 'neutral';
        $statusLabel = ucfirst($status);
        $supplierName = $receipt->supplier?->name ?? '—';
        $warehouseName = $receipt->warehouse?->name ?? '—';
        $canEdit = $status === 'draft' && !$receipt->is_replacement && auth()->user()?->hasRole(['owner', 'admin']);
        $actionRoute = $canEdit ? route('purchasing.purchase_receipts.edit', $receipt->id) : route('purchasing.purchase_receipts.show', $receipt->id);
        $actionLabel = $canEdit ? 'Lanjutkan' : 'Detail';
        $showRoute = route('purchasing.purchase_receipts.show', $receipt->id);
        $paymentStatus = (string) ($receipt->order?->payment_status ?? 'unpaid');
        $paymentLabel = match ($paymentStatus) { 'paid' => 'Lunas', 'partial' => 'Sebagian', default => 'Belum' };
        $paymentTone = match ($paymentStatus) { 'paid' => 'success', 'partial' => 'warning', default => 'neutral' };
    @endphp
    <tr>
        <td class="grn-main-cell">
            <div class="grn-row-heading">
                <a class="grn-code" href="{{ $showRoute }}">{{ $receipt->code ?? ('#'.$receipt->id) }}</a>
                <x-gf.badge :tone="$statusTone" class="grn-mobile-status">{{ $statusLabel }}</x-gf.badge>
            </div>
            <span class="grn-row-date">{{ $receipt->date ? id_day($receipt->date) : 'Tanpa tanggal' }}</span>
            @if ($receipt->order)
                <a class="grn-po" href="{{ route('purchasing.purchase_orders.show', $receipt->order->id) }}">PO {{ $receipt->order->code }}</a>
            @else
                <span class="grn-po">Tanpa PO</span>
            @endif
        </td>
        <td class="grn-supplier-cell">
            <strong>{{ $supplierName }}</strong>
            <span>{{ $warehouseName }}</span>
        </td>
        <td class="grn-total-cell">
            <strong>Rp {{ number_format($receipt->grand_total ?? 0, 0, ',', '.') }}</strong>
            <span>{{ rtrim(rtrim(number_format($receipt->total_stock_qty ?? 0, 2, ',', '.'), '0'), ',') }} stok</span>
        </td>
        <td class="grn-reject-cell">
            @if (($receipt->total_stock_reject ?? 0) > 0)
                <strong>{{ rtrim(rtrim(number_format($receipt->total_stock_reject, 2, ',', '.'), '0'), ',') }} stok</strong>
                <span>Rp {{ number_format($receipt->total_reject_rp ?? 0, 0, ',', '.') }}</span>
            @else
                <span>—</span>
            @endif
            @if ($hasReturn)<span class="grn-return">Retur {{ $returnCount ?: 1 }}x</span>@endif
        </td>
        <td class="grn-payment-cell"><x-gf.badge :tone="$paymentTone">{{ $paymentLabel }}</x-gf.badge></td>
        <td class="grn-status-cell"><x-gf.badge :tone="$statusTone">{{ $statusLabel }}</x-gf.badge></td>
        <td class="grn-action-cell"><x-gf.button variant="ghost" size="small" :href="$actionRoute">{{ $actionLabel }}</x-gf.button></td>
    </tr>
@empty
    <tr class="grn-empty-row"><td colspan="7"><x-gf.state title="Belum ada GRN" message="Coba ubah filter atau buat GRN baru." icon="bi-inbox" /></td></tr>
@endforelse
