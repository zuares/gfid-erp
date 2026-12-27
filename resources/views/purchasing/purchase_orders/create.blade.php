@extends('layouts.app')

@section('title', 'Purchase Order Baru')

@section('content')
<form id="po-create-form" action="{{ route('purchasing.purchase_orders.store') }}" method="POST">
    @csrf
    <input type="hidden" name="ignore_duplicate" id="ignore_duplicate" value="0">
    @if ($autoBomShortage ?? false)
        <input type="hidden" name="auto_bom_shortage" value="1">
    @endif

    <x-gf.page class="po-create-page" eyebrow="Pengadaan / Purchase Order" title="Buat PO Baru"
        description="Pilih supplier, lalu isi barang yang akan dibeli.">
        <div class="po-create-content">
            @if(session('duplicate_warning'))
                <div class="alert alert-warning d-flex align-items-start gap-3" role="alert">
                    <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
                    <div>
                        <strong>Peringatan duplikasi</strong>
                        <div>{{ session('duplicate_warning') }}</div>
                        <button type="button" class="btn btn-warning btn-sm mt-2"
                            onclick="document.getElementById('ignore_duplicate').value='1'; document.getElementById('po-create-form').submit();">
                            <i class="bi bi-check2-all" aria-hidden="true"></i> Ya, lanjutkan simpan
                        </button>
                    </div>
                </div>
            @endif

            @if(request('from_pr'))
                <input type="hidden" name="from_pr" value="{{ request('from_pr') }}">
                <div class="alert alert-info d-flex align-items-center gap-2" role="status">
                    <i class="bi bi-info-circle-fill" aria-hidden="true"></i>
                    <span>Menyalin item dari <strong>Purchase Request #{{ request('from_pr') }}</strong></span>
                </div>
            @endif

            @include('purchasing.purchase_orders._form')

            <div class="po-editor-actions">
                <x-gf.button :href="route('purchasing.purchase_orders.create')" variant="ghost" class="po-cancel-btn">
                    <i class="bi bi-arrow-left" aria-hidden="true"></i>Batal
                </x-gf.button>
                <x-gf.button type="submit" class="po-submit-btn">
                    <i class="bi bi-check2" aria-hidden="true"></i>Simpan PO
                </x-gf.button>
            </div>
        </div>
    </x-gf.page>
</form>

@push('head')
    <link rel="stylesheet" href="{{ asset('css/po-create.css') }}">
@endpush
@endsection
