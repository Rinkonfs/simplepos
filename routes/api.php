<?php

use App\Http\Controllers\{
    AccountingController,
    AuthController,
    BackupController,
    CategoryController,
    DiscountCodeController,
    OrderController,
    ProductController,
    PurchaseOrderController,
    ReportController,
    SettingController,
    StockMovementController,
    VendorController
};
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register']);
Route::post('/verify-email', [AuthController::class, 'verifyEmail']);
Route::post('/resend-verification', [AuthController::class, 'resendVerification']);
Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);
Route::get('/products', [ProductController::class, 'index']);
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/settings', [SettingController::class, 'index']);
Route::get('/public/po/{token}', [PurchaseOrderController::class, 'publicShow']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/discount-codes/validate', [DiscountCodeController::class, 'validateCode']);
    Route::post('/checkout', [OrderController::class, 'checkout']);

    // Profile & Orders (blocked for 'shop' role)
    Route::middleware('role:super_admin,seller,customer')->group(function () {
        Route::post('/profile', [AuthController::class, 'updateProfile']);
        Route::put('/profile/address', [AuthController::class, 'saveAddress']);
        Route::get('/orders', [OrderController::class, 'index']);
        Route::put('/orders/{order}', [OrderController::class, 'updateOrder']);
        Route::patch('/orders/{order}/cancel', [OrderController::class, 'cancel']);
        Route::delete('/orders/{order}', [OrderController::class, 'destroy']);
    });

    // Customer Search (available to Staff + Shop Kiosk)
    Route::middleware('role:super_admin,seller,shop')->group(function () {
        Route::get('/customers', [AuthController::class, 'customers']);
    });

    // Seller & Super Admin
    Route::middleware('role:super_admin,seller')->group(function () {
        Route::get('/vendors', [VendorController::class, 'index']);
        Route::post('/products', [ProductController::class, 'store']);
        Route::post('/products/bulk-upload', [ProductController::class, 'bulkUpload']);
        Route::post('/products/{product}', [ProductController::class, 'update']);
        Route::post('/products/{product}/batches', [ProductController::class, 'addBatch']);
        Route::delete('/product-images/{productImage}', [ProductController::class, 'destroyImage']);
        Route::patch('/orders/{order}/status', [OrderController::class, 'updateStatus']);
        Route::post('/orders/{order}/refund', [OrderController::class, 'refund']);
        Route::post('/orders/bulk-status', [OrderController::class, 'bulkUpdateStatus']);
    });

    // Super Admin ONLY
    Route::middleware('role:super_admin')->group(function () {
        Route::delete('/products-all', [ProductController::class, 'destroyAll']);
        Route::delete('/products/{product}', [ProductController::class, 'destroy']);

        Route::get('/stock-movements', [StockMovementController::class, 'index']);
        Route::put('/stock-movements/{stockMovement}', [StockMovementController::class, 'update']);
        Route::delete('/stock-movements/{stockMovement}', [StockMovementController::class, 'destroy']);

        Route::post('/vendors', [VendorController::class, 'store']);
        Route::put('/vendors/{vendor}', [VendorController::class, 'update']);
        Route::delete('/vendors/{vendor}', [VendorController::class, 'destroy']);

        Route::get('/purchase-orders', [PurchaseOrderController::class, 'index']);
        Route::post('/purchase-orders', [PurchaseOrderController::class, 'store']);
        Route::put('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update']);
        Route::patch('/purchase-orders/{purchaseOrder}/status', [PurchaseOrderController::class, 'updateStatus']);
        Route::post('/purchase-orders/{purchaseOrder}/pay', [PurchaseOrderController::class, 'recordPayment']);
        Route::delete('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'destroy']);

        Route::get('/accounting/summary', [AccountingController::class, 'summary']);

        Route::post('/categories', [CategoryController::class, 'store']);
        Route::put('/categories/{category}', [CategoryController::class, 'update']);
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);

        Route::get('/discount-codes', [DiscountCodeController::class, 'index']);
        Route::post('/discount-codes', [DiscountCodeController::class, 'store']);
        Route::delete('/discount-codes/{discountCode}', [DiscountCodeController::class, 'destroy']);

        Route::get('/settings/full', [SettingController::class, 'adminIndex']);
        Route::put('/settings', [SettingController::class, 'update']);

        Route::get('/backup/export', [BackupController::class, 'exportAll']);
        Route::post('/backup/import', [BackupController::class, 'importAll']);
        Route::delete('/backup/wipe-data', [BackupController::class, 'wipeAllDataExceptUsers']);

        Route::get('/reports/dashboard', [ReportController::class, 'dashboard']);
        Route::get('/reports/excel', [ReportController::class, 'exportExcel']);
        Route::get('/reports/pdf', [ReportController::class, 'exportPdf']);

        Route::get('/users', [AuthController::class, 'users']);
        Route::post('/users', [AuthController::class, 'storeUser']);
        Route::post('/users/bulk-import', [AuthController::class, 'bulkImportUsers']);
        Route::post('/users/{user}', [AuthController::class, 'updateUser']);
        Route::delete('/users/{user}', [AuthController::class, 'destroyUser']);
        Route::delete('/users-all', [AuthController::class, 'destroyAllUsers']);
        Route::get('/accounting/excel', [AccountingController::class, 'exportExcel']);
Route::get('/accounting/pdf', [AccountingController::class, 'exportPdf']);
Route::post('/accounting/entries', [AccountingController::class, 'storeEntry']);
Route::delete('/accounting/entries/{accountingEntry}', [AccountingController::class, 'destroyEntry']);
    });
});