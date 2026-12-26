@extends('layouts.app')

@section('title', 'Koneksi TikTok Ads')

@section('content')
<div class="container py-4">
    <h1 class="h4">Koneksi TikTok Ads</h1>
    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif
    @if($authorization?->status === 'connected')
        <div class="alert alert-success">TikTok Business berhasil terhubung.</div>
        <p>ID koneksi <code>{{ $authorization->id }}</code></p>
        <p>Advertiser ID yang diotorisasi</p>
        <ul>
            @forelse($authorization->advertiser_ids ?? [] as $id)
                <li><code>{{ $id }}</code></li>
            @empty
                <li>TikTok tidak mengembalikan ID akun iklan.</li>
            @endforelse
        </ul>
        <p class="text-muted">Token disimpan terenkripsi. Hubungkan ID koneksi ke toko melalui konfigurasi GMV Max.</p>
    @elseif($authorization?->status === 'pending')
        <div class="alert alert-info">Otorisasi sedang diproses. Pastikan queue worker berjalan.</div>
        <a class="btn btn-outline-secondary" href="{{ route('tiktok.business.status') }}">Perbarui status</a>
    @elseif($authorization?->status === 'failed')
        <div class="alert alert-danger">Pertukaran token gagal. Periksa App ID, App Secret, izin aplikasi, dan queue worker. Hubungkan ulang untuk memperoleh kode baru.</div>
    @else
        <p>Hubungkan akun TikTok Business untuk mengakses laporan GMV Max.</p>
    @endif
    <a class="btn btn-primary mt-2" href="{{ route('tiktok.business.connect') }}">Hubungkan TikTok Ads</a>
</div>
@endsection
