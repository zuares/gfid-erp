@extends('layouts.app')

@section('title', 'Update Massal Item')

@php
    $filters = [
        'filter_q' => request('filter_q', request('q')),
        'filter_type' => request('filter_type', request('type')),
        'filter_category_kind' => request('filter_category_kind', request('category_kind')),
        'filter_category_id' => request('filter_category_id', request('item_category_id')),
        'filter_supply_mode' => request('filter_supply_mode', request('supply_mode')),
    ];
    $hasFilters = collect($filters)->contains(fn ($value) => filled($value));
    $action = old('action', 'set_category');
@endphp

@push('head')
<style>
    .item-bulk-page { width: 100%; max-width: 1080px; margin-inline: auto; padding: 1rem var(--gf-content-gutter, .75rem) 4rem; color: var(--gf-color-content, #101828); }
    .item-bulk-topbar { display: flex; justify-content: flex-end; margin-bottom: .75rem; }
    .item-bulk-hero, .item-bulk-card { border: 1px solid var(--gf-color-line, #e4e7ec); border-radius: 18px; background: var(--gf-color-surface, #fff); box-shadow: var(--gf-shadow-md, 0 12px 32px rgba(16,24,40,.08)); }
    .item-bulk-hero { padding: 1.25rem 1.35rem; margin-bottom: 1rem; background: linear-gradient(120deg, color-mix(in srgb, var(--gf-color-brand, #5b5ce2) 9%, var(--gf-color-surface, #fff)), var(--gf-color-surface, #fff)); }
    .item-bulk-eyebrow { margin-bottom: .35rem; color: var(--gf-color-brand-strong, #4142bb); font-size: .68rem; font-weight: 850; letter-spacing: .1em; text-transform: uppercase; }
    .item-bulk-title { margin: 0; font-size: clamp(1.35rem, 2.2vw, 1.8rem); font-weight: 850; letter-spacing: -.04em; }
    .item-bulk-copy { max-width: 720px; margin: .45rem 0 0; color: var(--gf-color-muted, #667085); font-size: .8rem; line-height: 1.45; }
    .item-bulk-card { padding: 1.25rem 1.35rem; }
    .item-bulk-section + .item-bulk-section { margin-top: 1.2rem; padding-top: 1.2rem; border-top: 1px solid var(--gf-color-line, #e4e7ec); }
    .item-bulk-section-head { display: flex; justify-content: space-between; align-items: flex-start; gap: .75rem; margin-bottom: .8rem; }
    .item-bulk-section-title { margin: 0; font-size: .92rem; font-weight: 800; }
    .item-bulk-section-copy { margin: .2rem 0 0; color: var(--gf-color-muted, #667085); font-size: .72rem; line-height: 1.45; }
    .item-bulk-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .8rem; }
    .item-bulk-field label { display: block; margin: 0 0 .35rem .1rem; color: var(--gf-color-muted, #667085); font-size: .66rem; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; }
    .item-bulk-field input, .item-bulk-field select { width: 100%; min-height: 42px; padding: .55rem .7rem; border: 1px solid var(--gf-color-line, #e4e7ec); border-radius: 10px; color: var(--gf-color-content, #101828); background: var(--gf-color-surface, #fff); font: inherit; font-size: .8rem; }
    .item-bulk-field input:focus, .item-bulk-field select:focus { border-color: var(--gf-color-brand, #5b5ce2); box-shadow: 0 0 0 3px color-mix(in srgb, var(--gf-color-brand, #5b5ce2) 14%, transparent); outline: none; }
    .item-bulk-field small { display: block; margin-top: .35rem; color: var(--gf-color-muted, #667085); font-size: .68rem; line-height: 1.45; }
    .item-bulk-actions { display: flex; justify-content: flex-end; gap: .5rem; margin-top: .8rem; }
    .item-bulk-btn { display: inline-flex; align-items: center; justify-content: center; gap: .4rem; min-height: 40px; padding: 0 .85rem; border: 1px solid transparent; border-radius: 10px; font: inherit; font-size: .76rem; font-weight: 750; text-decoration: none; cursor: pointer; }
    .item-bulk-btn-primary { color: #fff; border-color: var(--gf-color-brand, #5b5ce2); background: var(--gf-color-brand, #5b5ce2); }
    .item-bulk-btn-primary:hover, .item-bulk-btn-primary:focus-visible { color: #fff; background: var(--gf-color-brand-strong, #4142bb); }
    .item-bulk-btn-secondary { color: var(--gf-color-content, #101828); border-color: var(--gf-color-line, #e4e7ec); background: var(--gf-color-surface, #fff); }
    .item-bulk-impact { display: flex; align-items: flex-start; gap: .6rem; margin-top: .9rem; padding: .8rem .9rem; border: 1px solid color-mix(in srgb, var(--gf-color-brand, #5b5ce2) 18%, var(--gf-color-line, #e4e7ec)); border-radius: 12px; color: var(--gf-color-muted, #667085); background: color-mix(in srgb, var(--gf-color-brand, #5b5ce2) 5%, var(--gf-color-surface, #fff)); font-size: .77rem; line-height: 1.45; }
    .item-bulk-impact strong { color: var(--gf-color-content, #101828); font-size: 1rem; }
    .item-bulk-preview { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .35rem .7rem; margin-top: .7rem; }
    .item-bulk-preview-item { display: flex; align-items: baseline; gap: .45rem; min-width: 0; padding: .35rem .45rem; border-radius: 7px; background: color-mix(in srgb, var(--gf-color-brand, #5b5ce2) 4%, var(--gf-color-surface, #fff)); font-size: .72rem; }
    .item-bulk-preview-item strong { overflow: hidden; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; text-overflow: ellipsis; white-space: nowrap; }
    .item-bulk-preview-item span { overflow: hidden; color: var(--gf-color-muted, #667085); text-overflow: ellipsis; white-space: nowrap; }
    .item-bulk-choice { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .55rem; }
    .item-bulk-choice label { display: flex; align-items: center; gap: .45rem; min-height: 42px; padding: .55rem .7rem; border: 1px solid var(--gf-color-line, #e4e7ec); border-radius: 10px; color: var(--gf-color-content, #101828); background: var(--gf-color-surface, #fff); font-size: .78rem; cursor: pointer; }
    .item-bulk-choice label:has(input:checked) { border-color: var(--gf-color-brand, #5b5ce2); background: color-mix(in srgb, var(--gf-color-brand, #5b5ce2) 6%, var(--gf-color-surface, #fff)); }
    .item-bulk-choice input { accent-color: var(--gf-color-brand, #5b5ce2); }
    .item-bulk-alert { padding: .7rem .85rem; margin-bottom: 1rem; border-radius: 11px; font-size: .78rem; }
    .item-bulk-alert-success { color: #087443; border: 1px solid #abefc6; background: #ecfdf3; }
    .item-bulk-alert-error { color: #b42318; border: 1px solid #fecdca; background: #fef3f2; }
    .item-bulk-warning { display: flex; align-items: flex-start; gap: .55rem; margin-top: 1rem; padding: .7rem .8rem; border: 1px solid #fedf89; border-radius: 10px; color: #92400e; background: #fffaeb; font-size: .74rem; line-height: 1.45; }
    .item-bulk-submit { margin-top: 1rem; padding-top: 1rem; border-top: 1px solid var(--gf-color-line, #e4e7ec); }
    .item-bulk-submit label { display: flex; align-items: flex-start; gap: .5rem; color: var(--gf-color-content, #101828); font-size: .76rem; line-height: 1.45; cursor: pointer; }
    .item-bulk-submit input { margin-top: .15rem; accent-color: var(--gf-color-brand, #5b5ce2); }
    @media (max-width: 760px) { .item-bulk-page { padding: .7rem .65rem 4rem; } .item-bulk-hero, .item-bulk-card { padding: 1rem; border-radius: 15px; } .item-bulk-grid { grid-template-columns: 1fr; gap: .7rem; } .item-bulk-preview, .item-bulk-choice { grid-template-columns: 1fr; } .item-bulk-actions { display: grid; grid-template-columns: 1fr 1fr; } .item-bulk-btn { width: 100%; min-height: 44px; } }
</style>
@endpush

@section('content')
<main class="item-bulk-page">
    <div class="item-bulk-topbar">
        <a href="{{ route('master.items.index') }}" class="item-bulk-btn item-bulk-btn-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i>Kembali ke Master Item</a>
    </div>

    @if(session('success'))
        <div class="item-bulk-alert item-bulk-alert-success" role="status"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="item-bulk-alert item-bulk-alert-error" role="alert"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>{{ $errors->first() }}</div>
    @endif

    <section class="item-bulk-hero">
        <div class="item-bulk-eyebrow"><i class="bi bi-boxes me-1" aria-hidden="true"></i>Master Item</div>
        <h1 class="item-bulk-title">Update Massal Item</h1>
        <p class="item-bulk-copy">Pilih target dengan filter, lalu terapkan perubahan ke seluruh item yang cocok. Cara ini tetap mencakup item di halaman berikutnya.</p>
    </section>

    <section class="item-bulk-card">
        <form method="get" action="{{ route('master.items.bulk_update_form') }}" class="item-bulk-section" aria-labelledby="item-bulk-target-title">
            <div class="item-bulk-section-head">
                <div><h2 id="item-bulk-target-title" class="item-bulk-section-title">1. Tentukan target item</h2><p class="item-bulk-section-copy">Kosongkan semua filter untuk menargetkan seluruh item master.</p></div>
            </div>
            <div class="item-bulk-grid">
                <div class="item-bulk-field"><label for="bulk-q">Cari item</label><input id="bulk-q" type="search" name="filter_q" value="{{ $filters['filter_q'] }}" placeholder="Kode, nama, atau SKU"></div>
                <div class="item-bulk-field"><label for="bulk-type">Tipe</label><select id="bulk-type" name="filter_type"><option value="">Semua tipe</option>@foreach($typeLabels as $key => $label)<option value="{{ $key }}" @selected($filters['filter_type'] === $key)>{{ $label }}</option>@endforeach</select></div>
                <div class="item-bulk-field"><label for="bulk-kind">Kelompok kategori</label><select id="bulk-kind" name="filter_category_kind"><option value="">Semua kelompok</option>@foreach($categoryKinds as $key => $label)<option value="{{ $key }}" @selected($filters['filter_category_kind'] === $key)>{{ $label }}</option>@endforeach</select></div>
                <div class="item-bulk-field"><label for="bulk-category">Kategori</label><select id="bulk-category" name="filter_category_id"><option value="">Semua kategori</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected((string) $filters['filter_category_id'] === (string) $category->id)>{{ $category->code }} — {{ $category->name }}</option>@endforeach</select></div>
                <div class="item-bulk-field"><label for="bulk-supply">Metode pasok</label><select id="bulk-supply" name="filter_supply_mode"><option value="">Semua metode</option>@foreach($supplyModes as $key => $label)<option value="{{ $key }}" @selected($filters['filter_supply_mode'] === $key)>{{ $label }}</option>@endforeach</select></div>
            </div>
            <div class="item-bulk-actions"><a href="{{ route('master.items.bulk_update_form') }}" class="item-bulk-btn item-bulk-btn-secondary">Reset filter</a><button type="submit" class="item-bulk-btn item-bulk-btn-primary"><i class="bi bi-search" aria-hidden="true"></i>Pratinjau target</button></div>
        </form>

        <div class="item-bulk-impact" role="status"><i class="bi bi-bullseye" aria-hidden="true"></i><div><strong>{{ number_format($targetCount, 0, ',', '.') }} item</strong> akan menjadi target update massal{{ $hasFilters ? ' sesuai filter saat ini' : '' }}.</div></div>
        @if($previewItems->isNotEmpty())
            <div class="item-bulk-preview" aria-label="Contoh item target">
                @foreach($previewItems as $item)<div class="item-bulk-preview-item"><strong>{{ $item->code }}</strong><span>{{ $item->name }}</span></div>@endforeach
            </div>
            @if($targetCount > $previewItems->count())<small class="d-block mt-2 text-secondary" style="font-size:.68rem;">Menampilkan {{ $previewItems->count() }} contoh pertama dari {{ number_format($targetCount, 0, ',', '.') }} item.</small>@endif
        @endif

        <form method="post" action="{{ route('master.items.bulk_update') }}" id="itemBulkForm">
            @csrf
            <input type="hidden" name="apply_all" value="1">
            @foreach($filters as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach

            <section class="item-bulk-section" aria-labelledby="item-bulk-action-title">
                <div class="item-bulk-section-head"><div><h2 id="item-bulk-action-title" class="item-bulk-section-title">2. Pilih perubahan</h2><p class="item-bulk-section-copy">Perubahan divalidasi dan disimpan dalam satu transaksi.</p></div></div>
                <div class="item-bulk-field"><label for="bulk-action">Aksi</label><select id="bulk-action" name="action" data-bulk-action required><option value="set_category" @selected($action === 'set_category')>Ubah kategori</option><option value="set_type" @selected($action === 'set_type')>Ubah tipe item</option><option value="set_hpp" @selected($action === 'set_hpp')>Set HPP sementara</option><option value="set_supply_policy" @selected($action === 'set_supply_policy')>Ubah metode pasok</option></select></div>

                <div class="item-bulk-field mt-3" data-bulk-panel="set_category"><label for="bulk-new-category">Kategori baru</label><select id="bulk-new-category" name="bulk_item_category_id"><option value="">Pilih kategori</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected(old('bulk_item_category_id') == $category->id)>{{ $category->code }} — {{ $category->name }}</option>@endforeach</select></div>
                <div class="item-bulk-field mt-3" data-bulk-panel="set_type" hidden><label for="bulk-new-type">Tipe baru</label><select id="bulk-new-type" name="bulk_type"><option value="">Pilih tipe</option>@foreach($typeLabels as $key => $label)<option value="{{ $key }}" @selected(old('bulk_type') === $key)>{{ $label }}</option>@endforeach</select><small>Klasifikasi akuntansi dan alur pasok akan disinkronkan mengikuti tipe baru.</small></div>
                <div class="item-bulk-grid mt-3" data-bulk-panel="set_hpp" hidden><div class="item-bulk-field"><label for="bulk-unit-cost">HPP per unit (Rp)</label><input id="bulk-unit-cost" type="number" name="bulk_unit_cost" min="0" step="0.01" value="{{ old('bulk_unit_cost') }}" placeholder="Contoh: 12500"></div><div class="item-bulk-field"><label for="bulk-notes">Catatan</label><input id="bulk-notes" type="text" name="bulk_notes" maxlength="255" value="{{ old('bulk_notes') }}" placeholder="Opsional"></div></div>
                <div class="item-bulk-grid mt-3" data-bulk-panel="set_supply_policy" hidden><div class="item-bulk-field"><label for="bulk-can-buy">Bisa dibeli</label><select id="bulk-can-buy" name="bulk_can_buy"><option value="1">Ya</option><option value="0">Tidak</option></select></div><div class="item-bulk-field"><label for="bulk-can-make">Bisa diproduksi</label><select id="bulk-can-make" name="bulk_can_make"><option value="1">Ya</option><option value="0">Tidak</option></select></div><div class="item-bulk-field"><label for="bulk-default-source">Sumber default</label><select id="bulk-default-source" name="bulk_default_supply_source"><option value="">Otomatis</option>@foreach(\App\Models\Item::supplySourceLabels() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></div></div>
            </section>

            <div class="item-bulk-warning"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i><span>Update massal akan mengubah <strong>{{ number_format($targetCount, 0, ',', '.') }} item</strong>. Pastikan filter dan nilai perubahan sudah benar sebelum menerapkan.</span></div>
            <div class="item-bulk-submit"><label><input type="checkbox" name="confirm_scope" value="1" required> Saya sudah memeriksa target dan menyetujui perubahan diterapkan ke seluruh item yang cocok dengan filter.</label><div class="item-bulk-actions"><a href="{{ route('master.items.index') }}" class="item-bulk-btn item-bulk-btn-secondary">Batal</a><button type="submit" class="item-bulk-btn item-bulk-btn-primary"><i class="bi bi-check2-circle" aria-hidden="true"></i>Terapkan update massal</button></div></div>
        </form>
    </section>
</main>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const action = document.querySelector('[data-bulk-action]');
    const panels = [...document.querySelectorAll('[data-bulk-panel]')];
    const form = document.getElementById('itemBulkForm');
    const targetCount = @json($targetCount);
    const syncPanels = () => panels.forEach((panel) => {
        const active = panel.dataset.bulkPanel === action.value;
        panel.hidden = !active;
        panel.querySelectorAll('input, select').forEach((field) => { field.disabled = !active; field.required = active && field.id !== 'bulk-notes'; });
    });
    action?.addEventListener('change', syncPanels);
    syncPanels();
    form?.addEventListener('submit', (event) => {
        if (targetCount < 1) { event.preventDefault(); window.alert('Tidak ada item yang cocok dengan filter target.'); return; }
        if (!window.confirm(`Terapkan update ke ${targetCount.toLocaleString('id-ID')} item?`)) event.preventDefault();
    });
});
</script>
@endpush
