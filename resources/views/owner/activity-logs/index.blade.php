@extends('layouts.app')
@section('title', 'Log Aktivitas User')

@section('content')
<style>
    .activity-panel { border: 1px solid #e5e7eb; border-radius: 12px; background: #fff; }
    .activity-stat { font-size: 1.7rem; font-weight: 700; line-height: 1.2; }
    .activity-muted { color: #64748b; }
    .activity-table th { font-size: .8rem; color: #64748b; white-space: nowrap; }
    .activity-table td, .activity-table th { padding: .85rem 1rem; vertical-align: middle; }
    .activity-path { font-size: .75rem; color: #64748b; overflow-wrap: anywhere; }
    .activity-shortcut { text-decoration: none; }
    .filter-card { background: #f8f9fa; border-radius: 12px; padding: 1rem; border: 1px solid #e9ecef; }
</style>

<div class="mb-4">
    <h4 class="mb-1 fw-bold">Log Aktivitas User</h4>
    <p class="activity-muted mb-0">Lihat halaman yang dibuka dan tombol yang diklik pengguna.</p>
</div>

<div class="activity-panel p-3 mb-4">
    <h5 class="fw-bold mb-3">Ringkasan sesuai filter</h5>
    <div class="row g-3">
        @foreach(['users' => 'Pengguna aktif', 'visits' => 'Kunjungan tercatat', 'clicks' => 'Klik tercatat', 'total' => 'Total catatan'] as $key => $label)
            <div class="col-6 col-md-3">
                <div class="bg-light rounded-3 p-3 h-100">
                    <div class="activity-stat">{{ number_format($summary[$key], 0, ',', '.') }}</div>
                    <div class="small activity-muted">{{ $label }}</div>
                </div>
            </div>
        @endforeach
    </div>
    @if($topPages->isNotEmpty())
        <div class="mt-3">
            <div class="fw-semibold mb-2">Halaman paling sering dikunjungi</div>
            <div class="d-flex flex-wrap gap-2">
                @foreach($topPages as $page)
                    <span class="badge bg-light text-dark border">{{ $page['label'] }} · {{ $page['total'] }} kunjungan</span>
                @endforeach
            </div>
        </div>
    @endif
</div>

<div class="activity-panel p-3 mb-4">
    <h5 class="fw-bold mb-1">Rekomendasi pintasan halaman</h5>
    <p class="small activity-muted">Pilihan halaman kerja berdasarkan peran. Tautan dibuka dengan akses akun Anda.</p>
    <div class="d-flex flex-wrap gap-2 mb-3">
        @foreach($shortcutRoles as $key => $label)
            <a class="btn btn-sm {{ $shortcutRole === $key ? 'btn-primary' : 'btn-outline-secondary' }}"
               href="{{ request()->fullUrlWithQuery(['shortcut_role' => $key, 'page' => null]) }}">{{ $label }}</a>
        @endforeach
    </div>
    <div class="d-flex flex-wrap gap-2">
        @foreach($shortcuts as $shortcut)
            <a class="btn btn-sm btn-light border activity-shortcut" href="{{ route($shortcut['name']) }}">
                <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>{{ $shortcut['label'] }}
            </a>
        @endforeach
    </div>
    @if($shortcutRole === 'owner')
        <p class="small activity-muted mt-3 mb-0">Aktivitas Owner tidak direkam oleh pelacak saat ini. Pintasan Owner merupakan rekomendasi berdasarkan fungsi halaman.</p>
    @endif
    @if($shortcutRole !== 'owner')
        <p class="small activity-muted mt-3 mb-0">Akses tiap pengguna dapat berbeda sesuai pengaturan hak akses.</p>
    @endif
</div>

<div class="filter-card mb-4">
    <form method="GET" action="{{ route('owner.activity-logs.index') }}" class="row g-2 align-items-end">
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Role / Jabatan</label>
            <select name="role" class="form-select form-select-sm rounded-pill px-3" onchange="this.form.elements.user_id.value=''; this.form.submit()">
                <option value="">Semua Role</option>
                @foreach($roles as $role)
                    <option value="{{ $role }}" {{ request('role') == $role ? 'selected' : '' }}>
                        {{ ucfirst($role) }}
                    </option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1">Filter Pengguna</label>
            <select name="user_id" class="form-select form-select-sm rounded-pill px-3"
                    onchange="if (this.value && this.form.elements.role.value && this.selectedOptions[0].dataset.role !== this.form.elements.role.value) this.form.elements.role.value=''; this.form.submit()">
                <option value="">Semua Karyawan</option>
                @foreach($users as $user)
                    <option value="{{ $user->id }}" data-role="{{ $user->role }}" {{ request('user_id') == $user->id ? 'selected' : '' }}>
                        {{ $user->name }} ({{ $user->role }})
                    </option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1">Jenis Interaksi</label>
            <select name="action" class="form-select form-select-sm rounded-pill px-3" onchange="this.form.submit()">
                <option value="">Semua Interaksi</option>
                <option value="visit" {{ request('action') == 'visit' ? 'selected' : '' }}>Kunjungan halaman</option>
                <option value="click" {{ request('action') == 'click' ? 'selected' : '' }}>Klik elemen</option>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1">Cari Halaman / Elemen</label>
            <div class="input-group input-group-sm">
                <input type="text" name="search" class="form-control rounded-pill-start px-3" placeholder="Contoh: /production atau Simpan" value="{{ request('search') }}">
                <button type="submit" class="btn btn-primary rounded-pill-end px-3">Cari</button>
            </div>
            <style>
                .rounded-pill-start { border-top-left-radius: 50rem; border-bottom-left-radius: 50rem; }
                .rounded-pill-end { border-top-right-radius: 50rem; border-bottom-right-radius: 50rem; }
            </style>
        </div>
        <div class="col-md-2">
            <a href="{{ route('owner.activity-logs.index') }}" class="btn btn-sm btn-light btn-pill border w-100 mt-4 mt-md-0">Reset Filter</a>
        </div>
    </form>
</div>

<div class="activity-panel">
    <div class="p-3 border-bottom">
        <h5 class="fw-bold mb-1">Rincian aktivitas</h5>
        <div class="small activity-muted">Klik menunjukkan interaksi dengan elemen. Catatan ini tidak memastikan transaksi berhasil.</div>
    </div>
    @if ($logs->count() === 0)
        <div class="text-center py-4 px-3 text-muted">
            @if($logs->total() > 0)
                <p class="mb-2">Halaman ini tidak berisi catatan.</p>
                <a class="btn btn-sm btn-outline-primary" href="{{ request()->fullUrlWithQuery(['page' => 1]) }}">Ke halaman pertama</a>
            @else
                <p class="fw-semibold mb-1">Tidak ada aktivitas yang cocok dengan filter ini.</p>
                @if(request()->filled('user_id') || request()->filled('role') || request()->filled('action') || request()->filled('search'))
                    <p class="small mb-3">Coba hapus filter role, jenis interaksi, atau pencarian untuk memperluas hasil.</p>
                    @if(request()->filled('user_id') && is_scalar(request('user_id')))
                        <a class="btn btn-sm btn-outline-primary me-1" href="{{ route('owner.activity-logs.index', ['user_id' => request('user_id')]) }}">Lihat semua aktivitas pengguna ini</a>
                    @endif
                    <a class="btn btn-sm btn-primary" href="{{ route('owner.activity-logs.index') }}">Hapus semua filter</a>
                @else
                    <p class="small mb-0">Belum ada catatan yang tersimpan. Pelacak merekam klik dan kunjungan saat pengguna meninggalkan halaman. Aktivitas Owner dan Developer tidak direkam.</p>
                @endif
            @endif
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover activity-table mb-0">
                <thead>
                    <tr><th>Waktu</th><th>Pengguna</th><th>Ringkasan aktivitas</th></tr>
                </thead>
                <tbody>
                @foreach($logs as $log)
                    @php
                        $pageLabel = $guide->label($log->url);
                        $seconds = $log->duration_ms !== null ? number_format($log->duration_ms / 1000, 1, ',', '.') : null;
                    @endphp
                    <tr>
                        <td class="small text-muted text-nowrap">{{ $log->created_at->format('d M Y') }}<br><strong>{{ $log->created_at->format('H:i:s') }}</strong></td>
                        <td>
                            <div class="fw-semibold">{{ $log->user->name ?? 'Pengguna tidak ditemukan' }}</div>
                            <div class="small activity-muted">{{ ucfirst($log->role ?? '') }}</div>
                        </td>
                        <td>
                            @if($log->action === 'visit')
                                <div>
                                    Membuka <strong>{{ $pageLabel }}</strong>
                                    @if($seconds !== null)
                                        selama {{ $seconds }} detik
                                    @endif
                                </div>
                            @elseif($log->action === 'click')
                                <div>Mengklik <strong>{{ $guide->clickLabel($log->target_element) }}</strong> di <strong>{{ $pageLabel }}</strong></div>
                            @else
                                <div>Aktivitas {{ $log->action }} di <strong>{{ $pageLabel }}</strong></div>
                            @endif
                            <div class="activity-path">{{ $guide->path($log->url) }}</div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="p-3 border-top">{{ $logs->links() }}</div>
    @endif
</div>
@endsection
