@extends('layouts.app')
@section('title', 'Pickup Order')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/gf-blade-ui.css') }}">
    <link rel="stylesheet" href="{{ asset('css/order-pickups.css') }}">
@endpush

@section('content')
<div class="pickup-page">
    <x-gf.page eyebrow="Pengiriman" title="Pickup Order" description="Pantau paket yang dibawa dan diserahkan ke jasa kirim.">
        <x-slot:actions>
            <x-gf.button :href="route('sales.order_pickups.create')"><i class="bi bi-plus-lg" aria-hidden="true"></i> Buat pickup</x-gf.button>
        </x-slot:actions>

        @if (session('success'))<div class="pickup-alert pickup-alert--success" role="status">{{ session('success') }}</div>@endif

        <div class="pickup-kpis" aria-label="Ringkasan sesi pickup">
            <div class="pickup-kpi"><span>Perlu scan</span><strong>{{ number_format((int) ($counts['draft'] ?? 0), 0, ',', '.') }}</strong></div>
            <div class="pickup-kpi"><span>Dalam proses</span><strong>{{ number_format((int) ($counts['in_transit'] ?? 0), 0, ',', '.') }}</strong></div>
            <div class="pickup-kpi"><span>Serah terima selesai</span><strong>{{ number_format((int) ($counts['handed_over'] ?? 0), 0, ',', '.') }}</strong></div>
        </div>

        <x-gf.panel title="Daftar pickup" subtitle="Cari nomor sesi, jasa kirim, nomor order, atau label paket.">
            <form method="GET" action="{{ route('sales.order_pickups.index') }}" class="pickup-filter">
                <div class="gf-field pickup-filter-search">
                    <label for="pickup-search">Cari pickup</label>
                    <input class="form-control" id="pickup-search" name="q" type="search" value="{{ $filters['q'] ?? '' }}" placeholder="Nomor sesi, resi, atau order">
                </div>
                <div class="gf-field">
                    <label for="pickup-status">Status</label>
                    <select class="form-control" id="pickup-status" name="status">
                        <option value="">Semua status</option>
                        <option value="draft" @selected(($filters['status'] ?? '') === 'draft')>Perlu scan</option>
                        <option value="in_transit" @selected(($filters['status'] ?? '') === 'in_transit')>Dalam proses</option>
                        <option value="handed_over" @selected(($filters['status'] ?? '') === 'handed_over')>Selesai</option>
                    </select>
                </div>
                <x-gf.button type="submit" variant="ghost">Terapkan</x-gf.button>
            </form>

            @if ($pickups->isEmpty())
                <x-gf.state title="Belum ada pickup" message="Buat sesi pickup untuk mulai mencatat paket yang diserahkan." icon="bi-box-seam" />
            @else
                <div class="pickup-list" role="list">
                    @foreach ($pickups as $pickup)
                        @php
                            $tone = match ($pickup->status) { 'handed_over' => 'success', 'in_transit' => 'warning', default => 'neutral' };
                            $label = match ($pickup->status) { 'handed_over' => 'Selesai', 'in_transit' => ($pickup->handoff_mode === 'courier_pickup' ? 'Menunggu kurir' : 'Sedang dibawa'), default => 'Perlu scan' };
                        @endphp
                        <a class="pickup-list-row" role="listitem" href="{{ route('sales.order_pickups.show', $pickup) }}">
                            <div class="pickup-list-main">
                                <strong>{{ $pickup->code }}</strong>
                                <span>{{ $pickup->carrier_name ?: 'Menunggu scan pertama' }} · {{ $pickup->employee?->name ?? 'Petugas tidak tersedia' }}</span>
                            </div>
                            <div class="pickup-list-meta">
                                <span>{{ $pickup->created_at?->format('d/m/Y H:i') }}</span>
                                <span>{{ $pickup->packages_count }} paket @if($pickup->exception_count) · {{ $pickup->exception_count }} selisih @endif</span>
                            </div>
                            <x-gf.badge :tone="$tone">{{ $label }}</x-gf.badge>
                            <i class="bi bi-chevron-right pickup-list-arrow" aria-hidden="true"></i>
                        </a>
                    @endforeach
                </div>
                <div class="pickup-pagination">{{ $pickups->links() }}</div>
            @endif
        </x-gf.panel>
    </x-gf.page>
</div>
@endsection
