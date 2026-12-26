<?php

use App\Http\Controllers\BarrelCodeController;
use App\Http\Controllers\CategoriesController;
use App\Http\Controllers\ChristmasOrderController;
use App\Http\Controllers\CoffeeController;
use App\Http\Controllers\CoffeeMetadataController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerDebtorsController;
use App\Http\Controllers\CustomerInvoiceController;
use App\Http\Controllers\CustomerPaymentAllocationController;
use App\Http\Controllers\CustomerPaymentController;
use App\Http\Controllers\CustomerRequestController;
use App\Http\Controllers\CustomerStatementController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\DeliveryDocumentController;
use App\Http\Controllers\DeliveryLegacyController;
use App\Http\Controllers\DepositController;
use App\Http\Controllers\Financials\BankStatementController;
use App\Http\Controllers\Financials\CardReconciliationController;
use App\Http\Controllers\FruitVegController;
use App\Http\Controllers\FruitVegGroupController;
use App\Http\Controllers\HarvestController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\KdsController;
use App\Http\Controllers\KdsProductController;
use App\Http\Controllers\KitchenController;
use App\Http\Controllers\KitchenIngredientProfileController;
use App\Http\Controllers\KitchenOrderController;
use App\Http\Controllers\KitchenProductController;
use App\Http\Controllers\KitchenWholesaleController;
use App\Http\Controllers\LabelAreaController;
use App\Http\Controllers\LabelTranslationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SalesImportController;
use App\Http\Controllers\SampleHamperController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StockCheckReviewController;
use App\Http\Controllers\StockingController;
use App\Http\Controllers\TestScraperController;
use App\Http\Controllers\TillPinController;
use App\Http\Controllers\TillProductBrowserController;
use App\Http\Controllers\UdeaDiagnosticsController;
use App\Http\Controllers\UiModeController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\VoucherActivityController;
use App\Http\Controllers\VoucherAdminToolsController;
use App\Http\Controllers\VoucherController;
use App\Http\Controllers\WasteController;
use App\Http\Controllers\ZebraLabelController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Lightweight session check for stale-page detection (no auth middleware - just checks if logged in)
Route::get('/auth/check', function () {
    return response()->json(['authenticated' => auth()->check()]);
})->name('auth.check');

// Customer requests board — public so the shop-floor tablet can show it without a
// login. Every write (create / edit / status change) lives in the auth group below.
Route::get('/customer-requests', [CustomerRequestController::class, 'index'])->name('customer-requests.index');

// A 112 px thumbnail of a product's till photo, for the public board. Public, but
// only for products on a current request line (the controller 404s otherwise) and
// never the full-size photo — `products.image` stays behind auth.
Route::get('/customer-requests/photo/{code}', [CustomerRequestController::class, 'photo'])
    ->where('code', '[A-Za-z0-9_-]+')
    ->middleware('throttle:120,1')
    ->name('customer-requests.photo');

// Shop mode switch-user, PIN and Locked (cycle 26). Outside the auth group on
// purpose: these are the screens a signed-out shared tablet shows, and the whole
// point is getting from nobody to somebody without a keyboard. What gates them is
// the trusted-device cookie, not a session — see Shop\SwitchUserController.
Route::prefix('shop')->name('shop.')->group(function () {
    Route::get('/switch', [\App\Http\Controllers\Shop\SwitchUserController::class, 'index'])->name('switch');
    Route::get('/switch/{user}', [\App\Http\Controllers\Shop\SwitchUserController::class, 'pin'])->name('switch.pin');
    // Rate limiting is in the controller, not `throttle:pin`: the named-limiter
    // middleware hashes its cache key, so a correct PIN could never clear the
    // counter. See SwitchUserController::limiterKey().
    Route::post('/switch/{user}', [\App\Http\Controllers\Shop\SwitchUserController::class, 'authenticate'])
        ->name('switch.authenticate');
    // GET, like the existing GET logout: a tab open past its CSRF token must
    // still lock rather than throw a 419, and the idle timer just navigates.
    Route::get('/lock', [\App\Http\Controllers\Shop\SwitchUserController::class, 'lock'])->name('lock');
    Route::get('/locked', [\App\Http\Controllers\Shop\SwitchUserController::class, 'locked'])->name('locked');
});

Route::get('/dashboard', [DashboardController::class, 'index'])->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    // Own Shop PIN, with the current password (cycle 27).
    Route::put('/profile/pin', [ProfileController::class, 'updatePin'])->name('profile.pin.update');

    // Shop mode — the simplified shop-floor interface.
    Route::prefix('shop')->name('shop.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Shop\ShopHomeController::class, 'index'])->name('home');
        Route::get('/stock-scan', [\App\Http\Controllers\Shop\StockScanController::class, 'index'])
            ->middleware('permission:stocking.scan')
            ->name('stock-scan');
        Route::get('/find', [\App\Http\Controllers\Shop\FindProductController::class, 'index'])
            ->middleware('permission:products.view')
            ->name('find-product');
        Route::get('/labels', [\App\Http\Controllers\Shop\LabelsController::class, 'index'])
            ->middleware('permission:labels.print')
            ->name('labels');
        Route::get('/labels/zebra', [\App\Http\Controllers\Shop\ZebraController::class, 'index'])
            ->middleware('permission:labels.print')
            ->name('zebra');
        // A product picture for any signed-in staff member. Not behind a task
        // permission: a Shop screen that shows the name may show the picture.
        Route::get('/products/{code}/photo', [\App\Http\Controllers\Shop\ProductPhotoController::class, 'show'])
            ->where('code', '[A-Za-z0-9_-]+')
            ->name('product-photo');

        Route::get('/vouchers', [\App\Http\Controllers\Shop\VouchersController::class, 'index'])
            ->middleware('permission:vouchers.redeem')
            ->name('vouchers');

        // End-of-day till count (cash reconciliation). The JSON endpoints it calls
        // are the till-count.* routes further down.
        Route::get('/till-count', [\App\Http\Controllers\Shop\TillCountController::class, 'index'])
            ->middleware('permission:cash_reconciliation.create')
            ->name('till-count');

        Route::middleware('permission:fruit_veg.operate')->group(function () {
            Route::get('/fv/waste', [\App\Http\Controllers\Shop\FruitVegController::class, 'waste'])->name('fv.waste');
            Route::get('/fv/harvest', [\App\Http\Controllers\Shop\FruitVegController::class, 'harvest'])->name('fv.harvest');
        });

        // Dynamis invoice pricing on a phone, beside the boxes. The same people as
        // the office page, and it calls that page's deliveries.dynamis-pricing.* endpoints.
        Route::middleware('role:manager,admin')->group(function () {
            Route::get('/fv/pricing', [\App\Http\Controllers\Shop\DynamisPricingController::class, 'index'])->name('fv.pricing');
            Route::get('/fv/pricing/{delivery}', [\App\Http\Controllers\Shop\DynamisPricingController::class, 'show'])->name('fv.pricing.show');
        });

        // Coffee stock: note what the coffee bar takes off the shelves; the list
        // of products is the managers' to choose.
        Route::middleware('permission:coffee_stock.use')->prefix('coffee-stock')->name('coffee-stock.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Shop\CoffeeStockController::class, 'index'])->name('index');
            Route::get('/state', [\App\Http\Controllers\Shop\CoffeeStockController::class, 'state'])->name('state');
            Route::post('/take', [\App\Http\Controllers\Shop\CoffeeStockController::class, 'take'])->name('take');
            Route::post('/movements/{movement}/undo', [\App\Http\Controllers\Shop\CoffeeStockController::class, 'undo'])->name('undo');
            Route::post('/count', [\App\Http\Controllers\Shop\CoffeeStockController::class, 'count'])->name('count');
            Route::middleware('permission:coffee_stock.manage')->group(function () {
                Route::post('/products', [\App\Http\Controllers\Shop\CoffeeStockController::class, 'addProduct'])->name('products.add');
                Route::delete('/products/{productId}', [\App\Http\Controllers\Shop\CoffeeStockController::class, 'removeProduct'])->name('products.remove');
            });
        });

        // The Till section: build a basket and send it to the till's pinned
        // tickets, and see everything pinned there.
        Route::middleware('permission:till.use')->prefix('till')->name('till.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Shop\TillController::class, 'index'])->name('index');
            Route::get('/products', [\App\Http\Controllers\Shop\TillController::class, 'products'])->name('products');
            Route::post('/scan', [\App\Http\Controllers\Shop\TillController::class, 'scan'])->name('scan');
            Route::post('/unknown', [\App\Http\Controllers\Shop\TillController::class, 'unknown'])->name('unknown');
            Route::get('/baskets/{basket}', [\App\Http\Controllers\Shop\TillController::class, 'show'])->name('baskets.show');
            Route::patch('/baskets/{basket}', [\App\Http\Controllers\Shop\TillController::class, 'rename'])->name('baskets.rename');
            Route::post('/baskets/{basket}/send', [\App\Http\Controllers\Shop\TillController::class, 'send'])->name('baskets.send');
            Route::post('/baskets/{basket}/update', [\App\Http\Controllers\Shop\TillController::class, 'update'])->name('baskets.update');
            Route::post('/baskets/{basket}/take-back', [\App\Http\Controllers\Shop\TillController::class, 'takeBack'])->name('baskets.take-back');
            Route::post('/baskets/{basket}/abandon', [\App\Http\Controllers\Shop\TillController::class, 'abandon'])->name('baskets.abandon');
            Route::patch('/baskets/{basket}/lines/{line}', [\App\Http\Controllers\Shop\TillController::class, 'updateLine'])
                ->name('baskets.lines.update')->scopeBindings();
            Route::delete('/baskets/{basket}/lines/{line}', [\App\Http\Controllers\Shop\TillController::class, 'removeLine'])
                ->name('baskets.lines.remove')->scopeBindings();
        });
        Route::get('/till/pinned', [\App\Http\Controllers\Shop\TillController::class, 'pinned'])
            ->middleware('permission:till.pins.view')
            ->name('till.pinned');
        // Taking a till's own ticket off the pinned list (kept here) and putting it back.
        Route::middleware('permission:till.pins.store')->group(function () {
            Route::post('/till/pinned/{ticket}/keep', [\App\Http\Controllers\Shop\TillController::class, 'keep'])->name('till.pinned.keep');
            Route::post('/till/kept/{stored}/put-back', [\App\Http\Controllers\Shop\TillController::class, 'putBack'])->name('till.kept.put-back');
        });

        // Supplier order review (order_clean cycle 1). Narrower than the office's
        // orders.manage: review, adjust quantities on drafts, export.
        Route::middleware('permission:orders.review')->group(function () {
            Route::get('/orders', [\App\Http\Controllers\Shop\OrderReviewController::class, 'index'])->name('orders');
            Route::get('/orders/{order}', [\App\Http\Controllers\Shop\OrderReviewController::class, 'show'])->name('orders.review');
            Route::get('/orders/{order}/items', [\App\Http\Controllers\Shop\OrderReviewController::class, 'items'])->name('orders.items');
            Route::patch('/orders/{order}/items/{item}', [\App\Http\Controllers\Shop\OrderReviewController::class, 'updateItem'])
                ->name('orders.item')
                ->scopeBindings();
            Route::get('/orders/{order}/export', [\App\Http\Controllers\Shop\OrderReviewController::class, 'export'])->name('orders.export');
        });

        // Trusting this device for PIN sign-in. A manager's password is the
        // whole security of the arrangement, so only they and admins may do it.
        Route::middleware('role:manager,admin')->group(function () {
            Route::get('/devices/trust', [\App\Http\Controllers\Shop\ShopDeviceController::class, 'create'])->name('devices.trust');
            Route::post('/devices/trust', [\App\Http\Controllers\Shop\ShopDeviceController::class, 'store'])->name('devices.trust.store');
        });

        Route::middleware('permission:deliveries.process')->group(function () {
            Route::get('/deliveries', [\App\Http\Controllers\Shop\DeliveryController::class, 'index'])->name('deliveries');
            Route::get('/deliveries/scan', [\App\Http\Controllers\Shop\DeliveryController::class, 'scan'])->name('deliveries.scan');
            Route::get('/deliveries/summary', [\App\Http\Controllers\Shop\DeliveryController::class, 'summary'])->name('deliveries.summary');
        });
    });

    // Switch this device between the shop-floor and office interfaces.
    Route::post('/ui-mode/{mode}', [UiModeController::class, 'set'])
        ->whereIn('mode', ['shop', 'office'])
        ->name('ui-mode.set');

    // Procedures (SOPs) read from BookStack. See docs/features/sops-bookstack.md.
    Route::prefix('help')->name('help.')->group(function () {
        Route::get('/image/{path}', [HelpController::class, 'image'])->where('path', 'uploads/images/.+')->name('image');
        Route::get('/page/{id}', [HelpController::class, 'page'])->whereNumber('id')->name('page');
        Route::post('/refresh', [HelpController::class, 'refresh'])->middleware('role:manager,admin')->name('refresh');
        Route::get('/{screen}', [HelpController::class, 'show'])->where('screen', '[A-Za-z0-9._-]+')->name('show');
    });

    // Role & Permission Test Routes
    Route::prefix('roles-test')->name('roles.')->group(function () {
        Route::get('/', [\App\Http\Controllers\RoleTestController::class, 'index'])->name('test');
        Route::get('/admin-only', [\App\Http\Controllers\RoleTestController::class, 'adminOnly'])
            ->middleware('role:admin')
            ->name('admin-only');
        Route::get('/manager-only', [\App\Http\Controllers\RoleTestController::class, 'managerOnly'])
            ->middleware('role:manager,admin')
            ->name('manager-only');
        Route::get('/sales-reports', [\App\Http\Controllers\RoleTestController::class, 'salesReports'])
            ->middleware('permission:sales.view_reports')
            ->name('sales-reports');
    });

    // Product routes
    // Literal /products/* paths must stay registered above /products/{id};
    // the permission groups below are ordered to preserve that.
    Route::middleware('permission:products.view')->group(function () {
        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::get('/products/suppliers', [ProductController::class, 'suppliersIndex'])->name('products.suppliers');
        Route::get('/products/udea-pricing', [ProductController::class, 'getUdeaPricing'])->name('products.udea-pricing');
    });

    Route::middleware('permission:products.create')->group(function () {
        Route::get('/products/create', [ProductController::class, 'create'])->name('products.create');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
    });

    Route::middleware('role:admin')->group(function () {
        Route::get('/products/independent-test', [\App\Http\Controllers\IndependentTestController::class, 'index'])->name('products.independent-test');
        Route::get('/products/search-test', \App\Http\Controllers\ProductSearchTestController::class)->name('products.search-test');
    });

    Route::middleware('permission:products.view')->group(function () {
        Route::get('/products/{id}', [ProductController::class, 'show'])->name('products.show');
        Route::get('/products/{id}/sales-data', [ProductController::class, 'salesData'])->name('products.sales-data');
        Route::get('/products/{id}/weekly-sales', [ProductController::class, 'weeklySalesData'])->name('products.weekly-sales');
        Route::get('/products/{id}/daily-sales', [ProductController::class, 'dailySalesData'])->name('products.daily-sales');
        Route::get('/products/{id}/transaction-details', [ProductController::class, 'transactionDetailsData'])->name('products.transaction-details');
        Route::get('/products/{id}/image', [ProductController::class, 'image'])->name('products.image');
        Route::get('/products/{id}/print-label', [ProductController::class, 'printLabel'])->name('products.print-label');
    });

    Route::middleware('permission:products.edit')->group(function () {
        Route::get('/products/{id}/edit', [ProductController::class, 'edit'])->name('products.edit');
        Route::put('/products/{id}', [ProductController::class, 'update'])->name('products.update');
        Route::post('/products/{id}/update-image', [ProductController::class, 'updateProductImage'])->name('products.update-image');
        Route::get('/products/{id}/refresh-udea-pricing', [ProductController::class, 'refreshUdeaPricing'])->name('products.refresh-udea-pricing');
        Route::patch('/products/{id}/name', [ProductController::class, 'updateName'])->name('products.update-name');
        Route::patch('/products/{id}/tax', [ProductController::class, 'updateTax'])->name('products.update-tax');
        Route::patch('/products/{id}/category', [ProductController::class, 'updateCategory'])->name('products.update-category');
        Route::patch('/products/{id}/price', [ProductController::class, 'updatePrice'])->name('products.update-price');
        Route::patch('/products/{id}/cost', [ProductController::class, 'updateCost'])->name('products.update-cost');
        Route::patch('/products/{id}/min-stock-override', [ProductController::class, 'updateMinStockOverride'])->name('products.update-min-stock-override');
        Route::patch('/products/{id}/short-dated-settings', [ProductController::class, 'updateShortDatedSettings'])->name('products.update-short-dated-settings');
        Route::patch('/products/{id}/barcode', [ProductController::class, 'updateBarcode'])->name('products.update-barcode');
        Route::post('/products/{id}/create-alternate', [ProductController::class, 'createAlternateBarcode'])->name('products.create-alternate');
        Route::patch('/products/{id}/display', [ProductController::class, 'updateDisplay'])->name('products.update-display');
        Route::post('/products/{id}/update-stock', [ProductController::class, 'updateStock'])->name('products.update-stock');
        Route::post('/products/{id}/toggle-stocking', [ProductController::class, 'toggleStocking'])->name('products.toggle-stocking');
        Route::post('/products/{id}/toggle-till-visibility', [ProductController::class, 'toggleTillVisibility'])->name('products.toggle-till-visibility');
    });

    Route::middleware('role:admin')->group(function () {
        Route::get('/tools/udea-debug', UdeaDiagnosticsController::class)->name('tools.udea-debug');
        Route::get('/tools/udea-case-test/{order}', \App\Http\Controllers\UdeaCaseTestController::class)->name('tools.udea-case-test');
        Route::post('/tools/udea-case-test-scrape', [\App\Http\Controllers\UdeaCaseTestController::class, 'scrape'])->name('tools.udea-case-test.scrape');
    });
    Route::get('/tools/ai-diagnostics', [\App\Http\Controllers\AiDiagnosticsController::class, 'index'])->middleware('role:admin')->name('tools.ai-diagnostics');
    Route::post('/tools/ai-diagnostics/test', [\App\Http\Controllers\AiDiagnosticsController::class, 'testConnection'])->middleware('role:admin')->name('tools.ai-diagnostics.test');
    Route::post('/tools/ai-diagnostics/settings', [\App\Http\Controllers\AiDiagnosticsController::class, 'saveSettings'])->middleware('role:admin')->name('tools.ai-diagnostics.settings');
    Route::get('/tools/udea-pallet-volumes', [\App\Http\Controllers\UdeaPalletVolumeController::class, 'index'])->middleware('role:admin')->name('tools.udea-pallet-volumes');
    Route::post('/tools/udea-pallet-volumes/sync', [\App\Http\Controllers\UdeaPalletVolumeController::class, 'sync'])->middleware('role:admin')->name('tools.udea-pallet-volumes.sync');

    // Till close check: till closes that went wrong (two days in one close, sales
    // on a finished close) and the fix for each. Admin only; it writes to the till.
    Route::middleware('role:admin')->prefix('tools/till-close-check')->group(function () {
        Route::get('/', [\App\Http\Controllers\TillCloseCheckController::class, 'index'])->name('tools.till-close-check');
        Route::post('/apply', [\App\Http\Controllers\TillCloseCheckController::class, 'apply'])->name('tools.till-close-check.apply');
        Route::post('/checked', [\App\Http\Controllers\TillCloseCheckController::class, 'check'])->name('tools.till-close-check.checked');
        Route::post('/fixes/{fix}/undo', [\App\Http\Controllers\TillCloseCheckController::class, 'undo'])->name('tools.till-close-check.undo');
    });

    // Product AJAX API routes (for real-time validation)
    Route::middleware('permission:products.view')->group(function () {
        Route::post('/api/products/check-barcode-duplicate', [ProductController::class, 'checkBarcodeDuplicate'])->name('api.products.check-barcode-duplicate');
        Route::post('/api/products/check-supplier-link-duplicate', [ProductController::class, 'checkSupplierLinkDuplicate'])->name('api.products.check-supplier-link-duplicate');
        Route::post('/api/products/suggest-barcode', [ProductController::class, 'suggestBarcode'])->name('api.products.suggest-barcode');
        Route::get('/api/products/search', \App\Http\Controllers\Api\ProductSearchController::class)->name('api.products.search');
    });

    Route::middleware('permission:stocking.scan')->group(function () {
        // Stocking scanner routes
        Route::get('/stocking', [StockingController::class, 'index'])->name('stocking.index');
        Route::post('/stocking/lookup', [StockingController::class, 'lookup'])->name('stocking.lookup');
        Route::post('/stocking/update-stock', [StockingController::class, 'updateStock'])->name('stocking.update-stock');
        Route::get('/stocking/logs', [StockingController::class, 'logs'])->name('stocking.logs')->middleware('role:admin');

        // Stock Check Review routes
        Route::get('/stock-review', [StockCheckReviewController::class, 'index'])->name('stock-review.index');
        Route::post('/stock-review/stock-check', [StockCheckReviewController::class, 'stockCheck'])->name('stock-review.stock-check');
        Route::post('/stock-review/set-to-zero', [StockCheckReviewController::class, 'setToZero'])->name('stock-review.set-to-zero');
        Route::post('/stock-review/mark-checked', [StockCheckReviewController::class, 'markChecked'])->name('stock-review.mark-checked');
        Route::post('/stock-review/toggle-category', [StockCheckReviewController::class, 'toggleCategory'])->name('stock-review.toggle-category')->middleware('role:admin,manager');
        Route::get('/stock-review/sales-data', [StockCheckReviewController::class, 'salesData'])->name('stock-review.sales-data');
        Route::get('/stock-review/history', [StockCheckReviewController::class, 'history'])->name('stock-review.history');
        Route::get('/stock-review/audit-log', [StockCheckReviewController::class, 'auditLog'])->name('stock-review.audit-log');

        // Destock Review routes
        Route::get('/destock-review', [\App\Http\Controllers\DestockReviewController::class, 'index'])->name('destock-review.index');
        Route::get('/destock-review/suggestions', [\App\Http\Controllers\DestockReviewController::class, 'suggestions'])->name('destock-review.suggestions');
    });

    Route::middleware('permission:products.view')->group(function () {
        // Supplier Code Lookup routes
        Route::get('/supplier-code-lookup', [\App\Http\Controllers\SupplierCodeLookupController::class, 'index'])->name('supplier-code-lookup.index');
        Route::post('/supplier-code-lookup', [\App\Http\Controllers\SupplierCodeLookupController::class, 'lookup'])->name('supplier-code-lookup.lookup');
    });

    // Invoice Management routes - specific routes BEFORE resource routes
    Route::middleware('permission:invoices.manage')->group(function () {
        Route::get('/invoices/create-simple', [\App\Http\Controllers\InvoiceController::class, 'createSimple'])->name('invoices.create-simple');
        Route::post('/invoices/store-simple', [\App\Http\Controllers\InvoiceController::class, 'storeSimple'])->name('invoices.store-simple');
        Route::post('/invoices/vat-rate', [\App\Http\Controllers\InvoiceController::class, 'getVatRate'])->name('invoices.vat-rate');
        Route::post('/invoices/{invoice}/mark-paid', [\App\Http\Controllers\InvoiceController::class, 'markPaid'])->name('invoices.mark-paid');

        // Invoice Attachments routes
        Route::prefix('invoices/{invoice}/attachments')->name('invoices.attachments.')->group(function () {
            Route::get('/', [\App\Http\Controllers\InvoiceAttachmentController::class, 'index'])->name('index');
            Route::post('/', [\App\Http\Controllers\InvoiceAttachmentController::class, 'store'])->name('store');
            Route::get('/config', [\App\Http\Controllers\InvoiceAttachmentController::class, 'getUploadConfig'])->name('config');
            Route::get('/missing', [\App\Http\Controllers\InvoiceAttachmentController::class, 'getMissing'])->name('missing');
        });
        Route::prefix('invoice-attachments/{attachment}')->name('invoices.attachments.')->group(function () {
            Route::get('/view', [\App\Http\Controllers\InvoiceAttachmentController::class, 'view'])->name('view');
            Route::get('/viewer', [\App\Http\Controllers\InvoiceAttachmentController::class, 'viewEmbedded'])->name('viewer');
            Route::get('/viewer-minimal', [\App\Http\Controllers\InvoiceAttachmentController::class, 'viewEmbeddedMinimal'])->name('viewer-minimal');
            Route::get('/download', [\App\Http\Controllers\InvoiceAttachmentController::class, 'download'])->name('download');
            Route::patch('/', [\App\Http\Controllers\InvoiceAttachmentController::class, 'update'])->name('update');
            Route::delete('/', [\App\Http\Controllers\InvoiceAttachmentController::class, 'destroy'])->name('destroy');
            Route::post('/replace', [\App\Http\Controllers\InvoiceAttachmentController::class, 'replace'])->name('replace');
        });

        // Bulk Upload Routes (must be before resource route)
        Route::prefix('invoices/bulk-upload')->name('invoices.bulk-upload.')->group(function () {
            Route::get('/', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'index'])->name('index');
            Route::post('/upload', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'upload'])->name('upload');
            Route::post('/camera-upload', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'cameraUpload'])->name('camera-upload');
            Route::get('/status/{batchId}', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'status'])->name('status');
            Route::get('/preview/{batchId}', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'preview'])->name('preview');
            Route::get('/amazon-pending', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'amazonPending'])->name('amazon-pending');
            Route::delete('/amazon-pending/files', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'deleteAmazonPendingFiles'])->name('delete-amazon-pending-files');
            Route::post('/{batchId}/cancel', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'cancel'])->name('cancel');
            Route::post('/{batchId}/process', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'startProcessing'])->name('process');
            Route::post('/{batchId}/create-from-review', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'createFromReview'])->name('create-from-review');
            Route::get('/check-parser', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'checkParserConfiguration'])->name('check-parser');
            Route::get('/{batchId}/file/{fileId}/viewer', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'fileViewer'])->name('file-viewer');
            Route::get('/{batchId}/file/{fileId}/view', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'viewFile'])->name('view-file');
            Route::delete('/{batchId}/file/{fileId}', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'deleteFile'])->name('delete-file');
            Route::post('/{batchId}/file/{fileId}/retry', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'retryFile'])->name('retry-file');
            Route::post('/{batchId}/file/{fileId}/cancel', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'cancelFile'])->name('cancel-file');
            Route::post('/{batchId}/file/{fileId}/send-to-ai', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'sendToAi'])->name('send-to-ai');
            Route::get('/{batchId}/file/{fileId}/thumbnails', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'getThumbnails'])->name('get-thumbnails');
            Route::post('/{batchId}/file/{fileId}/split', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'splitPdf'])->name('split-pdf');
            Route::put('/{batchId}/file/{fileId}/parsed-data', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'updateParsedData'])->name('update-parsed-data');
            Route::post('/{batchId}/file/{fileId}/parse-udea', [\App\Http\Controllers\InvoiceBulkUploadController::class, 'parseUdeaInvoice'])->name('parse-udea');
        });

        Route::patch('/invoices/{invoice}/notes', [\App\Http\Controllers\InvoiceController::class, 'updateNotes'])->name('invoices.update-notes');
        Route::post('/invoices/bulk-mark-paid', [\App\Http\Controllers\InvoiceController::class, 'bulkMarkPaid'])->name('invoices.bulk-mark-paid');
        Route::patch('/invoices/{invoice}/mark-unpaid', [\App\Http\Controllers\InvoiceController::class, 'markUnpaid'])->name('invoices.mark-unpaid');

        // Amazon Pending Invoices (must be before resource route)
        Route::prefix('invoices/amazon-pending')->name('amazon-pending.')->group(function () {
            Route::get('/', [\App\Http\Controllers\AmazonPendingInvoiceController::class, 'index'])->name('index');
            Route::get('/{pending}', [\App\Http\Controllers\AmazonPendingInvoiceController::class, 'show'])->name('show');
            Route::get('/{pending}/viewer', [\App\Http\Controllers\AmazonPendingInvoiceController::class, 'viewer'])->name('viewer');
            Route::get('/{pending}/view-invoice', [\App\Http\Controllers\AmazonPendingInvoiceController::class, 'viewInvoice'])->name('view-invoice');
            Route::put('/{pending}/payment', [\App\Http\Controllers\AmazonPendingInvoiceController::class, 'updatePayment'])->name('update-payment');
            Route::post('/{pending}/process', [\App\Http\Controllers\AmazonPendingInvoiceController::class, 'process'])->name('process');
            Route::delete('/{pending}', [\App\Http\Controllers\AmazonPendingInvoiceController::class, 'cancel'])->name('cancel');
            Route::post('/bulk-process', [\App\Http\Controllers\AmazonPendingInvoiceController::class, 'bulkProcess'])->name('bulk-process');
            Route::get('/ajax/summary', [\App\Http\Controllers\AmazonPendingInvoiceController::class, 'summary'])->name('ajax.summary');
            Route::post('/{pending}/preview-calculation', [\App\Http\Controllers\AmazonPendingInvoiceController::class, 'previewCalculation'])->name('preview-calculation');
        });

        Route::get('/invoices/export', [\App\Http\Controllers\InvoiceController::class, 'exportCsv'])->name('invoices.export');

        // RTD (Return of Trading Details) Management
        Route::prefix('rtd')->name('rtd.')->group(function () {
            Route::get('/', [\App\Http\Controllers\RtdController::class, 'index'])->name('index');
            Route::get('/year-report', [\App\Http\Controllers\RtdController::class, 'yearReport'])->name('year-report');
            Route::get('/issues', [\App\Http\Controllers\RtdController::class, 'issues'])->name('issues');
            Route::get('/suppliers', [\App\Http\Controllers\RtdController::class, 'suppliers'])->name('suppliers');
            Route::post('/suppliers/{supplier}/classify', [\App\Http\Controllers\RtdController::class, 'classifySupplier'])->name('suppliers.classify');

            // RTD Submissions
            Route::get('/submissions', [\App\Http\Controllers\RtdSubmissionController::class, 'index'])->name('submissions.index');
            Route::get('/submissions/create', [\App\Http\Controllers\RtdSubmissionController::class, 'create'])->name('submissions.create');
            Route::post('/submissions', [\App\Http\Controllers\RtdSubmissionController::class, 'store'])->name('submissions.store');
            Route::get('/submissions/{submission}', [\App\Http\Controllers\RtdSubmissionController::class, 'show'])->name('submissions.show');
            Route::get('/submissions/{submission}/report', [\App\Http\Controllers\RtdSubmissionController::class, 'report'])->name('submissions.report');
            Route::get('/submissions/{submission}/export-csv', [\App\Http\Controllers\RtdSubmissionController::class, 'exportCsv'])->name('submissions.export-csv');
            Route::get('/submissions/{submission}/debug-sales', [\App\Http\Controllers\RtdSubmissionController::class, 'debugSales'])->name('submissions.debug-sales');
            Route::post('/submissions/{submission}/submit', [\App\Http\Controllers\RtdSubmissionController::class, 'markSubmitted'])->name('submissions.submit');
            Route::post('/submissions/{submission}/recalculate', [\App\Http\Controllers\RtdSubmissionController::class, 'recalculate'])->name('submissions.recalculate');
            Route::post('/submissions/{submission}/add-invoices', [\App\Http\Controllers\RtdSubmissionController::class, 'addInvoices'])->name('submissions.add-invoices');
            Route::delete('/submissions/{submission}/invoices/{invoice}', [\App\Http\Controllers\RtdSubmissionController::class, 'removeInvoice'])->name('submissions.remove-invoice');
            Route::delete('/submissions/{submission}', [\App\Http\Controllers\RtdSubmissionController::class, 'destroy'])->name('submissions.destroy');

            Route::post('/{invoice}/parse', [\App\Http\Controllers\RtdController::class, 'parse'])->name('parse');
            Route::post('/{invoice}/force-parse', [\App\Http\Controllers\RtdController::class, 'forceParse'])->name('force-parse');
            Route::post('/{invoice}/compute', [\App\Http\Controllers\RtdController::class, 'compute'])->name('compute');
            Route::post('/{invoice}/accept', [\App\Http\Controllers\RtdController::class, 'accept'])->name('accept');
            Route::post('/{invoice}/unfreeze', [\App\Http\Controllers\RtdController::class, 'unfreeze'])->name('unfreeze');
            Route::post('/unfreeze-visible', [\App\Http\Controllers\RtdController::class, 'unfreezeVisible'])->name('unfreeze-visible');
            Route::post('/{invoice}/manual-assign', [\App\Http\Controllers\RtdController::class, 'manualAssign'])->name('manual-assign');
            Route::post('/recompute-all', [\App\Http\Controllers\RtdController::class, 'recomputeAll'])->name('recompute-all');
        });

        // RTD Fallback Management
        Route::prefix('rtd-fallbacks')->group(function () {
            Route::get('/', [\App\Http\Controllers\RtdFallbackController::class, 'index'])->name('rtd-fallbacks.index');
            Route::get('/unresolved', [\App\Http\Controllers\RtdFallbackController::class, 'unresolved'])->name('rtd-fallbacks.unresolved');
            Route::post('/bulk-assign', [\App\Http\Controllers\RtdFallbackController::class, 'bulkAssign'])->name('rtd-fallbacks.bulk-assign');
            Route::post('/recompute-affected', [\App\Http\Controllers\RtdFallbackController::class, 'recomputeAffected'])->name('rtd-fallbacks.recompute-affected');
            Route::put('/{fallback}', [\App\Http\Controllers\RtdFallbackController::class, 'update'])->name('rtd-fallbacks.update');
            Route::delete('/{fallback}', [\App\Http\Controllers\RtdFallbackController::class, 'destroy'])->name('rtd-fallbacks.destroy');
        });

        Route::resource('invoices', \App\Http\Controllers\InvoiceController::class);

        // VAT Rates Management
        Route::get('/vat-rates', [\App\Http\Controllers\VatRateController::class, 'index'])->name('vat-rates.index');
        Route::post('/vat-rates', [\App\Http\Controllers\VatRateController::class, 'store'])->name('vat-rates.store');
        Route::put('/vat-rates/{vatRate}', [\App\Http\Controllers\VatRateController::class, 'update'])->name('vat-rates.update');
        Route::delete('/vat-rates/{vatRate}', [\App\Http\Controllers\VatRateController::class, 'destroy'])->name('vat-rates.destroy');

        // Supplier Management routes
        Route::post('/suppliers/{supplier}/refresh-analytics', [\App\Http\Controllers\AccountingSuppliersController::class, 'refreshAnalytics'])->name('suppliers.refresh-analytics');
        Route::post('/suppliers/{supplier}/toggle-status', [\App\Http\Controllers\AccountingSuppliersController::class, 'toggleStatus'])->name('suppliers.toggle-status');
        Route::post('/suppliers/{supplier}/update-vat-classification', [\App\Http\Controllers\AccountingSuppliersController::class, 'updateVatClassification'])->name('suppliers.update-vat-classification');
        Route::post('/suppliers/{supplier}/update-rtd-classification', [\App\Http\Controllers\AccountingSuppliersController::class, 'updateRtdClassification'])->name('suppliers.update-rtd-classification');
        Route::get('/suppliers/outstanding-report', [\App\Http\Controllers\SupplierOutstandingController::class, 'index'])->name('suppliers.outstanding-report');
        Route::get('/suppliers/outstanding-report/export', [\App\Http\Controllers\SupplierOutstandingController::class, 'exportCsv'])->name('suppliers.outstanding-report.export');
        Route::get('/suppliers/payments', [\App\Http\Controllers\SupplierPaymentsController::class, 'index'])->name('suppliers.payments');
        Route::get('/suppliers/payments/export', [\App\Http\Controllers\SupplierPaymentsController::class, 'exportCsv'])->name('suppliers.payments.export');
        Route::get('/suppliers/organic-trust-report', [\App\Http\Controllers\OrganicTrustReportController::class, 'index'])->name('suppliers.organic-trust-report');
        Route::get('/suppliers/organic-trust-report/export-bought-in', [\App\Http\Controllers\OrganicTrustReportController::class, 'exportBoughtIn'])->name('suppliers.organic-trust-report.export-bought-in');
        Route::get('/suppliers/organic-trust-report/export-sales', [\App\Http\Controllers\OrganicTrustReportController::class, 'exportSales'])->name('suppliers.organic-trust-report.export-sales');
        Route::post('/suppliers/{supplier}/toggle-organic', [\App\Http\Controllers\OrganicTrustReportController::class, 'toggleOrganic'])->name('suppliers.toggle-organic');
        Route::post('/suppliers/{supplier}/update-organic-fields', [\App\Http\Controllers\OrganicTrustReportController::class, 'updateOrganicFields'])->name('suppliers.update-organic-fields');
        Route::post('/suppliers/organic-trust-report/options', [\App\Http\Controllers\OrganicTrustReportController::class, 'updateOptions'])->name('suppliers.organic-trust-report.options');
        // Daily sales email preview (see exactly what opted-in suppliers would receive, without sending)
        Route::get('/suppliers/daily-sales-preview', [\App\Http\Controllers\AccountingSuppliersController::class, 'dailySalesPreviewIndex'])->name('suppliers.daily-sales-preview');
        Route::post('/suppliers/daily-sales-preview/refresh', [\App\Http\Controllers\AccountingSuppliersController::class, 'dailySalesPreviewRefresh'])->name('suppliers.daily-sales-preview.refresh');
        Route::get('/suppliers/{supplier}/daily-sales-preview', [\App\Http\Controllers\AccountingSuppliersController::class, 'dailySalesPreview'])->name('suppliers.daily-sales-preview.show');
        Route::get('/suppliers/{supplier}/daily-sales-preview/csv', [\App\Http\Controllers\AccountingSuppliersController::class, 'dailySalesPreviewCsv'])->name('suppliers.daily-sales-preview.csv');
        Route::post('/suppliers/{supplier}/daily-sales-preview/send', [\App\Http\Controllers\AccountingSuppliersController::class, 'dailySalesPreviewSend'])->name('suppliers.daily-sales-preview.send');
        Route::resource('suppliers', \App\Http\Controllers\AccountingSuppliersController::class);
    });

    // Order Manager routes
    Route::prefix('order-manager')->name('order-manager.')->middleware('permission:orders.manage')->group(function () {
        Route::get('/', [\App\Http\Controllers\OrderManagerController::class, 'index'])->name('index');
        Route::get('/check', [\App\Http\Controllers\OrderManagerController::class, 'check'])->name('check');
        Route::post('/{supplier}/toggle', [\App\Http\Controllers\OrderManagerController::class, 'toggleManaged'])->name('toggle');
        Route::patch('/{supplier}/threshold', [\App\Http\Controllers\OrderManagerController::class, 'updateThreshold'])->name('threshold');
        Route::get('/{supplier}/products', [\App\Http\Controllers\OrderManagerController::class, 'products'])->name('products');
    });

    // Label area routes
    Route::get('/labels', [LabelAreaController::class, 'hub'])->name('labels.index')->middleware('permission:labels.print');
    Route::get('/labels/zebra', [LabelAreaController::class, 'zebra'])->name('labels.zebra')->middleware('permission:labels.print');
    // Before any labels/zebra/{…} route, so "list" is never captured as a parameter.
    Route::get('/labels/zebra/list', [LabelAreaController::class, 'zebraList'])->name('labels.zebra-list')->middleware('permission:labels.print');
    Route::get('/labels/shelf-labels', [LabelAreaController::class, 'shelfLabels'])->name('labels.shelf-labels')->middleware('permission:labels.print');
    Route::post('/labels/print-a4', [LabelAreaController::class, 'printA4'])->name('labels.print-a4')->middleware('permission:labels.print');
    Route::get('/labels/preview-a4', [LabelAreaController::class, 'previewA4'])->name('labels.preview-a4')->middleware('permission:labels.print');
    Route::get('/labels/preview/{productId}', [LabelAreaController::class, 'previewLabel'])->name('labels.preview')->middleware('permission:labels.print');

    // Requeue product route
    Route::post('/labels/requeue', [LabelAreaController::class, 'requeueProduct'])->name('labels.requeue')->middleware('permission:labels.print');

    // Clear all labels route
    Route::post('/labels/clear-all', [LabelAreaController::class, 'clearAllLabels'])->name('labels.clear-all')->middleware('permission:labels.manage');
    Route::post('/labels/dismiss-all', [LabelAreaController::class, 'dismissAll'])->name('labels.dismiss-all')->middleware('permission:labels.manage');

    // Restore batch of labels route
    Route::post('/labels/restore-batch', [LabelAreaController::class, 'restoreBatch'])->name('labels.restore-batch')->middleware('permission:labels.manage');

    // Scanner routes
    Route::post('/labels/lookup-barcode', [LabelAreaController::class, 'lookupBarcode'])->name('labels.lookup-barcode')->middleware('permission:labels.print');
    Route::post('/labels/scan', [LabelAreaController::class, 'processBarcodeScan'])->name('labels.scan')->middleware('permission:labels.print');
    Route::get('/labels/queue', [LabelAreaController::class, 'queue'])->name('labels.queue')->middleware('permission:labels.print');
    Route::get('/labels/printed-today', [LabelAreaController::class, 'printedToday'])->name('labels.printed-today')->middleware('permission:labels.print');
    Route::post('/labels/dismiss', [LabelAreaController::class, 'dismiss'])->name('labels.dismiss')->middleware('permission:labels.print');

    // Label translation - debug
    Route::get('/labels/zpl-debug', fn () => view('labels.zpl-debug'))->name('labels.zpl-debug')->middleware('permission:labels.manage');

    // Barcode scanner test page
    Route::get('/labels/barcode-scan-test', fn () => view('labels.barcode-scan-test'))->name('labels.barcode-scan-test')->middleware('permission:labels.manage');

    Route::post('/labels/regenerate-zpl', [LabelAreaController::class, 'regenerateZpl'])->name('labels.regenerate-zpl')->middleware('permission:labels.manage');

    // Label translation - shared
    Route::post('/labels/print-zpl', [LabelAreaController::class, 'printZpl'])->name('labels.print-zpl')->middleware('permission:labels.print');

    // Zebra printer spool (lives on the printer host, not this machine)
    Route::get('/labels/printer-queue', [LabelAreaController::class, 'printerQueue'])->name('labels.printer-queue')->middleware('permission:labels.print');
    Route::post('/labels/printer-cancel', [LabelAreaController::class, 'cancelPrinterJob'])
        ->name('labels.printer-cancel')
        ->middleware('permission:labels.manage');

    // Label Translation - unified workflow
    Route::get('/labels/translate', [LabelTranslationController::class, 'index'])->name('labels.translate')->middleware('permission:labels.print');
    Route::post('/labels/translate/check', [LabelTranslationController::class, 'checkExisting'])->name('labels.translate.check')->middleware('permission:labels.print');
    Route::post('/labels/translate/upload', [LabelTranslationController::class, 'upload'])->name('labels.translate.upload')->middleware('permission:labels.print');
    Route::post('/labels/translate/save', [LabelTranslationController::class, 'save'])->name('labels.translate.save')->middleware('permission:labels.print');
    Route::get('/labels/translate/{translation}', [LabelTranslationController::class, 'show'])->name('labels.translate.show')->middleware('permission:labels.print');
    Route::post('/labels/translate/{translation}/print', [LabelTranslationController::class, 'print'])->name('labels.translate.print')->middleware('permission:labels.print');
    Route::patch('/labels/translate/{translation}/auto-print', [LabelTranslationController::class, 'toggleAutoPrint'])->name('labels.translate.toggle-auto-print')->middleware('permission:labels.print');

    // Zebra Label Storage (ZebraDesigner .prn exports)
    Route::prefix('labels/zebra/manage')->name('zebra-labels.')->group(function () {
        Route::get('/', [ZebraLabelController::class, 'index'])->name('index')->middleware('permission:labels.print');
        Route::get('/create', [ZebraLabelController::class, 'create'])->name('create')->middleware('permission:labels.manage');
        Route::post('/lookup-product', [ZebraLabelController::class, 'lookupProduct'])->name('lookup-product')->middleware('permission:labels.print');
        Route::post('/', [ZebraLabelController::class, 'store'])->name('store')->middleware('permission:labels.manage');
        Route::get('/{zebraLabel}', [ZebraLabelController::class, 'show'])->name('show')->middleware('permission:labels.print');
        Route::delete('/{zebraLabel}', [ZebraLabelController::class, 'destroy'])->name('destroy')->middleware('permission:labels.manage');
        Route::post('/{zebraLabel}/print', [ZebraLabelController::class, 'print'])->name('print')->middleware('permission:labels.print');
        Route::patch('/{zebraLabel}/copies', [ZebraLabelController::class, 'updateCopies'])->name('update-copies')->middleware('permission:labels.manage');
        Route::patch('/{zebraLabel}/fields', [ZebraLabelController::class, 'updateFields'])->name('update-fields')->middleware('permission:labels.manage');
        Route::patch('/{zebraLabel}/country', [ZebraLabelController::class, 'setCountry'])->name('set-country')->middleware('permission:labels.print');
    });

    // Dynamis invoice pricing: invoice PDF -> docket -> price each F&V line for the till
    Route::middleware('role:manager,admin')->group(function () {
        Route::post('/deliveries/dynamis-invoice', [\App\Http\Controllers\DynamisPricingController::class, 'store'])->name('deliveries.dynamis-invoice');
        Route::get('/deliveries/{delivery}/dynamis-pricing', [\App\Http\Controllers\DynamisPricingController::class, 'show'])->name('deliveries.dynamis-pricing.show');
        Route::post('/deliveries/{delivery}/dynamis-pricing/settings', [\App\Http\Controllers\DynamisPricingController::class, 'updateSettings'])->name('deliveries.dynamis-pricing.settings');
        Route::post('/deliveries/{delivery}/dynamis-pricing/lines/{line}/product', [\App\Http\Controllers\DynamisPricingController::class, 'link'])->name('deliveries.dynamis-pricing.link');
        Route::post('/deliveries/{delivery}/dynamis-pricing/lines/{line}/apply', [\App\Http\Controllers\DynamisPricingController::class, 'apply'])->name('deliveries.dynamis-pricing.apply');
        Route::post('/deliveries/{delivery}/dynamis-pricing/lines/{line}/skip', [\App\Http\Controllers\DynamisPricingController::class, 'skip'])->name('deliveries.dynamis-pricing.skip');
        Route::post('/deliveries/{delivery}/dynamis-pricing/lines/{line}/show-on-till', [\App\Http\Controllers\DynamisPricingController::class, 'showOnTill'])->name('deliveries.dynamis-pricing.show-on-till');
        Route::post('/deliveries/{delivery}/dynamis-pricing/lines/{line}/country', [\App\Http\Controllers\DynamisPricingController::class, 'country'])->name('deliveries.dynamis-pricing.country');
        Route::post('/deliveries/{delivery}/dynamis-pricing/lines/{line}/new-product', [\App\Http\Controllers\DynamisPricingController::class, 'createProduct'])->name('deliveries.dynamis-pricing.new-product');
    });

    // Fruit & Veg routes
    Route::prefix('fruit-veg')->name('fruit-veg.')->group(function () {
        Route::get('/', [FruitVegController::class, 'index'])->name('index')->middleware('permission:fruit_veg.operate');
        Route::get('/availability', [FruitVegController::class, 'availability'])->name('availability')->middleware('permission:fruit_veg.operate');
        Route::post('/availability/toggle', [FruitVegController::class, 'toggleAvailability'])->name('availability.toggle')->middleware('permission:fruit_veg.operate');
        Route::post('/availability/bulk', [FruitVegController::class, 'bulkAvailability'])->name('availability.bulk')->middleware('permission:fruit_veg.operate');
        Route::get('/prices', [FruitVegController::class, 'prices'])->name('prices')->middleware('permission:fruit_veg.manage');
        Route::post('/prices/update', [FruitVegController::class, 'updatePrice'])->name('prices.update')->middleware('permission:fruit_veg.manage');
        Route::get('/manage', [FruitVegController::class, 'manage'])->name('manage')->middleware('permission:fruit_veg.manage');
        Route::post('/thumbnails/prune', [FruitVegController::class, 'pruneThumbnails'])->name('thumbnails.prune')->middleware('permission:fruit_veg.manage');
        Route::get('/labels', [FruitVegController::class, 'labels'])->name('labels')->middleware('permission:fruit_veg.operate');
        Route::get('/labels/preview', [FruitVegController::class, 'previewLabels'])->name('labels.preview')->middleware('permission:fruit_veg.operate');
        Route::post('/labels/print', [FruitVegController::class, 'printLabels'])->name('labels.print')->middleware('permission:fruit_veg.operate');
        Route::post('/labels/printed', [FruitVegController::class, 'markLabelsPrinted'])->name('labels.printed')->middleware('permission:fruit_veg.operate');
        Route::post('/labels/clear-all', [FruitVegController::class, 'clearAllLabels'])->name('labels.clear-all')->middleware('permission:fruit_veg.operate');
        Route::post('/labels/restore-last', [FruitVegController::class, 'restoreLastPrintedBatch'])->name('labels.restore-last')->middleware('permission:fruit_veg.operate');
        Route::post('/labels/remove', [FruitVegController::class, 'removeFromLabels'])->name('labels.remove')->middleware('permission:fruit_veg.operate');
        Route::post('/labels/add', [FruitVegController::class, 'addToLabels'])->name('labels.add')->middleware('permission:fruit_veg.operate');
        Route::post('/display/update', [FruitVegController::class, 'updateDisplay'])->name('display.update')->middleware('permission:fruit_veg.manage');
        Route::post('/country/update', [FruitVegController::class, 'updateCountry'])->name('country.update')->middleware('permission:fruit_veg.manage');
        Route::post('/unit/update', [FruitVegController::class, 'updateUnit'])->name('unit.update')->middleware('permission:fruit_veg.manage');
        Route::post('/class/update', [FruitVegController::class, 'updateClass'])->name('class.update')->middleware('permission:fruit_veg.manage');
        Route::get('/countries', [FruitVegController::class, 'getCountries'])->name('countries')->middleware('permission:fruit_veg.operate');
        Route::get('/units', [FruitVegController::class, 'getUnits'])->name('units')->middleware('permission:fruit_veg.operate');
        Route::get('/classes', [FruitVegController::class, 'getClasses'])->name('classes')->middleware('permission:fruit_veg.operate');
        Route::get('/search', [FruitVegController::class, 'searchProducts'])->name('search')->middleware('permission:fruit_veg.operate');
        Route::get('/quick-search', [FruitVegController::class, 'quickSearch'])->name('quick-search')->middleware('permission:fruit_veg.operate');
        Route::get('/product/{code}', [FruitVegController::class, 'editProduct'])->name('product.edit')->middleware('permission:fruit_veg.manage');
        Route::post('/product/{code}/update-image', [FruitVegController::class, 'updateProductImage'])->name('product.update-image')->middleware('permission:fruit_veg.manage');
        Route::get('/product-image/{code}', [FruitVegController::class, 'productImage'])->name('product-image')->middleware('permission:fruit_veg.operate');
        Route::get('/sales', [FruitVegController::class, 'sales'])->name('sales')->middleware('permission:fruit_veg.manage');
        Route::get('/sales/data', [FruitVegController::class, 'getSalesData'])->name('sales.data')->middleware('permission:fruit_veg.manage');
        Route::get('/sales/product/{code}/daily', [FruitVegController::class, 'getProductDailySales'])->name('sales.product.daily')->middleware('permission:fruit_veg.manage');
        Route::get('/price-sync', [FruitVegController::class, 'priceSync'])->name('price-sync')->middleware('permission:fruit_veg.manage');
        Route::post('/price-sync/sync', [FruitVegController::class, 'syncPrice'])->name('price-sync.sync')->middleware('permission:fruit_veg.manage');
        Route::post('/price-sync/bulk-sync', [FruitVegController::class, 'bulkSyncPrices'])->name('price-sync.bulk-sync')->middleware('permission:fruit_veg.manage');

        // F&V Order Generation
        Route::middleware('permission:orders.manage')->group(function () {
            Route::get('/orders', [FruitVegController::class, 'orders'])->name('orders');
            Route::post('/orders', [FruitVegController::class, 'generateOrder'])->name('orders.generate');
            Route::post('/orders/generate-stream', [FruitVegController::class, 'generateOrderWithProgress'])->name('orders.generate-stream');
            Route::get('/orders/christmas-sales', [FruitVegController::class, 'orderChristmasSales'])->name('orders.christmas-sales');
            Route::get('/orders/range-sales', [FruitVegController::class, 'orderRangeSales'])->name('orders.range-sales');
            // Hand-made product groups ("Apples") totalled on the order review
            Route::post('/orders/groups', [FruitVegGroupController::class, 'store'])->name('orders.groups.store');
            Route::post('/orders/groups/remove', [FruitVegGroupController::class, 'remove'])->name('orders.groups.remove');
            Route::patch('/orders/groups/{group}', [FruitVegGroupController::class, 'update'])->name('orders.groups.update');
            Route::delete('/orders/groups/{group}', [FruitVegGroupController::class, 'destroy'])->name('orders.groups.destroy');
        });

        // Harvest log (own-farm produce, records only)
        Route::get('/harvest', [HarvestController::class, 'index'])->name('harvest')->middleware('permission:fruit_veg.operate');
        Route::post('/harvest/row', [HarvestController::class, 'saveRow'])->name('harvest.save-row')->middleware('permission:fruit_veg.operate');
        Route::get('/harvest/rows', [HarvestController::class, 'rows'])->name('harvest.rows')->middleware('permission:fruit_veg.operate');
        Route::get('/harvest/history', [HarvestController::class, 'history'])->name('harvest.history')->middleware('permission:fruit_veg.operate');
        Route::delete('/harvest/{harvest}', [HarvestController::class, 'destroy'])->name('harvest.destroy')->middleware('permission:fruit_veg.operate');

        // Waste log (till-visible F&V range + full-range search, instant save)
        Route::get('/waste', [WasteController::class, 'index'])->name('waste')->middleware('permission:fruit_veg.operate');
        Route::post('/waste/entry', [WasteController::class, 'entry'])->name('waste.entry')->middleware('permission:fruit_veg.operate');
        Route::get('/waste/rows', [WasteController::class, 'rows'])->name('waste.rows')->middleware('permission:fruit_veg.operate');
        Route::get('/waste/search', [WasteController::class, 'search'])->name('waste.search')->middleware('permission:fruit_veg.operate');
        Route::get('/waste/history', [WasteController::class, 'history'])->name('waste.history')->middleware('permission:fruit_veg.operate');
        Route::delete('/waste/{wasteLog}', [WasteController::class, 'destroy'])->name('waste.destroy')->middleware('permission:fruit_veg.operate');
    });

    // Coffee routes
    Route::prefix('coffee')->name('coffee.')->middleware('permission:coffee.manage')->group(function () {
        Route::get('/', [CoffeeController::class, 'index'])->name('index');
        Route::get('/products', [CoffeeController::class, 'products'])->name('products');
        Route::post('/visibility/toggle', [CoffeeController::class, 'toggleVisibility'])->name('visibility.toggle');

        // Coffee KDS Metadata management
        Route::get('/metadata', [CoffeeMetadataController::class, 'index'])->name('metadata.index');
        Route::put('/metadata/{metadata}', [CoffeeMetadataController::class, 'update'])->name('metadata.update');
        Route::post('/metadata', [CoffeeMetadataController::class, 'store'])->name('metadata.store');
        Route::delete('/metadata/{metadata}', [CoffeeMetadataController::class, 'destroy'])->name('metadata.destroy');
        Route::post('/metadata/add-syrups', [CoffeeMetadataController::class, 'addSpecificSyrups'])->name('metadata.add-syrups');
        Route::post('/metadata/sync-kds', [CoffeeMetadataController::class, 'syncKds'])->name('metadata.sync-kds');
        Route::post('/metadata/{metadata}/list-on-kds', [CoffeeMetadataController::class, 'listOnKds'])->name('metadata.list-on-kds');
        Route::get('/sales', [CoffeeController::class, 'sales'])->name('sales');
        Route::get('/sales/data', [CoffeeController::class, 'getSalesData'])->name('sales.data');
        Route::get('/sales/product/{code}/daily', [CoffeeController::class, 'getProductDailySales'])->name('sales.product.daily');
        Route::get('/product-image/{code}', [CoffeeController::class, 'productImage'])->name('product-image');
    });

    // Kitchen/Recipe Management routes
    Route::prefix('kitchen')->name('kitchen.')->middleware('permission:kitchen.manage')->group(function () {
        // Static routes first
        Route::get('/', [KitchenController::class, 'index'])->name('index');
        Route::get('/create', [KitchenController::class, 'create'])->name('create');
        Route::post('/', [KitchenController::class, 'store'])->name('store');

        // Kitchen Products (must be before {recipe} wildcard)
        Route::prefix('products')->name('products.')->group(function () {
            Route::get('/', [KitchenProductController::class, 'index'])->name('index');
            Route::get('/search', [KitchenProductController::class, 'search'])->name('search');
            Route::post('/toggle', [KitchenProductController::class, 'toggle'])->name('toggle');
            Route::delete('/{kitchenProduct}', [KitchenProductController::class, 'destroy'])->name('destroy');
        });

        // Ingredient Profiles (must be before {recipe} wildcard)
        Route::prefix('profiles')->name('profiles.')->group(function () {
            Route::get('/', [KitchenIngredientProfileController::class, 'index'])->name('index');
            Route::get('/create', [KitchenIngredientProfileController::class, 'create'])->name('create');
            Route::post('/', [KitchenIngredientProfileController::class, 'store'])->name('store');
            Route::get('/{profile}/edit', [KitchenIngredientProfileController::class, 'edit'])->name('edit');
            Route::put('/{profile}', [KitchenIngredientProfileController::class, 'update'])->name('update');
            Route::delete('/{profile}', [KitchenIngredientProfileController::class, 'destroy'])->name('destroy');
            Route::post('/recalculate-all', [KitchenIngredientProfileController::class, 'recalculateAll'])->name('recalculate-all');
            Route::post('/{profile}/recalculate', [KitchenIngredientProfileController::class, 'recalculate'])->name('recalculate');
        });

        // Wholesale pricing (must be before {recipe} wildcard)
        Route::prefix('wholesale')->name('wholesale.')->group(function () {
            Route::get('/', [KitchenWholesaleController::class, 'index'])->name('index');
            Route::post('/{recipe}', [KitchenWholesaleController::class, 'store'])->name('store');
        });

        // Kitchen supplier orders + standing order (must be before {recipe} wildcard)
        Route::prefix('orders')->name('orders.')->group(function () {
            Route::get('/', [KitchenOrderController::class, 'index'])->name('index');
            Route::get('/create', [KitchenOrderController::class, 'create'])->name('create');
            Route::post('/', [KitchenOrderController::class, 'store'])->name('store');
            Route::get('/{kitchenOrder}', [KitchenOrderController::class, 'show'])->name('show');
            Route::get('/{kitchenOrder}/csv', [KitchenOrderController::class, 'csv'])->name('csv');
        });
        Route::get('/standing-order', [KitchenOrderController::class, 'standing'])->name('standing-order.edit');
        Route::put('/standing-order', [KitchenOrderController::class, 'updateStanding'])->name('standing-order.update');

        // AJAX API endpoints (must be before {recipe} wildcard)
        Route::get('/api/products/search', [KitchenController::class, 'searchProducts'])->name('api.products.search');
        Route::get('/api/recipes/{recipe}/costs', [KitchenController::class, 'getRecipeCosts'])->name('api.costs');
        Route::post('/api/recipes/{recipe}/recalculate', [KitchenController::class, 'recalculateCosts'])->name('api.recalculate');
        Route::get('/api/profiles/search', [KitchenIngredientProfileController::class, 'search'])->name('api.profiles.search');
        Route::get('/api/profiles/products/search', [KitchenIngredientProfileController::class, 'searchProducts'])->name('api.profiles.products.search');

        // Ingredient management
        Route::put('/ingredients/{ingredient}', [KitchenController::class, 'updateIngredient'])->name('ingredients.update');
        Route::delete('/ingredients/{ingredient}', [KitchenController::class, 'removeIngredient'])->name('ingredients.remove');

        // Recipe wildcard routes (must be last)
        Route::get('/{recipe}', [KitchenController::class, 'show'])->name('show');
        Route::get('/{recipe}/organic-form', [KitchenController::class, 'organicRegistrationForm'])->name('organic-form');
        Route::get('/{recipe}/edit', [KitchenController::class, 'edit'])->name('edit');
        Route::put('/{recipe}', [KitchenController::class, 'update'])->name('update');
        Route::delete('/{recipe}', [KitchenController::class, 'destroy'])->name('destroy');
        Route::post('/{recipe}/ingredients', [KitchenController::class, 'addIngredient'])->name('ingredients.add');
        Route::post('/{recipe}/scale', [KitchenController::class, 'saveScaledRecipe'])->name('scale');
    });

    // Categories management routes
    Route::prefix('categories')->name('categories.')->group(function () {
        Route::middleware('permission:categories.view')->group(function () {
            Route::get('/', [CategoriesController::class, 'index'])->name('index');
            Route::get('/{category}', [CategoriesController::class, 'show'])->name('show');
            Route::get('/{category}/products', [CategoriesController::class, 'products'])->name('products');
            Route::get('/{category}/sales', [CategoriesController::class, 'sales'])->name('sales');
            Route::get('/{category}/sales/data', [CategoriesController::class, 'getSalesData'])->name('sales.data');
            Route::get('/{category}/sales/product/{code}/daily', [CategoriesController::class, 'getProductDailySales'])->name('sales.product.daily');
            Route::get('/{category}/dashboard-data', [CategoriesController::class, 'getDashboardData'])->name('dashboard.data');
        });
        Route::middleware('permission:categories.manage')->group(function () {
            Route::post('/visibility/toggle', [CategoriesController::class, 'toggleVisibility'])->name('visibility.toggle');
            Route::post('/category-visibility/toggle', [CategoriesController::class, 'toggleCategoryVisibility'])->name('category-visibility.toggle');
        });
        Route::middleware('permission:categories.view')->group(function () {
            Route::get('/product-image/{code}', [CategoriesController::class, 'productImage'])->name('product-image');
        });
    });

    // Delivery management routes
    Route::middleware('permission:deliveries.manage')->group(function () {
        Route::resource('deliveries', DeliveryController::class)->except(['edit', 'update']);
        Route::post('/deliveries/detect-supplier', [DeliveryController::class, 'detectSupplier'])->name('deliveries.detect-supplier');
        Route::post('/deliveries/parse-pdf', [DeliveryController::class, 'parsePdf'])->name('deliveries.parse-pdf');
        Route::post('/deliveries/store-pdf', [DeliveryController::class, 'storePdf'])->name('deliveries.store-pdf');
        Route::post('/deliveries/parse-xlsx', [DeliveryController::class, 'parseXlsx'])->name('deliveries.parse-xlsx');
        Route::post('/deliveries/ai-suggest-xlsx', [DeliveryController::class, 'aiSuggestXlsx'])->name('deliveries.ai-suggest-xlsx');
        Route::post('/deliveries/store-xlsx', [DeliveryController::class, 'storeXlsx'])->name('deliveries.store-xlsx');
        Route::patch('/deliveries/{delivery}/items/{item}/price', [DeliveryController::class, 'updateItemPrice'])->name('deliveries.update-item-price');
        Route::patch('/deliveries/{delivery}/items/{item}/barcode', [DeliveryController::class, 'updateItemBarcode'])->name('deliveries.update-item-barcode');
        Route::post('/deliveries/{delivery}/toggle-order-stock', [DeliveryController::class, 'toggleOrderStock'])->name('deliveries.toggle-order-stock');
        Route::post('/deliveries/{delivery}/expected-date', [DeliveryController::class, 'updateExpectedDate'])->name('deliveries.expected-date');
        Route::post('/deliveries/{delivery}/update-costs', [DeliveryController::class, 'updateCosts'])->name('deliveries.update-costs');
        Route::post('/deliveries/{delivery}/sync-legacy', [DeliveryController::class, 'syncToLegacy'])->name('deliveries.sync-legacy');
        Route::get('/deliveries/{delivery}/lookup-supplier-code/{code}', [DeliveryController::class, 'lookupSupplierCode'])->name('deliveries.lookup-supplier-code');
        Route::delete('/deliveries/{delivery}/unparsed-lines/{index}', [DeliveryController::class, 'resolveUnparsedLine'])->name('deliveries.resolve-unparsed-line');
        Route::post('/deliveries/{delivery}/items', [DeliveryController::class, 'createDeliveryItem'])->name('deliveries.create-item');
        Route::post('/delivery-items/{item}/refresh-barcode', [DeliveryController::class, 'refreshBarcode'])->name('delivery-items.refresh-barcode');
        Route::get('/deliveries/{delivery}/debug-images', [DeliveryController::class, 'debugImages'])->name('deliveries.debug-images');
        Route::post('/deliveries/{delivery}/resolve-images', [DeliveryController::class, 'resolveImages'])->name('deliveries.resolve-images');
        Route::post('/deliveries/{delivery}/resolve-images-batch', [DeliveryController::class, 'resolveImagesBatch'])->name('deliveries.resolve-images-batch');

        // Delivery Documents
        Route::get('/deliveries/{delivery}/documents', [DeliveryDocumentController::class, 'index'])->name('deliveries.documents.index');
        Route::get('/delivery-documents/{document}/view', [DeliveryDocumentController::class, 'view'])->name('delivery-documents.view');
        Route::get('/delivery-documents/{document}/viewer', [DeliveryDocumentController::class, 'viewEmbedded'])->name('delivery-documents.viewer');
        Route::get('/delivery-documents/{document}/viewer-minimal', [DeliveryDocumentController::class, 'viewEmbeddedMinimal'])->name('delivery-documents.viewer-minimal');
        Route::get('/delivery-documents/{document}/download', [DeliveryDocumentController::class, 'download'])->name('delivery-documents.download');
        Route::delete('/delivery-documents/{document}', [DeliveryDocumentController::class, 'destroy'])->name('delivery-documents.destroy');

        // Barrel Codes management (deposit items from deliveries)
        Route::get('/barrel-codes', [BarrelCodeController::class, 'index'])->name('barrel-codes.index');
        Route::get('/barrel-codes/{barrelCode}/edit', [BarrelCodeController::class, 'edit'])->name('barrel-codes.edit');
        Route::put('/barrel-codes/{barrelCode}', [BarrelCodeController::class, 'update'])->name('barrel-codes.update');
        Route::get('/barrel-codes/{barrelCode}/image', [BarrelCodeController::class, 'image'])->name('barrel-codes.image');
        Route::post('/barrel-codes/{barrelCode}/image', [BarrelCodeController::class, 'updateImage'])->name('barrel-codes.update-image');
        Route::delete('/barrel-codes/{barrelCode}/image', [BarrelCodeController::class, 'removeImage'])->name('barrel-codes.remove-image');

        // Customer bottle deposits (docs/deposit/)
        Route::get('/deposits', [DepositController::class, 'index'])->name('deposits.index');
        Route::patch('/deposits/tiers/{barrelCode}', [DepositController::class, 'updateTier'])->name('deposits.tiers.update');
        Route::post('/deposits/products', [DepositController::class, 'storeProduct'])->name('deposits.products.store');
        Route::post('/deposits/products/confirm-all', [DepositController::class, 'confirmAll'])->name('deposits.products.confirm-all');
        Route::patch('/deposits/products/{productDeposit}', [DepositController::class, 'updateProduct'])->name('deposits.products.update');
        Route::delete('/deposits/products/{productDeposit}', [DepositController::class, 'destroyProduct'])->name('deposits.products.destroy');
        Route::patch('/deposits/products/{productDeposit}/price', [DepositController::class, 'priceReview'])->name('deposits.products.price');
        Route::patch('/deposits/settings', [DepositController::class, 'updateSettings'])->name('deposits.settings');
        Route::post('/deposits/refresh', [DepositController::class, 'refresh'])->name('deposits.refresh');
        Route::post('/deposits/sync', [DepositController::class, 'sync'])->name('deposits.sync');
    });

    // Delivery Legacy (Invoice Match) - replicates legacy PHP workflow
    Route::prefix('delivery-legacy')->name('delivery-legacy.')->middleware('permission:deliveries.process')->group(function () {
        Route::get('/', [DeliveryLegacyController::class, 'index'])->name('index');
        Route::get('/match', [DeliveryLegacyController::class, 'match'])->name('match');
        Route::get('/items', [DeliveryLegacyController::class, 'items'])->name('items');
        Route::post('/create-session', [DeliveryLegacyController::class, 'createSession'])->name('create-session');
        Route::patch('/scan-item', [DeliveryLegacyController::class, 'updateScannedQuantity'])->name('update-quantity');
        Route::post('/scan-increment', [DeliveryLegacyController::class, 'incrementScanQuantity'])->name('scan-increment');
        Route::patch('/update-case-units', [DeliveryLegacyController::class, 'updateCaseUnits'])->name('update-case-units');
        Route::post('/save-outer-barcode', [DeliveryLegacyController::class, 'saveOuterBarcode'])->name('save-outer-barcode');
        Route::post('/complete', [DeliveryLegacyController::class, 'completeDelivery'])->name('complete');
        Route::post('/undo-complete', [DeliveryLegacyController::class, 'undoComplete'])
            ->name('undo-complete')
            ->middleware('permission:deliveries.manage');
        Route::post('/merge-sessions', [DeliveryLegacyController::class, 'mergeSessions'])->name('merge-sessions');
        Route::patch('/change-supplier', [DeliveryLegacyController::class, 'changeSupplier'])->name('change-supplier');
        Route::delete('/delete-session', [DeliveryLegacyController::class, 'deleteSession'])->name('delete-session');
        Route::post('/resolve-images-batch', [DeliveryLegacyController::class, 'resolveImagesBatch'])->name('resolve-images-batch');
        Route::post('/deviation-report', [DeliveryLegacyController::class, 'deviationReport'])->name('deviation-report');
        Route::post('/goods-return-sheet', [DeliveryLegacyController::class, 'goodsReturnSheet'])->name('goods-return-sheet');
        Route::post('/print-translations', [DeliveryLegacyController::class, 'printTranslations'])->name('print-translations');
        Route::get('/translatable-products', [DeliveryLegacyController::class, 'translatableProducts'])->name('translatable-products');
        Route::post('/undo-last-print', [DeliveryLegacyController::class, 'undoLastPrint'])
            ->name('undo-last-print')
            ->middleware('permission:deliveries.manage');
    });

    // Order Management mockup routes (for UI testing)
    Route::middleware('role:admin')->group(function () {
        Route::get('/orders/mockups', fn () => view('orders.mockup-index'))->name('orders.mockups');
        Route::get('/orders/mockup/1-charts', fn () => view('orders.mockup-1-charts'))->name('orders.mockup.1');
        Route::get('/orders/mockup/2-compact', fn () => view('orders.mockup-2-compact'))->name('orders.mockup.2');
        Route::get('/orders/mockup/3-dashboard', fn () => view('orders.mockup-3-dashboard'))->name('orders.mockup.3');
        Route::get('/orders/mockup/layout-experiments', fn () => view('orders.mockup-layout-experiments'))->name('orders.mockup.layout-experiments');
        Route::get('/orders/mockup/layout-experiments2', fn () => view('orders.mockup-layout-experiments2'))->name('orders.mockup.layout-experiments2');
        Route::get('/orders/mockup/layout-experiments4', fn () => view('orders.mockup-layout-experiments4'))->name('orders.mockup.layout-experiments4');
        Route::get('/orders/mockup/layout-experiments3', fn () => view('orders.mockup-layout-experiments3'))->name('orders.mockup.layout-experiments3');

        // Real data mockup (Vico supplier)
        Route::get('/orders/mockup/vico-live', [OrderController::class, 'mockupVicoLive'])->name('orders.mockup.vico-live');
    });

    // Order Management routes
    Route::middleware('permission:orders.manage')->group(function () {
        Route::post('/orders/generate-stream', [OrderController::class, 'storeWithProgress'])->name('orders.generate-stream');
        // Must stay above Route::resource: orders/{order} would otherwise match "compare".
        Route::get('/orders/compare', [OrderController::class, 'compare'])->name('orders.compare');
        Route::post('/orders/compare/difference', [OrderController::class, 'storeDifference'])->name('orders.compare.difference');
        Route::post('/orders/compare/selection', [OrderController::class, 'storeSelection'])->name('orders.compare.selection');
        Route::resource('orders', OrderController::class);
        Route::post('/orders/{order}/complete', [OrderController::class, 'complete'])->name('orders.complete');
        Route::post('/orders/{order}/duplicate', [OrderController::class, 'duplicate'])->name('orders.duplicate');
        Route::get('/orders/{order}/export', [OrderController::class, 'export'])->name('orders.export');
        Route::get('/orders/{order}/grid-view', [OrderController::class, 'gridView'])->name('orders.grid-view');
        Route::get('/orders/{order}/layout-a2', [OrderController::class, 'showLayoutA2'])->name('orders.layout-a2');
        Route::get('/orders/{order}/layout-a2-dense', [OrderController::class, 'showLayoutA2Dense'])->name('orders.layout-a2-dense');
        Route::get('/orders/{order}/christmas-review', [OrderController::class, 'showChristmasReview'])->name('orders.christmas-review');
        Route::get('/orders/{order}/statistics', [OrderController::class, 'statistics'])->name('orders.statistics');
        Route::patch('/orders/{order}/coverage-overrides', [OrderController::class, 'updateCategoryCoverage'])->name('orders.coverage-overrides');
        Route::get('/orders/{order}/product-search', [OrderController::class, 'searchProducts'])->name('orders.product-search');
        Route::get('/orders/{order}/dormant-products', [OrderController::class, 'dormantProducts'])->name('orders.dormant-products');
        Route::get('/orders/{order}/christmas-sales', [OrderController::class, 'christmasSales'])->name('orders.christmas-sales');
        Route::get('/orders/{order}/range-sales', [OrderController::class, 'rangeSales'])->name('orders.range-sales');
        Route::post('/orders/{order}/add-product', [OrderController::class, 'addProduct'])->name('orders.add-product');
        Route::patch('/order-items/{orderItem}/quantity', [OrderController::class, 'updateQuantity'])->name('order-items.update-quantity');
        Route::patch('/order-items/{orderItem}/cases', [OrderController::class, 'updateCaseQuantity'])->name('order-items.update-cases');
        Route::patch('/order-items/{orderItem}/cost', [OrderController::class, 'updateItemCost'])->name('order-items.update-cost');
        Route::patch('/order-items/{orderItem}/priority', [OrderController::class, 'updateItemPriority'])->name('order-items.update-priority');
        Route::post('/orders/{order}/bulk-update', [OrderController::class, 'bulkUpdate'])->name('orders.bulk-update');
        Route::post('/orders/{order}/auto-approve-safe', [OrderController::class, 'autoApproveSafeItems'])->name('orders.auto-approve-safe');
        Route::post('/products/update-priority', [OrderController::class, 'updateProductPriority'])->name('products.update-priority');
    });

    // User Management routes (protected by permissions)
    // Trusted shop-floor devices and the switch log (cycle 27). Trusting is a
    // Shop-menu action on the device itself; this is the office half — see it,
    // revoke it, read who took over which tablet.
    Route::middleware('role:manager,admin')->group(function () {
        Route::get('/shop-devices', [\App\Http\Controllers\ShopDeviceAdminController::class, 'index'])
            ->name('shop-devices.index');
        Route::post('/shop-devices/{device}/revoke', [\App\Http\Controllers\ShopDeviceAdminController::class, 'revoke'])
            ->name('shop-devices.revoke');
    });

    Route::prefix('users')->name('users.')->group(function () {
        Route::get('/', [UserManagementController::class, 'index'])
            ->middleware('permission:users.view')
            ->name('index');
        Route::get('/create', [UserManagementController::class, 'create'])
            ->middleware('permission:users.create')
            ->name('create');
        Route::post('/', [UserManagementController::class, 'store'])
            ->middleware('permission:users.create')
            ->name('store');
        Route::get('/{user}/edit', [UserManagementController::class, 'edit'])
            ->middleware('permission:users.edit')
            ->name('edit');
        Route::patch('/{user}', [UserManagementController::class, 'update'])
            ->middleware('permission:users.edit')
            ->name('update');
        Route::delete('/{user}', [UserManagementController::class, 'destroy'])
            ->middleware('permission:users.delete')
            ->name('destroy');
    });

    // Settings routes
    Route::middleware('permission:settings.view')->group(function () {
        Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::post('/settings/clear-cache', [SettingsController::class, 'clearCache'])->name('settings.clear-cache');
        Route::get('/settings/system-info', [SettingsController::class, 'systemInfo'])->name('settings.system-info');
    });

    // KDS (Kitchen Display System) routes
    Route::prefix('kds')->name('kds.')->middleware('permission:kds.access')->group(function () {
        Route::get('/', [KdsController::class, 'index'])->name('index');
        Route::get('/orders', [KdsController::class, 'getOrders'])->name('orders');
        Route::post('/orders/{kdsOrder}/status', [KdsController::class, 'updateStatus'])->name('update-status');
        Route::get('/stream', [KdsController::class, 'stream'])->name('stream');
        Route::post('/poll', [KdsController::class, 'pollNewOrders'])->name('poll');
        Route::post('/clear-completed', [KdsController::class, 'clearCompleted'])->name('clear-completed');
        Route::post('/clear-all', [KdsController::class, 'clearAll'])->name('clear-all');
        Route::get('/realtime-check', [\App\Http\Controllers\KdsRealtimeController::class, 'checkNewOrders'])->name('realtime-check');

        // KDS product allow-list (controls which POS products feed the KDS)
        Route::get('/products', [KdsProductController::class, 'index'])->name('products.index');
        Route::get('/products/search', [KdsProductController::class, 'searchPos'])->name('products.search');
        Route::get('/products/pos-categories', [KdsProductController::class, 'posCategories'])->name('products.pos-categories');
        Route::post('/products/bulk-add', [KdsProductController::class, 'bulkAddCategory'])->name('products.bulk-add');
        Route::post('/products', [KdsProductController::class, 'store'])->name('products.store');
        Route::patch('/products/{kdsProduct}', [KdsProductController::class, 'update'])->name('products.update');
        Route::delete('/products/{kdsProduct}', [KdsProductController::class, 'destroy'])->name('products.destroy');
    });

    // Sales Import routes
    Route::prefix('sales-import')->name('sales-import.')->middleware('permission:sales.import_data')->group(function () {
        Route::get('/', [SalesImportController::class, 'index'])->name('index');
        Route::post('/daily', [SalesImportController::class, 'runDailyImport'])->name('run-daily');
        Route::post('/monthly', [SalesImportController::class, 'runMonthlySummaries'])->name('run-monthly');
        Route::post('/create-test-data', [SalesImportController::class, 'createTestData'])->name('create-test-data');
        Route::post('/performance-test', [SalesImportController::class, 'performanceTest'])->name('performance-test');
        Route::get('/logs', [SalesImportController::class, 'getImportLogs'])->name('logs');
        Route::post('/clear-data', [SalesImportController::class, 'clearData'])->name('clear-data');

        // Validation routes
        Route::get('/validation', [SalesImportController::class, 'validation'])->name('validation');
        Route::post('/validate-data', [SalesImportController::class, 'validateData'])->name('validate-data');
        Route::post('/comparison-data', [SalesImportController::class, 'getComparisonData'])->name('comparison-data');
        Route::post('/daily-summary', [SalesImportController::class, 'getDailySummary'])->name('daily-summary');
        Route::post('/category-validation', [SalesImportController::class, 'getCategoryValidation'])->name('category-validation');
        Route::post('/find-gaps', [SalesImportController::class, 'findGaps'])->name('find-gaps');
        Route::post('/find-daily-discrepancies', [SalesImportController::class, 'findDailyDiscrepancies'])->name('find-daily-discrepancies');

        // Accounting data routes (sales_accounting_daily + stock_transfer_daily)
        Route::post('/accounting-import', [SalesImportController::class, 'runAccountingImport'])->name('accounting-import');
        Route::post('/accounting-gaps', [SalesImportController::class, 'findAccountingGaps'])->name('accounting-gaps');
    });

    // Udea scraping test routes
    Route::prefix('tests')->name('tests.')->middleware('role:admin')->group(function () {
        Route::get('/guzzle', [TestScraperController::class, 'guzzleLogin'])->name('guzzle');
        Route::get('/client', [TestScraperController::class, 'clientFetch'])->name('client');
        Route::get('/dashboard', [TestScraperController::class, 'dashboard'])->name('dashboard');
        Route::get('/customer-price/{productCode}', [TestScraperController::class, 'testCustomerPrice'])->name('customer-price');
        Route::get('/language-debug', [\App\Http\Controllers\LanguageDebugController::class, 'testLanguageControl'])->name('language-debug');
        Route::get('/english-search-test', [\App\Http\Controllers\EnglishSearchTestController::class, 'testEnglishSearch'])->name('english-search-test');
        Route::get('/authentication-test', [\App\Http\Controllers\AuthenticationTestController::class, 'testAuthentication'])->name('authentication-test');
        Route::get('/language-flag-test', [\App\Http\Controllers\LanguageFlagTestController::class, 'testLanguageFlag'])->name('language-flag-test');
        Route::get('/specific-product-test', [\App\Http\Controllers\SpecificProductTestController::class, 'testSpecificProduct'])->name('specific-product-test');

        // Test hub - central index of all test pages
        Route::get('/hub', fn () => view('tests.hub'))->name('hub');

        // Phase 2 component testing
        Route::get('/phase2-components', function () {
            return view('test-phase2');
        })->name('phase2-components');

        // Phase 3 tab group component testing
        Route::get('/tab-group', function () {
            return view('test-tab-group');
        })->name('tab-group');
    });

    // Debug routes for testing supplier tables
    Route::middleware('role:admin')->group(function () {
        Route::get('/debug/suppliers', function () {
            try {
                // Test 1: Check if we can query suppliers table
                $suppliers = \DB::connection('pos')->table('suppliers')->limit(5)->get();

                // Test 2: Check if we can query supplier_link table
                $supplierLinks = \DB::connection('pos')->table('supplier_link')->limit(5)->get();

                // Test 3: Get table structure
                $supplierColumns = \DB::connection('pos')->getSchemaBuilder()->getColumnListing('suppliers');
                $linkColumns = \DB::connection('pos')->getSchemaBuilder()->getColumnListing('supplier_link');

                // Test 4: Try using the models
                $supplierModel = \App\Models\Supplier::first();
                $linkModel = \App\Models\SupplierLink::first();

                return view('debug.suppliers', compact(
                    'suppliers',
                    'supplierLinks',
                    'supplierColumns',
                    'linkColumns',
                    'supplierModel',
                    'linkModel'
                ));
            } catch (\Exception $e) {
                return 'Error: '.$e->getMessage();
            }
        });

        Route::get('/debug/product-suppliers', function () {
            // Get some products and check if they have supplier links
            $products = \App\Models\Product::limit(10)->get();
            $results = [];

            foreach ($products as $product) {
                $supplierLink = \App\Models\SupplierLink::where('Barcode', $product->CODE)->first();
                $stocking = \App\Models\Stocking::where('Barcode', $product->CODE)->first();
                $results[] = [
                    'product_id' => $product->ID,
                    'product_code' => $product->CODE,
                    'product_name' => $product->NAME,
                    'has_supplier_link' => $supplierLink ? 'YES' : 'NO',
                    'supplier_id' => $supplierLink ? $supplierLink->SupplierID : null,
                    'supplier_name' => $supplierLink && $supplierLink->supplier ? $supplierLink->supplier->Supplier : null,
                    'is_stocked' => $stocking ? 'YES' : 'NO',
                ];
            }

            return view('debug.product-suppliers', compact('results'));
        });

        Route::get('/debug/stock', function () {
            try {
                // Test 1: Check raw STOCKCURRENT data
                $stockData = \DB::connection('pos')->table('STOCKCURRENT')->limit(10)->get();

                // Test 2: Check specific product IDs and their stock
                $products = \App\Models\Product::limit(5)->get();
                $stockTests = [];

                foreach ($products as $product) {
                    $rawStock = \DB::connection('pos')
                        ->table('STOCKCURRENT')
                        ->where('PRODUCT', $product->ID)
                        ->first();

                    $modelStock = \App\Models\StockCurrent::where('PRODUCT', $product->ID)->first();

                    $stockTests[] = [
                        'product_id' => $product->ID,
                        'product_name' => $product->NAME,
                        'raw_stock_query' => $rawStock ? $rawStock->UNITS : 'NOT FOUND',
                        'model_stock_query' => $modelStock ? $modelStock->UNITS : 'NOT FOUND',
                        'getCurrentStock_method' => $product->getCurrentStock(),
                    ];
                }

                // Test 3: Check if any products have stock relationships
                $productsWithStock = \App\Models\Product::with('stockCurrent')->limit(10)->get();

                return view('debug.stock', compact('stockData', 'stockTests', 'productsWithStock'));

            } catch (\Exception $e) {
                return 'Error: '.$e->getMessage();
            }
        });
    });

    // Till Review routes
    Route::prefix('till-review')->name('till-review.')->middleware('permission:till_review.view')->group(function () {
        Route::get('/', [\App\Http\Controllers\TillReviewController::class, 'index'])->name('index');
        Route::get('/summary', [\App\Http\Controllers\TillReviewController::class, 'getSummary'])->name('summary');
        Route::get('/transactions', [\App\Http\Controllers\TillReviewController::class, 'getTransactions'])->name('transactions');
        Route::get('/hourly-sales', [\App\Http\Controllers\TillReviewController::class, 'getHourlySales'])->name('hourly-sales');
        Route::get('/cache-status', [\App\Http\Controllers\TillReviewController::class, 'getCacheStatus'])->name('cache-status');
        Route::post('/refresh-cache', [\App\Http\Controllers\TillReviewController::class, 'refreshCache'])->name('refresh-cache');
        Route::get('/export', [\App\Http\Controllers\TillReviewController::class, 'export'])->name('export');
    });

    // Cash Reconciliation (till count rewrite, 2026-11-07): the office page, the
    // legacy re-import for pre-cut-over days, and the CSV export.
    Route::prefix('cash-reconciliation')->name('cash-reconciliation.')->middleware('permission:cash_reconciliation.view')->group(function () {
        Route::get('/', [\App\Http\Controllers\Management\CashReconciliationController::class, 'index'])->name('index');
        Route::post('/sync', [\App\Http\Controllers\Management\CashReconciliationController::class, 'sync'])
            ->middleware('role:admin,manager')
            ->name('sync');
        Route::get('/export', [\App\Http\Controllers\Management\CashReconciliationController::class, 'export'])
            ->middleware('permission:cash_reconciliation.export')
            ->name('export');
    });

    // The till count's JSON endpoints, shared by the Shop screen and the office page.
    Route::prefix('till-count')->name('till-count.')->middleware('permission:cash_reconciliation.create')->group(function () {
        Route::post('/identify', [\App\Http\Controllers\Cash\TillCountController::class, 'identify'])->name('identify');
        Route::post('/forget', [\App\Http\Controllers\Cash\TillCountController::class, 'forget'])->name('forget');
        Route::post('/store', [\App\Http\Controllers\Cash\TillCountController::class, 'store'])->name('store');
    });

    // Financial Management routes
    Route::prefix('management')->name('management.')->middleware(['role:admin,manager'])->group(function () {
        // Bank Statement Import
        Route::prefix('bank-statements')->name('bank-statements.')->group(function () {
            Route::get('/', [BankStatementController::class, 'index'])->name('index');
            Route::post('/', [BankStatementController::class, 'store'])->name('store');
            Route::get('/reconciliation', [BankStatementController::class, 'reconciliation'])->name('reconciliation');
            Route::get('/status', [BankStatementController::class, 'getProcessingStatus'])->name('status');
            Route::get('/history', [BankStatementController::class, 'getUploadHistory'])->name('history');
            Route::delete('/delete', [BankStatementController::class, 'deleteUpload'])->name('delete');
            Route::post('/cleanup-duplicates', [BankStatementController::class, 'cleanupDuplicates'])->name('cleanup-duplicates');

            // Analysis routes
            Route::get('/analysis', [\App\Http\Controllers\Financials\BankStatementAnalysisController::class, 'index'])->name('analysis');
            Route::post('/analysis/match', [\App\Http\Controllers\Financials\BankStatementAnalysisController::class, 'matchTransaction'])->name('analysis.match');
            Route::post('/analysis/unmatch', [\App\Http\Controllers\Financials\BankStatementAnalysisController::class, 'unmatchTransaction'])->name('analysis.unmatch');
            Route::post('/analysis/refresh-pos', [\App\Http\Controllers\Financials\BankStatementAnalysisController::class, 'refreshPOSData'])->name('analysis.refresh-pos');
            Route::get('/analysis/export', [\App\Http\Controllers\Financials\BankStatementAnalysisController::class, 'export'])->name('analysis.export');
            Route::post('/analysis/suggest', [\App\Http\Controllers\Financials\BankStatementAnalysisController::class, 'suggestMatches'])->name('analysis.suggest');
        });

        // Card Transaction Reconciliation
        Route::prefix('card-reconciliation')->name('card-reconciliation.')->group(function () {
            Route::get('/', [CardReconciliationController::class, 'index'])->name('index');
            Route::post('/', [CardReconciliationController::class, 'store'])->name('store');
            Route::get('/status/{batchId}', [CardReconciliationController::class, 'status'])->name('status');
            Route::get('/transactions', [CardReconciliationController::class, 'transactions'])->name('transactions');
            Route::post('/match', [CardReconciliationController::class, 'match'])->name('match');
            Route::post('/unmatch', [CardReconciliationController::class, 'unmatch'])->name('unmatch');
            Route::get('/nearby-payments', [CardReconciliationController::class, 'nearbyPayments'])->name('nearby-payments');
            Route::get('/export', [CardReconciliationController::class, 'export'])->name('export');
            Route::match(['get', 'post'], '/settings', [CardReconciliationController::class, 'settings'])->name('settings');
            Route::delete('/delete', [CardReconciliationController::class, 'deleteBatch'])->name('delete');
            Route::post('/reprocess', [CardReconciliationController::class, 'reprocess'])->name('reprocess');
            Route::get('/preview-auto-match', [CardReconciliationController::class, 'previewAutoMatch'])->name('preview-auto-match');
            Route::post('/auto-match', [CardReconciliationController::class, 'autoMatchBatch'])->name('auto-match');

            // Terminal-Till Mappings
            Route::get('/terminal-mappings', [CardReconciliationController::class, 'terminalMappings'])->name('terminal-mappings');
            Route::post('/terminal-mappings', [CardReconciliationController::class, 'saveTerminalMapping'])->name('save-terminal-mapping');
            Route::delete('/terminal-mappings/{mapping}', [CardReconciliationController::class, 'deleteTerminalMapping'])->name('delete-terminal-mapping');
        });

        // Financial Dashboard
        Route::get('/financial/dashboard', [\App\Http\Controllers\Management\FinancialDashboardController::class, 'index'])
            ->name('financial.dashboard');

        // Sales Review
        Route::get('/sales-review', [\App\Http\Controllers\Management\SalesReviewController::class, 'index'])
            ->name('sales-review.index');
        Route::get('/sales-review/hourly', [\App\Http\Controllers\Management\SalesReviewController::class, 'hourly'])
            ->name('sales-review.hourly');

        // Supplier Sales (one supplier's products ranked by sales and consistency)
        Route::get('/supplier-sales', [\App\Http\Controllers\Management\SupplierSalesController::class, 'index'])
            ->name('supplier-sales.index');

        // Profit & Loss
        Route::get('/profit-loss', [\App\Http\Controllers\Management\ProfitLossController::class, 'index'])
            ->name('profit-loss.index');

        // Wages Management
        Route::get('/wages', [\App\Http\Controllers\Management\WageController::class, 'index'])
            ->name('wages.index');
        Route::post('/wages/upload', [\App\Http\Controllers\Management\WageController::class, 'upload'])
            ->name('wages.upload');
        Route::delete('/wages/year/{year}', [\App\Http\Controllers\Management\WageController::class, 'destroyYear'])
            ->name('wages.destroy-year');
        Route::delete('/wages/{wageEntry}', [\App\Http\Controllers\Management\WageController::class, 'destroy'])
            ->name('wages.destroy');

        // Electricity: consumption and cost from the bills (docs/features/electricity.md)
        Route::prefix('electricity')->name('electricity.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Management\ElectricityController::class, 'index'])->name('index');
            Route::get('/meter-split.csv', [\App\Http\Controllers\Management\ElectricityController::class, 'meterSplitCsv'])->name('meter-split');
            Route::patch('/meters/{meter}', [\App\Http\Controllers\Management\ElectricityController::class, 'updateMeter'])->name('meters.update');
            Route::get('/bills', [\App\Http\Controllers\Management\ElectricityBillController::class, 'index'])->name('bills.index');
            Route::post('/bills', [\App\Http\Controllers\Management\ElectricityBillController::class, 'store'])->name('bills.store');
            Route::post('/bills/import-from-invoices', [\App\Http\Controllers\Management\ElectricityBillController::class, 'importFromInvoices'])->name('bills.import-from-invoices');
            Route::get('/bills/{bill}', [\App\Http\Controllers\Management\ElectricityBillController::class, 'show'])->name('bills.show');
            Route::put('/bills/{bill}', [\App\Http\Controllers\Management\ElectricityBillController::class, 'update'])->name('bills.update');
            Route::post('/bills/{bill}/confirm', [\App\Http\Controllers\Management\ElectricityBillController::class, 'confirm'])->name('bills.confirm');
            Route::post('/bills/{bill}/reread', [\App\Http\Controllers\Management\ElectricityBillController::class, 'reread'])->name('bills.reread');
            Route::delete('/bills/{bill}', [\App\Http\Controllers\Management\ElectricityBillController::class, 'destroy'])->name('bills.destroy');
            Route::get('/bills/{bill}/pdf', [\App\Http\Controllers\Management\ElectricityBillController::class, 'pdf'])->name('bills.pdf');
        });

        // VAT Dashboard
        Route::prefix('vat-dashboard')->name('vat-dashboard.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Management\VatDashboardController::class, 'index'])->name('index');
            Route::get('/history', [\App\Http\Controllers\Management\VatDashboardController::class, 'history'])->name('history');
        });

        // VAT on Purchases Report
        Route::get('/vat-purchases', [\App\Http\Controllers\Management\VatPurchasesController::class, 'index'])
            ->name('vat-purchases.index');
        Route::get('/vat-purchases/export', [\App\Http\Controllers\Management\VatPurchasesController::class, 'export'])
            ->name('vat-purchases.export');

        // VAT Returns Management
        Route::prefix('vat-returns')->name('vat-returns.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Management\VatReturnController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Management\VatReturnController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Management\VatReturnController::class, 'store'])->name('store');
            Route::get('/{vatReturn}', [\App\Http\Controllers\Management\VatReturnController::class, 'show'])->name('show');
            Route::patch('/{vatReturn}/finalize', [\App\Http\Controllers\Management\VatReturnController::class, 'finalize'])->name('finalize');
            Route::get('/{vatReturn}/export', [\App\Http\Controllers\Management\VatReturnController::class, 'export'])->name('export');
            Route::post('/export-preview', [\App\Http\Controllers\Management\VatReturnController::class, 'exportPreview'])->name('export-preview');
            Route::delete('/{vatReturn}/invoices/{invoice}', [\App\Http\Controllers\Management\VatReturnController::class, 'removeInvoice'])->name('remove-invoice');
            Route::delete('/{vatReturn}', [\App\Http\Controllers\Management\VatReturnController::class, 'destroy'])->name('destroy');
        });

        // Sales Accounting Reports
        Route::prefix('sales-accounting')->name('sales-accounting.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Management\SalesAccountingReportController::class, 'index'])->name('index');
            Route::get('/export-csv', [\App\Http\Controllers\Management\SalesAccountingReportController::class, 'exportCsv'])->name('export-csv');
        });

        // OSAccounts Import Management
        Route::prefix('osaccounts-import')->name('osaccounts-import.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'index'])->name('index');
            Route::get('/validate-connection', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'validateConnection'])->name('validate-connection');
            Route::get('/check-supplier-mapping', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'checkSupplierMapping'])->name('check-supplier-mapping');
            Route::post('/import-suppliers', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'importSuppliers'])->name('import-suppliers');
            Route::post('/sync-suppliers', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'syncSuppliers'])->name('sync-suppliers');
            Route::post('/import-invoices', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'importInvoices'])->name('import-invoices');
            Route::post('/import-vat-lines', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'importVatLines'])->name('import-vat-lines');
            Route::post('/sync-payment-status', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'syncPaymentStatus'])->name('sync-payment-status');
            Route::post('/import-attachments', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'importAttachments'])->name('import-attachments');
            Route::post('/import-vat-returns', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'importVatReturns'])->name('import-vat-returns');
            Route::get('/stats', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'getImportStats'])->name('stats');
            Route::get('/test-stream', [\App\Http\Controllers\Management\OSAccountsImportController::class, 'testStream'])->name('test-stream');
        });

        // Cash Lodgements Management
        Route::prefix('cash-lodgements')->name('cash-lodgements.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Management\CashLodgementController::class, 'index'])->name('index');
            Route::post('/verify-bag', [\App\Http\Controllers\Management\CashLodgementController::class, 'verifyBag'])->name('verify-bag');
            Route::post('/update-bag', [\App\Http\Controllers\Management\CashLodgementController::class, 'updateBag'])->name('update-bag');
            Route::post('/create-lodgement', [\App\Http\Controllers\Management\CashLodgementController::class, 'createLodgement'])->name('create-lodgement');
            Route::get('/diagnostic', [\App\Http\Controllers\Management\CashLodgementDiagnosticController::class, 'index'])->name('diagnostic');
            Route::get('/diagnostic/export', [\App\Http\Controllers\Management\CashLodgementDiagnosticController::class, 'export'])->name('diagnostic.export');
            Route::get('/{lodgement}', [\App\Http\Controllers\Management\CashLodgementController::class, 'show'])->name('show');
            Route::get('/export/csv', [\App\Http\Controllers\Management\CashLodgementController::class, 'export'])->name('export');
        });

        // Stock Valuation Management
        Route::prefix('stock-valuation')->name('stock-valuation.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Management\StockValuationController::class, 'index'])->name('index');
            Route::get('/live', [\App\Http\Controllers\Management\StockValuationController::class, 'live'])->name('live');
            Route::get('/live/category/{category}', [\App\Http\Controllers\Management\StockValuationController::class, 'liveCategory'])->name('live.category');
            Route::post('/adjust-cost', [\App\Http\Controllers\Management\StockValuationController::class, 'adjustCost'])->name('adjust-cost');
            Route::get('/high-value', [\App\Http\Controllers\Management\StockValuationController::class, 'highValue'])->name('high-value');
            Route::post('/adjust-stock', [\App\Http\Controllers\Management\StockValuationController::class, 'adjustStock'])->name('adjust-stock');
            Route::get('/create', [\App\Http\Controllers\Management\StockValuationController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Management\StockValuationController::class, 'store'])->name('store');
            Route::get('/{snapshot}', [\App\Http\Controllers\Management\StockValuationController::class, 'show'])->name('show');
            Route::get('/{snapshot}/category/{category}', [\App\Http\Controllers\Management\StockValuationController::class, 'category'])->name('category');
            Route::post('/{snapshot}/override', [\App\Http\Controllers\Management\StockValuationController::class, 'override'])->name('override');
            Route::post('/{snapshot}/refresh', [\App\Http\Controllers\Management\StockValuationController::class, 'refresh'])->name('refresh');
            Route::post('/{snapshot}/finalize', [\App\Http\Controllers\Management\StockValuationController::class, 'finalize'])->name('finalize');
            Route::get('/{snapshot}/export', [\App\Http\Controllers\Management\StockValuationController::class, 'export'])->name('export');
            Route::delete('/{snapshot}', [\App\Http\Controllers\Management\StockValuationController::class, 'destroy'])->name('destroy');
        });
    });

    // Customer Invoicing
    Route::middleware('permission:customer-invoices.manage')->group(function () {
        Route::get('customer-invoices', [CustomerInvoiceController::class, 'index'])->name('customer-invoices.index');
        Route::get('customer-invoices/create', [CustomerInvoiceController::class, 'create'])->name('customer-invoices.create');
        Route::post('customer-invoices', [CustomerInvoiceController::class, 'store'])->name('customer-invoices.store');
        Route::get('customer-invoices/{customer_invoice}', [CustomerInvoiceController::class, 'show'])->name('customer-invoices.show');
        Route::get('customer-invoices/{customer_invoice}/edit', [CustomerInvoiceController::class, 'edit'])->name('customer-invoices.edit');
        Route::put('customer-invoices/{customer_invoice}', [CustomerInvoiceController::class, 'update'])->name('customer-invoices.update');
        Route::delete('customer-invoices/{customer_invoice}', [CustomerInvoiceController::class, 'destroy'])->name('customer-invoices.destroy');
        Route::post('customer-invoices/{customer_invoice}/issue', [CustomerInvoiceController::class, 'issue'])->name('customer-invoices.issue');
        Route::post('customer-invoices/{customer_invoice}/void', [CustomerInvoiceController::class, 'void'])->name('customer-invoices.void');
        Route::post('customer-invoices/{customer_invoice}/unvoid', [CustomerInvoiceController::class, 'unvoid'])->name('customer-invoices.unvoid');
        Route::get('customer-invoices/{customer_invoice}/pdf', [CustomerInvoiceController::class, 'downloadPdf'])->name('customer-invoices.pdf');

        Route::prefix('api/customer-invoices')->name('customer-invoices.api.')->group(function () {
            Route::get('customers/search', [CustomerController::class, 'search'])->name('customers.search');
            Route::post('customers', [CustomerController::class, 'apiStore'])->name('customers.store');
            Route::get('till-categories', [TillProductBrowserController::class, 'categories'])->name('till.categories');
            Route::get('till-products', [TillProductBrowserController::class, 'products'])->name('till.products');
            Route::get('products/search', [TillProductBrowserController::class, 'search'])->name('products.search');
        });

        // Customers HTML CRUD (browse, view, edit). Uses the same controller as the
        // JSON endpoints above but with redirect-based methods.
        Route::resource('customers', CustomerController::class);

        // Customer payments — record, list, view, void.
        Route::resource('customer-payments', CustomerPaymentController::class)
            ->except(['edit', 'update']);
        Route::get('api/customer-payments/tills', [CustomerPaymentController::class, 'tillsApi'])
            ->name('customer-payments.api.tills');
        Route::get('api/customer-payments/customers/{customer}/open-invoices', [CustomerPaymentController::class, 'customerOpenInvoicesApi'])
            ->name('customer-payments.api.open-invoices');

        // Matching recorded payments to invoices, after the fact. Deliberately not
        // customer-payments.edit/update — the payment itself stays immutable, only
        // its allocations change.
        Route::get('customer-payments/{customer_payment}/allocations', [CustomerPaymentAllocationController::class, 'edit'])
            ->name('customer-payments.allocations.edit');
        Route::put('customer-payments/{customer_payment}/allocations', [CustomerPaymentAllocationController::class, 'update'])
            ->name('customer-payments.allocations.update');
        Route::post('customer-payments/{customer_payment}/allocations/auto', [CustomerPaymentAllocationController::class, 'auto'])
            ->name('customer-payments.allocations.auto');
        Route::get('api/customer-payments/{customer_payment}/allocatable-invoices', [CustomerPaymentAllocationController::class, 'allocatableInvoicesApi'])
            ->name('customer-payments.api.allocatable-invoices');

        // The same matching from the invoice side — draw on the customer's credit.
        Route::get('customer-invoices/{customer_invoice}/apply-credit', [CustomerPaymentAllocationController::class, 'creditForm'])
            ->name('customer-invoices.apply-credit');
        Route::post('customer-invoices/{customer_invoice}/apply-credit', [CustomerPaymentAllocationController::class, 'applyCredit'])
            ->name('customer-invoices.apply-credit.store');

        // Customer statements
        Route::get('customers/{customer}/statement', [CustomerStatementController::class, 'show'])
            ->name('customers.statement');
        Route::get('customers/{customer}/statement/print', [CustomerStatementController::class, 'print'])
            ->name('customers.statement.print');
        Route::get('customers/{customer}/statement.pdf', [CustomerStatementController::class, 'downloadPdf'])
            ->name('customers.statement.pdf');
        Route::post('customers/{customer}/statement/email', [CustomerStatementController::class, 'email'])
            ->name('customers.statement.email');

        // Aged debtors
        Route::get('debtors', [CustomerDebtorsController::class, 'index'])->name('customers.debtors');
        Route::get('debtors/export', [CustomerDebtorsController::class, 'export'])->name('customers.debtors.export');
        Route::post('debtors/send-statements', [CustomerDebtorsController::class, 'sendStatements'])
            ->name('customers.debtors.send');
    });

    // Voucher redemption — available to till staff (employees, managers, admins)
    Route::middleware('permission:vouchers.redeem')->group(function () {
        Route::get('vouchers', [VoucherController::class, 'index'])->name('vouchers.index');
        Route::post('vouchers/lookup', [VoucherController::class, 'lookup'])->name('vouchers.lookup');
        Route::post('vouchers/deduct', [VoucherController::class, 'deduct'])->name('vouchers.deduct');
    });

    // Voucher Management — activation, generation and admin tools (managers/admins)
    Route::middleware('permission:vouchers.manage')->group(function () {
        Route::post('vouchers/activate', [VoucherController::class, 'activate'])->name('vouchers.activate');
        Route::get('vouchers/generate', [VoucherController::class, 'generateForm'])->name('vouchers.generate');
        Route::post('vouchers/generate', [VoucherController::class, 'generate'])->name('vouchers.generate.store');
        Route::get('vouchers/print', [VoucherController::class, 'print'])->name('vouchers.print');
        Route::post('vouchers/print', [VoucherController::class, 'printZebra'])->name('vouchers.print.send');
        Route::get('vouchers/list', [VoucherController::class, 'list'])->name('vouchers.list');
        Route::get('vouchers/exceptions', [VoucherController::class, 'exceptions'])->name('vouchers.exceptions');
        Route::post('vouchers/exceptions/{redemption}/reviewed', [VoucherController::class, 'markReviewed'])
            ->name('vouchers.exceptions.reviewed');
        Route::get('vouchers/activity', [VoucherActivityController::class, 'index'])->name('vouchers.activity');
        Route::get('vouchers/activity/feed', [VoucherActivityController::class, 'feed'])->name('vouchers.activity.feed');
        Route::get('vouchers/{voucher}/transactions', [VoucherController::class, 'transactions'])->name('vouchers.transactions');

        // Admin-only status management
        Route::middleware('role:admin')->group(function () {
            // Admin changeover tools (vouchers cycle 4); off when vouchers.admin_tools is false.
            Route::post('vouchers/bulk/deactivate', [VoucherAdminToolsController::class, 'deactivate'])->name('vouchers.bulk.deactivate');
            Route::post('vouchers/bulk/reactivate', [VoucherAdminToolsController::class, 'reactivate'])->name('vouchers.bulk.reactivate');
            Route::post('vouchers/bulk/delete', [VoucherAdminToolsController::class, 'delete'])->name('vouchers.bulk.delete');
            Route::post('vouchers/bulk/restore', [VoucherAdminToolsController::class, 'restore'])->name('vouchers.bulk.restore');
            Route::post('vouchers/bulk/for-sale', [VoucherAdminToolsController::class, 'forSale'])->name('vouchers.bulk.for-sale');
            // Activate an unsold voucher without a sale (charity / fundraiser), recorded as a sponsorship.
            Route::post('vouchers/{voucher}/sponsor', [VoucherController::class, 'sponsor'])->name('vouchers.sponsor');
            Route::post('vouchers/{voucher}/deactivate', [VoucherController::class, 'deactivate'])->name('vouchers.deactivate');
            Route::post('vouchers/{voucher}/reactivate', [VoucherController::class, 'reactivate'])->name('vouchers.reactivate');
        });
    });
    // Customer Requests — staff-only writes (the board itself is public, see top of file)
    Route::prefix('customer-requests')->name('customer-requests.')
        ->middleware('permission:customer-requests.manage')->group(function () {
            // Christmas orders: requests of type `christmas`, with their own screens.
            Route::prefix('christmas')->name('christmas.')->group(function () {
                Route::get('/', [ChristmasOrderController::class, 'index'])->name('index');
                Route::get('/create', [ChristmasOrderController::class, 'create'])->name('create');
                Route::post('/', [ChristmasOrderController::class, 'store'])->name('store');
                Route::get('/totals', [ChristmasOrderController::class, 'totals'])->name('totals');
                Route::get('/hampers', [ChristmasOrderController::class, 'hamperGallery'])->name('hampers');
                Route::get('/hampers/create', [ChristmasOrderController::class, 'createHamper'])->name('hampers.create');
                Route::patch('/lines/{item}/match', [ChristmasOrderController::class, 'match'])
                    ->whereNumber('item')->name('match');
                Route::middleware('role:manager,admin')->group(function () {
                    Route::get('/favourites', [ChristmasOrderController::class, 'favourites'])->name('favourites');
                    Route::put('/favourites', [ChristmasOrderController::class, 'saveFavourites'])->name('favourites.save');
                });
                // Sample hampers: made up from the shop to sell as they stand (type `hamper_sample`).
                Route::prefix('samples')->name('samples.')->group(function () {
                    Route::get('/', [SampleHamperController::class, 'index'])->name('index');
                    Route::get('/create', [SampleHamperController::class, 'create'])->name('create');
                    Route::post('/', [SampleHamperController::class, 'store'])->name('store');
                    Route::get('/{order}', [SampleHamperController::class, 'show'])
                        ->whereNumber('order')->name('show');
                    Route::get('/{order}/edit', [SampleHamperController::class, 'edit'])
                        ->whereNumber('order')->name('edit');
                    Route::put('/{order}', [SampleHamperController::class, 'update'])
                        ->whereNumber('order')->name('update');
                    Route::post('/{order}/retire', [SampleHamperController::class, 'retire'])
                        ->whereNumber('order')->name('retire');
                });
                // A hamper order or sample hamper as a ticket on the till's pinned list.
                Route::post('/{order}/till', [TillPinController::class, 'push'])
                    ->whereNumber('order')->name('till.push');
                Route::put('/till/{pin}', [TillPinController::class, 'refresh'])
                    ->whereNumber('pin')->name('till.refresh');
                Route::post('/till/{pin}/resend', [TillPinController::class, 'resend'])
                    ->whereNumber('pin')->name('till.resend');
                Route::delete('/till/{pin}', [TillPinController::class, 'remove'])
                    ->whereNumber('pin')->name('till.remove');
                Route::get('/{order}', [ChristmasOrderController::class, 'show'])
                    ->whereNumber('order')->name('show');
                Route::get('/{order}/edit', [ChristmasOrderController::class, 'edit'])
                    ->whereNumber('order')->name('edit');
                Route::put('/{order}', [ChristmasOrderController::class, 'update'])
                    ->whereNumber('order')->name('update');
                Route::patch('/{order}/stage', [ChristmasOrderController::class, 'stage'])
                    ->whereNumber('order')->name('stage');
                Route::post('/{order}/cancel', [ChristmasOrderController::class, 'cancel'])
                    ->whereNumber('order')->name('cancel');
                // One customer's hampers that differ: each its own hamper order, tied together as a set.
                Route::post('/{order}/copy', [ChristmasOrderController::class, 'copyHamper'])
                    ->whereNumber('order')->name('hampers.copy');
                Route::post('/{order}/split', [ChristmasOrderController::class, 'splitHamper'])
                    ->whereNumber('order')->name('hampers.split');
                Route::get('/{order}/photo', [ChristmasOrderController::class, 'photo'])
                    ->whereNumber('order')->name('photo');
                Route::post('/{order}/photo', [ChristmasOrderController::class, 'storePhoto'])
                    ->whereNumber('order')->name('photo.store');
                Route::delete('/{order}/photo', [ChristmasOrderController::class, 'removePhoto'])
                    ->whereNumber('order')->name('photo.remove');
            });
            Route::get('/create', [CustomerRequestController::class, 'create'])->name('create');
            Route::post('/', [CustomerRequestController::class, 'store'])->name('store');
            Route::patch('/items/{item}/status', [CustomerRequestController::class, 'updateItemStatus'])
                ->whereNumber('item')->name('items.status');
            Route::get('/{customerRequest}', [CustomerRequestController::class, 'show'])
                ->whereNumber('customerRequest')->name('show');
            Route::get('/{customerRequest}/edit', [CustomerRequestController::class, 'edit'])
                ->whereNumber('customerRequest')->name('edit');
            Route::put('/{customerRequest}', [CustomerRequestController::class, 'update'])
                ->whereNumber('customerRequest')->name('update');
            Route::post('/{customerRequest}/cancel', [CustomerRequestController::class, 'cancel'])
                ->whereNumber('customerRequest')->name('cancel');
        });
});

require __DIR__.'/auth.php';
