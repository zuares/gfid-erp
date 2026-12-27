<?php

use App\Http\Controllers\Master\CustomerController;
use App\Http\Controllers\Master\ContactController;
use App\Http\Controllers\Master\EmployeeController;
use App\Http\Controllers\Master\ItemBomController;
use App\Http\Controllers\Master\ItemCategoryController;
use App\Http\Controllers\Master\ItemController;
use App\Http\Controllers\Master\SupplierBankAccountController;
use App\Http\Controllers\Master\SupplierController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'master.items'])->group(function () {

    Route::prefix('master')->name('master.')->group(function () {

        /*
        |--------------------------------------------------------------------------
        | MASTER ITEMS
        |--------------------------------------------------------------------------
        | Admin dapat mengelola item tanpa otomatis membuka seluruh Master Data.
        | Endpoint quick supplier/category tetap tersedia karena dipakai oleh form item.
        */
        Route::get('items/meta', [ItemController::class, 'meta'])
            ->name('items.meta');

        Route::get('items/code-suggestions', [ItemController::class, 'codeSuggestions'])
            ->name('items.code_suggestions');

        Route::post('items/quick-suppliers', [SupplierController::class, 'quickStore'])
            ->name('items.quick_suppliers.store');

        Route::post('items/quick-categories', [ItemCategoryController::class, 'quickStore'])
            ->name('items.quick_categories.store');

        Route::post('items/quick-type-options', [ItemController::class, 'quickStoreTypeOption'])
            ->name('items.quick_type_options.store');

        Route::post('items/quick-purchase-treatments', [ItemController::class, 'quickStorePurchaseTreatment'])
            ->name('items.quick_purchase_treatments.store');

        Route::post('items/quick-expense-accounts', [ItemController::class, 'quickStoreExpenseAccount'])
            ->name('items.quick_expense_accounts.store');

        Route::get('items/suggest', [SupplierController::class, 'suggestItems'])
            ->name('items.suggest');

        Route::get('items/bulk-update', [ItemController::class, 'bulkUpdateForm'])
            ->name('items.bulk_update_form');

        Route::post('items/bulk-update', [ItemController::class, 'bulkUpdate'])
            ->name('items.bulk_update');

        Route::patch('items/{item}/update-expense-account', [ItemController::class, 'updateExpenseAccount'])
            ->name('items.update_expense_account');

        Route::resource('items', ItemController::class);

        Route::get('items/{item}/hpp-temp', [ItemController::class, 'editHppTemp'])
            ->name('items.hpp_temp.edit');
        Route::post('items/{item}/hpp-temp', [ItemController::class, 'storeHppTemp'])
            ->name('items.hpp_temp.store');
    });
});

Route::middleware(['web', 'auth', 'access:master'])->group(function () {

    Route::prefix('master')->name('master.')->group(function () {

        /*
        |--------------------------------------------------------------------------
        | KATEGORI ITEM (CRUD halaman terpisah)
        |--------------------------------------------------------------------------
         */
        Route::resource('item-categories', ItemCategoryController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->parameters(['item-categories' => 'item_category'])
            ->names('item_categories');

        /*
        |--------------------------------------------------------------------------
        | CUSTOMERS
        |--------------------------------------------------------------------------
         */
        Route::resource('customers', CustomerController::class)->except(['show']);

        Route::get('contacts', [ContactController::class, 'index'])->name('contacts.index');

        /*
        |--------------------------------------------------------------------------
        | EMPLOYEES (owner only)
        |--------------------------------------------------------------------------
         */
        Route::resource('employees', EmployeeController::class)
            ->except(['show'])
            ->middleware('role:owner');

        /*
        |--------------------------------------------------------------------------
        | SUPPLIERS + MAPPING
        |--------------------------------------------------------------------------
         */
        Route::post('suppliers/quick-store', [SupplierController::class, 'quickStore'])
            ->name('suppliers.quick_store');
        Route::resource('suppliers', SupplierController::class);

        // ✅ Mapping endpoints (AJAX)
        Route::get('suppliers/{supplier}/items', [SupplierController::class, 'itemsJson'])
            ->name('suppliers.items.json');

        Route::post('suppliers/{supplier}/items', [SupplierController::class, 'attachItem'])
            ->name('suppliers.items.attach');

        Route::put('suppliers/{supplier}/items/{item}', [SupplierController::class, 'updateItem'])
            ->name('suppliers.items.update');

        Route::delete('suppliers/{supplier}/items/{item}', [SupplierController::class, 'detachItem'])
            ->name('suppliers.items.detach');

        Route::post('suppliers/{supplier}/items/bulk', [SupplierController::class, 'bulkAttach'])
            ->name('suppliers.items.bulk');

        // Bank accounts (AJAX)
        Route::get('suppliers/{supplier}/bank-accounts', [SupplierBankAccountController::class, 'index'])
            ->name('suppliers.bank_accounts.index');
        Route::post('suppliers/{supplier}/bank-accounts', [SupplierBankAccountController::class, 'store'])
            ->name('suppliers.bank_accounts.store');
        Route::delete('suppliers/{supplier}/bank-accounts/{bankAccount}', [SupplierBankAccountController::class, 'destroy'])
            ->name('suppliers.bank_accounts.destroy');

        /*
        |--------------------------------------------------------------------------
        | BOM SKU (Item BOM)
        |--------------------------------------------------------------------------
         */
        Route::get('item-boms', [ItemBomController::class, 'index'])
            ->name('item_boms.index');

        Route::get('item-boms/api', [ItemBomController::class, 'apiIndex'])
            ->name('item_boms.api');

        Route::get('item-boms/bulk-update', [ItemBomController::class, 'bulkUpdateForm'])
            ->name('item_boms.bulk_update_form');

        Route::post('item-boms/bulk-update', [ItemBomController::class, 'bulkUpdate'])
            ->name('item_boms.bulk_update');

        Route::get('item-boms/create', [ItemBomController::class, 'create'])
            ->name('item_boms.create');

        Route::post('item-boms', [ItemBomController::class, 'store'])
            ->name('item_boms.store');

        Route::get('item-boms/{bom}/edit', [ItemBomController::class, 'edit'])
            ->name('item_boms.edit');

        Route::put('item-boms/{bom}', [ItemBomController::class, 'update'])
            ->name('item_boms.update');

        Route::delete('item-boms/{bom}', [ItemBomController::class, 'destroy'])
            ->name('item_boms.destroy');

        // Quick update satu BOM line dari form cutting job (AJAX)
        Route::patch('item-boms/{bom}/quick-line', [ItemBomController::class, 'quickUpdateLine'])
            ->name('item_boms.quick_line');

        // AJAX search select2
        Route::get('item-boms/ajax/items', [ItemBomController::class, 'ajaxItems'])
            ->name('item_boms.ajax_items');

        // CSV
        Route::get('item-boms/import', [ItemBomController::class, 'importForm'])
            ->name('item_boms.import_form');

        Route::post('item-boms/import', [ItemBomController::class, 'import'])
            ->name('item_boms.import');

        Route::get('item-boms/template.csv', [ItemBomController::class, 'downloadTemplate'])
            ->name('item_boms.download_template');

        // Duplicate
        Route::get('item-boms/duplicate', [ItemBomController::class, 'duplicateForm'])
            ->name('item_boms.duplicate_form');

        Route::post('item-boms/duplicate', [ItemBomController::class, 'duplicate'])
            ->name('item_boms.duplicate');

        Route::get('item-boms/{bom}', [ItemBomController::class, 'show'])
            ->name('item_boms.show');

    });

});
