@extends('layouts.app')
@section('title', 'Pickup ' . $pickup->code)

@push('head')
    <link rel="stylesheet" href="{{ asset('css/gf-blade-ui.css') }}">
    <link rel="stylesheet" href="{{ asset('css/order-pickups.css') }}">
@endpush

@section('content')
<div class="pickup-page" data-pickup-mode="{{ $pickup->handoff_mode }}">
    <x-gf.page eyebrow="Pengiriman / Pickup Order" :title="$pickup->code" :description="($pickup->carrier_name ?: 'Jasa kirim menunggu scan pertama') . ' · ' . ($pickup->handoff_mode === 'employee_dropoff' ? 'Diantar karyawan' : 'Diambil kurir')">
        <x-slot:actions>
            <x-gf.button :href="route('sales.order_pickups.index')" variant="ghost"><i class="bi bi-arrow-left" aria-hidden="true"></i> Daftar pickup</x-gf.button>
            <x-gf.badge :tone="match ($pickup->status) { 'handed_over' => 'success', 'in_transit' => 'warning', default => 'neutral' }">
                {{ match ($pickup->status) { 'handed_over' => 'Serah terima selesai', 'in_transit' => ($pickup->handoff_mode === 'courier_pickup' ? 'Menunggu kurir' : 'Sedang dibawa'), default => 'Perlu scan' } }}
            </x-gf.badge>
        </x-slot:actions>

        @if (session('success'))<div class="pickup-alert pickup-alert--success" role="status">{{ session('success') }}</div>@endif
        @if ($errors->any())<div class="pickup-alert pickup-alert--error" role="alert">{{ $errors->first() }}</div>@endif

        <div class="pickup-kpis" aria-label="Ringkasan paket">
            <div class="pickup-kpi"><span>Total scan</span><strong data-count="total">{{ $summary['total'] }}</strong><small>paket</small></div>
            <div class="pickup-kpi"><span>{{ $pickup->status === 'handed_over' ? 'Diserahkan' : 'Siap diserahkan' }}</span><strong data-count="{{ $pickup->status === 'handed_over' ? 'handed_over' : 'ready' }}">{{ $pickup->status === 'handed_over' ? $summary['handed_over'] : $summary['ready'] }}</strong><small>paket</small></div>
            <div class="pickup-kpi"><span>Selisih</span><strong data-count="exception">{{ $summary['exception'] }}</strong><small>paket</small></div>
        </div>

        <div class="pickup-detail-grid pickup-detail-grid--{{ $pickup->status }}">
            <div class="pickup-detail-main">
                @if ($pickup->status === 'draft')
                    <x-gf.panel title="Scan paket" subtitle="Scan satu label untuk setiap paket fisik. Gunakan nomor order tambahan bila label paket berbeda dari nomor order.">
                        <form id="pickup-scan-form" method="POST" action="{{ route('sales.order_pickups.scans.store', $pickup) }}" class="pickup-scan-form">
                            @csrf
                            <div class="gf-field pickup-scan-code">
                                <label for="package_code">Label paket / resi</label>
                                <input class="form-control" id="package_code" name="package_code" type="text" maxlength="200" required autocomplete="off" inputmode="text" placeholder="Scan label paket">
                            </div>
                            <div class="gf-field pickup-scan-order">
                                <label for="order_no">Nomor order <span class="pickup-optional">Jika berbeda</span></label>
                                <input class="form-control" id="order_no" name="order_no" type="text" maxlength="200" autocomplete="off" placeholder="Sama dengan label paket">
                            </div>
                            <x-gf.button type="submit"><i class="bi bi-upc-scan" aria-hidden="true"></i> Tambah paket</x-gf.button>
                        </form>
                        <p id="pickup-scan-feedback" class="pickup-scan-feedback" role="status" aria-live="polite">Jasa kirim diambil otomatis dari order pada Shipment yang sudah diposting.</p>
                    </x-gf.panel>
                @endif

                <x-gf.panel title="Daftar paket" subtitle="Jam scan mengikuti waktu server. Satu baris mewakili satu paket.">
                    <div id="pickup-empty" @if($packages->isNotEmpty()) hidden @endif>
                        <x-gf.state title="Belum ada paket" message="Scan label paket untuk mengisi sesi pickup ini." icon="bi-upc-scan" />
                    </div>
                    <div class="pickup-package-list" id="pickup-package-list" aria-live="polite">
                        @foreach ($packages as $package)
                            @include('sales.order_pickups._package', ['package' => $package, 'pickup' => $pickup])
                        @endforeach
                    </div>
                    @if ($packages->hasPages())<div class="pickup-pagination">{{ $packages->links() }}</div>@endif
                </x-gf.panel>
            </div>

            <aside class="pickup-detail-side" aria-label="Rincian dan tindakan sesi">
                <x-gf.panel title="Rincian sesi">
                    <dl class="pickup-facts">
                        <div><dt>Jasa kirim</dt><dd data-pickup-carrier>{{ $pickup->carrier_name ?: 'Menunggu scan pertama' }}</dd></div>
                        <div><dt>Petugas</dt><dd>{{ $pickup->employee?->name ?? 'Tidak tersedia' }}</dd></div>
                        <div><dt>Dibuat</dt><dd>{{ $pickup->created_at?->format('d/m/Y H:i') }}</dd></div>
                        @if($pickup->dispatched_at)<div><dt>{{ $pickup->handoff_mode === 'courier_pickup' ? 'Siap diserahkan' : 'Mulai dibawa' }}</dt><dd>{{ $pickup->dispatched_at->format('d/m/Y H:i:s') }}</dd></div>@endif
                        @if($pickup->handed_over_at)<div><dt>Diserahkan</dt><dd>{{ $pickup->handed_over_at->format('d/m/Y H:i:s') }}</dd></div>@endif
                        @if($pickup->receiver_name)<div><dt>Penerima</dt><dd>{{ $pickup->receiver_name }}</dd></div>@endif
                        @if($pickup->received_count !== null)<div><dt>Diterima</dt><dd>{{ $pickup->received_count }} paket</dd></div>@endif
                        @if($pickup->notes)<div><dt>Catatan awal</dt><dd>{{ $pickup->notes }}</dd></div>@endif
                        @if($pickup->handover_note)<div><dt>Catatan serah terima</dt><dd>{{ $pickup->handover_note }}</dd></div>@endif
                    </dl>
                    @if($pickup->proof_path)
                        <a class="pickup-proof-link" href="{{ route('sales.order_pickups.proof', $pickup) }}" target="_blank" rel="noopener noreferrer">Lihat foto bukti serah terima <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></a>
                    @endif
                </x-gf.panel>

                @if ($pickup->status === 'draft')
                    <x-gf.panel :title="$pickup->handoff_mode === 'courier_pickup' ? 'Siap diserahkan' : 'Mulai dibawa'" subtitle="Pastikan jumlah paket fisik sesuai daftar scan.">
                        <form method="POST" action="{{ route('sales.order_pickups.dispatch', $pickup) }}" data-submit-lock onsubmit="return confirm('Lanjutkan sesi pickup dengan paket yang sudah discan?')">
                            @csrf
                            <x-gf.button type="submit" class="pickup-wide-button" :disabled="$summary['total'] === 0">{{ $pickup->handoff_mode === 'courier_pickup' ? 'Konfirmasi paket siap' : 'Konfirmasi paket dibawa' }}</x-gf.button>
                        </form>
                    </x-gf.panel>
                @elseif ($pickup->status === 'in_transit')
                    <x-gf.panel title="Serah terima" subtitle="Tandai paket yang tertinggal atau ditolak sebagai selisih sebelum menyelesaikan sesi. Status pelacakan mengikuti data marketplace terakhir.">
                        <form method="POST" action="{{ route('sales.order_pickups.handover', $pickup) }}" enctype="multipart/form-data" class="pickup-handover-form" data-submit-lock onsubmit="return confirm('Selesaikan serah terima paket ini?')">
                            @csrf
                            <div class="gf-field"><label for="receiver_name">Nama penerima di jasa kirim *</label><input class="form-control" id="receiver_name" name="receiver_name" maxlength="120" value="{{ old('receiver_name') }}" required>@error('receiver_name')<span class="pickup-error">{{ $message }}</span>@enderror</div>
                            <div class="gf-field"><label for="received_count">Jumlah paket diterima *</label><input class="form-control" id="received_count" name="received_count" type="number" min="0" value="{{ old('received_count', $summary['ready']) }}" required>@error('received_count')<span class="pickup-error">{{ $message }}</span>@enderror</div>
                            <div class="gf-field"><label for="proof">Foto bukti <span class="pickup-optional">Opsional, maks. 5 MB</span></label><input class="form-control" id="proof" name="proof" type="file" accept="image/*">@error('proof')<span class="pickup-error">{{ $message }}</span>@enderror</div>
                            <div class="gf-field"><label for="handover_note">Catatan <span class="pickup-optional">Opsional</span></label><textarea class="form-control" id="handover_note" name="handover_note" maxlength="1000" rows="2">{{ old('handover_note') }}</textarea></div>
                            <x-gf.button type="submit" class="pickup-wide-button">Selesaikan serah terima</x-gf.button>
                        </form>
                    </x-gf.panel>
                @endif
            </aside>
        </div>
    </x-gf.page>
</div>
@push('scripts')<script src="{{ asset('js/order-pickups.js') }}" defer></script>@endpush
@endsection
