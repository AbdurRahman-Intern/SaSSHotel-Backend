<?php

use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\BookingExtraIncomeController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\ExternalIncomeController;
use App\Http\Controllers\Api\HallController;
use App\Http\Controllers\Api\HotelController;
use App\Http\Controllers\Api\HotelOwnerController;
use App\Http\Controllers\Api\InventoryItemController;
use App\Http\Controllers\Api\LoanController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\OwnHotelController;
use App\Http\Controllers\Api\PartnerController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\PlatformSettingsController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RequisitionController;
use App\Http\Controllers\Api\SalaryPaymentController;
use App\Http\Controllers\Api\StaffController;
use App\Http\Controllers\Api\StockMovementController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\HawalaController;

/*
|--------------------------------------------------------------------------
| routes/api.php  -  THE MAP OF THE API  (start reading the backend here)
|--------------------------------------------------------------------------
| Laravel adds the prefix "/api" automatically, so Route::get('/plans') is  GET http://localhost:8000/api/plans
|
| Three layers of protection, from the outside in:
|   1. auth:sanctum       -> must send a valid "Authorization: Bearer <token>"          (401 otherwise)
|   2. role:xxx           -> must have the right role                                   (403 otherwise)
|   3. hotel.active       -> hotel owners only: their hotel must not be suspended       (403 otherwise)
| And inside controllers, models with BelongsToTenant only ever see their own hotel's rows.
|
| Route::apiResource('halls', HallController::class) is a shortcut that creates:
|   GET /halls (index)   POST /halls (store)   GET /halls/{id} (show)   PUT|PATCH /halls/{id} (update)   DELETE /halls/{id} (destroy)
|
| TO ADD A NEW MODULE: migration -> model -> resource -> controller -> ONE line here (+ a React page).
*/

// ---------- PUBLIC ----------
// throttle:10,1 = max 10 login attempts per minute per IP (slows down password guessing).
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');
Route::get('/public/platform', [AuthController::class, 'publicInfo']); // platform name for the login page

// ---------- LOGGED-IN USERS (any role) ----------
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/auth/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:5,1');
    Route::get('/plans', [PlanController::class, 'index']);

    // ---------- SUPER ADMIN ONLY ----------
    Route::middleware('role:super_admin')->group(function () {
        Route::apiResource('hotels', HotelController::class);
        // Owner login of a hotel: change name/e-mail, reset a forgotten password.
        Route::patch('/hotels/{id}/owner', [HotelOwnerController::class, 'update']);
        Route::post('/hotels/{id}/owner/reset-password', [HotelOwnerController::class, 'resetPassword']);
        Route::get('/users', [PlatformController::class, 'users']);
        Route::get('/platform/stats', [PlatformController::class, 'stats']);
        Route::get('/platform/activity', [PlatformController::class, 'activity']);

        // Plans: GET /plans (list) is open to every logged-in user above; changing plans is Super Admin only.
        Route::apiResource('plans', PlanController::class)->only(['store', 'update', 'destroy']);

        // Platform settings (name, support contacts, defaults).
        Route::get('/platform/settings', [PlatformSettingsController::class, 'show']);
        Route::patch('/platform/settings', [PlatformSettingsController::class, 'update']);
    });

    // ---------- HOTEL OWNER + HOTEL STAFF (and hotel not suspended) ----------
    // The owner may do everything. A staff user (max 3 per hotel, created by the owner) may only use the modules
    // he has a permission for: `module:bookings` = GET needs bookings.view, other methods need bookings.manage.
    Route::middleware(['role:hotel_owner,hotel_staff', 'hotel.active'])->group(function () {
        // Hotel settings: everybody may READ (name, currency); only the owner changes them.
        Route::get('/my-hotel', [OwnHotelController::class, 'show']);

        // Owner only: settings and the team (spatie permissions).
        Route::middleware('role:hotel_owner')->group(function () {
            Route::patch('/my-hotel', [OwnHotelController::class, 'update']);
            Route::post('/my-hotel/logo', [OwnHotelController::class, 'uploadLogo']);
            Route::delete('/my-hotel/logo', [OwnHotelController::class, 'deleteLogo']);

            // Audit log (who changed what), backups of the hotel's data and CSV export of everything.
            Route::get('/audit-logs', [AuditLogController::class, 'index']);
            Route::get('/backups', [BackupController::class, 'index']);
            Route::post('/backups', [BackupController::class, 'store'])->middleware('throttle:6,1');
            Route::get('/backups/{id}/download', [BackupController::class, 'download']);
            Route::delete('/backups/{id}', [BackupController::class, 'destroy']);
            Route::get('/export', [ExportController::class, 'all'])->middleware('throttle:10,1');
            Route::get('/export/{dataset}', [ExportController::class, 'one'])->middleware('throttle:30,1');
            Route::get('/staff/permissions', [StaffController::class, 'permissions']);
            Route::apiResource('staff', StaffController::class)->except(['show']);
        });

        Route::get('/dashboard', DashboardController::class)->middleware('module:dashboard');

        // Bookings (+ hawala, requisition, completion, profit of one event)
        Route::middleware('module:bookings')->group(function () {
            Route::apiResource('bookings', BookingController::class);
            Route::get('/bookings/{bookingId}/extra-incomes', [BookingExtraIncomeController::class, 'index']);
            Route::post('/bookings/{bookingId}/extra-incomes', [BookingExtraIncomeController::class, 'store']);
            Route::put('/bookings/{bookingId}/extra-incomes/{incomeId}', [BookingExtraIncomeController::class, 'update']);
            Route::delete('/bookings/{bookingId}/extra-incomes/{incomeId}', [BookingExtraIncomeController::class, 'destroy']);
            Route::post('/bookings/{id}/payments', [BookingController::class, 'addPayment']);
            Route::post('/bookings/{id}/cancel', [BookingController::class, 'cancel']);
            Route::post('/bookings/{id}/complete', [BookingController::class, 'complete']);
            Route::post('/bookings/{id}/reopen', [BookingController::class, 'reopen']);
            Route::get('/bookings/{id}/profit-loss', [BookingController::class, 'profitLoss']);
            Route::get('/bookings/{id}/requisition', [RequisitionController::class, 'preview']);
            // Route::post('/bookings/{id}/requisition/issue', [RequisitionController::class, 'issue']);

            // Hawala
            Route::get('/bookings/{bookingId}/hawalas', [HawalaController::class, 'index']);
            Route::put('/bookings/{bookingId}/hawalas/{type}/draft', [HawalaController::class, 'saveDraft']);
            Route::post('/bookings/{bookingId}/hawalas/extra', [HawalaController::class, 'addExtra']);
            Route::get('/bookings/{bookingId}/hawalas/report', [HawalaController::class, 'report']);
            Route::get('/bookings/{bookingId}/hawalas/{type}/preview', [HawalaController::class, 'preview']);
            Route::post('/bookings/{bookingId}/hawalas/confirm', [HawalaController::class, 'confirm']);
            Route::get('/bookings/{bookingId}/hawalas/details', [HawalaController::class, 'bookingHawalas']);
        });
        Route::apiResource('halls', HallController::class)->middleware('module:halls');
        Route::apiResource('menus', MenuController::class)->middleware('module:menus');
        // Standard meat and vegetable formulas of a menu
        Route::get('/menus/{menuId}/fresh-recipes', [HawalaController::class, 'recipes'])->middleware('module:menus');
        Route::put('/menus/{menuId}/fresh-recipes', [HawalaController::class, 'saveRecipes'])->middleware('module:menus');

        // Inventory (warehouse)
        Route::middleware('module:inventory')->group(function () {
            Route::apiResource('inventory-items', InventoryItemController::class);
            Route::get('/stock-movements', [StockMovementController::class, 'index']);
            Route::post('/stock-movements/in', [StockMovementController::class, 'stockIn']);
            Route::post('/stock-movements/out', [StockMovementController::class, 'stockOut']);
            Route::post('/stock-movements/spoilage', [StockMovementController::class, 'spoilage']);
        });

        // People & money
        Route::apiResource('employees', EmployeeController::class)->middleware('module:employees');
        Route::apiResource('salary-payments', SalaryPaymentController::class)->middleware('module:salaries');
        Route::apiResource('partners', PartnerController::class)->middleware('module:partners');
        Route::post('/partners/{id}/transactions', [PartnerController::class, 'addTransaction'])->middleware('module:partners');
        Route::apiResource('loans', LoanController::class)->middleware('module:loans');
        Route::post('/loans/{id}/repayments', [LoanController::class, 'addRepayment'])->middleware('module:loans');
        Route::apiResource('expenses', ExpenseController::class)->middleware('module:expenses');
        Route::apiResource('external-income', ExternalIncomeController::class)->parameters(['external-income' => 'id'])->middleware('module:income');

        // Reports
        Route::get('/reports/profit-loss', [ReportController::class, 'profitLoss'])->middleware('module:reports');
    });
});
