<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\BankReconciliationController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\CashClosingController;
use App\Http\Controllers\Api\CatalogImportController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DayEndController;
use App\Http\Controllers\Api\DealController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\DiscountRequestController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\FixedAssetController;
use App\Http\Controllers\Api\GrnController;
use App\Http\Controllers\Api\HeldBillController;
use App\Http\Controllers\Api\JournalController;
use App\Http\Controllers\Api\LabelController;
use App\Http\Controllers\Api\LookupController;
use App\Http\Controllers\Api\PosController;
use App\Http\Controllers\Api\PriceListController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\PurchaseOrderController;
use App\Http\Controllers\Api\PurchaseReturnController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ReturnRequestController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\SettlementController;
use App\Http\Controllers\Api\SetupController;
use App\Http\Controllers\Api\StockAdjustmentController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\StockCountController;
use App\Http\Controllers\Api\StockImportController;
use App\Http\Controllers\Api\StockMoveController;
use App\Http\Controllers\Api\SupplierAccountController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\SupplierPayablesController;
use App\Http\Controllers\Api\TodoController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VoidRequestController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
 * Everything is under /api/v1. `permission:a|b` = any of; super-admins pass every check.
 * `branch` = works inside the branch sent in X-Branch-Id (see EnsureBranchAccess).
 */

Route::middleware('throttle:auth')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/refresh', [AuthController::class, 'refresh']);
});

/** Android app update info (the `android` setting). @unauthenticated */
Route::get('/app/android', [DeviceController::class, 'appInfo'])->middleware('throttle:60,1');

/** Docker healthcheck: app + database. @unauthenticated */
Route::get('/health', function () {
    DB::select('select 1');

    return ['status' => 'ok'];
});

Route::middleware('auth:api')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::put('/auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:auth');
    Route::get('/auth/sessions', [AuthController::class, 'sessions']);
    Route::delete('/auth/sessions/{id}', [AuthController::class, 'revokeSession']);

    // Android devices
    Route::get('/devices', [DeviceController::class, 'index'])->middleware('permission:devices:manage');
    Route::put('/devices/{device}', [DeviceController::class, 'update'])->middleware('permission:devices:manage');

    // Staff
    Route::get('/users', [UserController::class, 'index'])->middleware('permission:users:view');
    Route::get('/users/{user}', [UserController::class, 'show'])->middleware('permission:users:view');
    Route::post('/users', [UserController::class, 'store'])->middleware('permission:users:create');
    Route::put('/users/{user}', [UserController::class, 'update'])->middleware('permission:users:edit');
    Route::put('/users/{user}/password', [UserController::class, 'resetPassword'])->middleware('permission:users:edit');
    Route::get('/users/{user}/sessions', [UserController::class, 'sessions'])->middleware('permission:sessions:manage');
    Route::delete('/users/{user}/sessions', [UserController::class, 'revokeSessions'])->middleware('permission:sessions:manage');

    // Roles & permissions
    Route::get('/roles', [RoleController::class, 'index'])->middleware('permission:roles:manage|users:create|users:edit');
    Route::get('/permissions', [RoleController::class, 'permissions'])->middleware('permission:roles:manage');
    Route::post('/roles', [RoleController::class, 'store'])->middleware('permission:roles:manage');
    Route::put('/roles/{role}', [RoleController::class, 'update'])->middleware('permission:roles:manage');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->middleware('permission:roles:manage');

    // Branches
    Route::get('/branches', [BranchController::class, 'index']);
    Route::get('/branches/current', [BranchController::class, 'current'])->middleware('branch');
    Route::get('/branches/{branch}', [BranchController::class, 'show'])->middleware('permission:branches:manage');
    Route::post('/branches', [BranchController::class, 'store'])->middleware('permission:branches:manage');
    Route::put('/branches/{branch}', [BranchController::class, 'update'])->middleware('permission:branches:manage');

    // Catalogue: generics, manufacturers, categories (one controller, `lookup` = table)
    foreach (['generics', 'manufacturers', 'categories'] as $lookup) {
        Route::get("/{$lookup}", [LookupController::class, 'index'])->defaults('lookup', $lookup)->middleware('permission:products:view');
        Route::post("/{$lookup}", [LookupController::class, 'store'])->defaults('lookup', $lookup)->middleware('permission:products:edit');
        Route::put("/{$lookup}/{id}", [LookupController::class, 'update'])->defaults('lookup', $lookup)->whereNumber('id')->middleware('permission:products:edit');
    }

    // Products, units, barcodes
    Route::get('/products', [ProductController::class, 'index'])->middleware('permission:products:view');
    Route::get('/products/lookup', [ProductController::class, 'lookup'])->middleware('permission:products:view');
    Route::get('/products/{product}', [ProductController::class, 'show'])->middleware('permission:products:view');
    Route::post('/products', [ProductController::class, 'store'])->middleware('permission:products:edit');
    Route::put('/products/{product}', [ProductController::class, 'update'])->middleware('permission:products:edit');
    Route::post('/barcodes/generate', [ProductController::class, 'generateBarcodes'])->middleware('permission:products:edit');
    Route::get('/labels', [LabelController::class, 'index'])->middleware(['permission:products:view', 'branch']);
    Route::get('/labels/batches', [LabelController::class, 'batches'])->middleware(['permission:products:view', 'branch']);
    Route::get('/labels/racks', [LabelController::class, 'racks'])->middleware(['permission:products:view', 'branch']);

    // Distributor list import
    Route::post('/catalog-import/preview', [CatalogImportController::class, 'preview'])->middleware('permission:catalog:import');
    Route::post('/catalog-import/commit', [CatalogImportController::class, 'commit'])->middleware('permission:catalog:import');

    // Price lists
    // Backup & restore (whole database)
    Route::get('/backups', [BackupController::class, 'index'])->middleware('permission:backups:manage');
    Route::get('/backups/download', [BackupController::class, 'download'])->middleware('permission:backups:manage');
    Route::get('/backups/{name}', [BackupController::class, 'show'])->middleware('permission:backups:manage');
    Route::post('/backups/restore', [BackupController::class, 'restore']);

    Route::get('/deals', [DealController::class, 'index'])->middleware('permission:products:view|deals:manage');
    Route::post('/deals', [DealController::class, 'store'])->middleware('permission:deals:manage');
    Route::put('/deals/{deal}', [DealController::class, 'update'])->middleware('permission:deals:manage');
    Route::delete('/deals/{deal}', [DealController::class, 'destroy'])->middleware('permission:deals:manage');
    Route::get('/price-lists', [PriceListController::class, 'index'])->middleware('permission:products:view');
    Route::post('/price-lists', [PriceListController::class, 'store'])->middleware('permission:prices:edit');
    Route::put('/price-lists/{priceList}', [PriceListController::class, 'update'])->middleware('permission:prices:edit');
    Route::get('/price-lists/{priceList}/items', [PriceListController::class, 'items'])->middleware('permission:products:view');
    Route::put('/price-lists/{priceList}/items', [PriceListController::class, 'updateItems'])->middleware('permission:prices:edit');
    Route::get('/prices/resolve', [PriceListController::class, 'resolve'])->middleware(['permission:products:view', 'branch']);

    // Stock — everything here works in the branch sent in X-Branch-Id
    Route::middleware('branch')->group(function () {
        Route::get('/stock', [StockController::class, 'index'])->middleware('permission:stock:view');
        Route::get('/todo', [TodoController::class, 'index']); // Home checklist: each item checks its own permission
        Route::get('/stock/alerts', [StockController::class, 'alerts'])->middleware('permission:stock:view');
        Route::get('/stock/expiry', [StockController::class, 'expiry'])->middleware('permission:stock:view');
        Route::get('/stock/count-sheet', [StockCountController::class, 'sheet'])->middleware('permission:stock:view');
        Route::post('/stock/counts', [StockCountController::class, 'store'])->middleware('permission:stock:adjust');
        Route::get('/stock/refill', [StockMoveController::class, 'refill'])->middleware('permission:stock:view');
        Route::post('/stock/moves', [StockMoveController::class, 'store'])->middleware('permission:stock:adjust');
        Route::get('/stock/movements', [StockController::class, 'movements'])->middleware('permission:stock:view');
        Route::get('/stock/check', [StockController::class, 'check'])->middleware('permission:products:view');
        Route::put('/stock/levels', [StockController::class, 'updateLevels'])->middleware('permission:stock:levels');
        Route::get('/stock/products/{product}', [StockController::class, 'show'])->middleware('permission:stock:view');

        Route::get('/stock/adjustments', [StockAdjustmentController::class, 'index'])->middleware('permission:stock:view');
        Route::post('/stock/adjustments', [StockAdjustmentController::class, 'store'])->middleware('permission:stock:adjust');
        Route::post('/stock/write-offs', [StockAdjustmentController::class, 'writeOff'])->middleware('permission:stock:adjust');

        Route::middleware('permission:stock:opening-import')->group(function () {
            Route::get('/stock-imports', [StockImportController::class, 'index']);
            Route::post('/stock-imports', [StockImportController::class, 'store']);
            Route::put('/stock-imports/lock', [StockImportController::class, 'lock'])->middleware('permission:settings:edit');
            Route::get('/stock-imports/{stockImport}', [StockImportController::class, 'show']);
            Route::delete('/stock-imports/{stockImport}', [StockImportController::class, 'destroy']);
            Route::post('/stock-imports/{stockImport}/rows', [StockImportController::class, 'addRow']);
            Route::put('/stock-imports/{stockImport}/rows/{row}', [StockImportController::class, 'updateRow']);
            Route::delete('/stock-imports/{stockImport}/rows/{row}', [StockImportController::class, 'deleteRow']);
            Route::post('/stock-imports/{stockImport}/post', [StockImportController::class, 'post']);
            Route::post('/stock-imports/{stockImport}/reverse', [StockImportController::class, 'reverse']);
        });

        // Purchasing
        Route::get('/stock/products/{product}/purchases', [GrnController::class, 'productHistory'])->middleware('permission:stock:view|purchases:view|sales:create');

        Route::get('/purchasing/suggestions', [PurchaseOrderController::class, 'suggestions'])->middleware('permission:purchases:view');
        Route::post('/purchasing/suggestions/orders', [PurchaseOrderController::class, 'fromSuggestions'])->middleware('permission:purchases:order');
        Route::get('/purchase-orders', [PurchaseOrderController::class, 'index'])->middleware('permission:purchases:view');
        Route::get('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])->middleware('permission:purchases:view');
        Route::middleware('permission:purchases:order')->group(function () {
            Route::post('/purchase-orders', [PurchaseOrderController::class, 'store']);
            Route::put('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update']);
            Route::post('/purchase-orders/{purchaseOrder}/send', [PurchaseOrderController::class, 'send']);
            Route::post('/purchase-orders/{purchaseOrder}/close', [PurchaseOrderController::class, 'close']);
        });

        Route::get('/grns', [GrnController::class, 'index'])->middleware('permission:purchases:view');
        Route::get('/grns/{grn}', [GrnController::class, 'show'])->middleware('permission:purchases:view');
        Route::middleware('permission:purchases:receive')->group(function () {
            Route::post('/grns', [GrnController::class, 'store']);
            Route::put('/grns/{grn}', [GrnController::class, 'update']);
            Route::delete('/grns/{grn}', [GrnController::class, 'destroy']);
            Route::post('/grns/{grn}/items', [GrnController::class, 'addItem']);
            Route::post('/grns/{grn}/asset-items', [GrnController::class, 'saveAssetItem']);
            Route::put('/grns/{grn}/asset-items/{item}', [GrnController::class, 'updateAssetItem']);
            Route::delete('/grns/{grn}/asset-items/{item}', [GrnController::class, 'deleteAssetItem']);
            Route::put('/grns/{grn}/items/{item}', [GrnController::class, 'updateItem']);
            Route::delete('/grns/{grn}/items/{item}', [GrnController::class, 'deleteItem']);
            Route::post('/grns/{grn}/items/{item}/split', [GrnController::class, 'splitItem']);
            Route::post('/grns/{grn}/post', [GrnController::class, 'post']);
            Route::post('/grns/{grn}/reverse', [GrnController::class, 'reverse']);
        });

        Route::get('/purchase-returns', [PurchaseReturnController::class, 'index'])->middleware('permission:purchases:view');
        Route::get('/purchase-returns/batches', [PurchaseReturnController::class, 'batches'])->middleware('permission:purchases:return');
        Route::get('/purchase-returns/{purchaseReturn}', [PurchaseReturnController::class, 'show'])->middleware('permission:purchases:view');
        Route::post('/purchase-returns', [PurchaseReturnController::class, 'store'])->middleware('permission:purchases:return');

        // Till & sales
        Route::middleware('permission:sales:create')->group(function () {
            Route::get('/pos/search', [PosController::class, 'search']);
            Route::get('/pos/lookup', [PosController::class, 'lookup']);
            Route::post('/sales/quote', [SaleController::class, 'quote']);
            Route::post('/sales', [SaleController::class, 'store']);
            Route::get('/held-bills', [HeldBillController::class, 'index']);
            Route::post('/held-bills', [HeldBillController::class, 'store']);
            Route::delete('/held-bills/{heldBill}', [HeldBillController::class, 'destroy']);
        });
        Route::get('/sales', [SaleController::class, 'index'])->middleware('permission:sales:create|sales:view|sales:return');
        Route::get('/sales/find', [SaleController::class, 'find'])->middleware('permission:sales:create|sales:view|sales:return');
        Route::post('/sales/{sale}/reprint', [SaleController::class, 'reprinted'])->middleware('permission:sales:create|sales:view|sales:return');
        Route::get('/sales/day', [SaleController::class, 'day'])->middleware('permission:sales:create|sales:view|sales:return');
        Route::get('/sales/{sale}', [SaleController::class, 'show'])->middleware('permission:sales:create|sales:view|sales:return');
        Route::get('/sales/{sale}/receipt', [SaleController::class, 'receipt'])->middleware('permission:sales:create|sales:view|sales:return');
        // Returning straight away needs return approval; everyone else asks (return-requests).
        Route::post('/sales/{sale}/returns', [SaleController::class, 'storeReturn'])->middleware('permission:sales:return-approve');
        Route::post('/sales/{sale}/return-requests', [SaleController::class, 'requestReturn'])->middleware('permission:sales:create|sales:return|sales:return-approve');
        Route::get('/return-requests', [ReturnRequestController::class, 'index'])->middleware('permission:sales:create|sales:return|sales:return-approve');
        Route::get('/return-requests/{returnRequest}', [ReturnRequestController::class, 'show'])->middleware('permission:sales:create|sales:return|sales:return-approve');
        Route::post('/return-requests/{returnRequest}/cancel', [ReturnRequestController::class, 'cancel'])->middleware('permission:sales:create|sales:return|sales:return-approve');
        Route::post('/return-requests/{returnRequest}/approve', [ReturnRequestController::class, 'approve'])->middleware('permission:sales:return-approve');
        Route::post('/return-requests/{returnRequest}/reject', [ReturnRequestController::class, 'reject'])->middleware('permission:sales:return-approve');
        Route::post('/sales/{sale}/void-requests', [SaleController::class, 'requestVoid'])->middleware('permission:sales:create|sales:void-approve');
        Route::get('/discount-requests', [DiscountRequestController::class, 'index'])->middleware('permission:sales:create|sales:discount-override');
        Route::post('/discount-requests', [DiscountRequestController::class, 'store'])->middleware('permission:sales:create');
        Route::get('/discount-requests/{discountRequest}', [DiscountRequestController::class, 'show'])->middleware('permission:sales:create|sales:discount-override');
        Route::post('/discount-requests/{discountRequest}/cancel', [DiscountRequestController::class, 'cancel'])->middleware('permission:sales:create|sales:discount-override');
        Route::post('/discount-requests/{discountRequest}/approve', [DiscountRequestController::class, 'approve'])->middleware('permission:sales:discount-override');
        Route::post('/discount-requests/{discountRequest}/reject', [DiscountRequestController::class, 'reject'])->middleware('permission:sales:discount-override');
        Route::get('/void-requests', [VoidRequestController::class, 'index'])->middleware('permission:sales:create|sales:void-approve');
        Route::post('/void-requests/{voidRequest}/approve', [VoidRequestController::class, 'approve'])->middleware('permission:sales:void-approve');
        Route::post('/void-requests/{voidRequest}/reject', [VoidRequestController::class, 'reject'])->middleware('permission:sales:void-approve');
        Route::get('/cash-closing', [CashClosingController::class, 'show'])->middleware('permission:cash:close');
        Route::post('/cash-closing', [CashClosingController::class, 'store'])->middleware('permission:cash:close');
        Route::get('/cash-closing/uncounted', [CashClosingController::class, 'uncounted'])->middleware('permission:cash:close');
        Route::get('/cash-closings/{closing}/slip', [CashClosingController::class, 'slip'])->middleware('permission:cash:close');

        // Day-end summary (cashiers: their branch only)
        Route::get('/reports/day-end', [DayEndController::class, 'show'])->middleware('permission:reports:view|cash:close');

        // Dashboard & reports (`?branches=all|1,3`, see ReportBranches)
        Route::middleware('permission:reports:view')->group(function () {
            Route::get('/reports/branches', [ReportController::class, 'branches']);
            Route::get('/dashboard', [ReportController::class, 'dashboard']);
            Route::get('/reports/sales', [ReportController::class, 'sales']);
            Route::get('/reports/stock-valuation', [ReportController::class, 'stockValuation']);
            Route::get('/reports/slow-moving', [ReportController::class, 'slowMoving']);
            Route::get('/reports/stock-movement', [ReportController::class, 'stockMovement']);
            Route::get('/reports/sales-register', [ReportController::class, 'salesRegister']);
            Route::get('/reports/purchases', [ReportController::class, 'purchases']);
            Route::get('/reports/price-lists', [ReportController::class, 'priceLists']);
        });

        // Customer money taken at this branch
        Route::post('/customer-payments', [CustomerController::class, 'storePayment'])->middleware('permission:customers:payments');
        Route::post('/customer-payments/{payment}/void', [CustomerController::class, 'voidPayment'])->middleware('permission:customers:payments');
        Route::post('/customer-ledger', [CustomerController::class, 'storeEntry'])->middleware('permission:customers:payments');

        // Supplier accounts (per branch)
        Route::get('/supplier-balances', [SupplierAccountController::class, 'balances'])->middleware('permission:suppliers:ledger');
        Route::get('/suppliers/{supplier}/ledger', [SupplierAccountController::class, 'ledger'])->middleware('permission:suppliers:ledger');
        // Only the accountant pays suppliers (on account here; against invoices below).
        Route::post('/supplier-payments', [SupplierAccountController::class, 'storePayment'])->middleware('permission:accounts:post');
        Route::post('/supplier-payments/{payment}/void', [SupplierAccountController::class, 'voidPayment'])->middleware('permission:accounts:post');
        Route::post('/supplier-ledger', [SupplierAccountController::class, 'storeEntry'])->middleware('permission:suppliers:payments');

        // The accountant's side: supplier invoices (one per GRN), advances, payments against invoices with tax withheld
        Route::get('/supplier-invoices', [SupplierPayablesController::class, 'invoices'])->middleware('permission:accounts:view|purchases:view');
        Route::get('/supplier-invoices/uninvoiced', [SupplierPayablesController::class, 'uninvoiced'])->middleware('permission:accounts:view|purchases:view');
        Route::post('/supplier-invoices', [SupplierPayablesController::class, 'storeInvoice'])->middleware('permission:accounts:post');
        Route::post('/supplier-invoices/{invoice}/void', [SupplierPayablesController::class, 'voidInvoice'])->middleware('permission:accounts:post');
        Route::get('/suppliers/{supplier}/payables', [SupplierPayablesController::class, 'payables'])->middleware('permission:accounts:view');
        Route::post('/supplier-payments/invoices/preview', [SupplierPayablesController::class, 'previewPayment'])->middleware('permission:accounts:post');
        Route::post('/supplier-payments/invoices', [SupplierPayablesController::class, 'pay'])->middleware('permission:accounts:post');
        Route::get('/supplier-advances', [SupplierPayablesController::class, 'advances'])->middleware('permission:accounts:view');
        Route::post('/supplier-advances', [SupplierPayablesController::class, 'storeAdvance'])->middleware('permission:accounts:post');
        // Expenses recorded first, paid later (the accountant)
        Route::get('/expense-bills', [ExpenseController::class, 'bills'])->middleware('permission:accounts:view');
        Route::post('/expense-bills', [ExpenseController::class, 'storeBill'])->middleware('permission:accounts:post');
        Route::post('/expense-bills/{bill}/void', [ExpenseController::class, 'voidBill'])->middleware('permission:accounts:post');
        Route::get('/expense-payments', [ExpenseController::class, 'payments'])->middleware('permission:accounts:view');
        Route::post('/expense-payments/preview', [ExpenseController::class, 'preview'])->middleware('permission:accounts:post');
        Route::post('/expense-payments', [ExpenseController::class, 'pay'])->middleware('permission:accounts:post');
        Route::post('/expense-payments/{payment}/void', [ExpenseController::class, 'voidPayment'])->middleware('permission:accounts:post');
        Route::post('/supplier-advances/{advance}/void', [SupplierPayablesController::class, 'voidAdvance'])->middleware('permission:accounts:post');
    });

    // Customers (global accounts)
    Route::get('/customers', [CustomerController::class, 'index'])->middleware('permission:customers:view|customers:manage|sales:create');
    Route::get('/customer-receivables', [CustomerController::class, 'receivables'])->middleware('permission:customers:view');
    Route::get('/customers/{customer}', [CustomerController::class, 'show'])->middleware('permission:customers:view|customers:manage|sales:create');
    Route::get('/customers/{customer}/ledger', [CustomerController::class, 'ledger'])->middleware('permission:customers:view');
    Route::post('/customers', [CustomerController::class, 'store'])->middleware('permission:customers:manage');
    Route::put('/customers/{customer}', [CustomerController::class, 'update'])->middleware('permission:customers:manage');
    Route::post('/customers/{customer}/contacts', [CustomerController::class, 'storeContact'])->middleware('permission:customers:manage');
    Route::put('/customers/{customer}/contacts/{contact}', [CustomerController::class, 'updateContact'])->middleware('permission:customers:manage');

    Route::put('/supplier-products', [SupplierAccountController::class, 'updateSupplierProduct'])->middleware('permission:purchases:order|suppliers:manage');

    // Suppliers
    Route::get('/suppliers', [SupplierController::class, 'index'])->middleware('permission:suppliers:view|suppliers:manage');
    Route::get('/suppliers/{supplier}', [SupplierController::class, 'show'])->middleware('permission:suppliers:view|suppliers:manage');
    Route::post('/suppliers', [SupplierController::class, 'store'])->middleware('permission:suppliers:manage');
    Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])->middleware('permission:suppliers:manage');

    // Settings
    Route::get('/settings/till', [SettingController::class, 'till'])->middleware('permission:sales:create|settings:view');
    Route::get('/setup/status', [SetupController::class, 'status'])->middleware('permission:settings:view|settings:edit');
    Route::get('/settings', [SettingController::class, 'index'])->middleware('permission:settings:view|settings:edit');
    Route::put('/settings/{key}', [SettingController::class, 'update'])->middleware('permission:settings:edit');

    // Accounts (double-entry books): across branches, the branch comes with each request
    Route::get('/accounts', [AccountController::class, 'index'])->middleware('permission:accounts:view');
    Route::post('/accounts', [AccountController::class, 'store'])->middleware('permission:accounts:manage');
    Route::get('/accounts/settings', [AccountController::class, 'settings'])->middleware('permission:accounts:view');
    Route::put('/accounts/settings', [AccountController::class, 'updateSettings'])->middleware('permission:accounts:manage');
    Route::get('/accounts/opening-reference', [AccountController::class, 'openingReference'])->middleware('permission:accounts:view');
    Route::get('/accounts/trial-balance', [AccountController::class, 'trialBalance'])->middleware('permission:accounts:view');
    Route::get('/accounts/books-check', [AccountController::class, 'booksCheck'])->middleware('permission:accounts:view');
    Route::get('/accounts/pending-sales', [AccountController::class, 'pendingSales'])->middleware('permission:accounts:view');
    Route::post('/accounts/post-sales', [AccountController::class, 'postSales'])->middleware('permission:accounts:post');
    Route::get('/accounts/held-vouchers', [AccountController::class, 'heldVouchers'])->middleware('permission:accounts:view');
    Route::post('/accounts/held-vouchers/post', [AccountController::class, 'postHeldVouchers'])->middleware('permission:accounts:post');
    Route::get('/accounts/profit-loss', [AccountController::class, 'profitLoss'])->middleware('permission:accounts:view');
    Route::get('/accounts/balance-sheet', [AccountController::class, 'balanceSheet'])->middleware('permission:accounts:view');
    Route::get('/accounts/cash-book', [AccountController::class, 'cashBook'])->middleware('permission:accounts:view');
    Route::get('/accounts/money', [AccountController::class, 'money'])->middleware('permission:accounts:view|suppliers:payments|customers:payments');
    Route::get('/accounts/drawers', [AccountController::class, 'drawers'])->middleware('permission:accounts:post|suppliers:payments');
    Route::put('/accounts/{account}', [AccountController::class, 'update'])->middleware('permission:accounts:manage');
    Route::get('/accounts/{account}/ledger', [AccountController::class, 'ledger'])->middleware('permission:accounts:view');
    Route::get('/accounts/{account}/reconciliation', [BankReconciliationController::class, 'show'])->middleware('permission:accounts:view');
    Route::put('/accounts/{account}/reconciliation', [BankReconciliationController::class, 'clear'])->middleware('permission:accounts:post');
    Route::get('/fixed-assets', [FixedAssetController::class, 'index'])->middleware('permission:accounts:view');
    Route::post('/fixed-assets', [FixedAssetController::class, 'storeExisting'])->middleware('permission:accounts:post');
    Route::put('/fixed-assets/{asset}', [FixedAssetController::class, 'update'])->middleware('permission:accounts:post');
    Route::post('/fixed-assets/{asset}/dispose', [FixedAssetController::class, 'dispose'])->middleware('permission:accounts:post');
    Route::get('/asset-categories', [FixedAssetController::class, 'categories'])->middleware('permission:accounts:view|purchases:receive');
    Route::post('/asset-categories', [FixedAssetController::class, 'saveCategory'])->middleware('permission:accounts:manage');
    Route::put('/asset-categories/{category}', [FixedAssetController::class, 'updateCategory'])->middleware('permission:accounts:manage');
    Route::get('/depreciation', [FixedAssetController::class, 'runs'])->middleware('permission:accounts:view');
    Route::get('/depreciation/preview', [FixedAssetController::class, 'preview'])->middleware('permission:accounts:view');
    Route::post('/depreciation', [FixedAssetController::class, 'run'])->middleware('permission:accounts:post');
    Route::post('/depreciation/undo', [FixedAssetController::class, 'undoLast'])->middleware('permission:accounts:post');
    Route::get('/payees', [ExpenseController::class, 'payees'])->middleware('permission:accounts:view');
    Route::post('/payees', [ExpenseController::class, 'storePayee'])->middleware('permission:accounts:post');
    Route::put('/payees/{payee}', [ExpenseController::class, 'updatePayee'])->middleware('permission:accounts:post');
    Route::get('/withholding-taxes', [SupplierPayablesController::class, 'taxes'])->middleware('permission:accounts:view');
    Route::post('/withholding-taxes', [SupplierPayablesController::class, 'storeTax'])->middleware('permission:accounts:manage');
    Route::put('/withholding-taxes/{tax}', [SupplierPayablesController::class, 'updateTax'])->middleware('permission:accounts:manage');
    Route::post('/withholding-taxes/{tax}/rates', [SupplierPayablesController::class, 'storeRate'])->middleware('permission:accounts:manage');
    Route::put('/withholding-taxes/{tax}/rates/{rate}', [SupplierPayablesController::class, 'toggleRate'])->middleware('permission:accounts:manage');
    Route::get('/withholding-rates', [SupplierPayablesController::class, 'rates'])->middleware('permission:accounts:view');
    Route::delete('/withholding-taxes/{tax}/rates/{rate}', [SupplierPayablesController::class, 'destroyRate'])->middleware('permission:accounts:manage');
    Route::get('/withholding/deductions', [SupplierPayablesController::class, 'deductions'])->middleware('permission:accounts:view');
    Route::get('/withholding/advance-tax', [SupplierPayablesController::class, 'advanceTax'])->middleware('permission:accounts:view');
    Route::get('/withholding/deposits', [SupplierPayablesController::class, 'deposits'])->middleware('permission:accounts:view');
    Route::post('/withholding/deposits', [SupplierPayablesController::class, 'storeDeposit'])->middleware('permission:accounts:post');
    Route::post('/withholding/deposits/{deposit}/void', [SupplierPayablesController::class, 'voidDeposit'])->middleware('permission:accounts:post');
    Route::get('/settlements/open', [SettlementController::class, 'open'])->middleware('permission:accounts:view');
    Route::get('/settlements', [SettlementController::class, 'index'])->middleware('permission:accounts:view');
    Route::post('/settlements', [SettlementController::class, 'store'])->middleware('permission:accounts:post');
    Route::post('/settlements/{settlement}/reverse', [SettlementController::class, 'reverse'])->middleware('permission:accounts:post');
    Route::get('/journal', [JournalController::class, 'index'])->middleware('permission:accounts:view');
    Route::post('/journal', [JournalController::class, 'store'])->middleware('permission:accounts:post');
    Route::get('/journal/for-source', [JournalController::class, 'forSource'])->middleware('permission:accounts:view');
    Route::get('/journal/{entry}', [JournalController::class, 'show'])->middleware('permission:accounts:view');
    Route::get('/journal/{entry}/documents', [JournalController::class, 'documents'])->middleware('permission:accounts:view');
    Route::post('/journal/{entry}/reverse', [JournalController::class, 'reverse'])->middleware('permission:accounts:post');

    // Activity log
    Route::get('/activity', [ActivityLogController::class, 'index'])->middleware('permission:activity:view');
});
