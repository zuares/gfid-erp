<?php

use App\Http\Controllers\Api\ItemController as ApiItemController;
use App\Http\Controllers\Owner\AccessControlController;
use App\Http\Controllers\Owner\DatabaseModeController;
use App\Http\Controllers\Owner\DatabaseSnapshotController;
use App\Http\Controllers\Owner\WorkLogController;

Route::middleware(['auth'])
    ->get('/api/v1/items/suggest', [ApiItemController::class, 'suggest'])
    ->name('web_api.items.suggest');

// Grouping per domain
require __DIR__.'/web/auth.php';
require __DIR__.'/web/dashboard.php';
require __DIR__.'/web/developer.php';
require __DIR__.'/web/design-system.php';
require __DIR__.'/web/purchasing.php';
require __DIR__.'/web/inventory.php';
require __DIR__.'/web/production.php';
require __DIR__.'/web/production-legacy.php'; // @deprecated — Orders/Issues/Receipts/Activities (lihat file)
require __DIR__.'/web/payroll.php';
require __DIR__.'/web/costing.php';
require __DIR__.'/web/marketplace.php';
require __DIR__.'/web/social-media.php';
require __DIR__.'/web/master.php';
require __DIR__.'/web/sales.php';
require __DIR__.'/web/accounting.php';
require __DIR__.'/web/standalone-accounting.php';
require __DIR__.'/web/shipments.php';
require __DIR__.'/web/imports.php';
require __DIR__.'/web/settings.php';
require __DIR__.'/web/whatsapp.php';
require __DIR__.'/web/tools.php';

// NOTE: Route produksi-lama (orders/issues/receipts/activities) dipindah ke
// routes/web/production-legacy.php agar konsisten dengan pola routing per-domain.

// OWNER WORK LOG
Route::middleware(['auth'])
    ->prefix('owner')
    ->name('owner.')
    ->group(function () {

        Route::middleware('role:owner')->group(function () {
            Route::get('access-control', [AccessControlController::class, 'index'])->name('access-control.index');
            Route::post('access-control/reset-password', [AccessControlController::class, 'resetPassword'])->name('access-control.reset-password');
            Route::put('access-control', [AccessControlController::class, 'update'])->name('access-control.update');

            // Activity Logs
            Route::get('activity-logs', [App\Http\Controllers\Owner\ActivityLogController::class, 'index'])->name('activity-logs.index');
        });

        Route::post('database-mode', [DatabaseModeController::class, 'switch'])->name('database-mode.switch');

        // Snapshot & Rollback
        Route::get('snapshots', [DatabaseSnapshotController::class, 'index'])->name('snapshots.index');
        Route::post('snapshots', [DatabaseSnapshotController::class, 'store'])->name('snapshots.store');
        Route::patch('snapshots/{filename}', [DatabaseSnapshotController::class, 'restore'])->name('snapshots.restore');
        Route::delete('snapshots/{filename}', [DatabaseSnapshotController::class, 'destroy'])->name('snapshots.destroy');

        Route::post('work-logs/{workLog}/done', [WorkLogController::class, 'markDone'])->name('work-logs.mark-done');
        Route::post('work-logs/{workLog}/reopen', [WorkLogController::class, 'reopen'])->name('work-logs.reopen');

        Route::resource('work-logs', WorkLogController::class)->parameters([
            'work-logs' => 'workLog',
        ]);
    });

use App\Http\Controllers\Marketplace\EscrowController;
use App\Http\Controllers\Marketplace\MarketplaceAnalyticsController;
use App\Http\Controllers\Marketplace\MarketplaceProfitOverviewController;
use App\Http\Controllers\Marketplace\MarketplaceSalesDashboardController;
use App\Http\Controllers\Marketplace\PayoutController;
use App\Http\Controllers\Marketplace\ShopeeShopPerformanceController;
use App\Http\Controllers\Marketplace\ShopeeTransactionController;
use App\Http\Controllers\Marketplace\TikTokFinancialTransactionController;
use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\MarketplaceFinanceController;
use App\Http\Controllers\MarketplacePromotionsController;
use App\Http\Controllers\MarketplaceSettingsController;
use App\Http\Controllers\MarketplaceSystemController;
use App\Http\Controllers\MarketplaceVouchersController;
use App\Http\Controllers\Owner\FulfillmentController;
use App\Http\Controllers\Owner\SkuMappingController;
use App\Http\Controllers\ShopeeStoreAuthController;
use App\Http\Controllers\TikTokShopAuthController;
use App\Http\Controllers\TikTokBusinessAuthController;

// Marketplace — halaman
Route::middleware(['auth', 'access:marketplace'])->group(function () {
    Route::get('/marketplace/toko', [MarketplaceController::class, 'toko'])->name('marketplace.toko');
    Route::get('/marketplace/orders', [MarketplaceController::class, 'orders'])->name('marketplace.orders');
    Route::get('/marketplace/webhook-tests', [MarketplaceController::class, 'webhookTests'])->name('marketplace.webhook-tests');
    Route::get('/marketplace/chat', [\App\Http\Controllers\MarketplaceChatController::class, 'page'])->name('marketplace.chat');
    Route::get('/marketplace/chat/audit', [\App\Http\Controllers\MarketplaceChatController::class, 'audit'])->name('marketplace.chat.audit');
    Route::get('/marketplace/products', [\App\Http\Controllers\MarketplaceProductController::class, 'page'])->name('marketplace.products');
    Route::get('/marketplace/boost', [\App\Http\Controllers\MarketplaceBoostController::class, 'page'])->name('marketplace.boost');
    Route::get('/marketplace/promotions', [MarketplacePromotionsController::class, 'promotions'])->name('marketplace.promotions');
    Route::get('/marketplace/promotions/create', [MarketplacePromotionsController::class, 'promotionCreatePage'])->name('marketplace.promotions.create');
    Route::get('/marketplace/promotions/{store}/{discountId}/edit', [MarketplacePromotionsController::class, 'promotionEdit'])->name('marketplace.promotions.edit');
    Route::get('/marketplace/promotions/summary', [MarketplacePromotionsController::class, 'promotionsSummary'])->name('marketplace.promotions.summary');
    Route::get('/marketplace/fulfillment', [MarketplaceController::class, 'fulfillment'])->name('marketplace.fulfillment');
    Route::get('/marketplace/fulfillment/{fulfillment}/process', [MarketplaceController::class, 'fulfillmentProcess'])->name('marketplace.fulfillment.process');
    Route::get('/marketplace/fulfillment/{fulfillment}/history', [FulfillmentController::class, 'history'])->name('marketplace.fulfillment.history');
    Route::get('/marketplace/picking', [MarketplaceController::class, 'picking'])->name('marketplace.picking');
    Route::get('/marketplace/sku-mapping/registered', [MarketplaceController::class, 'skuMappingRegistered'])->name('marketplace.sku-mapping.registered');
    Route::get('/marketplace/sku-mapping', [MarketplaceController::class, 'skuMapping'])->name('marketplace.sku-mapping');
    Route::get('/marketplace/sync', [MarketplaceController::class, 'sync'])->name('marketplace.sync');
    Route::get('/marketplace/settlement', [MarketplaceFinanceController::class, 'settlement'])->name('marketplace.settlement');
    Route::patch('/marketplace/orders/{order}/return-profit-review', [MarketplaceController::class, 'reviewReturnRemainder'])
        ->name('marketplace.orders.return-profit-review');
    Route::get('/marketplace/penghasilan', [MarketplaceFinanceController::class, 'incomeDetail'])->name('marketplace.income-detail');
    Route::get('/marketplace/escrow', [EscrowController::class, 'index'])->name('marketplace.escrow');
    Route::get('/marketplace/payout', [PayoutController::class, 'index'])->name('marketplace.payout');
    Route::get('/marketplace/shopee-transactions', [ShopeeTransactionController::class, 'index'])->name('marketplace.shopee.transactions');
    Route::get('/marketplace/tiktok-financial-transactions', [TikTokFinancialTransactionController::class, 'index'])->name('marketplace.tiktok.financial-transactions');
    Route::get('/marketplace/tiktok-wallet-transactions', [TikTokFinancialTransactionController::class, 'wallet'])->name('marketplace.tiktok.wallet.transactions');
    Route::get('/marketplace/penghasilan/produk', [MarketplaceFinanceController::class, 'incomeProducts'])->name('marketplace.income-detail.products');
    Route::get('/marketplace/profit', [MarketplaceFinanceController::class, 'profit'])->name('marketplace.profit');
    Route::get('/marketplace/ads', [MarketplaceController::class, 'ads'])->name('marketplace.ads');
    Route::get('/marketplace/roas-calculator', [MarketplaceFinanceController::class, 'roasCalculator'])->name('marketplace.roas-calculator');
    Route::get('/marketplace/api/roas-calculator/ads-data', [MarketplaceFinanceController::class, 'fetchAdsDataForRoas'])->name('marketplace.api.roas-calculator.ads-data');
    Route::get('/marketplace/cache-monitor', [MarketplaceSystemController::class, 'cacheMonitor'])->name('marketplace.cache-monitor');
    Route::post('/marketplace/cache-monitor/run', [MarketplaceSystemController::class, 'runCacheCleanup'])->name('marketplace.cache-monitor.run')
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

    Route::get('/marketplace/settings', [MarketplaceSettingsController::class, 'settings'])->name('marketplace.settings');
    Route::post('/marketplace/settings', [MarketplaceSettingsController::class, 'updateSettings'])->name('marketplace.settings.update');
    Route::get('marketplace/settings/sample-greeting', [MarketplaceSettingsController::class, 'printSampleGreetingCard'])->name('marketplace.settings.sample_greeting');
    Route::post('/marketplace/settings/preview-pdf', [MarketplaceSettingsController::class, 'previewSettingsPdf'])->name('marketplace.settings.previewPdf');
    Route::post('/marketplace/settings/delete-template', [MarketplaceSettingsController::class, 'deleteTemplate'])->name('marketplace.settings.delete_template');
    Route::get('/marketplace/analytics', [MarketplaceAnalyticsController::class, 'index'])->name('marketplace.analytics');
    Route::get('/marketplace/analytics/daily/{date}', [MarketplaceAnalyticsController::class, 'dailyDetail'])
        ->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('marketplace.analytics.daily');
    Route::middleware('role:owner')->group(function () {
        Route::get('/marketplace/dashboard/sales', [MarketplaceSalesDashboardController::class, 'index'])->name('marketplace.dashboard.sales');
        Route::get('/marketplace/dashboard/sales/export', [MarketplaceSalesDashboardController::class, 'export'])->name('marketplace.dashboard.sales.export');
        Route::get('/marketplace/dashboard/products/orders', [MarketplaceSalesDashboardController::class, 'productOrders'])->name('marketplace.dashboard.products.orders');
        Route::get('/marketplace/dashboard/payments/{date}', [MarketplaceSalesDashboardController::class, 'paymentDetail'])->name('marketplace.dashboard.payments.detail');
        Route::get('/marketplace/dashboard/promotions/{date}', [MarketplaceSalesDashboardController::class, 'promotionDetail'])->name('marketplace.dashboard.promotions.detail');
        Route::get('/marketplace/dashboard/shipping/{date}', [MarketplaceSalesDashboardController::class, 'shippingDetail'])->name('marketplace.dashboard.shipping.detail');
    });
    Route::get('/marketplace/shopee-performance', [ShopeeShopPerformanceController::class, 'index'])->name('marketplace.shopee-performance');
    Route::post('/marketplace/shopee-performance/sync', [ShopeeShopPerformanceController::class, 'sync'])->name('marketplace.shopee-performance.sync');
    Route::get('/marketplace/issues', [MarketplaceSystemController::class, 'issueCenter'])->name('marketplace.issues');
    Route::get('/marketplace/returns/review', [\App\Http\Controllers\MarketplaceReturnReviewController::class, 'index'])->name('marketplace.return-review');
    Route::patch('/marketplace/returns/review/{order}', [\App\Http\Controllers\MarketplaceReturnReviewController::class, 'update'])->name('marketplace.return-review.update');
    Route::get('/marketplace/returns', [\App\Http\Controllers\MarketplaceReturnController::class, 'index'])->name('marketplace.returns');
    Route::get('/marketplace/kilat', [\App\Http\Controllers\MarketplaceBookingController::class, 'index'])->name('marketplace.kilat');
    Route::get('/marketplace/sync-queue-logs', [\App\Http\Controllers\MarketplaceSyncQueueLogController::class, 'index'])->name('marketplace.sync-queue-logs');
});

Route::middleware(['auth', 'access:marketplace'])->group(function () {
    Route::get('/tiktok/ads-connection', [TikTokBusinessAuthController::class, 'status'])->name('tiktok.business.status');
    Route::get('/tiktok/connect', [TikTokBusinessAuthController::class, 'redirect'])->name('tiktok.business.connect');
    Route::get('/tiktok/callback', [TikTokBusinessAuthController::class, 'callback'])->name('tiktok.business.callback');
    // Shopee OAuth
    Route::get('/marketplace/shopee/connect', [ShopeeStoreAuthController::class, 'redirect'])->name('marketplace.shopee.connect');
    Route::get('/marketplace/shopee/callback', [ShopeeStoreAuthController::class, 'callback'])->name('marketplace.shopee.callback');

    // TikTok Shop OAuth
    Route::get('/marketplace/tiktok/connect', [TikTokShopAuthController::class, 'redirect'])->name('marketplace.tiktok.connect');
    Route::get('/marketplace/tiktok/callback', [TikTokShopAuthController::class, 'callback'])->name('marketplace.tiktok.callback');
});

// Marketplace API
Route::middleware(['auth', 'access:marketplace'])->prefix('api/marketplace')->group(function () {
    Route::post('/bootstrap', [MarketplaceController::class, 'bootstrap'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

    Route::get('/channels', [MarketplaceController::class, 'channels']);
    Route::get('/tiktok/connection-status/{connectionId}', [TikTokShopAuthController::class, 'connectionStatus'])
        ->where('connectionId', '[0-9a-fA-F-]{36}');
    Route::get('/stores', [MarketplaceController::class, 'stores']);
    Route::get('/stores/{store}/shop-info', [MarketplaceController::class, 'shopInfo']);
    Route::get('/stores/{store}/escrow-stored', [EscrowController::class, 'storedList'])->name('marketplace.api.escrow-stored');
    Route::get('/stores/{store}/escrow-list', [EscrowController::class, 'list'])->name('marketplace.api.escrow-list');
    Route::get('/stores/{store}/escrow-orders', [EscrowController::class, 'orders'])->name('marketplace.api.escrow-orders');
    Route::post('/stores/{store}/escrow-detail-batch', [EscrowController::class, 'detailBatch'])->name('marketplace.api.escrow-detail-batch');
    Route::get('/stores/{store}/escrow-detail', [EscrowController::class, 'detail'])->name('marketplace.api.escrow-detail');
    Route::get('/stores/{store}/escrow-stored-detail', [EscrowController::class, 'storedDetail'])->name('marketplace.api.escrow-stored-detail');
    Route::get('/stores/{store}/payout-info', [PayoutController::class, 'info'])->name('marketplace.api.payout-info');
    Route::get('/stores/{store}/payout-detail', [PayoutController::class, 'detail'])->name('marketplace.api.payout-detail');
    Route::get('/stores/{store}/payout-records', [PayoutController::class, 'records'])->name('marketplace.api.payout-records');
    Route::post('/stores/{store}/sync-payouts', [PayoutController::class, 'sync'])->name('marketplace.api.sync-payouts');
    Route::get('/stores/{store}/shopee-transactions', [ShopeeTransactionController::class, 'data'])->name('marketplace.api.shopee-transactions');
    Route::get('/stores/{store}/shopee-transactions/export', [ShopeeTransactionController::class, 'export'])->name('marketplace.api.shopee-transactions.export');
    Route::post('/stores/{store}/shopee-transactions/sync', [ShopeeTransactionController::class, 'sync'])
        ->name('marketplace.api.shopee-transactions.sync');
    Route::get('/stores/{store}/shopee-transactions/sync-status', [ShopeeTransactionController::class, 'syncStatus'])
        ->name('marketplace.api.shopee-transactions.sync-status');
    Route::get('/stores/{store}/tiktok-financial-transactions', [TikTokFinancialTransactionController::class, 'data'])->name('marketplace.api.tiktok-financial-transactions');
    Route::get('/stores/{store}/tiktok-wallet-transactions', [TikTokFinancialTransactionController::class, 'data'])->name('marketplace.api.tiktok-wallet-transactions');
    Route::get('/stores/{store}/tiktok-financial-transactions/reconciliation', [TikTokFinancialTransactionController::class, 'reconciliation'])->name('marketplace.api.tiktok-financial-transactions.reconciliation');
    Route::get('/stores/{store}/tiktok-financial-transactions/export', [TikTokFinancialTransactionController::class, 'export'])->name('marketplace.api.tiktok-financial-transactions.export');
    Route::get('/stores/{store}/tiktok-wallet-transactions/export', [TikTokFinancialTransactionController::class, 'export'])->name('marketplace.api.tiktok-wallet-transactions.export');
    Route::post('/stores/{store}/tiktok-financial-transactions/sync', [TikTokFinancialTransactionController::class, 'sync'])
        ->name('marketplace.api.tiktok-financial-transactions.sync');
    Route::get('/stores/{store}/tiktok-financial-transactions/sync-status', [TikTokFinancialTransactionController::class, 'syncStatus'])
        ->name('marketplace.api.tiktok-financial-transactions.sync-status');
    Route::get('/stores/{store}/tiktok-statements/{statementId}/transactions', [TikTokFinancialTransactionController::class, 'statementTransactions'])
        ->name('marketplace.api.tiktok-statement-transactions');
    Route::get('/stores/{store}/tiktok-orders/{orderId}/statement-transactions', [TikTokFinancialTransactionController::class, 'orderStatement'])->name('marketplace.api.tiktok-order-statement');
    Route::post('/stores/{store}/sync-orders', [MarketplaceController::class, 'syncOrders'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/stores/{store}/sync-orders-background', [MarketplaceController::class, 'syncOrdersBackground'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/stores/{store}/sync-progress', [MarketplaceController::class, 'syncOrdersProgress']);

    Route::post('/stores/{store}/sync-historical', [MarketplaceController::class, 'syncHistorical'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/stores/{store}/force-sync-background', [MarketplaceController::class, 'forceSyncBackground'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

    // Logistics Endpoints
    Route::get('/stores/{store}/orders/{orderSn}/shipping-parameter', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'getShippingParameter']);
    Route::get('/stores/{store}/orders/{orderSn}/booking-detail', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'getBookingDetail']);
    Route::get('/stores/{store}/orders/{orderSn}/raw-detail', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'getOrderDetailRaw']);
    Route::get('/stores/{store}/orders/{orderSn}/tracking', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'getTrackingInfo']);
    Route::get('/stores/{store}/packages/{packageNumber}/raw-detail', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'getPackageDetailRaw']);
    Route::get('/stores/{store}/return-list/raw-detail', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'getReturnListRaw']);
    Route::get('/stores/{store}/booking-list', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'getBookingList']);
    Route::get('/stores/{store}/order-list', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'getOrderList']);
    Route::get('/stores/{store}/pending-buyer-invoice-order-list', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'getPendingBuyerInvoiceOrderList']);
    Route::post('/stores/{store}/sync-bookings', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'syncBookings'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/stores/{store}/orders/{orderSn}/ship', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'arrangeShipment'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class])
        ->name('marketplace.logistics.ship');
    Route::get('/stores/{store}/orders/{orderSn}/document', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'printDocument']);
    Route::get('/stores/{store}/orders/{orderSn}/sync-awb', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'syncAwb']);
    Route::post('/documents/bulk-print', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'createBulkPrintJob'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/documents/bulk-print/{uuid}', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'downloadBulkPrintJob']);
    Route::get('/stores/{store}/documents/bulk-greetings', [\App\Http\Controllers\MarketplaceLogisticsController::class, 'printBulkGreetings']);

    Route::get('/local-orders', [MarketplaceController::class, 'localOrders']);
    Route::get('/analytics-orders', [MarketplaceController::class, 'analyticsOrders']);
    Route::get('/analytics-summary', [MarketplaceAnalyticsController::class, 'summary']);
    Route::get('/analytics-kpis', [MarketplaceAnalyticsController::class, 'kpis']);
    Route::get('/analytics-annual-month', [MarketplaceAnalyticsController::class, 'annualMonth']);
    Route::get('/analytics-annual-month-detail', [MarketplaceAnalyticsController::class, 'annualMonthDetail']);
    Route::get('/analytics-annual-year', [MarketplaceAnalyticsController::class, 'annualYear']);
    Route::get('/analytics-annual-financials', [MarketplaceAnalyticsController::class, 'annualFinancials']);
    Route::post('/analytics-annual-export', [MarketplaceAnalyticsController::class, 'annualExport'])->name('marketplace.analytics.annual-export');
    Route::get('/analytics-stores', [MarketplaceAnalyticsController::class, 'stores']);
    Route::get('/analytics-hpp-audit', [MarketplaceAnalyticsController::class, 'hppAudit']);
    Route::get('/analytics-products', [MarketplaceAnalyticsController::class, 'products']);
    Route::get('/analytics-cohort', [MarketplaceAnalyticsController::class, 'cohort']);
    Route::get('/analytics-cohort-options', [MarketplaceAnalyticsController::class, 'cohortOptions']);
    Route::get('/analytics-cash-orders', [MarketplaceAnalyticsController::class, 'cashOrders']);
    Route::get('/analytics-return-orders', [MarketplaceAnalyticsController::class, 'returnOrders']);
    Route::get('/analytics-revenue-cases', [MarketplaceAnalyticsController::class, 'revenueCases']);
    Route::get('/analytics-ad-cost', [MarketplaceController::class, 'analyticsAdCost']);
    Route::get('/shopee-performance/data', [ShopeeShopPerformanceController::class, 'data'])->name('marketplace.api.shopee-performance.data');
    Route::get('/local-orders/{order}/buyer-completed-orders', [MarketplaceController::class, 'buyerCompletedOrders']);
    Route::get('/local-orders-paginated', [MarketplaceController::class, 'localOrdersPaginated']);
    Route::get('/local-order-counts', [MarketplaceController::class, 'localOrderCounts']);

    // Produk Marketplace
    Route::get('/products', [\App\Http\Controllers\MarketplaceProductController::class, 'index']);
    Route::get('/products/create/options', [\App\Http\Controllers\MarketplaceProductController::class, 'createOptions']);
    Route::post('/products/create/categories', [\App\Http\Controllers\MarketplaceProductController::class, 'createCategories']);
    Route::post('/products/create/attributes', [\App\Http\Controllers\MarketplaceProductController::class, 'createAttributes']);
    Route::post('/products/create/logistics', [\App\Http\Controllers\MarketplaceProductController::class, 'createLogistics']);
    Route::post('/products/create/images/upload', [\App\Http\Controllers\MarketplaceProductController::class, 'uploadCreateImages']);
    Route::post('/products/create/publish', [\App\Http\Controllers\MarketplaceProductController::class, 'publishCreate']);
    Route::get('/products/{product}/category-info', [\App\Http\Controllers\MarketplaceProductController::class, 'categoryInfo']);
    Route::get('/products/{product}/edit', [\App\Http\Controllers\MarketplaceProductController::class, 'edit']);
    Route::post('/products/sync', [\App\Http\Controllers\MarketplaceProductController::class, 'sync'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/products/auto-map', [\App\Http\Controllers\MarketplaceProductController::class, 'autoMap'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/products/{product}/stock', [\App\Http\Controllers\MarketplaceProductController::class, 'updateStock']);
    Route::post('/products/{product}/price', [\App\Http\Controllers\MarketplaceProductController::class, 'updatePrice'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/products/{product}/base-info', [\App\Http\Controllers\MarketplaceProductController::class, 'updateBaseInfo'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/products/{product}/images', [\App\Http\Controllers\MarketplaceProductController::class, 'updateImages'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/products/{product}/images/upload', [\App\Http\Controllers\MarketplaceProductController::class, 'uploadImages'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/products/{product}/unlist', [\App\Http\Controllers\MarketplaceProductController::class, 'toggleUnlist'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/products/{product}/sku', [\App\Http\Controllers\MarketplaceProductController::class, 'updateSku'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/products/{product}/model-sku', [\App\Http\Controllers\MarketplaceProductController::class, 'updateModelSku'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/products/{product}/orders', [\App\Http\Controllers\MarketplaceProductController::class, 'orders']);
    Route::get('/products/{product}/history', [\App\Http\Controllers\MarketplaceProductController::class, 'history']);
    Route::get('/products/{product}/change-logs', [\App\Http\Controllers\MarketplaceProductController::class, 'changeLogs']);

    // Promosi / Diskon
    Route::get('/promotions', [MarketplaceController::class, 'promotionsIndex']);
    Route::get('/promotions/summary', [MarketplaceController::class, 'promotionsSummaryData']);
    Route::get('/promotions/{store}/{discountId}', [MarketplaceController::class, 'promotionDetail']);
    Route::post('/promotions', [MarketplaceController::class, 'promotionCreate'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/promotions/{store}/{discountId}/update', [MarketplaceController::class, 'promotionUpdate'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/promotions/{store}/{discountId}/activate', [MarketplaceController::class, 'promotionActivate'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/promotions/{store}/{discountId}/deactivate', [MarketplaceController::class, 'promotionDeactivate'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/promotions/{store}/{discountId}/end', [MarketplaceController::class, 'promotionEnd'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/promotions/{store}/{discountId}/delete', [MarketplaceController::class, 'promotionDelete'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/promotions/{store}/{discountId}/delete-item', [MarketplaceController::class, 'promotionDeleteItem'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

    // Voucher Toko Shopee
    Route::get('/vouchers', [MarketplaceVouchersController::class, 'index']);
    Route::get('/vouchers/automations', [MarketplaceVouchersController::class, 'automations']);
    Route::post('/vouchers/automations', [MarketplaceVouchersController::class, 'storeAutomation'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/vouchers/automations/{automation}', [MarketplaceVouchersController::class, 'updateAutomation'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/vouchers/automations/{automation}/run', [MarketplaceVouchersController::class, 'runAutomation'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::delete('/vouchers/automations/{automation}', [MarketplaceVouchersController::class, 'destroyAutomation'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/vouchers/{store}/{voucherId}', [MarketplaceVouchersController::class, 'show']);
    Route::post('/vouchers', [MarketplaceVouchersController::class, 'store'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/vouchers/{store}/{voucherId}/update', [MarketplaceVouchersController::class, 'update'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/vouchers/{store}/{voucherId}/end', [MarketplaceVouchersController::class, 'end'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/vouchers/{store}/{voucherId}/delete', [MarketplaceVouchersController::class, 'destroy'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

    // Naikkan Produk (boost)
    $noCsrf = [\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class];
    Route::get('/boost/status', [\App\Http\Controllers\MarketplaceBoostController::class, 'status']);
    Route::post('/boost/now', [\App\Http\Controllers\MarketplaceBoostController::class, 'boostNow'])->withoutMiddleware($noCsrf);
    Route::get('/boost/logs', [\App\Http\Controllers\MarketplaceBoostController::class, 'logs']);
    // Jadwal jam-tetap
    Route::get('/boost/schedules', [\App\Http\Controllers\MarketplaceBoostController::class, 'schedules']);
    Route::post('/boost/schedules', [\App\Http\Controllers\MarketplaceBoostController::class, 'storeSchedule'])->withoutMiddleware($noCsrf);
    Route::post('/boost/schedules/{schedule}/toggle', [\App\Http\Controllers\MarketplaceBoostController::class, 'toggleSchedule'])->withoutMiddleware($noCsrf);
    Route::delete('/boost/schedules/{schedule}', [\App\Http\Controllers\MarketplaceBoostController::class, 'destroySchedule'])->withoutMiddleware($noCsrf);
    // Antrian rotasi (pool)
    Route::get('/boost/pool', [\App\Http\Controllers\MarketplaceBoostController::class, 'pool']);
    Route::post('/boost/pool', [\App\Http\Controllers\MarketplaceBoostController::class, 'storePool'])->withoutMiddleware($noCsrf);
    Route::post('/boost/pool/{poolItem}/toggle', [\App\Http\Controllers\MarketplaceBoostController::class, 'togglePool'])->withoutMiddleware($noCsrf);
    Route::delete('/boost/pool/{poolItem}', [\App\Http\Controllers\MarketplaceBoostController::class, 'destroyPool'])->withoutMiddleware($noCsrf);

    // Chat Marketplace
    Route::get('/chat/unread-count', [\App\Http\Controllers\MarketplaceChatController::class, 'unreadCount']);
    Route::get('/chat/test-shopee-chat', [\App\Http\Controllers\MarketplaceChatController::class, 'diagnoseChat']);
    Route::get('/chat/conversations', [\App\Http\Controllers\MarketplaceChatController::class, 'conversations']);
    Route::get('/chat/conversations/{conversation}/messages', [\App\Http\Controllers\MarketplaceChatController::class, 'messages']);
    Route::get('/chat/messages/{message}/raw', [\App\Http\Controllers\MarketplaceChatController::class, 'messageRaw']);
    Route::post('/chat/conversations/{conversation}/send', [\App\Http\Controllers\MarketplaceChatController::class, 'send'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/chat/conversations/{conversation}/read', [\App\Http\Controllers\MarketplaceChatController::class, 'markRead'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/chat/start-from-order', [\App\Http\Controllers\MarketplaceChatController::class, 'startFromOrder'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/sync-logs', [MarketplaceController::class, 'syncLogs']);
    Route::get('/sync-queue-logs/syncs', [\App\Http\Controllers\MarketplaceSyncQueueLogController::class, 'getSyncLogs']);
    Route::get('/sync-queue-logs/queues', [\App\Http\Controllers\MarketplaceSyncQueueLogController::class, 'getQueueStatus']);
    Route::get('/sync-queue-logs/streams', [\App\Http\Controllers\MarketplaceSyncQueueLogController::class, 'getStreamLogs']);
    Route::post('/sync-queue-logs/queues/retry-all', [\App\Http\Controllers\MarketplaceSyncQueueLogController::class, 'retryAllFailedJobs'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::delete('/sync-queue-logs/queues/flush-all', [\App\Http\Controllers\MarketplaceSyncQueueLogController::class, 'flushFailedJobs'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/sync-queue-logs/queues/{uuid}/retry', [\App\Http\Controllers\MarketplaceSyncQueueLogController::class, 'retryFailedJob'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::delete('/sync-queue-logs/queues/{uuid}', [\App\Http\Controllers\MarketplaceSyncQueueLogController::class, 'deleteFailedJob'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/settlements', [MarketplaceController::class, 'settlements']);
    Route::get('/stores/{store}/sync-settlements-progress', [MarketplaceController::class, 'syncSettlementsProgress']);
    Route::post('/stores/{store}/sync-income-details', [MarketplaceController::class, 'syncIncomeDetails']);
    Route::post('/settlements/purge', [MarketplaceController::class, 'purgeSettlements'])
        ->middleware('role:owner');
    Route::post('/stores/{store}/purge-marketplace-data', [MarketplaceController::class, 'purgeMarketplaceData'])
        ->middleware('role:owner');
    Route::post('/stores/{store}/sync-settlements', [MarketplaceController::class, 'syncSettlements']);
    Route::post('/stores/{store}/sync-settlements-background', [MarketplaceController::class, 'syncSettlementsBackground']);
    Route::post('/stores/{store}/sync-released-settlements', [MarketplaceController::class, 'syncReleasedSettlements']);
    Route::get('/order-profits', MarketplaceProfitOverviewController::class);

    // Returns Module
    Route::get('/returns/live', [\App\Http\Controllers\MarketplaceReturnController::class, 'live']);
    Route::get('/returns/stored', [\App\Http\Controllers\MarketplaceReturnController::class, 'storedRrc']);
    Route::post('/returns/sync-all', [\App\Http\Controllers\MarketplaceReturnController::class, 'syncAllReturns'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/stores/{store}/returns/list', [\App\Http\Controllers\MarketplaceReturnController::class, 'getReturnList']);
    Route::get('/returns/sync-status', [\App\Http\Controllers\MarketplaceReturnController::class, 'syncStatus']);
    Route::post('/stores/{store}/returns/sync', [\App\Http\Controllers\MarketplaceReturnController::class, 'syncReturns'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/stores/{store}/returns/{returnSn}/detail', [\App\Http\Controllers\MarketplaceReturnController::class, 'getReturnDetail']);
    Route::get('/stores/{store}/returns/{returnSn}/tracking', [\App\Http\Controllers\MarketplaceReturnController::class, 'getTracking']);
    Route::post('/stores/{store}/returns/{returnSn}/confirm', [\App\Http\Controllers\MarketplaceReturnController::class, 'confirmAndRestock'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

    // Pesanan Kilat (Booking) Module
    Route::get('/bookings/stored', [\App\Http\Controllers\MarketplaceBookingController::class, 'stored']);
    Route::post('/bookings/sync-all', [\App\Http\Controllers\MarketplaceBookingController::class, 'syncAll'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/stores/{store}/bookings/{bookingSn}/detail', [\App\Http\Controllers\MarketplaceBookingController::class, 'detail']);
    Route::get('/stores/{store}/bookings/{bookingSn}/tracking', [\App\Http\Controllers\MarketplaceBookingController::class, 'tracking']);
    Route::get('/stores/{store}/bookings/{bookingSn}/shipping-parameter', [\App\Http\Controllers\MarketplaceBookingController::class, 'shippingParameter']);
    Route::post('/stores/{store}/bookings/{bookingSn}/ship', [\App\Http\Controllers\MarketplaceBookingController::class, 'ship'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/stores/{store}/bookings/{bookingSn}/document', [\App\Http\Controllers\MarketplaceBookingController::class, 'printDocument']);
    Route::post('/documents/booking-bulk-print', [\App\Http\Controllers\MarketplaceBookingController::class, 'createBulkPrintJob'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/documents/booking-bulk-print/{uuid}', [\App\Http\Controllers\MarketplaceBookingController::class, 'downloadBulkPrintJob']);
    Route::get('/ads-analytics', [MarketplaceController::class, 'adsAnalytics']);
    Route::get('/stores/{store}/ads-balance', [MarketplaceController::class, 'adsBalance']);
    Route::get('/stores/{store}/ads-shop-performance', [MarketplaceController::class, 'adsShopPerformance']);
    Route::get('/ads-balance-all', [MarketplaceController::class, 'adsBalanceAll']);
    Route::get('/ads-balance-history', [MarketplaceController::class, 'adsBalanceHistory']);
    Route::get('/ads-daily', [MarketplaceController::class, 'adsDaily']);
    Route::post('/ads-daily/sync', [MarketplaceController::class, 'syncAdsDaily'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/ads-settings/save', [MarketplaceController::class, 'saveAdsSetting'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/stores/{store}/sync-ad-campaigns', [MarketplaceController::class, 'syncAdCampaigns'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/stores/{store}/debug-ad-api', [MarketplaceController::class, 'debugAdApi']); // TODO: hapus setelah debug
    Route::get('/issue-items', [MarketplaceController::class, 'issueItems']);
    Route::get('/issue-summary', [MarketplaceController::class, 'issueSummary']);
    Route::post('/remap-items', [MarketplaceController::class, 'remapOrderItems'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/sync-hpp', [MarketplaceController::class, 'syncHpp'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/auto-map-by-code/preview', [MarketplaceController::class, 'previewAutoMapByCode']);
    Route::post('/auto-map-by-code', [MarketplaceController::class, 'autoMapByCode'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/stores-summary', [MarketplaceController::class, 'storesSummary']);
    Route::get('/items/search', [MarketplaceController::class, 'searchInternalItems']);
    Route::get('/items/by-code', [MarketplaceController::class, 'itemByCode']);
    Route::patch('/order-items/{item}/fill-sku', [MarketplaceController::class, 'fillItemSku'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::patch('/order-items/{item}/map-sku', [MarketplaceController::class, 'mapItemSku'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::patch('/order-items/{item}/fill-hpp', [MarketplaceController::class, 'fillItemHpp'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/order-items/{item}/recalc-profit', [MarketplaceController::class, 'recalcItemProfit'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/order-items/bulk-map', [MarketplaceController::class, 'bulkMapSku'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::patch('/ad-campaigns/{campaign}/break-even', [MarketplaceController::class, 'updateCampaignBreakEven'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::patch('/settlements/{settlement}/ad-cost', [MarketplaceController::class, 'updateSettlementAdCost'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

    // ── Analisa Iklan: mapping item internal & grouping ───────────────────────
    Route::get('/ad-campaigns/{campaign}/detail', [MarketplaceController::class, 'campaignDetail']); // read-only GMV Max detail
    Route::patch('/ad-campaigns/{campaign}/map-item', [MarketplaceController::class, 'mapCampaignItem'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::patch('/ad-campaigns/{campaign}/group', [MarketplaceController::class, 'assignCampaignGroup'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/ad-groups', [MarketplaceController::class, 'storeAdGroup'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::patch('/ad-groups/{group}', [MarketplaceController::class, 'updateAdGroup'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

    Route::get('/warehouses', [MarketplaceController::class, 'warehouses']);
    Route::post('/stores', [MarketplaceController::class, 'storeStore'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::patch('/stores/{store}', [MarketplaceController::class, 'updateStore'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::delete('/stores/{store}', [MarketplaceController::class, 'deleteStore'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/stores/{store}/disconnect', [MarketplaceController::class, 'disconnectStore'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/stores/{store}/toggle-active', [MarketplaceController::class, 'toggleActive'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
});

// Fulfillment API
Route::middleware(['auth', 'access:marketplace'])->prefix('api/fulfillments')->group(function () {
    Route::get('/', [FulfillmentController::class, 'index']);
    Route::get('/batch-stats', [FulfillmentController::class, 'batchStats']);
    Route::post('/create-draft', [FulfillmentController::class, 'createDraft'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/scan', [FulfillmentController::class, 'scanOrder'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/remap-all', [FulfillmentController::class, 'remapAll'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    // Picking workflow
    Route::get('/picking-queue', [FulfillmentController::class, 'pickingQueue']);
    Route::post('/start-picking', [FulfillmentController::class, 'startPicking'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/{fulfillment}', [FulfillmentController::class, 'show']);
    Route::patch('/{fulfillment}/lines/{line}', [FulfillmentController::class, 'updateLine'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/confirm', [FulfillmentController::class, 'confirm'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/refresh-stock', [FulfillmentController::class, 'refreshStock'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/mark-packed', [FulfillmentController::class, 'markPacked'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/unpack', [FulfillmentController::class, 'unpack'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/lines/{line}/toggle-picked', [FulfillmentController::class, 'toggleLinePicked'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/lines/{line}/flag-problem', [FulfillmentController::class, 'flagLineProblem'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/lines/{line}/resolve-problem', [FulfillmentController::class, 'resolveLineProblem'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/complete-picking', [FulfillmentController::class, 'completePicking'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/lines/{line}/substitute', [FulfillmentController::class, 'substituteItem'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/lines/{line}/split', [FulfillmentController::class, 'splitLine'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/lines/{line}/restore-split', [FulfillmentController::class, 'restoreSplitLine'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/batch-confirm', [FulfillmentController::class, 'batchConfirm'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/pack', [FulfillmentController::class, 'packOrder'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/{fulfillment}/confirm-packed', [FulfillmentController::class, 'confirmPacked'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/{fulfillment}/audit-logs', [FulfillmentController::class, 'auditLogs']);
});

// Dev/Owner Tools (Restricted to Owner, available in all environments)
$noCsrf = [\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class];
Route::middleware(['auth', 'role:owner'])->group(function () use ($noCsrf) {
    Route::post('/api/dev/fresh-orders', [MarketplaceSystemController::class, 'devFreshOrders'])->withoutMiddleware($noCsrf);
    Route::post('/api/dev/seed-orders', [MarketplaceSystemController::class, 'devSeedOrders'])->withoutMiddleware($noCsrf);
    Route::post('/api/dev/reset-fulfillments', [MarketplaceSystemController::class, 'devResetFulfillments'])->withoutMiddleware($noCsrf);
    Route::post('/api/dev/run-audit', [\App\Http\Controllers\DashboardController::class, 'devRunAudit'])->withoutMiddleware($noCsrf);
    Route::get('/api/dev/next-order', [MarketplaceController::class, 'devNextOrder']);
    Route::get('/api/dev/stats', [MarketplaceController::class, 'devStats']);
});

// SKU Mapping API
Route::middleware(['auth', 'access:marketplace'])->prefix('api/sku-mappings')->group(function () {
    Route::get('/', [SkuMappingController::class, 'index']);
    Route::post('/', [SkuMappingController::class, 'store'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::put('/{skuMapping}', [SkuMappingController::class, 'update'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::patch('/{skuMapping}', [SkuMappingController::class, 'update'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::delete('/{skuMapping}', [SkuMappingController::class, 'destroy'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/search-items', [SkuMappingController::class, 'searchItems']);
    Route::get('/unmapped-skus', [SkuMappingController::class, 'unmappedSkus']);
    Route::get('/categories', [SkuMappingController::class, 'categories']);
    Route::post('/quick-create-category', [SkuMappingController::class, 'quickCreateCategory'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::post('/quick-create-item', [SkuMappingController::class, 'quickCreateItem'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
});

if (app()->environment(['local', 'testing'])) {
    Route::post('/dev/dummy/bulk-print', [\App\Http\Controllers\Dev\DummyBulkPrintController::class, 'createBulkPrintJob'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
}

// API endpoint for tracking
Route::post('activity-logs', [App\Http\Controllers\Owner\ActivityLogController::class, 'store'])->name('activity-logs.store')->middleware('auth')->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
Route::post('/api/marketplace/sync-finance-all', function (\Illuminate\Http\Request $request) {
    // Dedupe: jangan membuat antrean kedua ketika run masih queued/processing.
    $active = \App\Models\MarketplaceFinanceSyncRun::whereIn('status', ['queued', 'processing'])
        ->where(function ($q) {
            $q->where('started_at', '>=', now()->subMinutes(15))
                ->orWhere(function ($queued) {
                    $queued->whereNull('started_at')
                        ->where('created_at', '>=', now()->subMinutes(15));
                });
        })
        ->exists();
    if ($active) {
        return response()->json(['status' => 'busy', 'message' => 'Sync finance masih berjalan — tunggu sampai selesai.'], 409);
    }

    // Rentang: days (1-183 hari) ATAU months (1/3/6). Mode: missing = cek DB
    // dulu, ambil yang belum ada saja; full = tarik ulang semua.
    $days = $request->filled('days') ? max(1, min(183, (int) $request->input('days'))) : null;
    $months = (int) $request->input('months', 1);
    if (! in_array($months, [1, 3, 6], true)) {
        $months = 1;
    }
    $mode = $request->input('mode') === 'full' ? 'full' : 'missing';

    $label = $days !== null ? "{$days} hr" : "{$months} bln";
    $trigger = "manual {$label}".($mode === 'missing' ? ' · cek dulu' : ' · full');

    /*
    | Pre-check untuk rentang pendek (≤ 2 bulan) mode "cek dulu": kalau tidak
    | ada satu pun order COMPLETED di rentang itu yang settlement-nya masih
    | bolong / pending lewat cooldown, TIDAK usah antre job background sama
    | sekali — langsung jawab "sudah lengkap". Kriteria bolong = persis
    | eligibility syncSettlements (cooldown 60 mnt, ikut
    | MarketplaceSyncService::PENDING_SETTLEMENT_REFRESH_COOLDOWN_MINUTES).
    */
    $rangeDays = $days ?? ($months * 31);
    if ($mode === 'missing' && $rangeDays <= 62) {
        $from = now()->subDays($rangeDays - 1)->startOfDay();
        $cooldown = now()->subMinutes(60);

        $needsSync = \App\Models\MarketplaceOrder::query()
            ->where('order_status', 'COMPLETED')
            ->whereNull('settlement_sync_error_code')
            ->where('ordered_at', '>=', $from)
            ->where(function ($q) use ($cooldown) {
                $q->whereNotExists(function ($s) {
                    $s->select(\Illuminate\Support\Facades\DB::raw(1))
                        ->from('marketplace_order_settlements')
                        ->whereColumn('marketplace_order_settlements.channel_order_id', 'marketplace_orders.channel_order_id')
                        ->whereColumn('marketplace_order_settlements.store_id', 'marketplace_orders.store_id');
                })->orWhereExists(function ($s) use ($cooldown) {
                    $s->select(\Illuminate\Support\Facades\DB::raw(1))
                        ->from('marketplace_order_settlements')
                        ->whereColumn('marketplace_order_settlements.channel_order_id', 'marketplace_orders.channel_order_id')
                        ->whereColumn('marketplace_order_settlements.store_id', 'marketplace_orders.store_id')
                        ->whereNull('marketplace_order_settlements.settlement_time')
                        ->where('marketplace_order_settlements.synced_at', '<=', $cooldown);
                });
            })
            ->exists();

        if (! $needsSync) {
            return response()->json([
                'status' => 'no_change',
                'message' => "Data {$label} sudah lengkap — tidak ada yang perlu di-sync.",
            ]);
        }
    }

    $run = \App\Models\MarketplaceFinanceSyncRun::create([
        'trigger' => $trigger,
        'status' => 'queued',
    ]);

    try {
        \App\Jobs\SyncFinanceJob::dispatch($trigger, $months, $days, $mode, $run->id);
    } catch (\Throwable $e) {
        $run->update([
            'status' => 'error',
            'error_message' => substr($e->getMessage(), 0, 1000),
            'finished_at' => now(),
        ]);
        throw $e;
    }

    return response()->json([
        'status' => 'queued',
        'message' => "Sync finance {$label} (".($mode === 'missing' ? 'hanya yang belum ada' : 'tarik ulang semua').') masuk antrean.',
        'run_id' => $run->id,
        'days' => $days,
        'months' => $months,
        'mode' => $mode,
    ]);
})->middleware(['auth', 'access:marketplace']) // tanpa ini endpoint bisa dipicu siapa pun (URL ngrok publik!)
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

Route::get('/api/marketplace/sync-finance-status', function () {
    // Run yang masih berjalan: baca tail file log live per-run supaya detail
    // progres tampil di UI secara real-time, tidak menunggu selesai.
    $liveTail = function (int $runId): ?string {
        $p = storage_path("logs/sync-finance-run-{$runId}.log");
        if (! is_file($p)) {
            return null;
        }
        $c = @file_get_contents($p);

        return $c !== false && $c !== '' ? mb_substr($c, -4000) : null;
    };

    $runs = \App\Models\MarketplaceFinanceSyncRun::orderByDesc('id')->limit(15)->get()
        ->map(fn ($r) => [
            'id' => $r->id,
            'trigger' => $r->trigger,
            'status' => $r->status,
            'error' => $r->error_message,
            'started_at' => optional($r->started_at)->format('d/m H:i:s'),
            'finished_at' => optional($r->finished_at)->format('d/m H:i:s'),
            'duration' => ($r->started_at && $r->finished_at) ? abs($r->finished_at->diffInSeconds($r->started_at)) : null,
            'output' => $r->status === 'processing'
                ? ($liveTail($r->id) ?? ($r->output ? mb_substr($r->output, -4000) : null))
                : ($r->output ? mb_substr($r->output, -4000) : $liveTail($r->id)),
        ]);

    return response()->json(['runs' => $runs, 'server_time' => now()->format('H:i:s')]);
})->middleware(['auth', 'access:marketplace']);
