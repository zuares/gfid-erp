@extends('layouts.app')

@section('title', 'Marketplace • Retur')

@push('head')
<style>
    :root{
        --shp-accent:#334155;
        --shp-accent-2:#1f2937;
        --shp-border:rgba(148,163,184,.18);
        --shp-border-strong:rgba(148,163,184,.30);
        --shp-muted:#64748b;
    }
    .page-wrap{ max-width:var(--gf-content-max,1280px); margin-inline:auto; padding:.75rem var(--gf-content-gutter,.75rem) 4rem; background:transparent!important; }

    .card-main{
        background: var(--card);
        border-radius: 8px;
        border: 1px solid var(--shp-border);
        box-shadow: none;
        overflow:hidden;
    }
    body[data-theme="dark"] .card-main{
        border-color: rgba(51,65,85,.85);
        box-shadow: none;
    }

    .ship-topbar{
        position:sticky;
        top:0;
        z-index:300;
        display:flex;
        justify-content:space-between;
        align-items:center;
        gap:.6rem;
        flex-wrap:wrap;
        padding:.45rem .75rem;
        margin-inline:-.75rem;
        margin-bottom:.65rem;
        background:var(--card,#fff);
        border-bottom:1px solid var(--shp-border);
    }
    body[data-theme="dark"] .ship-topbar{ background:var(--card,#0f172a); }
    .title{ font-weight: 750; font-size:1rem; letter-spacing: 0; margin:0; }
    .sub{ color:var(--shp-muted); font-size:.78rem; }
    body[data-theme="dark"] .sub{ color:#9ca3af; }
    
    .controls{ display:flex; align-items:center; gap:.5rem; flex-wrap:wrap; }
    .returns-controls{ display:grid; grid-template-columns:minmax(0,1fr); gap:.5rem; align-items:end; }
    .return-filter-field{ min-width:0; }
    .return-select-field .ds-select-control{ min-height:var(--gf-touch-target,44px); border-color:var(--gf-color-line,var(--shp-border)); background:var(--gf-color-surface,var(--card,#fff)); }
    .return-select-field .ds-select-control select{ min-height:42px; color:var(--gf-color-content,var(--shp-accent-2)); font-size:.82rem; }
    .return-select-field .ds-select-control:focus-within{ border-color:var(--gf-color-brand,#5b5ce2); box-shadow:0 0 0 .2rem color-mix(in srgb,var(--gf-color-brand,#5b5ce2) 20%,transparent); }
    .return-type-group{ display:flex; width:max-content; min-height:var(--gf-touch-target,44px); }
    .return-type-group .btn{ min-height:var(--gf-touch-target,44px); }
    .return-actions{ display:flex; align-items:center; gap:.5rem; }
    .return-actions .btn{ min-height:var(--gf-touch-target,44px); }
    @media (min-width:1100px){
        .returns-controls{ grid-template-columns:minmax(140px,.75fr) minmax(180px,1fr) auto auto; }
        .return-type-group{ grid-column:3; grid-row:1; }
        .return-actions{ grid-column:4; grid-row:1; }
    }
    @media (max-width:575.98px){
        .returns-heading-row{ flex-direction:column; gap:.75rem; }
        .returns-date-field{ width:100%!important; }
        .return-type-group{ grid-column:1/-1; }
        .return-actions{ grid-column:1/-1; justify-content:space-between; }
        #lastSyncTime{ margin:0!important; }
    }

    .ret-table { width: 100%; border-collapse: separate; border-spacing: 0; }
    .ret-table thead th {
        font-size: .75rem; font-weight: 600; color: var(--shp-muted); text-transform: uppercase;
        padding: .6rem .75rem; border-bottom: 1px solid var(--shp-border); background: #f8fafc;
    }
    body[data-theme="dark"] .ret-table thead th { background: #0f172a; border-color: rgba(51,65,85,.85); }
    .ret-table tbody td {
        padding: .75rem; border-bottom: 1px solid var(--shp-border); vertical-align: middle; font-size: .85rem;
    }
    .ret-table tbody tr:hover td { background: #f1f5f9; }
    body[data-theme="dark"] .ret-table tbody tr:hover td { background: #1e293b; }

    /* Modern Tab Toggle */
    .btn-check:checked + .btn {
        background-color: #ffffff !important;
        color: var(--shp-accent-2) !important;
        box-shadow: 0 1px 3px rgba(0,0,0,0.1);
    }
    body[data-theme="dark"] .btn-check:checked + .btn {
        background-color: #334155 !important;
        color: #ffffff !important;
    }
</style>
@endpush

@section('content')
<div class="page-wrap">
    
    <div class="ship-topbar flex-column align-items-stretch gap-3">
        <!-- Baris Pertama: Title & Date Picker -->
        <div class="returns-heading-row d-flex justify-content-between align-items-start w-100">
            <div>
                <div class="title">Retur Marketplace</div>
                <a class="btn btn-outline-primary btn-sm mt-2" href="{{ route('marketplace.return-review') }}">Peninjauan HPP Retur</a>
                <div class="sub">Kelola retur pembeli dan pesanan gagal kirim (RTS).</div>
            </div>
            
            <!-- Date Picker (Kanan Atas Sejajar dengan Title) -->
            <div class="returns-date-field input-group input-group-sm border bg-light rounded overflow-hidden shadow-sm" style="width: 220px; flex-shrink: 0;">
                <span class="input-group-text bg-transparent border-0 text-muted ps-2 pe-1"><i class="bi bi-calendar3"></i></span>
                <input type="text" id="dateRange" class="form-control border-0 bg-transparent shadow-none px-2 fw-medium" placeholder="Semua Waktu" readonly style="font-size: 0.85rem; cursor: pointer;">
            </div>
        </div>

        <!-- Baris Kedua: Controls (Filter & Action) -->
        <div class="returns-controls w-100 mt-1">
            <x-gf.select-field id="platformSelect" label="Platform" icon="bi-shop" wrapper-class="return-filter-field return-select-field">
                    <option value="all">Semua platform</option>
                    <option value="shopee">Shopee</option>
                    <option value="tiktok">TikTok Shop</option>
            </x-gf.select-field>

            <x-gf.select-field id="storeSelect" label="Toko" icon="bi-shop-window" wrapper-class="return-filter-field return-select-field">
                    <option value="all" data-all-stores="true">Semua toko</option>
                    @foreach($stores as $store)
                        @php
                            $channelCode = strtolower((string) ($store->channel?->code ?? ''));
                            $platformKey = in_array($channelCode, ['tiktok', 'tt', 'ttk', 'tkt'], true) ? 'tiktok' : 'shopee';
                        @endphp
                        <option value="{{ $store->id }}" data-platform="{{ $platformKey }}">{{ $store->name }}</option>
                    @endforeach
            </x-gf.select-field>

            <!-- Tab Toggle -->
            <div class="return-type-group btn-group bg-light rounded p-1 border shadow-sm" role="group" aria-label="Jenis daftar retur">
                <input type="radio" class="btn-check" name="returnType" id="typeReturn" value="return" checked onchange="currentPage=0; fetchReturns(true)">
                <label class="btn btn-sm fw-semibold border-0 text-muted px-3 mb-0" for="typeReturn" style="border-radius:4px;">Retur</label>

                <input type="radio" class="btn-check" name="returnType" id="typeRts" value="rts" onchange="currentPage=0; fetchReturns(true)">
                <label class="btn btn-sm fw-semibold border-0 text-muted px-3 mb-0" for="typeRts" style="border-radius:4px;">RTS (Gagal)</label>
            </div>

            <!-- Refresh & Last Sync -->
            <div class="return-actions">
                <span id="lastSyncTime" class="d-none d-md-inline" style="font-size: 0.75rem; color: var(--gf-color-muted,#6c757d); align-self: center; font-weight: 500;"></span>
                <button class="btn btn-sm btn-dark rounded shadow-sm" id="btnRefresh" title="Muat ulang data dari database" aria-label="Muat ulang data dari database" disabled>
                    <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                </button>
                <button class="btn btn-sm btn-outline-primary fw-medium rounded px-3 shadow-sm" id="btnSyncHistorical" onclick="triggerHistoricalBackfill()" disabled>
                    <i class="bi bi-cloud-download me-1" aria-hidden="true"></i> Tarik Histori
                </button>
            </div>
        </div>
        <div id="returnSyncStatus" class="alert alert-info d-flex align-items-start gap-2 py-2 px-3 mb-0" role="status" aria-live="polite">
            <i class="bi bi-arrow-repeat mt-1" aria-hidden="true"></i>
            <span id="returnSyncStatusText">Memeriksa status sinkronisasi retur...</span>
        </div>
    </div>

    <div class="small text-muted mb-3" role="note">
        Status refund mengikuti marketplace. Retur barang yang sudah diterima tetap perlu diperiksa dan diproses gudang di ERP.
    </div>

    <!-- KPI Section -->
    <div class="row g-3 mb-3">
        <div class="col-md-3 col-6">
            <div class="card-main p-3 text-center h-100" style="background: var(--card);">
                <div class="text-muted small fw-bold text-uppercase mb-1">Total Data</div>
                <div class="fs-4 fw-bolder text-dark" id="kpiTotal">0</div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="card-main p-3 text-center h-100" style="background: var(--card);">
                <div class="text-muted small fw-bold text-uppercase mb-1">Perlu Diproses</div>
                <div class="fs-4 fw-bolder text-warning" id="kpiPending">0</div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="card-main p-3 text-center h-100" style="background: var(--card);">
                <div class="text-muted small fw-bold text-uppercase mb-1">Selesai</div>
                <div class="fs-4 fw-bolder text-success" id="kpiCompleted">0</div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="card-main p-3 text-center h-100" style="background: var(--card);">
                <div class="text-muted small fw-bold text-uppercase mb-1">Total Nilai (Rp)</div>
                <div class="fs-5 fw-bolder text-primary mt-1" id="kpiValue">0</div>
            </div>
        </div>
    </div>

    <!-- Separate Search Section -->
    <div class="card-main mb-3" style="background: var(--card);">
        <div class="p-2">
            <div class="input-group input-group-lg border-0 bg-light rounded overflow-hidden">
                <span class="input-group-text bg-transparent border-0 text-muted ps-4 pe-2"><i class="bi bi-search fs-5"></i></span>
                <input type="text" id="searchInput" class="form-control border-0 bg-transparent shadow-none px-2 fw-bold" placeholder="Scan Barcode / Ketik Nomor Pesanan / Resi (AWB)..." autofocus autocomplete="off" style="font-size: 1.05rem; color: var(--shp-accent-2);">
            </div>
        </div>
    </div>

    <div class="card-main mb-4">
        <div class="table-responsive">
            <table class="ret-table" id="returnsTable">
                <thead>
                    <tr>
                        <th class="ps-4">Toko</th>
                        <th>Tanggal</th>
                        <th>No. Retur / Pesanan</th>
                        <th>Resi Pengembalian</th>
                        <th>Produk</th>
                        <th>Tipe & Alasan</th>
                        <th>Status</th>
                        <th>Nilai</th>
                        <th class="text-center pe-4">Aksi</th>
                    </tr>
                </thead>
                <tbody id="returnsBody">
                    <tr>
                        <td colspan="9" class="text-center py-5"><div class="spinner-border text-primary" role="status"></div><div class="mt-2 text-muted">Memuat data dari semua toko...</div></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Konfirmasi -->
<div class="modal fade" id="confirmModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-bottom-0 pb-0">
                <h5 class="modal-title fw-bold">Terima & Masukkan Gudang</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>Anda akan mengkonfirmasi penerimaan paket fisik untuk Retur <strong><span id="c_returnSn" class="text-primary"></span></strong>.</p>
                <div class="alert alert-warning d-flex align-items-center" role="alert">
                    <i class="bi bi-exclamation-triangle-fill fs-4 me-3"></i>
                    <div>
                        Tindakan ini akan <strong>menyetujui retur di Shopee</strong> dan uang akan dikembalikan ke pembeli. Sekaligus, sistem akan membuat <strong>Draf Dokumen Retur</strong> di ERP Anda.
                    </div>
                </div>
                <p class="mb-0 text-muted small">Pastikan barang fisik sudah Anda periksa dan sesuai dengan klaim pembeli.</p>
            </div>
            <div class="modal-footer border-top-0 pt-0">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                <button type="button" class="btn btn-success fw-bold" id="btnConfirmSubmit">Ya, Terima & Restock</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Detail -->
<div class="modal fade" id="detailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-bottom-0 pb-0">
                <h5 class="modal-title fw-bold">Detail Retur & Refund</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="detailModalBody">
                <!-- Content injected via JS -->
            </div>
            <div class="modal-footer border-top-0 pt-0">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Tracking -->
<div class="modal fade" id="trackingModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-bottom-0 pb-0">
                <h5 class="modal-title fw-bold">Status Pengiriman Retur</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="trackingModalBody">
                <div class="text-center py-4">
                    <div class="spinner-border text-primary" role="status"></div>
                    <div class="mt-2 text-muted">Memuat data pelacakan...</div>
                </div>
            </div>
        </div>
    </div>
</div>


@endsection

@push('scripts')
<script>
    const token = document.querySelector('meta[name="csrf-token"]').getAttribute('content');

    // MP Helpers dummy implementation if not globally defined
    const api = async (url, options = {}) => {
        options.headers = options.headers || {};
        options.headers['Accept'] = 'application/json';
        if (!options.headers['Content-Type'] && !(options.body instanceof FormData)) {
            options.headers['Content-Type'] = 'application/json';
        }
        if (options.method && options.method !== 'GET') {
            options.headers['X-CSRF-TOKEN'] = token;
        }
        const res = await fetch(url, options);
        let data;
        try { data = await res.json(); } catch(e) {}
        if (!res.ok) throw new Error(data?.message || data?.error || res.statusText);
        return data;
    };

    let selectedStoreId = 'all';
    let currentReturnSn = '';
    let currentPage = 0;
    let isLoading = false;
    let requestSequence = 0;
    let allReturnsData = [];

    function escapeReturnHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, character => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        })[character]);
    }

    // Peta id → nama toko, untuk kolom "Toko" di tabel.
    const STORE_NAMES = {};
    const STORE_PLATFORMS = {};
    @foreach($stores as $s)
    @php
        $platformName = in_array(strtolower((string) ($s->channel?->code ?? '')), ['tiktok', 'tt', 'ttk', 'tkt'], true) ? 'TikTok Shop' : 'Shopee';
    @endphp
    STORE_NAMES[{{ $s->id }}] = @json($s->name);
    STORE_PLATFORMS[{{ $s->id }}] = @json($platformName);
    @endforeach

    const storeSelect = document.getElementById('storeSelect');
    const platformSelect = document.getElementById('platformSelect');
    const btnRefresh = document.getElementById('btnRefresh');
    const tbody = document.getElementById('returnsBody');
    const dateRangeEl = document.getElementById('dateRange');

    // Set default store selection to 'all'
    storeSelect.value = 'all';
    const allStoresOption = storeSelect.querySelector('[data-all-stores]');
    const storeOptions = [...storeSelect.querySelectorAll('option[data-platform]')];

    function updateStoreOptions() {
        const platform = platformSelect.value;
        const visibleStores = storeOptions.filter(option => platform === 'all' || option.dataset.platform === platform);
        storeSelect.replaceChildren(allStoresOption.cloneNode(true), ...visibleStores.map(option => option.cloneNode(true)));
        storeSelect.value = 'all';
        selectedStoreId = 'all';
        btnSyncHistorical.disabled = true;
    }

    // Init Flatpickr untuk rentang 15 hari ke belakang (inklusif = -14 hari kalender)
    const today = new Date();
    const past15 = new Date();
    past15.setDate(today.getDate() - 14);

    let fp;
    if (window.flatpickr) {
        fp = flatpickr(dateRangeEl, {
            mode: "range",
            dateFormat: "Y-m-d",
            defaultDate: [past15, today],
            maxDate: "today",
            onChange: function(selectedDates, dateStr, instance) {
                if (selectedDates.length === 2) {
                    currentPage = 0;
                    fetchReturns(true);
                }
            },
            onClose: function(selectedDates, dateStr, instance) {
                instance.set("maxDate", "today");
            }
        });
    }

    const btnSyncHistorical = document.getElementById('btnSyncHistorical');

    platformSelect.addEventListener('change', function() {
        updateStoreOptions();
        currentPage = 0;
        fetchReturns(true);
    });

    storeSelect.addEventListener('change', function() {
        selectedStoreId = this.value;
        btnSyncHistorical.disabled = !selectedStoreId || selectedStoreId === 'all';
        currentPage = 0;
        fetchReturns(true);
    });

    // Refresh hanya memuat ulang data lokal tanpa memanggil API kanal.
    btnRefresh.addEventListener('click', function() {
        currentPage = 0;
        fetchReturns(true);
    });

    let searchTimeout = null;
    const searchInput = document.getElementById('searchInput');
    searchInput.addEventListener('keyup', function(e) {
        clearTimeout(searchTimeout);
        // Jika menekan enter, langsung fetch tanpa delay
        if (e.key === 'Enter') {
            currentPage = 0;
            fetchReturns(true);
        } else {
            // Debounce 500ms
            searchTimeout = setTimeout(() => {
                currentPage = 0;
                fetchReturns(true);
            }, 500);
        }
    });

    function triggerHistoricalBackfill() {
        if (!selectedStoreId) return alert('Pilih toko terlebih dahulu!');
        
        let year = prompt('Tarik histori mundur sampai tahun berapa? (Contoh: 2022)', '2022');
        if (!year) return;
        
        if (confirm(`Peringatan: Sistem akan menyedot histori Pesanan & Retur dari tahun ${year} hingga hari ini untuk toko yang dipilih.\n\nProses ini berjalan di latar belakang (Background Job) dan akan memakan waktu sesuai banyaknya pesanan Anda.\n\nLanjutkan?`)) {
            api(`/api/marketplace/stores/${selectedStoreId}/sync-historical`, {
                method: 'POST',
                body: JSON.stringify({ year: year })
            }).then(res => {
                alert(res.message || 'Tugas diletakkan di latar belakang!');
            }).catch(err => {
                alert('Gagal memicu mesin waktu: ' + err.message);
            });
        }
    }

    async function fetchReturns(reset = false) {
        const requestId = ++requestSequence;
        isLoading = true;
        btnRefresh.disabled = true;

        if (reset) {
            tbody.innerHTML = `<tr><td colspan="9" class="text-center py-5"><div class="spinner-border text-primary" role="status"></div><div class="mt-2 text-muted">Memuat data...</div></td></tr>`;
            allReturnsData = [];
        }

        try {
            let tsFrom, tsTo;
            if (fp && fp.selectedDates && fp.selectedDates.length === 2) {
                tsFrom = Math.floor(fp.selectedDates[0].getTime() / 1000);
                tsTo = Math.floor(fp.selectedDates[1].getTime() / 1000) + 86399;
            } else {
                const t = new Date();
                const p = new Date();
                p.setDate(t.getDate() - 14);
                tsFrom = Math.floor(p.getTime() / 1000);
                tsTo = Math.floor(t.getTime() / 1000) + 86399;
            }
            
            // Note: Tidak ada lagi error batasan 15 hari dari flatpickr 
            // Karena UI sekarang bebas menarik range manapun dari Database lokal!
            let storesToFetch;
            if (selectedStoreId === 'all') {
                storesToFetch = [...storeSelect.options]
                    .filter(option => option.value !== 'all')
                    .map(option => Number(option.value));
            } else storesToFetch = [Number(selectedStoreId)];

            let newReturns = [];
            let hasMore = false;
            const failedStores = [];
            
            const returnType = document.querySelector('input[name="returnType"]:checked')?.value || 'return';
            const searchQuery = document.getElementById('searchInput').value.trim();

            // Baca semua baris dalam rentang sekaligus (data dari DB lokal, jumlahnya kecil).
            // Menghindari bug paginasi lintas-toko: offset yang sama diterapkan ke tiap toko
            // lalu digabung, sehingga baris bisa terlewat/lompat. Dengan sekali muat penuh,
            // gabungan antar-toko sudah benar dan diurutkan di klien.
            const promises = storesToFetch.map(sId =>
                api(`/api/marketplace/stores/${sId}/returns/list?page_no=0&page_size=1000&create_time_from=${tsFrom}&create_time_to=${tsTo}&type=${returnType}&search=${encodeURIComponent(searchQuery)}`)
                .then(res => {
                    if (res && res.return) {
                        res.return.forEach(r => r.store_id = sId);
                    }
                    return res;
                })
                .catch(e => { failedStores.push(sId); console.warn('Gagal fetch data lokal', sId, e); return null; })
            );

            const results = await Promise.all(promises);
            if (requestId !== requestSequence) return;
            if (failedStores.length === storesToFetch.length && storesToFetch.length > 0) {
                throw new Error('Data toko tidak dapat dimuat. Coba muat ulang.');
            }
            results.forEach(res => {
                if (res && res.return) {
                    newReturns = newReturns.concat(res.return);
                    if (res.more) hasMore = true;
                }
            });

            allReturnsData = reset ? newReturns : allReturnsData.concat(newReturns);

            // Jaring pengaman anti-duplikat: satu return_sn hanya boleh muncul sekali
            // (jaga-jaga bila ada jalur yang menggabungkan data dua kali).
            const seenReturns = new Set();
            allReturnsData = allReturnsData.filter(r => {
                const key = r.return_sn || (r.store_id + '|' + r.order_sn);
                if (seenReturns.has(key)) return false;
                seenReturns.add(key);
                return true;
            });

            allReturnsData.sort((a, b) => b.create_time - a.create_time);

            renderTable(hasMore);
            const localDataWarning = failedStores.length
                ? `${failedStores.length} toko gagal dimuat dari database lokal. Tekan Muat Ulang untuk mencoba lagi.`
                : '';
            await updateReturnSyncStatus(localDataWarning);

        } catch (e) {
            if (requestId !== requestSequence) return;
            setSyncNotice('danger', `Gagal memuat daftar retur: ${e.message}`);
            if (reset) {
                tbody.innerHTML = `<tr><td colspan="9" class="text-center py-5 text-danger"><i class="bi bi-exclamation-triangle fs-3 d-block mb-2"></i>Gagal mengambil data retur: ${escapeReturnHtml(e.message)}</td></tr>`;
            } else {
                alert('Gagal mengambil data lebih lanjut: ' + e.message);
            }
        } finally {
            if (requestId === requestSequence) {
                isLoading = false;
                btnRefresh.disabled = false;
            }
        }
    }

    function setSyncNotice(tone, message) {
        const notice = document.getElementById('returnSyncStatus');
        const text = document.getElementById('returnSyncStatusText');
        const icon = notice.querySelector('i');
        notice.className = `alert alert-${tone} d-flex align-items-start gap-2 py-2 px-3 mb-0`;
        icon.className = tone === 'danger'
            ? 'bi bi-exclamation-triangle-fill mt-1'
            : tone === 'warning'
                ? 'bi bi-exclamation-circle-fill mt-1'
                : tone === 'success'
                    ? 'bi bi-check-circle-fill mt-1'
                    : 'bi bi-arrow-repeat mt-1';
        text.textContent = message;
    }

    function formatSyncTime(value) {
        if (!value) return '';
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleString('id-ID', {
            day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit'
        });
    }

    async function updateReturnSyncStatus(localDataWarning = '') {
        try {
            const response = await api('/api/marketplace/returns/sync-status');
            const stores = response.stores || [];
            const relevantStores = selectedStoreId === 'all'
                ? stores
                : stores.filter(store => String(store.store_id) === String(selectedStoreId));

            const latestSuccess = relevantStores
                .filter(store => store.last_success_at)
                .map(store => store.last_success_at)
                .sort((a, b) => new Date(b) - new Date(a))[0];
            const lastSyncEl = document.getElementById('lastSyncTime');
            if (lastSyncEl) {
                lastSyncEl.textContent = latestSuccess ? `Sync API: ${formatSyncTime(latestSuccess)}` : 'Sync API: belum berhasil';
            }
            const withDataWarning = message => localDataWarning ? `${message} ${localDataWarning}` : message;

            if (!relevantStores.length) {
                setSyncNotice('warning', withDataWarning('Belum ada toko marketplace aktif yang terhubung untuk sinkronisasi retur.'));
                return;
            }

            const failed = relevantStores.filter(store => store.state === 'failed');
            if (failed.length) {
                const details = failed.map(store => `${store.store_name}: ${store.error || 'penyebab tidak tersedia'}`).join(' · ');
                setSyncNotice('danger', withDataWarning(`Sync retur gagal untuk ${failed.length} toko. ${details}`));
                return;
            }

            const pending = relevantStores.filter(store => ['queued', 'running'].includes(store.state));
            const successful = relevantStores.filter(store => store.state === 'succeeded' && store.last_success_at);
            const lastSyncLabel = latestSuccess ? ` Sync berhasil terakhir: ${formatSyncTime(latestSuccess)}.` : '';

            if (pending.length) {
                setSyncNotice('warning', withDataWarning(`Sync retur sedang ${pending.some(store => store.state === 'running') ? 'berjalan' : 'menunggu antrean'} untuk ${pending.length} toko.${lastSyncLabel}`));
            } else if (successful.length) {
                setSyncNotice(localDataWarning ? 'warning' : 'success', withDataWarning(`Status sinkronisasi retur normal untuk ${successful.length} toko.${lastSyncLabel}`));
            } else {
                setSyncNotice(localDataWarning ? 'warning' : 'info', withDataWarning('Sinkron otomatis aktif. Belum ada hasil sync yang tercatat; cek lagi setelah antrean berjalan.'));
            }
        } catch (error) {
            setSyncNotice('danger', `${localDataWarning ? `${localDataWarning} ` : ''}Status sync retur tidak dapat diperiksa: ${error.message}`);
        }
    }

    function renderTable(hasMore) {
        // Update KPIs
        let totalPending = 0;
        let totalCompleted = 0;
        let totalValue = 0;
        const completedStatuses = ['COMPLETED', 'CLOSED', 'REFUND_PAID', 'RETURN_OR_REFUND_REQUEST_COMPLETE', 'REPLACEMENT_REQUEST_COMPLETE', 'EXCHANGE_REQUEST_COMPLETE'];
        const cancelledStatuses = ['CANCELLED', 'CANCELED', 'RETURN_OR_REFUND_REQUEST_CANCEL', 'REPLACEMENT_REQUEST_CANCEL', 'EXCHANGE_REQUEST_CANCEL'];
        
        allReturnsData.forEach(r => {
            const status = String(r.status || '').toUpperCase();
            if (status && !completedStatuses.includes(status) && !cancelledStatuses.includes(status) && !status.includes('REJECT')) {
                totalPending++;
            }
            if (completedStatuses.includes(status)) {
                totalCompleted++;
            }
            totalValue += Number(r.amount_before_discount || 0);
        });

        document.getElementById('kpiTotal').innerText = allReturnsData.length;
        document.getElementById('kpiPending').innerText = totalPending;
        document.getElementById('kpiCompleted').innerText = totalCompleted;
        document.getElementById('kpiValue').innerText = 'Rp ' + totalValue.toLocaleString('id-ID');

        if (allReturnsData.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="text-center py-5 text-muted">Tidak ada data retur pada rentang tanggal dan toko ini.</td></tr>';
            return;
        }

        tbody.innerHTML = '';
        allReturnsData.forEach(r => {
            let typeBadge = '';
            if (r.return_solution === 1) {
                typeBadge = '<span class="badge bg-danger text-white border"><i class="bi bi-cash me-1"></i>Refund Saja</span>';
            } else {
                typeBadge = '<span class="badge bg-primary text-white border"><i class="bi bi-box-seam me-1"></i>Retur & Refund</span>';
            }
            
            let itemsHtml = '';
            if (r.item && r.item.length > 0) {
                itemsHtml = '<div class="d-flex flex-column gap-1">';
                r.item.forEach(itm => {
                    // Tampilkan item_sku DAN variation_sku bila keduanya ada, agar dua varian
                    // dari produk yang sama (item_sku sama, variation_sku beda) tidak terlihat
                    // seperti item kembar.
                    const skuText = [itm.item_sku, itm.variation_sku].filter(Boolean).join(' / ');
                    const skuBadge = skuText ? `<span class="badge bg-light text-dark border me-1">${skuText}</span>` : '';
                    const itemLabel = itm.variation_name || itm.internal_name || itm.item_name || itm.variation_sku || itm.item_sku || 'Item';
                    itemsHtml += `<div class="d-flex align-items-center gap-2">
                        <img src="${itm.images && itm.images.length ? itm.images[0] : ''}" style="width:30px; height:30px; object-fit:cover; border-radius:4px;" onerror="this.style.display='none'">
                        <div>
                            <div class="small fw-semibold text-wrap" style="max-width:200px; line-height: 1.3;">${itemLabel}</div>
                            <div class="small text-muted mt-1">${skuBadge} Qty: ${itm.return_item_quantity || 1}</div>
                        </div>
                    </div>`;
                });
                itemsHtml += '</div>';
            }

            let cleanStatus = '';
            const status = String(r.status || '').toUpperCase();
            if (completedStatuses.includes(status)) {
                const recvDate = r.update_time ? new Date(r.update_time * 1000).toLocaleString('id-ID', {day:'numeric', month:'short', year:'numeric'}) : '';
                const doneLabel = Number(r.return_solution) === 1 ? 'Refund selesai di marketplace' : 'Retur selesai di marketplace';
                const followUp = Number(r.return_solution) === 1 ? 'Tanpa penerimaan barang di gudang' : 'Penerimaan gudang ERP tetap perlu dicek';
                cleanStatus = `<div class="badge bg-success-subtle text-success border border-success-subtle mb-1 d-block text-wrap"><i class="bi bi-check-circle me-1"></i>${doneLabel}</div><div class="small text-muted text-center">${followUp}${recvDate ? ` · ${recvDate}` : ''}</div>`;
            } else if (status === 'WAITING_SELLER_RECEIVE' || status === 'SELLER_DISPUTE') {
                cleanStatus = `<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle"><i class="bi bi-truck me-1"></i>Masih Di Jalan</span>`;
            } else if (cancelledStatuses.includes(status)) {
                cleanStatus = `<span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle"><i class="bi bi-x-circle me-1"></i>Dibatalkan</span>`;
            } else if (status.includes('REJECT')) {
                cleanStatus = `<span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle"><i class="bi bi-x-circle me-1"></i>Ditolak</span>`;
            } else {
                cleanStatus = `<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-hourglass-split me-1"></i>Diproses ${STORE_PLATFORMS[r.store_id] || 'marketplace'}</span>`;
            }

            let btnHtml = `<button class="btn btn-sm btn-outline-primary fw-bold shadow-sm d-block w-100 mb-1" onclick="openDetailModal('${r.return_sn}', '${r.store_id}')"><i class="bi bi-info-circle me-1"></i>Detail</button>`;
            if (r.status === 'WAITING_SELLER_RECEIVE') {
                btnHtml += `<button class="btn btn-sm btn-success fw-bold shadow-sm d-block w-100 mb-1" onclick="openConfirmModal('${r.return_sn}', '${r.store_id}')"><i class="bi bi-check2-all me-1"></i>Terima & Restock</button>`;
            }
            const isRefundOnly = Number(r.return_solution) === 1;
            const canTrackReturn = !isRefundOnly && r.is_return_shipment !== false && r.tracking_number;
            if (canTrackReturn) {
                btnHtml += `<button class="btn btn-sm btn-outline-info d-block w-100" onclick="trackReturn('${r.return_sn}', '${r.store_id}')"><i class="bi bi-truck me-1"></i>Lacak: ${r.tracking_number}</button>`;
            }

            let returnTrackingHtml = '';
            if (isRefundOnly) {
                returnTrackingHtml = '<span class="text-muted small">Tidak ada pengembalian barang</span>';
            } else if (r.tracking_number) {
                returnTrackingHtml = `<div class="d-flex flex-column gap-1"><span class="badge bg-info-subtle text-info-emphasis border border-info-subtle text-wrap text-start" style="max-width:170px"><i class="bi bi-arrow-return-left me-1"></i>${r.tracking_number}</span><span class="small text-muted">Resi ke penjual</span></div>`;
            } else {
                returnTrackingHtml = '<span class="text-warning-emphasis small"><i class="bi bi-hourglass-split me-1"></i>Belum diterbitkan</span>';
            }

            const createDate = r.create_time ? new Date(r.create_time * 1000).toLocaleString('id-ID', {
                day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'
            }) : '—';

            const storeName = STORE_NAMES[r.store_id] || ('Toko #' + r.store_id);
            const reasonText = r.reason_text_code || r.reason || '';

            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td class="ps-4">
                    <span class="badge bg-dark-subtle text-dark-emphasis border fw-semibold"><i class="bi bi-shop me-1"></i>${storeName}</span>
                </td>
                <td class="text-muted small text-nowrap"><i class="bi bi-calendar3 me-1"></i>${createDate}</td>
                <td>
                    <div class="fw-semibold text-primary mb-1">${r.return_sn}</div>
                    <div class="small text-muted"><i class="bi bi-box-seam me-1"></i>${r.order_sn}</div>
                </td>
                <td>${returnTrackingHtml}</td>
                <td>${itemsHtml || '<span class="text-muted small">—</span>'}</td>
                <td>
                    ${typeBadge}
                    ${reasonText ? `<div class="small text-muted mt-1">${reasonText}</div>` : ''}
                </td>
                <td class="text-center align-middle">${cleanStatus}</td>
                <td class="fw-bold text-nowrap">Rp ${Number(r.amount_before_discount || 0).toLocaleString('id-ID')}</td>
                <td class="text-center pe-4">${btnHtml}</td>
            `;
            tbody.appendChild(tr);
        });

        if (hasMore) {
            const trMore = document.createElement('tr');
            trMore.innerHTML = `
                <td colspan="9" class="text-center py-3 bg-light">
                    <button class="btn btn-sm btn-outline-primary fw-bold" onclick="loadMore()">Muat Lebih Banyak</button>
                </td>
            `;
            tbody.appendChild(trMore);
        }
    }

    window.loadMore = function() {
        currentPage += 40;
        fetchReturns(false);
    };

    // Load default
    btnRefresh.disabled = false;
    fetchReturns(true);
    updateReturnSyncStatus();

    // Scheduler and the page-open job write to the database in the background.
    // Refresh this local view periodically so new rows appear without a manual sync.
    window.setInterval(() => {
        if (document.visibilityState === 'visible' && !isLoading && !document.querySelector('.modal.show')) {
            fetchReturns(true);
        }
    }, 60000);

    let currentStoreId = '';

    window.openConfirmModal = function(returnSn, storeId) {
        currentReturnSn = returnSn;
        currentStoreId = storeId;
        document.getElementById('c_returnSn').textContent = returnSn;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmModal')).show();
    };

    document.getElementById('btnConfirmSubmit').addEventListener('click', async function() {
        const btn = this;
        const originalText = btn.innerHTML;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Memproses...';
        btn.disabled = true;

        try {
            const res = await api(`/api/marketplace/stores/${currentStoreId}/returns/${currentReturnSn}/confirm`, {
                method: 'POST'
            });

            alert(res.message || 'Sukses!');
            
            // Tutup modal
            bootstrap.Modal.getInstance(document.getElementById('confirmModal')).hide();
            
            // Pindah ke ERP Draft
            if (res.redirect_url) {
                window.location.href = res.redirect_url;
            } else {
                currentPage = 0;
                fetchReturns(true);
            }

        } catch (e) {
            alert('Gagal: ' + e.message);
        } finally {
            btn.innerHTML = originalText;
            btn.disabled = false;
        }
    });

    window.trackReturn = async function(returnSn, storeId) {
        const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('trackingModal'));
        const body = document.getElementById('trackingModalBody');
        const escapeText = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]));
        
        body.innerHTML = `
            <div class="text-center py-4">
                <div class="spinner-border text-primary" role="status"></div>
                <div class="mt-2 text-muted">Memuat data pelacakan resi untuk retur ${escapeText(returnSn)}...</div>
            </div>
        `;
        modal.show();

        try {
            const data = await api(`/api/marketplace/stores/${storeId}/returns/${returnSn}/tracking`);
            
            if (!data || !data.tracking_info || data.tracking_info.length === 0) {
                body.innerHTML = `<div class="alert alert-warning border-0 shadow-sm d-flex align-items-center mb-0"><i class="bi bi-info-circle fs-4 me-3"></i> ${escapeText(data?.message || 'Belum ada data pelacakan yang tersedia.')}</div>`;
                return;
            }

            let html = data.tracking_source === 'return_records'
                ? '<div class="small text-muted mb-3">Riwayat proses retur TikTok Shop; bukan scan dari kurir.</div>'
                : '';
            html += '<div class="timeline ps-3 border-start border-2 border-primary" style="margin-left: 10px;">';
            data.tracking_info.forEach(t => {
                const timeStr = Number(t.update_time) > 0 ? new Date(t.update_time * 1000).toLocaleString('id-ID', {
                    day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'
                }) : 'Waktu belum tersedia';
                
                let imagesHtml = '';
                const imgs = [...(t.epop_image_list || []), ...(t.epod_image_list || [])];
                if (imgs.length > 0) {
                    imagesHtml = '<div class="mt-2 d-flex gap-2 flex-wrap">';
                    imgs.forEach(img => {
                        try {
                            const imageUrl = new URL(img);
                            if (!['http:', 'https:'].includes(imageUrl.protocol)) return;
                            const safeUrl = escapeText(imageUrl.href);
                            imagesHtml += `<a href="${safeUrl}" target="_blank" rel="noopener noreferrer"><img src="${safeUrl}" class="rounded border shadow-sm" style="width: 60px; height: 60px; object-fit: cover;" alt="Bukti pelacakan"></a>`;
                        } catch (_) { /* Abaikan alamat gambar yang tidak valid. */ }
                    });
                    imagesHtml += '</div>';
                }

                html += `
                    <div class="position-relative mb-4">
                        <div class="position-absolute bg-primary rounded-circle" style="width: 12px; height: 12px; left: -23px; top: 5px;"></div>
                        <div class="fw-bold text-dark" style="font-size: 0.9rem;">${escapeText(t.tracking_description || t.description || 'Status diperbarui')}</div>
                        <div class="text-muted" style="font-size: 0.8rem;"><i class="bi bi-clock me-1"></i>${escapeText(timeStr)}</div>
                        ${imagesHtml}
                    </div>
                `;
            });
            html += '</div>';

            body.innerHTML = html;
        } catch (e) {
            body.innerHTML = `<div class="alert alert-danger border-0 shadow-sm d-flex align-items-center mb-0"><i class="bi bi-exclamation-triangle fs-4 me-3"></i> Gagal memuat data: ${escapeText(e.message)}</div>`;
        }
    };

    window.openDetailModal = async function(returnSn, storeId) {
        const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('detailModal'));
        const body = document.getElementById('detailModalBody');
        
        body.innerHTML = `
            <div class="text-center py-5">
                <div class="spinner-border text-primary" role="status"></div>
                <div class="mt-2 text-muted">Memuat detail retur...</div>
            </div>
        `;
        modal.show();

        try {
            const data = await api(`/api/marketplace/stores/${storeId}/returns/${returnSn}/detail`);
            const channelLabel = ['TIKTOK', 'TTK', 'TT'].includes(String(data.channel_code || '').toUpperCase())
                ? 'TikTok Shop'
                : (['SHOPEE', 'SHP'].includes(String(data.channel_code || '').toUpperCase()) ? 'Shopee' : 'Marketplace');

            let html = `<div class="mb-3">
                <div class="fw-bold mb-1">Status Retur (${channelLabel})</div>
                <div class="badge bg-secondary mb-2">${data.status || 'UNKNOWN'}</div>
                <div><strong>Order:</strong> ${data.order_sn || '-'}</div>
                <div><strong>Nilai refund:</strong> ${data.amount_before_discount !== undefined ? Number(data.amount_before_discount || 0).toLocaleString('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }) : '-'}</div>
                <div><strong>Alasan:</strong> ${data.reason || data.reason_text_code || '-'}</div>
                <div><strong>Resi pengembalian:</strong> ${data.tracking_number || 'Belum tersedia'}</div>
            </div>`;

            if (data.item && data.item.length > 0) {
                html += `<div class="fw-bold mb-2 mt-4 border-bottom pb-1">Daftar Barang yang Diretur</div>`;
                data.item.forEach(itm => {
                    const sku = itm.item_sku || itm.variation_sku || '';
                    html += `
                        <div class="d-flex align-items-center gap-3 mb-3 border p-2 rounded bg-light">
                            <img src="${itm.images && itm.images.length ? itm.images[0] : ''}" style="width:60px; height:60px; object-fit:cover; border-radius:6px;" onerror="this.style.display='none'">
                            <div>
                                <div class="fw-semibold" style="line-height:1.2;">${itm.item_name || 'Item'}</div>
                                <div class="small text-muted mt-1">Variasi: ${itm.variation_name || '-'}</div>
                                <div class="mt-1">
                                    <span class="badge bg-white text-dark border border-secondary shadow-sm">SKU: ${sku}</span>
                                    <span class="badge bg-info text-white shadow-sm ms-1">Qty: ${itm.return_item_quantity || 1}</span>
                                </div>
                            </div>
                        </div>
                    `;
                });
            }

            body.innerHTML = html;
        } catch(e) {
            body.innerHTML = `<div class="alert alert-danger"><i class="bi bi-exclamation-triangle-fill me-2"></i>Gagal memuat detail: ${e.message}</div>`;
        }
    };
</script>
@endpush
