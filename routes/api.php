<?php

use App\Http\Controllers\Api\Admin\ActivityLogController;
use App\Http\Controllers\Api\Admin\AuthController;
use App\Http\Controllers\Api\Admin\BannerController as AdminBannerController;
use App\Http\Controllers\Api\Admin\BrandController as AdminBrandController;
use App\Http\Controllers\Api\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Api\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Api\Admin\DashboardController;
use App\Http\Controllers\Api\Admin\DeviceSeriesController as AdminDeviceSeriesController;
use App\Http\Controllers\Api\Admin\FaqController as AdminFaqController;
use App\Http\Controllers\Api\Admin\FinanceController;
use App\Http\Controllers\Api\Admin\GoogleSheetsController;
use App\Http\Controllers\Api\Admin\ImeiController;
use App\Http\Controllers\Api\Admin\InstallmentController;
use App\Http\Controllers\Api\Admin\PosController;
use App\Http\Controllers\Api\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Api\Admin\ProductUnitController;
use App\Http\Controllers\Api\Admin\PurchaseController;
use App\Http\Controllers\Api\Admin\ServiceOrderController;
use App\Http\Controllers\Api\Admin\SettingController as AdminSettingController;
use App\Http\Controllers\Api\Admin\SupplierController as AdminSupplierController;
use App\Http\Controllers\Api\Admin\TestimonialController as AdminTestimonialController;
use App\Http\Controllers\Api\PublicApi\BannerController;
use App\Http\Controllers\Api\PublicApi\CatalogFilterController;
use App\Http\Controllers\Api\PublicApi\CategoryController;
use App\Http\Controllers\Api\PublicApi\FaqController;
use App\Http\Controllers\Api\PublicApi\ProductController;
use App\Http\Controllers\Api\PublicApi\SettingController;
use App\Http\Controllers\Api\PublicApi\SheetMediaController;
use App\Http\Controllers\Api\PublicApi\TestimonialController;
use Illuminate\Support\Facades\Route;

// ── Public Routes (CI/CD Tested) ──
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/settings', [SettingController::class, 'index']);
    Route::get('/banners', [BannerController::class, 'index']);
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/catalog-filters', [CatalogFilterController::class, 'index']);
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/{slug}', [ProductController::class, 'show']);
    Route::get('/testimonials', [TestimonialController::class, 'index']);
    Route::get('/faqs', [FaqController::class, 'index']);
});

// Signed JPEG transcode routes for Google Sheets =IMAGE() cells (path-based .jpg & query fallback)
Route::middleware('throttle:300,1')->group(function () {
    Route::get('/media/sheet-image', [SheetMediaController::class, 'show']);
    Route::get('/media/sheet-image/{sig}/{path}', [SheetMediaController::class, 'show'])->where('path', '.*');
});

// ── Auth Routes ──
Route::post('/login', [AuthController::class, 'login']);

// Test endpoint to verify token header reception
Route::get('/test-auth', function (\Illuminate\Http\Request $request) {
    return response()->json([
        'header' => $request->header('Authorization'),
        'user' => $request->user(),
    ]);
})->middleware('auth:sanctum');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);

    // ── Admin Routes ──
    Route::prefix('admin')->middleware(\App\Http\Middleware\AutoSyncGoogleSheets::class)->group(function () {
        Route::put('/profile/password', [AuthController::class, 'updatePassword']);
        Route::get('/dashboard', [DashboardController::class, 'index']);

        // Categories, Brands & Device Series
        Route::get('/categories', [AdminCategoryController::class, 'index']);
        Route::post('/categories', [AdminCategoryController::class, 'store']);
        Route::put('/categories/{category}', [AdminCategoryController::class, 'update']);
        Route::delete('/categories/{category}', [AdminCategoryController::class, 'destroy']);

        Route::apiResource('/brands', AdminBrandController::class)->except(['show']);
        Route::apiResource('/device-series', AdminDeviceSeriesController::class)->except(['show']);

        // Products & Images
        Route::get('/products', [AdminProductController::class, 'index']);
        Route::post('/products', [AdminProductController::class, 'store']);
        Route::post('/products/with-unit', [AdminProductController::class, 'storeWithUnit']);
        Route::put('/products/{product}', [AdminProductController::class, 'update']);
        Route::delete('/products/{product}', [AdminProductController::class, 'destroy']);
        Route::post('/products/{product}/images', [AdminProductController::class, 'storeImages']);
        Route::delete('/products/{product}/images/{image}', [AdminProductController::class, 'destroyImage']);

        // Serialized Units, IMEI Lookup & Branch Transfers
        Route::post('/imei/lookup', [ImeiController::class, 'lookup']);
        Route::get('/units', [ProductUnitController::class, 'index']);
        Route::post('/units', [ProductUnitController::class, 'store']);
        Route::put('/units/{unit}', [ProductUnitController::class, 'update']);
        Route::delete('/units/{unit}', [ProductUnitController::class, 'destroy']);
        Route::post('/units/{unit}/images', [ProductUnitController::class, 'storeImages']);
        Route::delete('/units/{unit}/images/{image}', [ProductUnitController::class, 'destroyImage']);
        Route::post('/units/{unit}/repairs', [ProductUnitController::class, 'addRepair']);
        Route::get('/stock-transfers', [ProductUnitController::class, 'transfers']);
        Route::post('/stock-transfers', [ProductUnitController::class, 'transferBranch']);

        // Contacts
        Route::apiResource('/suppliers', AdminSupplierController::class)->except(['show']);
        Route::apiResource('/customers', AdminCustomerController::class)->except(['show']);

        // Purchases (Stock-In & Buyback)
        Route::get('/purchases', [PurchaseController::class, 'index']);
        Route::get('/purchases/{purchase}', [PurchaseController::class, 'show']);
        Route::post('/purchases', [PurchaseController::class, 'store']);
        Route::post('/purchases/{purchase}/pay-debt', [PurchaseController::class, 'payDebt']);

        // POS Cashier, Sales & Returns
        Route::post('/pos/checkout', [PosController::class, 'checkout']);
        Route::get('/sales', [PosController::class, 'sales']);
        Route::get('/sales/{sale}', [PosController::class, 'saleShow']);
        Route::post('/sales/{sale}/return', [PosController::class, 'processReturn']);

        // Direct Store Installments
        Route::get('/installments', [InstallmentController::class, 'index']);
        Route::get('/installments/{installment}', [InstallmentController::class, 'show']);
        Route::post('/installments/{installment}/pay', [InstallmentController::class, 'pay']);

        // Customer Phone Service Orders
        Route::get('/services', [ServiceOrderController::class, 'index']);
        Route::post('/services', [ServiceOrderController::class, 'store']);
        Route::get('/services/{serviceOrder}', [ServiceOrderController::class, 'show']);
        Route::put('/services/{serviceOrder}', [ServiceOrderController::class, 'update']);
        Route::post('/services/{serviceOrder}/payments', [ServiceOrderController::class, 'storePayment']);
        Route::delete('/services/{serviceOrder}', [ServiceOrderController::class, 'destroy']);

        // Finance, Capital, Cash Drawers & Accounting Reports
        Route::get('/accounts', [FinanceController::class, 'accounts']);
        Route::get('/expenses', [FinanceController::class, 'expenses']);
        Route::post('/expenses', [FinanceController::class, 'storeExpense']);
        Route::get('/capital-movements', [FinanceController::class, 'capitalMovements']);
        Route::post('/capital-movements', [FinanceController::class, 'storeCapitalMovement']);
        Route::get('/cash-drawers', [FinanceController::class, 'cashDrawers']);
        Route::post('/cash-drawers/open', [FinanceController::class, 'openDrawer']);
        Route::post('/cash-drawers/{cashDrawer}/close', [FinanceController::class, 'closeDrawer']);
        Route::get('/reports/profit-loss', [FinanceController::class, 'profitLoss']);
        Route::get('/reports/balance-sheet', [FinanceController::class, 'balanceSheet']);
        Route::get('/journals', [FinanceController::class, 'journals']);

        // Banners
        Route::get('/banners', [AdminBannerController::class, 'index']);
        Route::post('/banners', [AdminBannerController::class, 'store']);
        Route::put('/banners/{banner}', [AdminBannerController::class, 'update']);
        Route::delete('/banners/{banner}', [AdminBannerController::class, 'destroy']);

        // Settings
        Route::get('/settings', [AdminSettingController::class, 'index']);
        Route::put('/settings', [AdminSettingController::class, 'update']);
        Route::post('/settings/upload-image', [AdminSettingController::class, 'uploadImage']);

        // Google Sheets Sync & Excel Export
        Route::get('/google-sheets/status', [GoogleSheetsController::class, 'status']);
        Route::post('/google-sheets/config', [GoogleSheetsController::class, 'saveConfig']);
        Route::post('/google-sheets/test', [GoogleSheetsController::class, 'testConnection']);
        Route::post('/google-sheets/sync', [GoogleSheetsController::class, 'syncNow']);
        Route::get('/google-sheets/export-excel', [GoogleSheetsController::class, 'exportExcel']);

        // Testimonials
        Route::get('/testimonials', [AdminTestimonialController::class, 'index']);
        Route::post('/testimonials', [AdminTestimonialController::class, 'store']);
        Route::put('/testimonials/{testimonial}', [AdminTestimonialController::class, 'update']);
        Route::delete('/testimonials/{testimonial}', [AdminTestimonialController::class, 'destroy']);

        // FAQs
        Route::get('/faqs', [AdminFaqController::class, 'index']);
        Route::post('/faqs', [AdminFaqController::class, 'store']);
        Route::put('/faqs/{faq}', [AdminFaqController::class, 'update']);
        Route::delete('/faqs/{faq}', [AdminFaqController::class, 'destroy']);

        // Activity Logs (Read-only Audit Trail)
        Route::get('/activity-logs', [ActivityLogController::class, 'index']);
    });
});
