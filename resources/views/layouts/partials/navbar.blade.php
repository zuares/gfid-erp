{{-- resources/views/layouts/partials/navbar.blade.php --}}
@php
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

$navUser     = auth()->user();
$navIsOwner  = $navUser && method_exists($navUser, 'isOwner') && $navUser->isOwner();
$navRole     = strtolower((string) ($navUser->role ?? ''));
$navIsAdmin  = $navRole === 'admin';
$navShowBell = $navIsOwner || $navIsAdmin;

$navPendingCount = 0;
$navPendingItems = [];

if ($navShowBell) {
    $navCacheKey = 'navbar_notif_owner_v6_' . (int) $navUser->id;
    $navPending  = Cache::remember($navCacheKey, now()->addSeconds(20), function () use ($navIsOwner) {
        $todayStart = today()->startOfDay();
        $todayEnd   = today()->endOfDay();
        $marketplaceVariantStock = app(\App\Services\Marketplace\MarketplaceVariantStockSummaryService::class)->summary();

        $grnDrafts = \App\Models\PurchaseReceipt::where('status', 'draft')
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'code']);

        // QC cutting yang gagal mem-post Auto BOM tidak boleh hilang dari
        // perhatian Owner. QC sudah tersimpan, namun masih perlu koreksi lot
        // atau Qty OK/BOM sebelum WIP, mutasi stok, dan jurnal dibuat.
        $cuttingQcOwnerReviews = \App\Models\CuttingJob::query()
            ->where('status', \App\Services\Production\QcService::CUTTING_QC_PENDING_OWNER_REVIEW)
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get(['id', 'code']);

        $shipmentDeletionRequests = Schema::hasTable('shipment_deletion_requests')
            ? \App\Models\ShipmentDeletionRequest::query()
                ->with(['shipment:id,code', 'requestedBy:id,name', 'orderScan:id,order_no', 'line:id,item_id', 'line.item:id,code'])
                ->where('status', \App\Models\ShipmentDeletionRequest::STATUS_PENDING)
                ->latest('id')
                ->limit(10)
                ->get()
            : collect();

        $inventoryAdjustmentRequests = $navIsOwner && Schema::hasTable('inventory_adjustments')
            ? \App\Models\InventoryAdjustment::query()
                ->with(['warehouse:id,code', 'creator:id,name'])
                ->where('status', \App\Models\InventoryAdjustment::STATUS_PENDING)
                ->whereNull('approved_by')
                ->latest('id')
                ->limit(10)
                ->get(['id', 'code', 'warehouse_id', 'created_by'])
            : collect();

        // ── CRM Storefront notifications ──────────────────────────────────────
        $crmAgingCount = 0;
        $crmNewOrders  = 0;
        $crmProspects  = 0;

        if (class_exists(\App\Models\StorefrontOrder::class)) {
            // Order pending > 24 jam (aging)
            $crmAgingCount = \App\Models\StorefrontOrder::where('status', 'pending')
                ->where('created_at', '<=', now()->subHours(24))
                ->count();

            // Order masuk hari ini (baru)
            $crmNewOrders = \App\Models\StorefrontOrder::whereBetween('created_at', [$todayStart, $todayEnd])
                ->where('status', 'pending')
                ->count();
        }

        if (class_exists(\App\Models\StorefrontEvent::class) && class_exists(\App\Models\StorefrontOrder::class)) {
            // Prospects baru hari ini (add_to_cart tanpa order)
            $crmProspects = \App\Models\StorefrontEvent::where('event_type', 'add_to_cart')
                ->whereBetween('created_at', [$todayStart, $todayEnd])
                ->whereNotNull('visitor_token')
                ->whereNotExists(function ($query) use ($todayStart, $todayEnd) {
                    $query->selectRaw('1')
                        ->from('storefront_orders as orders')
                        ->whereColumn('orders.visitor_token', 'storefront_events.visitor_token')
                        ->whereBetween('orders.created_at', [$todayStart, $todayEnd]);
                })
                ->distinct('visitor_token')
                ->count('visitor_token');
        }

        return [
            'grn_drafts'     => $grnDrafts,
            'cutting_qc_owner_reviews' => $cuttingQcOwnerReviews,
            'shipment_deletion_requests' => $shipmentDeletionRequests,
            'inventory_adjustment_requests' => $inventoryAdjustmentRequests,
            'marketplace_variant_stock' => $marketplaceVariantStock,
            'crm_aging'      => $crmAgingCount,
            'crm_new_orders' => $crmNewOrders,
            'crm_prospects'  => $crmProspects,
        ];
    });

    // GRN hanya untuk owner.
    if ($navIsOwner) {
        foreach (($navPending['shipment_deletion_requests'] ?? collect()) as $deletionRequest) {
            $targetLabel = $deletionRequest->target_type === 'order'
                ? 'Order '.($deletionRequest->orderScan?->order_no ?: $deletionRequest->target_label)
                : 'Item '.($deletionRequest->line?->item?->code ?: $deletionRequest->target_label);
            $navPendingItems[] = [
                'type'  => 'shipment_deletion_request',
                'read_key' => 'shipment_deletion_request:'.$deletionRequest->id,
                'label' => $targetLabel,
                'sub'   => 'Menunggu approval hapus · '.($deletionRequest->requestedBy?->name ?: 'Admin'),
                'url'   => route('sales.shipments.deletion_requests.index'),
                'icon'  => '🗑️',
            ];
        }
        foreach (($navPending['inventory_adjustment_requests'] ?? collect()) as $adjustment) {
            $navPendingItems[] = [
                'type'  => 'inventory_adjustment_request',
                'read_key' => 'inventory_adjustment_request:'.$adjustment->id,
                'label' => $adjustment->code ?? 'Koreksi persediaan #'.$adjustment->id,
                'sub'   => 'Menunggu finalisasi Owner · '.($adjustment->warehouse?->code ?? 'Gudang')
                    .' · '.($adjustment->creator?->name ?? 'Admin'),
                'url'   => route('inventory.adjustments.show', $adjustment),
                'icon'  => '🧮',
            ];
        }
        foreach (($navPending['grn_drafts'] ?? collect()) as $grn) {
            $navPendingItems[] = [
                'type'  => 'grn',
                'read_key' => 'grn:'.$grn->id,
                'label' => $grn->code ?? 'GRN #' . $grn->id,
                'sub'   => 'Belum di-post',
                'url'   => route('purchasing.purchase_receipts.show', $grn->id),
                'icon'  => '📦',
            ];
        }
        foreach (($navPending['cutting_qc_owner_reviews'] ?? collect()) as $cuttingJob) {
            $navPendingItems[] = [
                'type'  => 'cutting_qc_owner_review',
                'read_key' => 'cutting_qc_owner_review:'.$cuttingJob->id,
                'label' => $cuttingJob->code ?? 'Cutting Job #'.$cuttingJob->id,
                'sub'   => 'Auto BOM kurang stok lot — koreksi persediaan',
                'url'   => route('production.qc.cutting.edit', $cuttingJob->id),
                'icon'  => '✂️',
            ];
        }
    }

    $marketplaceVariantStock = $navPending['marketplace_variant_stock'] ?? [];
    $marketplaceEmptyVariants = (int) ($marketplaceVariantStock['marketplace_zero_internal_available'] ?? 0);
    $internalEmptyMarketplaceStock = (int) ($marketplaceVariantStock['internal_empty_marketplace_stock'] ?? 0);

    if ($marketplaceEmptyVariants > 0) {
        $navPendingItems[] = [
            'type' => 'marketplace_empty_variants',
            'read_key' => 'marketplace_empty_variants:'.$marketplaceEmptyVariants,
            'label' => $marketplaceEmptyVariants.' variant stok marketplace kosong',
            'sub' => 'Stok internal tersedia · siap diperbarui',
            'url' => route('marketplace.products.empty-variants', [
                'stock_scope' => 'marketplace_empty',
                'stock_status' => 'zero',
            ]),
            'icon' => '🔄',
        ];
    }

    if ($internalEmptyMarketplaceStock > 0) {
        $navPendingItems[] = [
            'type' => 'marketplace_internal_stock_audit',
            'read_key' => 'marketplace_internal_stock_audit:'.$internalEmptyMarketplaceStock,
            'label' => $internalEmptyMarketplaceStock.' variant perlu audit stok',
            'sub' => 'Stok internal kosong · marketplace masih ada stok',
            'url' => route('marketplace.products.empty-variants', [
                'stock_scope' => 'internal_empty_marketplace_stock',
            ]),
            'icon' => '⚠️',
        ];
    }

    // ── CRM items ─────────────────────────────────────────────────────────────
    if (($navPending['crm_aging'] ?? 0) > 0) {
        $navPendingItems[] = [
            'type'  => 'crm_aging',
            'read_key' => 'crm_aging:'.today()->toDateString().':'.$navPending['crm_aging'],
            'label' => $navPending['crm_aging'] . ' order pending >24 jam',
            'sub'   => 'Segera konfirmasi ke customer',
            'url'   => route('admin.crm.orders'),
            'icon'  => '⏰',
        ];
    }
    if (($navPending['crm_new_orders'] ?? 0) > 0) {
        $navPendingItems[] = [
            'type'  => 'crm_new_orders',
            'read_key' => 'crm_new_orders:'.today()->toDateString().':'.$navPending['crm_new_orders'],
            'label' => $navPending['crm_new_orders'] . ' order baru hari ini',
            'sub'   => 'Menunggu konfirmasi pembayaran',
            'url'   => route('admin.crm.orders'),
            'icon'  => '🛒',
        ];
    }
    if (($navPending['crm_prospects'] ?? 0) > 0) {
        $navPendingItems[] = [
            'type'  => 'crm_prospects',
            'read_key' => 'crm_prospects:'.today()->toDateString().':'.$navPending['crm_prospects'],
            'label' => $navPending['crm_prospects'] . ' prospect baru hari ini',
            'sub'   => 'Add to cart tapi belum checkout',
            'url'   => route('admin.crm.prospects'),
            'icon'  => '👤',
        ];
    }

    $navPendingCount = count($navPendingItems);
}
@endphp

<style>
    /* ============================
       GLOBAL NAVBAR LAYOUT
    ============================ */
    .app-navbar {
        --navbar-brand: #5b5ce2;
        --navbar-cyan: #13b8c4;

        position: fixed;
        top: 0;
        left: 0;
        right: 0;

        height: calc(58px + env(safe-area-inset-top, 0px));
        padding-top: env(safe-area-inset-top, 0px);
        z-index: 1050;

        background:
            radial-gradient(circle at 0% 0%, rgba(91, 92, 226, .11), transparent 28%),
            color-mix(in srgb, var(--sidebar) 94%, var(--card) 6%);
        border-bottom: 1px solid color-mix(in srgb, var(--line) 78%, var(--navbar-brand) 22%);
        box-shadow: 0 8px 22px rgba(16, 24, 40, .05), inset 0 -1px rgba(255,255,255,.35);

        backdrop-filter: none;
        -webkit-backdrop-filter: none;

        display: flex;
        align-items: center;
    }

    .app-navbar::before {
        content: '';
        position: absolute;
        inset: 0 0 auto;
        height: 3px;
        background: linear-gradient(90deg, var(--navbar-brand), var(--navbar-cyan));
        opacity: .95;
        pointer-events: none;
    }

    body {
        /* kasih ruang buat navbar fixed */
        padding-top: calc(58px + env(safe-area-inset-top, 0px));
    }

    .app-navbar .navbar-inner {
        max-width: 100%;
        margin-inline: auto;
        width: 100%;
        min-height: 100%;

        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: .6rem;
        padding-inline: .85rem;
    }

    /* Semua kontrol navbar tetap menempel ke sisi kanan, termasuk saat
       brand mengambil ruang lebih besar di viewport kecil. */
    .app-navbar .navbar-actions {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: .5rem;
        flex: 0 0 auto;
        min-width: 0;
        margin-inline-start: auto;
    }

    /* Notification tetap di kanan, dengan menu role/user menjadi action
       paling ujung pada desktop. */
    .app-navbar .navbar-actions > #notifWrapper {
        order: 4;
        position: relative;
    }

    .app-navbar .navbar-actions > .theme-toggle-btn { order: 1; }
    .app-navbar .navbar-actions > .mobile-logout-btn { order: 2; }
    .app-navbar .navbar-actions > .mobile-menu-btn { order: 3; }
    .app-navbar .navbar-actions > .desktop-nav { order: 5; }

    /* BRAND */
    .app-navbar .navbar-brand {
        display: flex;
        align-items: center;
        gap: .58rem;
        min-width: 0;
        color: var(--text) !important;
        font-size: .92rem;
        font-weight: 850;
        letter-spacing: -.035em;
        text-transform: none;
        padding: 0;
        margin: 0;
        text-decoration: none;
    }
    .app-navbar .navbar-brand-mark {
        display: grid;
        width: 32px;
        height: 32px;
        flex: 0 0 32px;
        place-items: center;
        border-radius: 11px;
        background: linear-gradient(145deg, var(--navbar-brand), var(--navbar-cyan));
        box-shadow: 0 8px 16px rgba(91, 92, 226, .22);
    }
    .app-navbar .navbar-brand img {
        width: 24px;
        height: 24px;
        object-fit: contain;
    }
    .app-navbar .navbar-brand-copy {
        display: grid;
        min-width: 0;
        line-height: 1.1;
    }
    .app-navbar .navbar-brand-copy strong {
        color: var(--text);
        font-size: .86rem;
        font-weight: 850;
    }
    .app-navbar .navbar-brand-copy small {
        margin-top: .18rem;
        color: var(--muted);
        font-size: .56rem;
        font-weight: 750;
        letter-spacing: .08em;
        text-transform: uppercase;
    }

    /* THEME BUTTON */
    .theme-toggle-btn {
        min-width: 44px;
        min-height: 44px;
        border-radius: 999px;
        border: 1px solid var(--line);
        padding: .26rem .7rem;
        font-size: .8rem;

        background: color-mix(in srgb, var(--card) 90%, var(--accent-soft) 10%);
        color: var(--text);

        display: inline-flex;
        align-items: center;
        gap: .35rem;

        cursor: pointer;
        touch-action: manipulation;
    }

    .theme-toggle-btn .icon {
        font-size: 1rem;
        line-height: 1;
    }

    .theme-toggle-btn .label {
        font-size: .78rem;
    }

    /* MOBILE: sembunyikan label supaya hemat space */
    @media (max-width: 767.98px) {
        .theme-toggle-btn .label {
            display: none;
        }
    }

    /* HAMBURGER */
    .mobile-menu-btn {
        width: 44px;
        height: 44px;
        border: 0;
        background: transparent;
        padding: .2rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        color: var(--muted);
        cursor: pointer;
        touch-action: manipulation;
    }

    .mobile-menu-btn svg {
        width: 22px;
        height: 22px;
        stroke-width: 2.2;
    }

    :root[data-theme="dark"] .mobile-menu-btn {
        color: var(--text);
    }

    /* MOBILE LOGOUT BUTTON */
    .mobile-logout-btn {
        width: 44px;
        height: 44px;
        border: 0;
        background: transparent;
        padding: .2rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        color: #ef4444;
        /* merah nyaman */
        cursor: pointer;
        touch-action: manipulation;
    }

    .mobile-logout-btn svg {
        width: 20px;
        height: 20px;
        stroke-width: 2.1;
        stroke: currentColor;
        fill: none;
    }

    .mobile-logout-btn:active {
        transform: translateY(1px) scale(.96);
        opacity: .9;
    }

    @media (min-width: 768px) {
        .mobile-logout-btn {
            display: none;
        }
    }

    /* ============================
       NOTIFICATION BELL
    ============================ */
    .notif-bell-btn {
        width: 44px;
        height: 44px;
        position: relative;
        border: 0;
        background: transparent;
        padding: .22rem .4rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        color: var(--muted);
        cursor: pointer;
        touch-action: manipulation;
        border-radius: 8px;
        transition: background .15s;
    }
    .notif-bell-btn:hover {
        background: color-mix(in srgb, var(--accent-soft) 60%, transparent 40%);
        color: var(--accent);
    }
    .notif-bell-btn svg {
        width: 20px;
        height: 20px;
        stroke-width: 2;
        stroke: currentColor;
        fill: none;
    }
    .notif-badge {
        position: absolute;
        top: 1px;
        right: 1px;
        min-width: 16px;
        height: 16px;
        padding: 0 4px;
        border-radius: 999px;
        background: #ef4444;
        color: #fff;
        font-size: 10px;
        font-weight: 700;
        line-height: 16px;
        text-align: center;
        pointer-events: none;
    }
    .notif-dropdown {
        position: absolute;
        top: calc(100% + 6px);
        inset-inline-end: 0;
        inset-inline-start: auto;
        width: min(360px, calc(100vw - 24px));
        min-width: min(260px, calc(100vw - 24px));
        max-width: min(360px, calc(100vw - 24px));
        background: var(--card);
        border: 1px solid var(--line);
        border-radius: 10px;
        box-shadow: 0 8px 28px rgba(0,0,0,.18);
        z-index: 2000;
        overflow: hidden;
        display: none;
    }
    .notif-dropdown.open { display: block; }
    .notif-dropdown-header {
        padding: .55rem .85rem;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: .65rem;
        color: var(--muted);
        border-bottom: 1px solid var(--line);
    }
    .notif-dropdown-title {
        min-width: 0;
        font-size: .78rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: .04em;
    }
    .notif-header-count {
        display: inline-block;
        min-width: 16px;
        margin-left: .3rem;
        padding: 0 5px;
        border-radius: 999px;
        background: #ef4444;
        color: #fff;
        font-size: 10px;
        line-height: 16px;
        text-align: center;
        vertical-align: 1px;
    }
    .notif-mark-all {
        flex: 0 0 auto;
        border: 0;
        padding: .2rem 0;
        background: transparent;
        color: var(--accent);
        font: inherit;
        font-size: .72rem;
        font-weight: 600;
        cursor: pointer;
        text-transform: none;
        white-space: nowrap;
    }
    .notif-mark-all:hover { text-decoration: underline; }
    .notif-mark-all:focus-visible {
        outline: 2px solid var(--navbar-cyan);
        outline-offset: 2px;
        border-radius: 3px;
    }
    .notif-list {
        max-height: min(420px, calc(100vh - 140px));
        overflow-y: auto;
        overscroll-behavior: contain;
    }
    .notif-item {
        display: flex;
        align-items: center;
        gap: .6rem;
        padding: .6rem .85rem;
        text-decoration: none;
        color: var(--text);
        font-size: .875rem;
        border-bottom: 1px solid var(--line);
        transition: background .12s;
    }
    .notif-item:last-child { border-bottom: 0; }
    .notif-item:hover { background: color-mix(in srgb, var(--accent-soft) 50%, var(--card) 50%); }
    .notif-item.is-read { display: none; }
    .notif-item-icon { font-size: 1.1rem; flex-shrink: 0; }
    .notif-item-label { flex: 1; }
    .notif-item-count {
        background: #ef4444;
        color: #fff;
        font-size: .72rem;
        font-weight: 700;
        border-radius: 999px;
        padding: 1px 7px;
        flex-shrink: 0;
    }
    .notif-empty {
        padding: .8rem .85rem;
        font-size: .85rem;
        color: var(--muted);
        text-align: center;
    }

    /* DESKTOP NAV LINKS */
    .app-navbar .desktop-nav {
        display: none;
    }

    .app-navbar .nav-link {
        color: var(--text) !important;
        font-size: .88rem;
        padding-inline: .75rem;
        opacity: .92;
    }

    .app-navbar .nav-link:hover {
        opacity: 1;
    }

    .app-navbar .nav-link.active {
        font-weight: 600;
        color: var(--accent) !important;
    }

    .app-navbar .dropdown-menu {
        background: var(--card);
        border: 1px solid var(--line);
        box-shadow: 0 8px 25px rgba(15, 23, 42, 0.25);
    }

    .app-navbar .dropdown-item {
        color: var(--text);
        min-height: 44px;
        display: flex;
        align-items: center;
    }

    .app-navbar .dropdown-item:hover {
        background: color-mix(in srgb, var(--accent-soft) 80%, var(--card) 20%);
        color: var(--accent);
    }

    .app-navbar button:focus-visible,
    .app-navbar a:focus-visible {
        outline: 2px solid var(--navbar-cyan);
        outline-offset: 2px;
    }

    @media (max-width: 767.98px) {
        .app-navbar .navbar-brand-copy small {
            display: none;
        }
    }

    @media (min-width: 768px) {
        .app-navbar {
            left: var(--sidebar-width-tablet);
            height: calc(62px + env(safe-area-inset-top, 0px));
        }

        /* Identitas utama tinggal di sidebar agar shell terasa satu bidang. */
        .app-navbar .navbar-brand {
            display: none;
        }

        body {
            padding-top: calc(62px + env(safe-area-inset-top, 0px));
        }

        .app-navbar .navbar-inner {
            padding-inline: 1.1rem 1.25rem;
            justify-content: flex-end;
        }

        .app-navbar .navbar-actions {
            gap: .65rem;
        }

        .app-navbar .desktop-nav {
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .app-navbar .nav-link {
            min-height: 44px;
            display: inline-flex;
            align-items: center;
        }
    }

    @media (min-width: 992px) {
        .app-navbar {
            left: var(--sidebar-width-desktop);
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .app-navbar,
        .theme-toggle-btn,
        .notif-dropdown,
        .notif-item,
        .mobile-menu-btn,
        .mobile-logout-btn {
            transition: none;
        }
    }
</style>

<nav class="app-navbar">
    <div class="navbar-inner">

        {{-- LEFT: Brand --}}
        <a class="navbar-brand" href="{{ url('/') }}">
            <span class="navbar-brand-mark" aria-hidden="true">
                <img src="{{ asset('images/logo-mark.svg') }}" alt="">
            </span>
            <span class="navbar-brand-copy">
                <strong>GFID</strong>
                <small>Operations OS</small>
            </span>
        </a>

        {{-- RIGHT: mobile cluster (theme + logout + hamburger) + desktop nav --}}
        <div class="navbar-actions">

            {{-- NOTIFICATION BELL (owner + admin) --}}
            @if ($navShowBell)
            <div class="notif-wrapper" id="notifWrapper">
                <button type="button" class="notif-bell-btn" id="notifBellBtn" aria-label="Notifikasi">
                    <svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                        <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/>
                        <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
                    </svg>
                    @if ($navPendingCount > 0)
                        <span class="notif-badge" id="notifBellBadge">{{ $navPendingCount > 99 ? '99+' : $navPendingCount }}</span>
                    @endif
                </button>

                <div class="notif-dropdown" id="notifDropdown">
                    <div class="notif-dropdown-header">
                        <span class="notif-dropdown-title">
                            Perlu Tindakan
                            <span class="notif-header-count" id="notifHeaderCount" @if ($navPendingCount === 0) hidden @endif>{{ $navPendingCount }}</span>
                        </span>
                        <button type="button" class="notif-mark-all" id="notifMarkAll" @if ($navPendingCount === 0) hidden @endif>
                            Sudah dilakukan tindakan semua
                        </button>
                    </div>
                    <div class="notif-list" id="notifList">
                    @if (count($navPendingItems) > 0)
                        @foreach ($navPendingItems as $item)
                            <a href="{{ $item['url'] }}" class="notif-item" data-notif-key="{{ $item['read_key'] }}">
                                <span class="notif-item-icon">{{ $item['icon'] }}</span>
                                <span class="notif-item-label">
                                    <span style="display:block;font-weight:600;font-size:.83rem;">{{ $item['label'] }}</span>
                                    <span style="display:block;font-size:.75rem;color:var(--muted);">{{ $item['sub'] }}</span>
                                </span>
                                <svg style="width:14px;height:14px;stroke:var(--muted);fill:none;stroke-width:2;flex-shrink:0;" viewBox="0 0 24 24"><path d="M9 18l6-6-6-6"/></svg>
                            </a>
                        @endforeach
                    @endif
                        <div class="notif-empty" id="notifEmpty" @if (count($navPendingItems) > 0) hidden @endif>Semua beres ✓</div>
                    </div>
                </div>
            </div>
            @endif

            {{-- THEME TOGGLE --}}
            <button type="button" class="theme-toggle-btn" id="themeToggleBtn" aria-label="Ganti tema tampilan">
                <span class="icon" id="themeToggleIcon">🌙</span>
                <span class="label muted" id="themeToggleLabel">Mode Gelap</span>
            </button>

            @auth
                {{-- MOBILE LOGOUT ICON (hanya mobile) --}}
                <button type="button" class="mobile-logout-btn d-md-none" id="mobileLogoutBtn" aria-label="Logout">
                    <svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                        <path d="M9 5h-2.5A2.5 2.5 0 0 0 4 7.5v9A2.5 2.5 0 0 0 6.5 19H9" />
                        <path d="M15 16l3-4-3-4" />
                        <path d="M18 12H10" />
                    </svg>
                </button>

                {{-- form logout khusus mobile (hidden) --}}
                <form id="mobileLogoutForm" action="{{ route('logout') }}" method="POST" class="d-none">
                    @csrf
                </form>
            @endauth

            {{-- HAMBURGER: buka mobile sidebar --}}
            <button type="button" class="mobile-menu-btn d-md-none" id="mobileSidebarToggle"
                aria-label="Buka menu navigasi" aria-controls="mobileSidebarPanel" aria-expanded="false">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round"
                    stroke-linejoin="round">
                    <path d="M4 6h16" />
                    <path d="M4 12h16" />
                    <path d="M4 18h16" />
                </svg>
            </button>

            {{-- DESKTOP NAVIGATION --}}
            <div class="desktop-nav d-none d-md-flex">
                {{-- (kalau nanti mau tambah link menu lain bisa di sini) --}}

                {{-- RIGHT: auth --}}
                <ul class="navbar-nav align-items-center ms-2">
                    @guest
                        @if (Route::has('login'))
                            <li class="nav-item">
                                <a class="btn btn-sm btn-outline-primary" href="{{ route('login') }}">
                                    Login
                                </a>
                            </li>
                        @endif
                    @else
                        <li class="nav-item dropdown">
                            <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"
                                aria-expanded="false">
                                {{ Auth::user()->name ?? Auth::user()->email }}
                                <span class="text-muted small">({{ ucfirst($navRole ?: 'user') }})</span>
                            </a>
                            <div class="dropdown-menu dropdown-menu-end">
                                @if (Route::has('profile.edit'))
                                    <a class="dropdown-item" href="{{ route('profile.edit') }}">
                                        <i class="bi bi-person-gear me-2" aria-hidden="true"></i>Profil & password
                                    </a>
                                    <div class="dropdown-divider"></div>
                                @endif
                                <form action="{{ route('logout') }}" method="POST">
                                    @csrf
                                    <button type="submit" class="dropdown-item">
                                        Logout
                                    </button>
                                </form>
                            </div>
                        </li>
                    @endguest
                </ul>
            </div>
        </div>
    </div>
</nav>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Mobile logout
        const mobileLogoutBtn = document.getElementById('mobileLogoutBtn');
        const mobileLogoutForm = document.getElementById('mobileLogoutForm');
        if (mobileLogoutBtn && mobileLogoutForm) {
            mobileLogoutBtn.addEventListener('click', function() {
                if (confirm('Yakin mau logout?')) {
                    mobileLogoutForm.submit();
                }
            });
        }

        // Notification bell toggle
        const notifBellBtn  = document.getElementById('notifBellBtn');
        const notifDropdown = document.getElementById('notifDropdown');
        if (notifBellBtn && notifDropdown) {
            const notifItems = Array.from(notifDropdown.querySelectorAll('.notif-item[data-notif-key]'));
            const notifHeaderCount = document.getElementById('notifHeaderCount');
            const notifBellBadge = document.getElementById('notifBellBadge');
            const notifMarkAll = document.getElementById('notifMarkAll');
            const notifEmpty = document.getElementById('notifEmpty');
            const notifReadStorageKey = @json('gfid:navbar-notif-read:v1:'.(int) ($navUser?->id ?? 0));

            let readKeys = new Set();
            try {
                const storedKeys = JSON.parse(window.localStorage.getItem(notifReadStorageKey) || '[]');
                if (Array.isArray(storedKeys)) {
                    const currentKeys = new Set(notifItems.map(function(item) {
                        return item.dataset.notifKey;
                    }));
                    readKeys = new Set(storedKeys.filter(function(key) {
                        return currentKeys.has(key);
                    }));
                }
            } catch (error) {
                // Browser storage can be disabled; notifications remain usable for this session.
            }

            function persistReadKeys() {
                try {
                    window.localStorage.setItem(notifReadStorageKey, JSON.stringify(Array.from(readKeys)));
                } catch (error) {
                    // Ignore storage failures so the notification menu still works.
                }
            }

            function updateNotificationState() {
                let visibleCount = 0;
                notifItems.forEach(function(item) {
                    const isRead = readKeys.has(item.dataset.notifKey);
                    item.classList.toggle('is-read', isRead);
                    if (!isRead) {
                        visibleCount += 1;
                    }
                });

                if (notifHeaderCount) {
                    notifHeaderCount.textContent = visibleCount;
                    notifHeaderCount.hidden = visibleCount === 0;
                }
                if (notifBellBadge) {
                    notifBellBadge.textContent = visibleCount > 99 ? '99+' : visibleCount;
                    notifBellBadge.hidden = visibleCount === 0;
                }
                if (notifMarkAll) {
                    notifMarkAll.hidden = visibleCount === 0;
                }
                if (notifEmpty) {
                    notifEmpty.hidden = visibleCount > 0;
                }
            }

            updateNotificationState();

            notifBellBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                notifDropdown.classList.toggle('open');
            });
            // Tutup kalau klik di luar
            document.addEventListener('click', function(e) {
                if (!notifDropdown.contains(e.target) && e.target !== notifBellBtn) {
                    notifDropdown.classList.remove('open');
                }
            });
            // Membuka item hanya menuju halaman terkait; item tetap dihitung
            // sampai tindakan diselesaikan atau semua ditandai selesai.
            notifItems.forEach(function(a) {
                a.addEventListener('click', function() {
                    notifDropdown.classList.remove('open');
                });
            });

            if (notifMarkAll) {
                notifMarkAll.addEventListener('click', function() {
                    notifItems.forEach(function(item) {
                        readKeys.add(item.dataset.notifKey);
                    });
                    persistReadKeys();
                    updateNotificationState();
                });
            }
        }
    });
</script>
