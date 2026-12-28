<?php

use App\Http\Controllers\Sales\ShipmentController;
use App\Http\Controllers\Sales\ShipmentDeletionApprovalController;
use App\Http\Controllers\Sales\ShipmentReturnController;
use App\Http\Controllers\Sales\OrderPickupController;
use App\Models\Shipment;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'access:sales'])
    ->prefix('sales')
    ->as('sales.')
    ->group(function () {

        Route::prefix('order-pickups')->as('order_pickups.')
            ->controller(OrderPickupController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/create', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{pickup}', 'show')->name('show');
                Route::get('/{pickup}/proof', 'proof')->name('proof');
                Route::post('/{pickup}/scans', 'scan')->name('scans.store');
                Route::delete('/{pickup}/scans/{package}', 'destroyPackage')->name('scans.destroy');
                Route::post('/{pickup}/dispatch', 'dispatch')->name('dispatch');
                Route::post('/{pickup}/scans/{package}/exception', 'markException')->name('scans.exception');
                Route::post('/{pickup}/scans/{package}/restore', 'restorePackage')->name('scans.restore');
                Route::post('/{pickup}/handover', 'handover')->name('handover');
            });

        /**
         * =========================
         *  SHIPMENTS
         * =========================
         */
        Route::get('shipments/deletion-requests', [ShipmentDeletionApprovalController::class, 'index'])
            ->name('shipments.deletion_requests.index')
            ->middleware('role:owner');
        Route::post('shipments/deletion-requests/{deletionRequest}/approve', [ShipmentDeletionApprovalController::class, 'approve'])
            ->name('shipments.deletion_requests.approve')
            ->middleware('role:owner');
        Route::post('shipments/deletion-requests/{deletionRequest}/reject', [ShipmentDeletionApprovalController::class, 'reject'])
            ->name('shipments.deletion_requests.reject')
            ->middleware('role:owner');

        Route::prefix('shipments')
            ->as('shipments.')
            ->controller(ShipmentController::class)
            ->group(function () {

                // ⚠️ Penting: harus sebelum {shipment}
                Route::get('report', 'report')->name('report');
                Route::get('invoice-lookup', 'invoiceLookup')->name('invoice_lookup');

                Route::get('/', 'index')->name('index');
                Route::get('create', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::post('dev-fresh', 'devFreshShipments')
                    ->name('dev_fresh')
                    ->middleware('role:owner');

                Route::get('{shipment}', 'show')->name('show');
                Route::get('{shipment}/scan-order', 'editOrderFirst')->name('scan_order');
                Route::get('{shipment}/cancel', 'cancelForm')
                    ->name('cancel_form')
                    ->middleware('role:owner');
                Route::get('{shipment}/edit', 'edit')->name('edit');
                Route::delete('{shipment}', 'destroy')->name('destroy');

                Route::post('{shipment}/clear-lines', 'clearLines')->name('clear_lines');
                Route::get('{shipment}/scan-lookup', 'scanLookup')->name('scan_lookup');
                Route::post('{shipment}/scan-order', 'scanOrder')->name('scan_order_store');
                Route::post('{shipment}/order-scans/delete', 'deleteOrderScan')
                    ->name('delete_order_scan');
                Route::post('{shipment}/scan-item', 'scanItem')->name('scan_item');

                Route::post('{shipment}/submit', 'submit')->name('submit');
                Route::post('{shipment}/wave/post', 'postWave')->name('wave_post');
                Route::post('{shipment}/daily/close', 'closeDailyShipment')->name('daily_close');
                Route::post('{shipment}/post', 'post')->name('post');
                Route::post('{shipment}/sync-scans', 'syncScans')->name('sync_scans');

                Route::get('{shipment}/export-lines', 'exportLines')->name('export_lines');
                Route::post('{shipment}/import-lines', 'importLines')->name('import_lines');
                Route::post('{shipment}/import-preview', 'importPreview')->name('import_preview');
                Route::get('/{shipment}/reconcile', [ShipmentController::class, 'reconcile'])
                    ->name('reconcile');

                // Rekonsiliasi manual disembunyikan sementara. Link lama tetap
                // aman dan dibawa ke halaman cek shipment biasa.
                Route::get('/{shipment}/rekon', fn (\App\Models\Shipment $shipment) => redirect()
                    ->route('sales.shipments.confirm_orders', $shipment))
                    ->name('rekon');
                Route::get('/{shipment}/confirm', 'confirmOrders')->name('confirm_orders');
                // Endpoint lama dibiarkan untuk kompatibilitas data/scan yang
                // masih dipakai halaman pembuatan shipment lama; tidak ada UI
                // operator yang mengarah ke editor rekonsiliasi.
                Route::post('/{shipment}/rekon/match', 'rekonMatch')->name('rekon_match');
                Route::post('/{shipment}/rekon/auto-link', 'autoLinkShipmentScans')->name('rekon_auto_link');
                Route::post('/{shipment}/rekon/apply', 'rekonApply')->name('rekon_apply');
                Route::put('/{shipment}/rekon-scan/{orderNo}', 'updateRekonScan')->name('rekon_update_scan');
                Route::delete('/{shipment}/rekon-scan/{orderNo}', 'deleteRekonScan')->name('rekon_delete_scan');
                Route::post('/{shipment}/rekon-scan/{orderNo}/link', 'linkRekonScan')->name('rekon_link_scan');
                Route::delete('/{shipment}/rekon-reset', 'resetRekonScans')->name('rekon_reset_scans');

                Route::post('{shipment}/cancel', 'cancelPosted')
                    ->name('cancel')
                    ->middleware('role:owner');
            });

        // Lines tetap dipisah karena parameternya langsung {line}
        Route::patch('shipments/lines/{line}', [ShipmentController::class, 'updateLineQty'])
            ->name('shipments.update_line_qty');

        Route::delete('shipments/lines/{line}', [ShipmentController::class, 'destroyLine'])
            ->name('shipments.destroy_line');

        /**
         * =========================
         *  SHIPMENT RETURNS
         * =========================
         */
        Route::prefix('shipment-returns')
            ->as('shipment_returns.')
            ->controller(ShipmentReturnController::class)
            ->group(function () {

                Route::get('/', 'index')->name('index');
                Route::get('create', 'create')->name('create');
                Route::post('/', 'store')->name('store');

                Route::post('{shipmentReturn}/scan-order', 'scanOrder')->name('scan_order');
                Route::patch('{shipmentReturn}/order-scans/{orderScan}/empty-item-reason', 'updateEmptyItemReason')->name('empty_item_reason');
                Route::get('{shipmentReturn}/scan-lookup', 'scanLookup')->name('scan_lookup');
                Route::get('{shipmentReturn}/review-preview', 'reviewPreview')->name('review_preview');
                Route::get('{shipmentReturn}/scan-items', 'editItemFirst')->name('scan_items');
                Route::get('{shipmentReturn}/edit', 'edit')->name('edit');

                // ✅ Cetak barcode (qty label default = qty retur, bisa disesuaikan)
                Route::get('{shipmentReturn}/barcode', 'barcode')->name('barcode');
                Route::get('{shipmentReturn}/barcode-print', [\App\Http\Controllers\Inventory\BarcodeLabelController::class, 'print'])
                    ->name('barcode_print');

                Route::get('{shipmentReturn}', 'show')->name('show');

                Route::post('{shipmentReturn}/orders/bulk', 'bulkOrders')->name('bulk_orders');
                Route::post('{shipmentReturn}/orders/clear', 'clearOrders')->name('clear_orders');
                Route::post('{shipmentReturn}/scan-item', 'scanItem')->name('scan_item');
                Route::post('{shipmentReturn}/submit', 'submit')->name('submit');
                Route::post('{shipmentReturn}/receive', 'receive')->name('receive');
                Route::patch('{shipmentReturn}/lines/{line}/profit-disposition', 'reviewProfitDisposition')->name('profit_disposition');
                Route::post('{shipmentReturn}/cancel', 'cancel')->name('cancel');
                Route::post('{shipmentReturn}/post', 'post')->name('post');
                Route::post('{shipmentReturn}/sync-scans', 'syncScans')->name('sync_scans');
            });

        Route::patch('shipment-return-lines/{line}', [ShipmentReturnController::class, 'updateLineQty'])
            ->name('shipment_returns.update_line_qty');

        /**
         * =========================
         *  MANUAL SHIPMENT LABEL
         * =========================
         */
        Route::get('manual-shipment', [ShipmentController::class, 'manualShipment'])
            ->name('shipments.manual');
        Route::post('manual-shipment', [ShipmentController::class, 'manualShipmentStore'])
            ->name('shipments.manual.store');
        Route::post('manual-shipment/{shipment}/post', [ShipmentController::class, 'manualShipmentPost'])
            ->name('shipments.manual.post');
        Route::delete('manual-shipment/{shipment}', [ShipmentController::class, 'manualShipmentDestroy'])
            ->name('shipments.manual.destroy');

        // AJAX: lookup shipment by code (for return create form)
        Route::get('api/shipments/lookup', function (\Illuminate\Http\Request $req) {
            $code = strtoupper(trim($req->query('code', '')));
            if (! $code) {
                return response()->json(null);
            }

            $shipment = Shipment::with('store:id,code,name')
                ->where('code', $code)
                ->first(['id', 'code', 'store_id', 'date']);

            if (! $shipment) {
                return response()->json(null);
            }

            return response()->json([
                'id' => $shipment->id,
                'code' => $shipment->code,
                'store_id' => $shipment->store_id,
                'store_code' => $shipment->store?->code,
                'store_name' => $shipment->store?->name,
            ]);
        })->name('api.shipments.lookup');
    });
