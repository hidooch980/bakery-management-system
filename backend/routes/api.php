<?php

use App\Http\Controllers\Api\AppReleaseController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\BakeryApplicationController;
use App\Http\Controllers\Api\BakeryController;
use App\Http\Controllers\Api\BakeryShareController;
use App\Http\Controllers\Api\BalanceSheetController;
use App\Http\Controllers\Api\BankAccountController;
use App\Http\Controllers\Api\BankSmsController;
use App\Http\Controllers\Api\CashCountController;
use App\Http\Controllers\Api\ChaneBoardController;
use App\Http\Controllers\Api\ChaneEntryController;
use App\Http\Controllers\Api\ConsignmentFlourController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\CustomerDebtController;
use App\Http\Controllers\Api\CustomerInteractionController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\DieselTankController;
use App\Http\Controllers\Api\DoughEntryController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\FinanceController;
use App\Http\Controllers\Api\FlourAllocationController;
use App\Http\Controllers\Api\FlourDayController;
use App\Http\Controllers\Api\FlourSaleController;
use App\Http\Controllers\Api\FlourStockController;
use App\Http\Controllers\Api\HolidayController;
use App\Http\Controllers\Api\IncomeController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\LoanController;
use App\Http\Controllers\Api\OfflineSyncController;
use App\Http\Controllers\Api\OwnerHomeController;
use App\Http\Controllers\Api\PosDeviceReportController;
use App\Http\Controllers\Api\PowerBiExportController;
use App\Http\Controllers\Api\PowerOutageController;
use App\Http\Controllers\Api\PurchaseController;
use App\Http\Controllers\Api\QuotaController;
use App\Http\Controllers\Api\RecordController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SalaryController;
use App\Http\Controllers\Api\SalaryPaymentRequestController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\SellerAccountController;
use App\Http\Controllers\Api\SellerCollectionController;
use App\Http\Controllers\Api\SellerPageController;
use App\Http\Controllers\Api\SellerPerformanceController;
use App\Http\Controllers\Api\SellerWarningRuleController;
use App\Http\Controllers\Api\SettlementRequestController;
use App\Http\Controllers\Api\SmallItemsController;
use App\Http\Controllers\Api\SmartController;
use App\Http\Controllers\Api\StaffAccountController;
use App\Http\Controllers\Api\StaffAdjustmentController;
use App\Http\Controllers\Api\StaffAdvanceController;
use App\Http\Controllers\Api\StaffAdvanceRequestController;
use App\Http\Controllers\Api\StaffPenaltyRequestController;
use App\Http\Controllers\Api\StaffReportController;
use App\Http\Controllers\Api\StockCountController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\SupplierPaymentController;
use App\Http\Controllers\Api\TodayController;
use App\Http\Controllers\Api\UserManagementController;
use App\Http\Controllers\Api\WorkStartController;
use App\Http\Controllers\BaleWebhookController;
use App\Http\Controllers\ReportExportController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Bakery Management API (v1)
|--------------------------------------------------------------------------
| Every route below is permission-gated with spatie/laravel-permission.
| There is no public registration route — only an admin may create accounts.
*/

Route::prefix('v1')->group(function () {
    // Unauthenticated on purpose and deliberately empty of detail: the app
    // asks it only "are you the bakery, and are you up?" while deciding
    // which published address to talk to during a server move.
    Route::get('/health', fn () => response()->json([
        'success' => true,
        'service' => 'bakery',
        'version' => config('app.version'),
    ]));

    // The newest APK published on this server, for the in-app updater.
    // Public because it is asked before sign-in; it names a version and a
    // file anyone can download. Every phone asks once a launch — thirty a
    // minute per address is far above that and far below a scraper.
    Route::get('/app/latest', [AppReleaseController::class, 'latest'])
        ->middleware('throttle:30,1');

    // Five a minute. Ten was set when nobody had counted how many people
    // actually log in here: five staff, once a day each, on phones that
    // keep them signed in. Anything faster than five is not this shop.
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:20,1');
    Route::post('/auth/otp/request', [AuthController::class, 'requestOtp'])->middleware('throttle:10,1');
    Route::post('/auth/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:15,1');

    // A bakery asking to use this. Unauthenticated on purpose and dull
    // on purpose: it writes a row saying somebody asked, and creates no
    // shop, no login and no entitlement. The owner opens the shop
    // afterwards, signed in, from the other half of this controller.
    //
    // Throttled harder than login. There is no account behind this to
    // lock, so the rate is the only wall there is.
    Route::post('/bakery-applications', [BakeryApplicationController::class, 'store'])
        ->middleware('throttle:3,10');

    // آپدیت‌های ربات بله (وب‌هوک). نشانی مخفی، نانوایی را مشخص می‌کند.
    Route::post('/bale/webhook/{secret}', BaleWebhookController::class)
        ->middleware('throttle:120,1')
        ->name('bale.webhook');

    // Forgotten passwords, by text. Both answer the same way whether the
    // number is registered or not, so neither can be used to find out who
    // works here. The throttle is a second wall: the real limit is counted
    // per phone number inside the controller, because that is what costs
    // money and rings at night.
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:6,1');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:10,1');

    // `idempotent` sits inside the auth group, not on the api group: it
    // needs to know who is asking, and group middleware runs before
    // sanctum has resolved the user. It is a no-op unless the client
    // sends an Idempotency-Key, so older app versions are unaffected.
    // `active` runs after sanctum has resolved the user and before
    // anything reads or writes: an account switched off must stop working
    // on the next request, not at the next sign-in it never makes.
    // `picks-bakery` sits right after sanctum and before anything reads:
    // an owner with several shops names the one on screen, and it has to
    // be in force before the first global scope runs, not after.
    Route::middleware([
        'auth:sanctum', 'active', 'app-version', 'picks-bakery', 'idempotent',
    ])->group(function () {
        // --- Available to every authenticated user ---
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/change-password', [AuthController::class, 'changePassword'])
            ->middleware('permission:change-password');

        // Your own devices, and signing them out. No permission gate: these
        // read and close nothing but the caller's own sessions, and the
        // person who needs them most is whoever has just lost a phone —
        // not necessarily somebody with a role that can do anything else.
        Route::get('/devices', [AuthController::class, 'devices']);
        Route::delete('/devices/others', [AuthController::class, 'revokeOtherDevices']);
        Route::delete('/devices/{token}', [AuthController::class, 'revokeDevice'])
            ->whereNumber('token');
        Route::get('/bakery', [BakeryController::class, 'show']);
        // No permission gate: it lists only what this person already
        // reaches, and somebody who reaches one shop gets one row.
        Route::get('/bakeries/mine', [BakeryController::class, 'mine']);

        // --- Attendance (all staff) ---
        Route::middleware('permission:record-attendance')->group(function () {
            Route::post('/attendance/check-in', [AttendanceController::class, 'checkIn']);
            Route::post('/attendance/check-out', [AttendanceController::class, 'checkOut']);
            Route::get('/attendance/today', [AttendanceController::class, 'today']);
            Route::get('/attendance/my-history', [AttendanceController::class, 'myHistory']);

            // Whoever is holding a phone ticks in the ones who are not.
            Route::middleware('permission:record-attendance-for-others')->group(function () {
                Route::get('/attendance/roster', [AttendanceController::class, 'roster']);
                Route::post('/attendance/check-in/{user}', [AttendanceController::class, 'checkInFor']);
                Route::post('/attendance/check-out/{user}', [AttendanceController::class, 'checkOutFor']);
            });
        });

        // --- Dough maker ---
        Route::post('/dough-entries', [DoughEntryController::class, 'store'])
            ->middleware('permission:record-dough');
        Route::get('/dough-entries/my-history', [DoughEntryController::class, 'myHistory'])
            ->middleware('permission:view-own-dough-history');

        // --- Chane gir ---
        Route::get('/dough-entries/pending', [DoughEntryController::class, 'pending'])
            ->middleware('permission:view-pending-dough');
        Route::post('/chane-entries', [ChaneEntryController::class, 'store'])
            ->middleware('permission:record-chane');
        Route::get('/chane-entries/shapers', [ChaneEntryController::class, 'shapers'])
            ->middleware('permission:record-chane');
        Route::get('/chane-entries/my-history', [ChaneEntryController::class, 'myHistory'])
            ->middleware('permission:view-own-chane-history');

        // --- Seller ---
        Route::get('/chane-entries/pending', [ChaneEntryController::class, 'pending'])
            ->middleware('permission:view-pending-chane');
        Route::post('/sales', [SaleController::class, 'store'])
            ->middleware('permission:record-sale');
        Route::get('/sales/today', [SaleController::class, 'today'])
            ->middleware('permission:view-own-sales');
        Route::get('/sales/payment-types', [SaleController::class, 'paymentTypes']);
        // Named on a «منزل» line, so it needs exactly the permission that
        // records one.
        Route::get('/sales/staff', [SaleController::class, 'staff'])
            ->middleware('permission:record-sale');
        Route::get('/sales/my-account', [SaleController::class, 'myAccount'])
            ->middleware('permission:view-own-sales');
        // The seller's own ledger: what they took on and what they handed over.
        Route::get('/sales/my-account/ledger', [SaleController::class, 'myLedger'])
            ->middleware('permission:view-own-sales');

        // The seller asks to settle; the admin confirms it in the panel.
        Route::middleware('permission:view-own-sales')->group(function () {
            // What the schools, offices and dormitories owe this seller,
            // and the money they hand back.
            Route::get('/my-collections', [SellerCollectionController::class, 'index']);
            Route::post('/my-collections/{customer}/collect', [SellerCollectionController::class, 'collect']);

            Route::get('/settlement-requests', [SettlementRequestController::class, 'index']);
            // The open debts, one line each, for a seller handing over only
            // part of what they owe.
            Route::get('/settlement-requests/settleable', [SettlementRequestController::class, 'settleable']);
            // One figure the seller can pay against, rather than a list
            // of sales to reconcile.
            Route::get('/settlement-requests/account', [SettlementRequestController::class, 'account']);
            Route::post('/settlement-requests', [SettlementRequestController::class, 'store']);
        });

        // گزارش روز قبل دستگاه کارتخوان: فروشنده صبح می‌فرستد، مدیر هم می‌تواند.
        Route::middleware('permission:record-sale|view-all-reports')->group(function () {
            Route::get('/pos-device-reports/status', [PosDeviceReportController::class, 'status']);
            Route::post('/pos-device-reports/parse-photo', [PosDeviceReportController::class, 'parsePhoto']);
            Route::post('/pos-device-reports', [PosDeviceReportController::class, 'store']);
            Route::get('/pos-device-reports/{posDeviceReport}/photo', [PosDeviceReportController::class, 'photo'])
                ->whereNumber('posDeviceReport');
        });
        // مقایسهٔ روزانه با نان کارتخوانِ ثبت ما فقط برای مدیر.
        Route::get('/pos-device-reports', [PosDeviceReportController::class, 'index'])
            ->middleware('permission:view-all-reports');

        // --- Seller: flour sold by the kilo or by the sack ---
        Route::post('/flour-sales', [FlourSaleController::class, 'store'])
            ->middleware('permission:record-flour-sale');
        Route::get('/flour-sales/today', [FlourSaleController::class, 'today'])
            ->middleware('permission:view-own-flour-sales');
        Route::get('/flour-sales/options', [FlourSaleController::class, 'options'])
            ->middleware('permission:record-flour-sale');

        // --- Admin: staff management ---
        Route::middleware('permission:manage-users')->group(function () {
            Route::get('/users/roles', [UserManagementController::class, 'roles']);
            Route::patch('/users/{user}/toggle-active', [UserManagementController::class, 'toggleActive']);
            Route::apiResource('users', UserManagementController::class);
        });

        // --- Daily start ticks for shaping and baking ---
        Route::get('/work-starts/today', [WorkStartController::class, 'today']);
        Route::post('/work-starts', [WorkStartController::class, 'store'])
            ->middleware('permission:record-work-start');
        Route::get('/work-starts/rules', [WorkStartController::class, 'rules']);

        // A person's own record, behind no permission at all: it is about
        // them, and the tariff only works as a rule if the person it
        // applies to can see where they stand in it.
        Route::get('/work-starts/mine', [WorkStartController::class, 'mine']);
        Route::get('/work-starts/late-report', [WorkStartController::class, 'lateReport'])
            ->middleware('permission:view-work-start-report');

        // --- Production board: shater, chane gir and seller ---
        Route::get('/chane-board', [ChaneBoardController::class, 'show'])
            ->middleware('permission:view-chane-board');

        // --- Customers: sellers read, admins manage ---
        Route::get('/customers', [CustomerController::class, 'index']);
        Route::get('/customers/types', [CustomerController::class, 'types']);
        Route::middleware('permission:manage-customers')->group(function () {
            Route::post('/customers', [CustomerController::class, 'store']);
            Route::put('/customers/{customer}', [CustomerController::class, 'update']);
            Route::delete('/customers/{customer}', [CustomerController::class, 'destroy']);
        });

        // --- Warehouse ---
        Route::get('/inventory', [InventoryController::class, 'index'])
            ->middleware('permission:view-inventory');
        Route::get('/inventory/movements', [InventoryController::class, 'movements'])
            ->middleware('permission:view-inventory');
        // «گردش روزانه آرد»: یک روز انبار آرد به کیسه، فقط خواندنی.
        Route::get('/inventory/flour/day', [FlourDayController::class, 'show'])
            ->middleware('permission:view-inventory');
        Route::middleware('permission:manage-inventory')->group(function () {
            Route::post('/inventory/movements', [InventoryController::class, 'store']);
            Route::patch('/inventory/{key}/threshold', [InventoryController::class, 'updateThreshold']);

            // آنچه واقعاً روی قفسه هست، در برابر آنچه دفتر می‌گوید.
            Route::get('/stock-counts', [StockCountController::class, 'index']);
            Route::post('/stock-counts', [StockCountController::class, 'store']);
        });

        // --- Flour quota, split across the three delivery periods ---
        Route::middleware('permission:view-inventory')->group(function () {
            Route::get('/flour-allocations/current', [FlourAllocationController::class, 'current']);
            Route::get('/flour-allocations', [FlourAllocationController::class, 'index']);
        });
        Route::middleware('permission:manage-inventory')->group(function () {
            Route::post('/flour-allocations', [FlourAllocationController::class, 'store']);
            Route::put('/flour-allocations/{allocation}', [FlourAllocationController::class, 'update']);
            Route::delete('/flour-allocations/{allocation}', [FlourAllocationController::class, 'destroy']);

            // Diesel follows the flour quota above, and was panel-only:
            // the litres off a docket had to be carried back to a desk to
            // be entered, and by then the docket was in somebody's pocket.
            Route::get('/diesel/quota', [QuotaController::class, 'dieselQuota']);
            Route::get('/diesel/ledger', [QuotaController::class, 'dieselLedger']);
            Route::patch('/diesel/quota', [QuotaController::class, 'updateDieselQuota']);
            Route::post('/diesel/deliveries', [QuotaController::class, 'storeDieselDelivery']);
            Route::delete('/diesel/deliveries/{delivery}', [QuotaController::class, 'destroyDieselDelivery']);
            // «باک گازوئیل»: برآورد سیستم و ثبت سطح واقعی باک.
            Route::get('/diesel/tank', [DieselTankController::class, 'show']);
            Route::post('/diesel/tank-readings', [DieselTankController::class, 'store']);
        });

        // ثبت و مشاهدهٔ آرد همکار با مجوز اختصاصی هم در دسترس است.
        Route::middleware('permission:manage-inventory|record-consignment-flour')->group(function () {
            Route::get('/consignment-flour/balance', [ConsignmentFlourController::class, 'balance']);
            // Before the {consignment} routes below, or «partners» is read
            // as an id and matched by the model binding.
            Route::get('/consignment-flour/partners', [ConsignmentFlourController::class, 'partners']);
            // پروندهٔ هر همکار: گردش ریز به کیسه.
            Route::get('/consignment-flour/partners/{customer}/statement', [ConsignmentFlourController::class, 'statement']);
            // «ارسال» the flour account to the partner: preview, then send.
            // Sending is checked again for an admin inside.
            Route::get('/consignment-flour/partners/{customer}/report', [ConsignmentFlourController::class, 'reportPreview']);
            Route::post('/consignment-flour/partners/{customer}/report', [ConsignmentFlourController::class, 'reportSend']);
            Route::get('/consignment-flour', [ConsignmentFlourController::class, 'index']);
            Route::post('/consignment-flour', [ConsignmentFlourController::class, 'store']);
        });

        // اصلاح و حذف همچنان مجوز مدیریت انبار می‌خواهد.
        Route::middleware('permission:manage-inventory')->group(function () {
            Route::patch('/consignment-flour/{consignment}/settle', [ConsignmentFlourController::class, 'settle']);
            Route::post('/consignment-flour/{consignment}/returns', [ConsignmentFlourController::class, 'storeReturn']);
            Route::delete('/consignment-flour/{consignment}', [ConsignmentFlourController::class, 'destroy']);
        });

        // --- Buying: the door, and the books ---
        //
        // Two permissions, because they are two acts. Writing down what
        // came off the lorry is the seller's — they are the one standing
        // there, the same reason they tick the bakers in. What the shop
        // owes the mill, paying it, and correcting an invoice already
        // filed belong to whoever holds the money.
        //
        // The literal paths are declared before `{purchase}` and
        // `{supplier}` below, or the model binding matches «options» as
        // an id and answers 404 to a form that has never worked.
        Route::middleware('permission:record-purchase')->group(function () {
            Route::get('/suppliers', [SupplierController::class, 'index']);
            Route::get('/purchases/options', [PurchaseController::class, 'options']);
            Route::get('/purchases/mine', [PurchaseController::class, 'mine']);
            Route::post('/purchases', [PurchaseController::class, 'store']);
        });

        // --- «ثبت تحویل بار»: فروشنده مقدار، مدیر قیمت ---
        Route::middleware('permission:record-purchase')->group(function () {
            Route::get('/deliveries/options', [DeliveryController::class, 'options']);
            Route::get('/deliveries', [DeliveryController::class, 'index']);
            Route::post('/deliveries', [DeliveryController::class, 'store']);
        });
        Route::middleware('permission:manage-purchases')->group(function () {
            Route::get('/deliveries/pending', [DeliveryController::class, 'pending']);
            Route::post('/deliveries/complete', [DeliveryController::class, 'complete']);
        });

        Route::middleware('permission:manage-purchases')->group(function () {
            Route::get('/suppliers/balances', [SupplierController::class, 'balances']);
            Route::post('/suppliers', [SupplierController::class, 'store']);
            Route::get('/suppliers/{supplier}/account', [SupplierPaymentController::class, 'account']);
            Route::put('/suppliers/{supplier}', [SupplierController::class, 'update']);
            Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy']);

            Route::get('/purchases', [PurchaseController::class, 'index']);
            Route::get('/purchases/{purchase}', [PurchaseController::class, 'show']);
            Route::put('/purchases/{purchase}', [PurchaseController::class, 'update']);
            Route::delete('/purchases/{purchase}', [PurchaseController::class, 'destroy']);

            Route::get('/supplier-payments', [SupplierPaymentController::class, 'index']);
            Route::post('/supplier-payments', [SupplierPaymentController::class, 'store']);
            Route::delete('/supplier-payments/{payment}', [SupplierPaymentController::class, 'destroy']);
        });

        // --- Holidays: everyone reads, admin manages ---
        Route::get('/holidays', [HolidayController::class, 'index']);
        Route::get('/holidays/today', [HolidayController::class, 'today']);
        Route::get('/holidays/types', [HolidayController::class, 'types']);
        Route::middleware('permission:manage-bakery')->group(function () {
            Route::post('/holidays', [HolidayController::class, 'store']);
            Route::put('/holidays/{holiday}', [HolidayController::class, 'update']);
            Route::delete('/holidays/{holiday}', [HolidayController::class, 'destroy']);
        });

        // --- Admin: bakery settings ---
        Route::put('/bakery', [BakeryController::class, 'update'])
            ->middleware('permission:manage-bakery');

        // The card-terminal link to nanino was here. Removed 1405/06/12:
        // their gateway answers «Full authentication is required to
        // access this resource» to any server-to-server call, and the
        // owner confirmed nanino does not offer this as a service.
        // Getting past it would mean defeating bot protection, which is
        // the same line as solving the captcha, so it was not attempted.
        // The support class and the bakeries columns are kept, so it can
        // be reconnected in an afternoon if nanino ever publishes an API.

        // --- Admin: backups ---
        // Status and a «take one now», nothing that hands the file over:
        // the whole shop in one download is not a convenience worth the
        // risk, and a .sql.gz is no use on a phone.
        Route::middleware('permission:manage-bakery')->group(function () {
            Route::get('/backups', [BackupController::class, 'index']);
            Route::post('/backups', [BackupController::class, 'store']);
        });

        // وضعیت و ساعت خاموشی برق مناطق (هیدوچ و سیب): خواندن برای همهٔ
        // نقش‌ها روی خانهٔ خودشان؛ تغییر وضعیت و اتصال حساب برق من فقط مدیر.
        Route::get('/power-outages', [PowerOutageController::class, 'index']);
        Route::middleware(['role:admin', 'permission:view-all-reports'])->group(function () {
            Route::put('/power-outages/{areaKey}', [PowerOutageController::class, 'update']);
            Route::post('/power-outages/refresh', [PowerOutageController::class, 'refresh']);
            Route::post('/power-outages/{areaKey}/refresh', [PowerOutageController::class, 'refreshArea']);
            Route::post('/power-outages/connect/send-otp', [PowerOutageController::class, 'connectSendOtp']);
            Route::post('/power-outages/connect/verify-otp', [PowerOutageController::class, 'connectVerifyOtp']);
            Route::post('/power-outages/disconnect', [PowerOutageController::class, 'disconnect']);
        });

        // --- Admin: reports & flour stock ---
        Route::middleware('permission:view-all-reports')->group(function () {
            // One answer, before the dashboard it stands in front of: is
            // the shop sound, and what is the owner's to do. Same words as
            // the panel, composed in one class so the two cannot drift.
            Route::get('/today', [TodayController::class, 'show']);

            // خانهٔ مدیر (طرح ۴): سه عدد، مسیر آرد تا نان و کارهای امروز.
            // فقط مالک؛ مدیرِ داخلی با همین مجوز گزارش هم آن را نمی‌بیند.
            Route::get('/owner-home', [OwnerHomeController::class, 'show'])
                ->middleware('role:admin');

            Route::get('/reports/dashboard', [ReportController::class, 'dashboard']);
            Route::get('/reports/production', [ReportController::class, 'production']);
            Route::get('/reports/sales', [ReportController::class, 'sales']);

            // What each seller sold, and one seller sale by sale. Sits
            // beside the other reports and behind the same permission:
            // it is the same class of question, asked per person.
            Route::get('/reports/sellers', [SellerPerformanceController::class, 'index']);
            Route::get('/reports/sellers/{seller}', [SellerPerformanceController::class, 'show']);
            // گزارش فروشنده (طرح ۲): یک صفحه برای یک فروشنده.
            Route::get('/seller-page', [SellerPageController::class, 'show']);

            // What each bench got out of a sack, against the formula. Here
            // rather than beside the attendance reports, which a seller can
            // read: this is what somebody's work came to, and it belongs
            // with «what each seller sold» behind the owner's permission.
            Route::get('/reports/staff-yield', [ReportController::class, 'staffYield']);
            Route::get('/reports/flour', [ReportController::class, 'flourConsumption']);
            Route::get('/reports/flour-diesel', [ReportController::class, 'flourDiesel']);
            // Where every good in the store went, not just how much is left.
            Route::get('/reports/inventory', [ReportController::class, 'inventory']);
            Route::get('/reports/efficiency', [ReportController::class, 'efficiency']);
            // What the shop got through, a day, a week or a month at a time.
            Route::get('/reports/consumption-series', [ReportController::class, 'consumptionSeries']);

            Route::get('/flour/balance', [FlourStockController::class, 'balance']);
            Route::get('/flour/movements', [FlourStockController::class, 'index']);
            Route::post('/flour/movements', [FlourStockController::class, 'store']);
        });

        // گزارش‌های تازه با دورهٔ مشترک: فهرست، سند و خروجی اکسل/PDF.
        // دست‌کم یکی از دو مجوز گزارش لازم است. مجوز هر گزارش را خود
        // کنترلر هم می‌سنجد، چون گزارش‌های مالی و تولیدی مجوز جدا دارند.
        Route::middleware('permission:view-financial-reports|view-all-reports')->group(function () {
            Route::get('/reports/v2', [ReportExportController::class, 'menu']);
            Route::get('/reports/v2/{key}', [ReportExportController::class, 'show']);
            Route::get('/reports/v2/{key}/export/{format}', [ReportExportController::class, 'export']);
        });

        Route::middleware('permission:view-attendance-reports')->group(function () {
            Route::get('/reports/attendance', [ReportController::class, 'attendance']);
            Route::get('/reports/attendance-summary', [ReportController::class, 'attendanceSummary']);
        });

        // Every employee can see their own payslips. Declared before the
        // salaries resource so `/salaries/{salary}` does not swallow "mine".
        Route::get('/salaries/mine', [SalaryController::class, 'mine']);

        // The same money as one figure, for the card on their home screen.
        // Their pay was visible to everyone but them.
        Route::get('/salaries/my-summary', [SalaryController::class, 'mySummary']);

        // And what they have drawn against them. Whoever took the advance
        // is the person who most needs to know what next month is short by.
        Route::get('/staff-advances/mine', [StaffAdvanceController::class, 'mine']);

        // Asking for one, which used to happen in the doorway and left no
        // record of who asked or what was said back. Open to every
        // employee: asking is not the same as granting.
        // Asking to be paid for the month. No amount is sent — the wage is
        // what was agreed, and the person asking is saying he has not had
        // it, not proposing a figure.
        Route::get('/salary-requests/mine', [SalaryPaymentRequestController::class, 'mine']);
        Route::post('/salary-requests', [SalaryPaymentRequestController::class, 'store']);
        Route::delete('/salary-requests/{salaryRequest}', [SalaryPaymentRequestController::class, 'destroy']);

        Route::get('/advance-requests/mine', [StaffAdvanceRequestController::class, 'mine']);
        Route::post('/advance-requests', [StaffAdvanceRequestController::class, 'store']);
        Route::delete('/advance-requests/{advanceRequest}', [StaffAdvanceRequestController::class, 'destroy']);

        // Penalty request: the seller asks; only the manager's yes docks pay.
        Route::middleware('permission:view-own-sales|manage-finance')->group(function () {
            Route::get('/penalty-requests/options', [StaffPenaltyRequestController::class, 'options']);
            Route::get('/penalty-requests/mine', [StaffPenaltyRequestController::class, 'mine']);
            Route::post('/penalty-requests', [StaffPenaltyRequestController::class, 'store']);
            Route::delete('/penalty-requests/{penaltyRequest}', [StaffPenaltyRequestController::class, 'destroy']);
        });

        // --- Admin: finance (expenses & payroll) ---
        Route::middleware('permission:manage-finance')->group(function () {
            Route::get('/expenses/categories', [ExpenseController::class, 'categories']);
            Route::get('/expenses/insurance-summary', [ExpenseController::class, 'insuranceSummary']);
            Route::apiResource('expenses', ExpenseController::class)->except(['show']);

            // Rewards and penalties, recorded on the day. The pay sheet
            // opens on their total rather than asking the owner to
            // remember who was late three weeks ago.
            Route::get('/staff-adjustments/period', [StaffAdjustmentController::class, 'forPeriod']);
            Route::get('/staff-adjustments', [StaffAdjustmentController::class, 'index']);
            Route::post('/staff-adjustments', [StaffAdjustmentController::class, 'store']);
            Route::delete('/staff-adjustments/{adjustment}', [StaffAdjustmentController::class, 'destroy']);
            // Whether to take what the tariff worked out is the owner's,
            // and the literal paths sit before the model-bound one above
            // would match «waive» as an id.
            Route::patch('/staff-adjustments/{adjustment}/waive', [StaffAdjustmentController::class, 'waive']);
            Route::patch('/staff-adjustments/{adjustment}/restore', [StaffAdjustmentController::class, 'restore']);

            // پرونده مالی و اصلاح رکورد اصلی فقط برای مدیر امور مالی.
            Route::get('/loans', [LoanController::class, 'index']);
            Route::post('/loans/{loan}/payments', [LoanController::class, 'pay']);
            Route::get('/staff-accounts/{person}', [StaffAccountController::class, 'show']);
            Route::patch('/staff-account-entries/{kind}/{id}', [StaffAccountController::class, 'update']);
            Route::get('/salaries/employees', [SalaryController::class, 'employees']);
            Route::patch('/salaries/{salary}/mark-paid', [SalaryController::class, 'markPaid']);
            Route::apiResource('salaries', SalaryController::class)->except(['show']);

            Route::get('/staff-advances/outstanding', [StaffAdvanceController::class, 'outstanding']);

            // No approve route on purpose: paying the person through the
            // pay sheet is what approval means, and that is where the
            // figures are on screen before the money moves.
            Route::get('/salary-requests', [SalaryPaymentRequestController::class, 'index']);
            Route::patch('/salary-requests/{salaryRequest}/reject', [SalaryPaymentRequestController::class, 'reject']);

            Route::get('/advance-requests', [StaffAdvanceRequestController::class, 'index']);
            Route::patch('/advance-requests/{advanceRequest}/approve', [StaffAdvanceRequestController::class, 'approve']);
            Route::patch('/advance-requests/{advanceRequest}/reject', [StaffAdvanceRequestController::class, 'reject']);
            Route::get('/penalty-requests', [StaffPenaltyRequestController::class, 'index']);
            Route::patch('/penalty-requests/{penaltyRequest}/approve', [StaffPenaltyRequestController::class, 'approve']);
            Route::patch('/penalty-requests/{penaltyRequest}/reject', [StaffPenaltyRequestController::class, 'reject']);
            Route::patch('/penalty-requests/{penaltyRequest}/cancel', [StaffPenaltyRequestController::class, 'cancel']);
            // The rules that file warnings into the list above.
            Route::get('/seller-warning-rules', [SellerWarningRuleController::class, 'index']);
            Route::patch('/seller-warning-rules/{rule}', [SellerWarningRuleController::class, 'update']);
            Route::apiResource('staff-advances', StaffAdvanceController::class)
                ->parameters(['staff-advances' => 'advance'])
                ->only(['index', 'store', 'destroy']);
        });

        // --- Admin: miscellaneous income ---
        Route::middleware('permission:manage-finance')->group(function () {
            Route::get('/incomes/categories', [IncomeController::class, 'categories']);
            Route::apiResource('incomes', IncomeController::class)->except(['show']);

            // --- Who has asked to use this system ---
            // Guarded again inside the controller: only the head shop,
            // never an admin of a shop that was itself opened this way.
            Route::get('/bakery-applications', [BakeryApplicationController::class, 'index']);
            Route::post('/bakery-applications/{application}/approve', [BakeryApplicationController::class, 'approve']);
            Route::post('/bakery-applications/{application}/reject', [BakeryApplicationController::class, 'reject']);

            // --- Seller accounts: what each seller still owes ---
            Route::get('/seller-accounts', [SellerAccountController::class, 'index']);
            // Where the figure came from, day by day. «معلوم نیست عدد از
            // کجا آمده» — the page showed one number per seller and
            // nothing behind it.
            Route::get('/seller-accounts/{seller}/daily-report', [SellerAccountController::class, 'dailyReport']);
            Route::get('/seller-accounts/{seller}/breakdown', [SellerAccountController::class, 'breakdown']);
            // «سابقهٔ تسویه‌های فروشنده» — there was no list: the owner
            // settling somebody at the counter left only a bank movement.
            Route::get('/seller-accounts/{seller}/history', [SellerAccountController::class, 'history']);
            // «دفتر حساب»: debts and handovers with the running balance.
            Route::get('/seller-accounts/{seller}/ledger', [SellerAccountController::class, 'ledger']);
            Route::post('/seller-accounts/{seller}/settle', [SellerAccountController::class, 'settle']);
            // «اصلاح تسویهٔ اشتباه» — the wrong seller, amount or day.
            Route::post('/seller-settlements/{record}/reverse', [SellerAccountController::class, 'reverse']);
            Route::post('/seller-accounts/{seller}/settle-loaves', [SellerAccountController::class, 'settleLoaves']);
            Route::post('/settlement-requests/{settlement}/confirm', [SellerAccountController::class, 'confirm']);
            Route::post('/settlement-requests/{settlement}/reject', [SellerAccountController::class, 'reject']);

            // --- CRM: what was said to a customer, and what is owed back ---
            Route::get('/follow-ups', [CustomerInteractionController::class, 'dueFollowUps']);
            Route::get('/customers/{customer}/interactions', [CustomerInteractionController::class, 'index']);
            Route::post('/customers/{customer}/interactions', [CustomerInteractionController::class, 'store']);
            Route::post('/interactions/{interaction}/complete', [CustomerInteractionController::class, 'complete']);

            // --- What the schools and offices still owe ---
            Route::get('/customer-debts', [CustomerDebtController::class, 'index']);
            Route::post('/customer-debts/{customer}/settle', [CustomerDebtController::class, 'settle']);

            // --- Partner shares (دنگ) and the profit split ---
            Route::get('/shares/split', [BakeryShareController::class, 'split']);
            Route::get('/shares/settlements', [BakeryShareController::class, 'settlements']);
            Route::post('/shares/{share}/settle', [BakeryShareController::class, 'settle']);
            Route::apiResource('shares', BakeryShareController::class)->except(['show']);
        });

        // --- Admin: bank accounts and balances ---
        Route::middleware('permission:manage-finance')->group(function () {
            // What is actually in the drawer, against what the books say.
            Route::get('/cash-counts', [CashCountController::class, 'index']);
            Route::post('/cash-counts', [CashCountController::class, 'store']);

            // «پیامک‌های بانکی»: the owner's phone sends, the owner decides.
            // The controller refuses anyone but the admin.
            Route::get('/bank-sms', [BankSmsController::class, 'index']);
            Route::post('/bank-sms', [BankSmsController::class, 'store'])->middleware('throttle:30,1');
            Route::get('/bank-sms/count', [BankSmsController::class, 'count']);
            Route::get('/bank-sms/accounts', [BankSmsController::class, 'accounts']);
            Route::post('/bank-sms/accounts', [BankSmsController::class, 'saveAccount']);
            Route::delete('/bank-sms/accounts/{mapping}', [BankSmsController::class, 'deleteAccount']);
            Route::post('/bank-sms/{sms}/confirm', [BankSmsController::class, 'confirm']);
            Route::post('/bank-sms/{sms}/ignore', [BankSmsController::class, 'ignore']);
            Route::post('/bank-sms/{sms}/link', [BankSmsController::class, 'link']);

            Route::post('/bank-accounts/transfer', [BankAccountController::class, 'transfer']);
            Route::get('/bank-accounts/{account}/transactions', [BankAccountController::class, 'transactions']);
            Route::post('/bank-accounts/{account}/transactions', [BankAccountController::class, 'record']);
            // The parameter must be named `account` to match the controller
            // signature, or implicit binding silently hands over an empty model.
            Route::apiResource('bank-accounts', BankAccountController::class)
                ->except(['show'])
                ->parameters(['bank-accounts' => 'account']);
        });

        // --- Admin: financial reports ---
        Route::middleware('permission:view-financial-reports')->group(function () {
            Route::get('/reports/financial', [ReportController::class, 'financial']);
            Route::get('/reports/financial-trend', [ReportController::class, 'financialTrend']);
            Route::get('/reports/payroll', [ReportController::class, 'payroll']);
            // The staff read as people rather than as rows in four
            // separate reports: one row each to compare them, and one
            // page each to talk to them. Behind the financial permission
            // because what a person costs is somebody's pay.
            Route::get('/reports/staff', [StaffReportController::class, 'index']);
            Route::get('/reports/staff/{person}', [StaffReportController::class, 'show']);
            Route::get('/reports/debts', [ReportController::class, 'debts']);
            // What the shop owns against what it owes, as of now.
            Route::get('/reports/balance-sheet', [BalanceSheetController::class, 'show']);
            Route::get('/reports/profit-and-loss', [ReportController::class, 'profitAndLoss']);
            // «سود روزانه»: sales − flour − wages − expenses, the last week.
            Route::get('/reports/daily-profit', [ReportController::class, 'dailyProfit']);
            // Income and cost bucketed daily, weekly or monthly.
            Route::get('/reports/financial-series', [ReportController::class, 'financialSeries']);
            // Flat rows for Power BI and anything else that models its own
            // data — see docs/POWERBI.md.
            Route::get('/reports/export/{dataset}', [PowerBiExportController::class, 'show']);
        });

        // --- موج صف ۱۴۰۵/۱۰/۰۶: هوشمندسازی، مالی، آفلاین و ریزها ---
        Route::middleware('permission:view-financial-reports|view-all-reports')->group(function () {
            Route::get('/smart/overview', [SmartController::class, 'overview']);
            Route::get('/finance/pnl', [FinanceController::class, 'pnl']);
            Route::post('/finance/simulate', [FinanceController::class, 'simulate']);
            Route::get('/finance/budget', [FinanceController::class, 'budget']);
            Route::get('/finance/search', [FinanceController::class, 'search']);
            Route::get('/finance/compare', [FinanceController::class, 'compare']);
            Route::get('/finance/export.csv', [FinanceController::class, 'exportCsv']);
            Route::get('/sellers/performance', [SellerPerformanceController::class, 'performance']);
            Route::get('/attendance/today-summary', [SmallItemsController::class, 'attendanceTodaySummary']);
        });
        Route::middleware('permission:manage-finance')->group(function () {
            Route::post('/finance/budget', [FinanceController::class, 'storeBudget']);
            Route::get('/finance/card-to-card', [FinanceController::class, 'cardToCard']);
            Route::put('/finance/card-to-card', [FinanceController::class, 'updateCardToCard']);
            Route::get('/pos-device-reports/{posDeviceReport}/reconciliation', [PosDeviceReportController::class, 'reconciliation']);
            Route::post('/pos-device-reports/{posDeviceReport}/approve', [PosDeviceReportController::class, 'approve']);
            Route::get('/leave-requests', [SmallItemsController::class, 'leaveRequests']);
            Route::patch('/leave-requests/{leaveRequest}', [SmallItemsController::class, 'decideLeaveRequest']);
            Route::get('/customer-debts/{customer}/receipt', [SmallItemsController::class, 'debtReceipt']);
        });
        // همگام‌سازی آفلاین؛ اجازهٔ هر نوع داخل کنترلر بررسی می‌شود.
        Route::post('/offline/sync', [OfflineSyncController::class, 'sync'])
            ->middleware('throttle:60,1');

        Route::middleware('permission:record-sale')->group(function () {
            Route::post('/sales/quick', [SmallItemsController::class, 'quickSale']);
            Route::post('/sales/undo-last', [SmallItemsController::class, 'undoLastSale']);
            Route::get('/sales/ready-stock', [SmallItemsController::class, 'readyStock']);
            Route::get('/customers/search', [SmallItemsController::class, 'customerSearch']);
            Route::get('/customers/daily-quota', [SmallItemsController::class, 'dailyQuota']);
            Route::get('/phone-orders', [SmallItemsController::class, 'phoneOrders']);
            Route::post('/phone-orders', [SmallItemsController::class, 'storePhoneOrder']);
            Route::post('/phone-orders/{phoneOrder}/ready', [SmallItemsController::class, 'readyPhoneOrder']);
            Route::patch('/phone-orders/{phoneOrder}', [SmallItemsController::class, 'updatePhoneOrderStatus']);
        });
        Route::middleware('permission:record-dough|record-chane|view-chane-board|view-all-reports')->group(function () {
            Route::get('/dough/rest-timer', [SmallItemsController::class, 'doughRestTimer']);
            Route::get('/oven-batches', [SmallItemsController::class, 'ovenBatches']);
            Route::post('/production-notes', [SmallItemsController::class, 'storeProductionNote']);
            Route::get('/production-notes', [SmallItemsController::class, 'productionNotes']);
        });
        Route::middleware('permission:view-chane-board|record-sale|view-all-reports')->group(function () {
            Route::post('/oven-batches', [SmallItemsController::class, 'storeOvenBatch']);
            Route::post('/oven-batches/{ovenBatch}/exit', [SmallItemsController::class, 'exitOvenBatch']);
        });
        Route::middleware('permission:record-chane')->group(function () {
            Route::post('/chane-entries/{chane}/actual-weight', [SmallItemsController::class, 'chaneActualWeight']);
        });
        Route::middleware('permission:manage-inventory')->group(function () {
            Route::post('/inventory/flour-entry', [SmallItemsController::class, 'flourEntry']);
        });
        Route::middleware('permission:view-inventory|manage-inventory')->group(function () {
            Route::get('/inventory/materials', [SmallItemsController::class, 'materials']);
        });
        // درخواست مرخصی خود کارمند؛ مساعده از قبل مسیر خودش را دارد.
        Route::post('/leave-requests', [SmallItemsController::class, 'storeLeaveRequest']);
        Route::get('/leave-requests/mine', [SmallItemsController::class, 'myLeaveRequests']);
        Route::middleware('permission:manage-bakery')->group(function () {
            Route::post('/backups/restore-test', [BackupController::class, 'restoreTest']);
        });

        // --- «ویرایش سوابق»: ویرایش و حذف با دلیل، فقط برای مدیر ---
        // هر بخش یک RecordType است؛ ذخیره بدون دلیل، روی ماه گذشته بدون
        // تأیید، یا روی رکورد قفل‌شده انجام نمی‌شود.
        Route::middleware(['role:admin', 'permission:manage-bakery'])->group(function () {
            Route::get('/records', [RecordController::class, 'hub']);
            Route::get('/records/{type}', [RecordController::class, 'index']);
            Route::get('/records/{type}/{id}', [RecordController::class, 'show']);
            Route::put('/records/{type}/{id}', [RecordController::class, 'update']);
            Route::delete('/records/{type}/{id}', [RecordController::class, 'destroy']);
            // برخی شبکه‌ها بدنهٔ DELETE را می‌اندازند؛ همان کار با POST.
            Route::post('/records/{type}/{id}/delete', [RecordController::class, 'destroy']);
            Route::get('/audit-logs', [RecordController::class, 'audit']);
        });

    });
});
