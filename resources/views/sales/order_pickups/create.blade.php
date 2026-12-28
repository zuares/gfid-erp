@extends('layouts.app')
@section('title', 'Buat Pickup Order')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/gf-blade-ui.css') }}">
    <link rel="stylesheet" href="{{ asset('css/order-pickups.css') }}">
@endpush

@section('content')
<div class="pickup-page">
    <x-gf.page eyebrow="Pengiriman / Pickup Order" title="Buat pickup" description="Jasa kirim akan terisi otomatis dari order pertama yang discan.">
        <x-slot:actions><x-gf.button :href="route('sales.order_pickups.index')" variant="ghost">Kembali ke daftar</x-gf.button></x-slot:actions>

        <x-gf.panel title="Informasi pickup" subtitle="Pilih cara serah terima dan petugas. Setiap sesi menampung paket dari satu jasa kirim.">
            <form method="POST" action="{{ route('sales.order_pickups.store') }}" class="pickup-form" data-submit-lock>
                @csrf
                <div class="gf-field">
                    <label for="handoff_mode">Cara serah terima <span aria-hidden="true">*</span></label>
                    <select class="form-control" id="handoff_mode" name="handoff_mode" required>
                        <option value="courier_pickup" @selected(old('handoff_mode') === 'courier_pickup')>Kurir mengambil di lokasi</option>
                        <option value="employee_dropoff" @selected(old('handoff_mode') === 'employee_dropoff')>Karyawan mengantar ke jasa kirim</option>
                    </select>
                    @error('handoff_mode')<span class="pickup-error" role="alert">{{ $message }}</span>@enderror
                </div>
                <div class="gf-field">
                    <label for="employee_id">Petugas pembawa / penyerah <span aria-hidden="true">*</span></label>
                    <select class="form-control" id="employee_id" name="employee_id" required>
                        <option value="">Pilih petugas</option>
                        @foreach ($employees as $employee)
                            <option value="{{ $employee->id }}" @selected((string) old('employee_id', auth()->id()) === (string) $employee->id)>{{ $employee->name }} @if($employee->employee_code)({{ $employee->employee_code }})@endif</option>
                        @endforeach
                    </select>
                    @error('employee_id')<span class="pickup-error" role="alert">{{ $message }}</span>@enderror
                </div>
                <div class="gf-field pickup-form-full">
                    <label for="notes">Catatan sesi <span class="pickup-optional">Opsional</span></label>
                    <textarea class="form-control" id="notes" name="notes" rows="3" maxlength="1000">{{ old('notes') }}</textarea>
                    @error('notes')<span class="pickup-error" role="alert">{{ $message }}</span>@enderror
                </div>
                <div class="pickup-form-actions"><x-gf.button type="submit">Buat dan mulai scan</x-gf.button></div>
            </form>
        </x-gf.panel>
    </x-gf.page>
</div>
@push('scripts')<script src="{{ asset('js/order-pickups.js') }}" defer></script>@endpush
@endsection
