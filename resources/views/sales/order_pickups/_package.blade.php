@php
    $linkedOrders = $package->shipmentOrderScan?->marketplaceOrders ?? collect();
    $directOrder = $package->shipmentOrderScan?->fulfillment?->marketplaceOrder;
    $marketplaceOrder = $linkedOrders->first() ?? $directOrder;
    $currentMarketplaceStatus = $marketplaceOrder?->order_status ?: ($marketplaceOrder?->status ?: $package->marketplace_status);
    $tone = match ($package->status) { 'handed_over' => 'success', 'exception' => 'danger', default => 'neutral' };
    $label = match ($package->status) { 'handed_over' => 'Diserahkan', 'exception' => 'Selisih', default => ($pickup->status === 'in_transit' ? ($pickup->handoff_mode === 'courier_pickup' ? 'Menunggu kurir' : 'Dibawa') : 'Siap') };
@endphp
<article class="pickup-package" data-package-id="{{ $package->id }}">
    <div class="pickup-package-main">
        <strong class="pickup-package-code">{{ $package->package_code }}</strong>
        <span>Order {{ $package->order_no }} · {{ $package->shipment_code }}</span>
        @if ($package->store_name)<span>{{ $package->store_name }}</span>@endif
    </div>
    <div class="pickup-package-meta">
        <span>Scan {{ $package->scanned_at?->format('d/m/Y H:i:s') }}</span>
        <span>Oleh {{ $package->scanner?->name ?? 'Pengguna tidak tersedia' }}</span>
        <span>Status order terakhir: {{ $currentMarketplaceStatus ?: 'Belum tertaut marketplace' }}</span>
        <span>Jasa kirim saat scan: {{ $package->carrier_name ?: 'Belum tersedia' }}</span>
        @if ($marketplaceOrder?->tracking_status)<span>Status pelacakan terakhir: {{ $marketplaceOrder->tracking_status }} @if($marketplaceOrder->tracking_checked_at)({{ $marketplaceOrder->tracking_checked_at->format('d/m/Y H:i') }})@endif</span>@endif
        @if ($package->exception_reason)<span class="pickup-exception-reason">Alasan: {{ $package->exception_reason }}</span>@endif
    </div>
    <div class="pickup-package-actions">
        <x-gf.badge :tone="$tone">{{ $label }}</x-gf.badge>
        @if ($pickup->status === 'draft')
            <form method="POST" action="{{ route('sales.order_pickups.scans.destroy', [$pickup, $package]) }}" data-submit-lock onsubmit="return confirm('Hapus paket ini dari sesi pickup?')">
                @csrf @method('DELETE')
                <x-gf.button type="submit" variant="ghost" size="small">Hapus</x-gf.button>
            </form>
        @elseif ($pickup->status === 'in_transit' && $package->status === 'ready')
            <details class="pickup-exception-details">
                <summary>Catat selisih</summary>
                <form method="POST" action="{{ route('sales.order_pickups.scans.exception', [$pickup, $package]) }}" data-submit-lock>
                    @csrf
                    <label for="exception-{{ $package->id }}">Alasan paket tidak diserahkan</label>
                    <input class="form-control" id="exception-{{ $package->id }}" name="exception_reason" maxlength="250" required placeholder="Misalnya: tertinggal atau ditolak kurir">
                    <x-gf.button type="submit" variant="danger" size="small">Simpan selisih</x-gf.button>
                </form>
            </details>
        @elseif ($pickup->status === 'in_transit' && $package->status === 'exception')
            <form method="POST" action="{{ route('sales.order_pickups.scans.restore', [$pickup, $package]) }}" data-submit-lock>
                @csrf
                <x-gf.button type="submit" variant="ghost" size="small">Kembalikan</x-gf.button>
            </form>
        @endif
    </div>
</article>
