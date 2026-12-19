<?php

use App\Http\Controllers\Api\AccountingController;
use App\Http\Controllers\Api\AddressController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BannerController;
use App\Http\Controllers\Api\BlogController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CouponController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\InventoryCountController;
use App\Http\Controllers\Api\StockDocumentController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\PosController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\PurchaseController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ReturnController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\SalesRankingController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\SupplierReturnController;
use App\Http\Controllers\Api\WishlistController;
use Illuminate\Support\Facades\Route;

// Весь /api уже под общим throttle:api (60/мин на юзера или IP, см.
// RouteServiceProvider::configureRateLimiting) — этого достаточно для
// публичного каталога. Для /login и /register этого мало: 60 попыток пароля
// в минуту это по сути отсутствие защиты от подбора, поэтому лимит строже.
Route::middleware('throttle:5,1')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
});

// Вход покупателя по номеру телефона и коду из SMS. Лимиты на SMS (на номер
// и IP в час) — в PhoneLoginService; здесь — грубая защита от перебора кода
Route::prefix('auth/phone')->group(function () {
    Route::post('/send-code', [AuthController::class, 'sendPhoneCode'])->middleware('throttle:5,1');
    Route::post('/verify', [AuthController::class, 'verifyPhoneCode'])->middleware('throttle:10,1');
});

// Вход кассира бейджем + PIN — только с зарегистрированной кассы (заголовок
// X-Pos-Terminal). Перебор PIN ограничен ещё и по бейджу в контроллере.
Route::post('/pos/staff-login', [\App\Http\Controllers\Api\PosStaffLoginController::class, 'login'])
    ->middleware('throttle:10,1');

Route::get('/ping', \App\Http\Controllers\Api\PingController::class);

// Автообновление мобильного приложения — проверяют и до входа в аккаунт.
// Свой счётчик: проверка идёт при каждом открытии, а телефоны в магазине
// выходят с одного IP — общий лимит они отнимали бы у каталога
Route::withoutMiddleware('throttle:api')->middleware('throttle:60,1,mobileupdate')->group(function () {
    Route::post('/mobile/update', [\App\Http\Controllers\Api\MobileUpdateController::class, 'bundle']);
    Route::get('/mobile/apk', [\App\Http\Controllers\Api\MobileUpdateController::class, 'apk']);
});

Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/categories/{category}', [CategoryController::class, 'show']);

Route::get('/products', [ProductController::class, 'index']);
// generate-sku — только для персонала (группа products.edit ниже); раньше
// публичный дубль этого роута перехватывал запрос без авторизации.
Route::get('/products/{product}', [ProductController::class, 'show'])->where('product', '(?!generate-sku$)[^/]+');

// Поиск товара по фото (Gemini Vision) — отдельный строгий лимит, т.к. каждый
// запрос дороже обычного каталожного и оплачивается через Gemini API.
Route::middleware('throttle:10,1')->post('/products/recognize-photo', [ProductController::class, 'recognizeByPhoto']);

Route::get('/reviews', [ReviewController::class, 'index']);
Route::get('/reviews/{review}', [ReviewController::class, 'show']);

Route::get('/blog', [BlogController::class, 'index']);
Route::get('/blog/{slug}', [BlogController::class, 'show']);

Route::get('/settings/public', [SettingController::class, 'publicSettings']);

Route::get('/banners', [BannerController::class, 'index']);

Route::get('/orders/track/{orderNumber}', [OrderController::class, 'trackByNumber']);

// Электронная копия чека по QR с бумажного чека — только по uuid заказа
Route::get('/receipts/{uuid}', [\App\Http\Controllers\Api\ReceiptController::class, 'show'])
    ->middleware('throttle:30,1');

// Касса самообслуживания — гость без логина, поэтому вне auth:sanctum.
// Каталог self-service использует существующие публичные /products,
// /categories, /settings/public выше — здесь только то, что специфично
// для self-service: создание заказа, оплата, статус.
Route::prefix('self-service')->middleware('throttle:60,1')->group(function () {
    // Обмен одноразового кода пейринга на постоянный device-токен киоска.
    // Отдельный, более строгий rate-limit — код всего 6 цифр.
    Route::post('/pair', [\App\Http\Controllers\Api\SelfServiceDeviceController::class, 'pair'])
        ->middleware('throttle:10,1');

    // Эти роуты дёргает сама касса — требуют валидный device-токен,
    // выданный через /pair (см. EnsureSelfServiceDevice).
    Route::middleware('self-service.device')->group(function () {
        Route::post('/orders', [\App\Http\Controllers\Api\SelfServiceController::class, 'store']);
        Route::get('/orders/{orderUuid}', [\App\Http\Controllers\Api\SelfServiceController::class, 'show']);
        Route::get('/orders/{orderUuid}/payment-status', [\App\Http\Controllers\Api\SelfServiceController::class, 'paymentStatus']);
        Route::post('/orders/{orderUuid}/cancel', [\App\Http\Controllers\Api\SelfServiceController::class, 'cancel']);
        Route::get('/orders/{orderUuid}/receipt', [\App\Http\Controllers\Api\SelfServiceController::class, 'receipt']);

        // PIN/бейдж сотрудника для удаления товара из корзины — строгий
        // rate-limit против перебора короткого PIN прямо на кассе
        Route::post('/staff-override', [\App\Http\Controllers\Api\SelfServiceStaffController::class, 'authorizeOverride'])
            ->middleware('throttle:10,1');
    });

    // Демо-подтверждение оплаты временным QR (TemporaryQrPaymentProvider):
    // покупатель сам жмёт «Я оплатил». Провайдер работает только в
    // local/testing — на проде этих роутов нет вовсе, оплату подтверждает
    // только подписанный вебхук GoPay.
    if (app()->environment(['local', 'testing'])) {
        Route::get('/pay/{token}', [\App\Http\Controllers\Api\SelfServiceController::class, 'payInfo']);
        Route::post('/pay/{token}/confirm', [\App\Http\Controllers\Api\SelfServiceController::class, 'confirmPayment']);
    }

    // Вебхук GoPay (events_url и legacy callback_url) — подлинность
    // проверяется HMAC-подписью внутри контроллера, поэтому вне auth/device-групп.
    // Адрес сохранён прежним: он уже прописан у GoPay как callback_url.
    Route::post('/gopay/webhook', [\App\Http\Controllers\Api\GoPayWebhookController::class, 'handle'])
        ->withoutMiddleware('throttle:60,1');
});

Route::middleware('auth:sanctum')->group(function () {

    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);
    Route::post('/user/profile', [AuthController::class, 'updateProfile']);
    // FCM-токен устройства мобильного приложения (push о статусе заказа)
    Route::post('/push/token', [\App\Http\Controllers\Api\PushTokenController::class, 'store']);
    Route::delete('/push/token', [\App\Http\Controllers\Api\PushTokenController::class, 'destroy']);
    Route::get('/my-debts', [AuthController::class, 'myDebts']);
    // Покупатель сам гасит свой долг по QR GoPay (принадлежность долга
    // проверяет контроллер). Выпуск QR и проверка статуса ходят в GoPay —
    // у них отдельные строгие лимиты
    Route::post('/my-debts/qr', [\App\Http\Controllers\Api\MyDebtQrController::class, 'storeAll'])
        ->middleware('throttle:10,1,debtqr');
    Route::post('/my-debts/{debt}/qr', [\App\Http\Controllers\Api\MyDebtQrController::class, 'store'])
        ->middleware('throttle:10,1,debtqr');
    Route::get('/my-debts/qr/{payment}', [\App\Http\Controllers\Api\MyDebtQrController::class, 'show']);
    Route::post('/my-debts/qr/{payment}/check', [\App\Http\Controllers\Api\MyDebtQrController::class, 'check'])
        ->middleware('throttle:10,1,debtqrcheck');
    Route::post('/my-debts/qr/{payment}/cancel', [\App\Http\Controllers\Api\MyDebtQrController::class, 'cancel'])
        ->middleware('throttle:20,1,debtqrcancel');
    Route::get('/my-permissions', [PermissionController::class, 'myPermissions']);

    // Выбор адреса на карте. Префикс в throttle — отдельный счётчик, не общий
    // с другими лимитированными роутами того же пользователя
    Route::middleware('throttle:40,1,geocode')->group(function () {
        Route::get('/geocode/reverse', [\App\Http\Controllers\Api\GeocodeController::class, 'reverse']);
        Route::get('/geocode/search', [\App\Http\Controllers\Api\GeocodeController::class, 'search']);
    });

    Route::get('/wishlist', [WishlistController::class, 'index']);
    Route::post('/wishlist/toggle', [WishlistController::class, 'toggle']);

    Route::post('/coupons/validate', [CouponController::class, 'validateCoupon']);

    Route::middleware('staff')->group(function () {

        Route::middleware('permission:categories.manage')->group(function () {
            Route::post('/categories', [CategoryController::class, 'store']);
            Route::put('/categories/{category}', [CategoryController::class, 'update']);
        });
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])
            ->middleware('permission:categories.delete');

        Route::middleware('permission:products.edit')->group(function () {
            Route::post('/products', [ProductController::class, 'store']);
            Route::put('/products/{product}', [ProductController::class, 'update']);
            Route::get('/products/generate-sku', [ProductController::class, 'generateSku']);
            Route::post('/products/ai-description', [ProductController::class, 'aiDescription']);
            // Группы горячих товаров (/admin/hot-products)
            Route::post('/hot-groups', [SettingController::class, 'updateHotGroups']);
            // «Удалить фон» у фото товара (локальная служба rembg)
            Route::post('/products/remove-background', [\App\Http\Controllers\Api\ProductImageController::class, 'removeBackground'])
                ->middleware('throttle:30,1');
            Route::post('/hot-groups/rename', [SettingController::class, 'renameHotGroup']);
            Route::post('/hot-groups/delete', [SettingController::class, 'deleteHotGroup']);
        });
        Route::delete('/products/{product}', [ProductController::class, 'destroy'])
            ->middleware('permission:products.delete');
        // Весовая этикетка (/admin/print-labels): отдельное право, чтобы печатать
        // могли сотрудники без доступа к редактированию товаров
        Route::post('/products/{product}/weighted-barcode', [ProductController::class, 'generateWeightedBarcode'])
            ->middleware('permission:labels.print_weighted');

        Route::post('/reviews/{review}/approve', [ReviewController::class, 'approve']);

        Route::put('/orders/{order}', [OrderController::class, 'update']);
        // Записать кассовую продажу на клиента (или вернуть «гостя») — деньги и склад не затрагиваются
        Route::put('/orders/{order}/customer', [OrderController::class, 'setCustomer']);
        // Idempotency-Key: повтор после обрыва связи не выдаст деньги дважды
        Route::post('/orders/{order}/return-items', [OrderController::class, 'returnItems'])
            ->middleware('idempotency');

        Route::middleware('superadmin')->group(function () {
            Route::get('/users/{user}/history', [\App\Http\Controllers\Api\UserController::class, 'history']);
            Route::apiResource('users', \App\Http\Controllers\Api\UserController::class);
        });

        Route::middleware('permission:suppliers.manage')->group(function () {
            Route::apiResource('suppliers', SupplierController::class)->except(['destroy']);
        });
        Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy'])
            ->middleware('permission:suppliers.delete')
            ->name('suppliers.destroy');

        Route::middleware('permission:purchases.manage')->group(function () {
            Route::apiResource('purchases', PurchaseController::class)->except(['destroy']);
            Route::post('purchases/{purchase}/pay', [PurchaseController::class, 'registerPayment']);
            Route::get('purchases/{purchase}/returnable-items', [PurchaseController::class, 'returnableItems']);
        });
        Route::delete('/purchases/{purchase}', [PurchaseController::class, 'destroy'])
            ->middleware('permission:purchases.delete')
            ->name('purchases.destroy');

        Route::middleware('permission:supplier_returns.manage')->group(function () {
            Route::apiResource('supplier-returns', SupplierReturnController::class)->except(['destroy']);
            Route::post('supplier-returns/{supplierReturn}/confirm', [SupplierReturnController::class, 'confirm']);
            Route::post('supplier-returns/{supplierReturn}/cancel', [SupplierReturnController::class, 'cancel']);
        });
        Route::delete('/supplier-returns/{supplierReturn}', [SupplierReturnController::class, 'destroy'])
            ->middleware('permission:supplier_returns.delete')
            ->name('supplier-returns.destroy');

        Route::middleware('permission:inventory.manage')->group(function () {
            Route::apiResource('inventory/adjustments', InventoryController::class)->except(['destroy'])->names([
                'index'   => 'inventory.adjustments.index',
                'store'   => 'inventory.adjustments.store',
                'show'    => 'inventory.adjustments.show',
                'update'  => 'inventory.adjustments.update',
            ]);

            // Черновик инвентаризации: факт вводится сразу, остатки меняются только в apply
            Route::get('inventory/count', [InventoryCountController::class, 'show']);
            Route::put('inventory/count/items', [InventoryCountController::class, 'upsertItem']);
            Route::post('inventory/count/apply', [InventoryCountController::class, 'apply']);

            Route::get('stock-documents', [StockDocumentController::class, 'index']);

            // Партии (ФИФО): отчёт по партиям и ввод начальных остатков
            Route::get('inventory/batches', [\App\Http\Controllers\Api\StockBatchController::class, 'index']);
            Route::get('inventory/opening-balance', [\App\Http\Controllers\Api\StockBatchController::class, 'openingIndex']);
            Route::post('inventory/opening-balance', [\App\Http\Controllers\Api\StockBatchController::class, 'openingStore']);
        });
        Route::delete('/inventory/adjustments/{adjustment}', [InventoryController::class, 'destroy'])
            ->middleware('permission:inventory.delete')
            ->name('inventory.adjustments.destroy');

        Route::middleware('permission:debts.view')->group(function () {
            Route::get('accounting/debts', [AccountingController::class, 'debts']);
            // Idempotency-Key: повтор после обрыва связи не запишет платёж дважды
            Route::post('accounting/debts/{debt}/pay', [AccountingController::class, 'payDebt'])
                ->middleware('idempotency');
            // Погашение безналом — QR GoPay
            Route::post('accounting/debts/{debt}/qr', [AccountingController::class, 'createDebtQr']);
            Route::get('accounting/debts/qr/{payment}', [AccountingController::class, 'debtQrStatus']);
            Route::post('accounting/debts/qr/{payment}/cancel', [AccountingController::class, 'cancelDebtQr']);
            Route::get('accounting/debts/payments/{payment}/receipt', [AccountingController::class, 'debtPaymentReceipt']);

            // Страница «Взыскание»: просрочка, журнал контактов, SMS-напоминания
            Route::get('collector/debts', [\App\Http\Controllers\Api\CollectorController::class, 'index']);
            // Клиенты: одна строка на должника, оплата общей суммой на его долги
            Route::get('collector/clients', [\App\Http\Controllers\Api\CollectorController::class, 'clients']);
            Route::post('collector/clients/{clientId}/qr', [\App\Http\Controllers\Api\CollectorController::class, 'clientQr'])
                ->whereNumber('clientId');
            Route::post('collector/clients/{clientId}/pay', [\App\Http\Controllers\Api\CollectorController::class, 'payClient'])
                ->whereNumber('clientId')
                ->middleware('idempotency');
            Route::get('collector/clients/{clientId}/contacts', [\App\Http\Controllers\Api\CollectorController::class, 'clientContacts'])
                ->whereNumber('clientId');
            Route::post('collector/clients/{clientId}/contacts', [\App\Http\Controllers\Api\CollectorController::class, 'storeClientContact'])
                ->whereNumber('clientId');
            Route::post('collector/clients/{clientId}/due-date', [\App\Http\Controllers\Api\CollectorController::class, 'postponeClient'])
                ->whereNumber('clientId');
            Route::post('collector/clients/{clientId}/sms', [\App\Http\Controllers\Api\CollectorController::class, 'clientSms'])
                ->whereNumber('clientId')
                ->middleware('throttle:30,1,collectorsms');
            Route::get('collector/export', [\App\Http\Controllers\Api\CollectorController::class, 'export']);
            Route::get('collector/debts/{debt}/contacts', [\App\Http\Controllers\Api\CollectorController::class, 'contacts']);
            Route::post('collector/debts/{debt}/contacts', [\App\Http\Controllers\Api\CollectorController::class, 'storeContact']);
            Route::delete('collector/contacts/{contact}', [\App\Http\Controllers\Api\CollectorController::class, 'destroyContact']);
            // SMS платные — отдельный лимит на пользователя
            Route::post('collector/debts/{debt}/sms', [\App\Http\Controllers\Api\CollectorController::class, 'sms'])
                ->middleware('throttle:30,1,collectorsms');
            // Уведомление в приложении бесплатное, но тоже с лимитом от повторов
            Route::post('collector/debts/{debt}/push', [\App\Http\Controllers\Api\CollectorController::class, 'push'])
                ->middleware('throttle:30,1,collectorpush');
            Route::post('collector/clients/{clientId}/push', [\App\Http\Controllers\Api\CollectorController::class, 'clientPush'])
                ->whereNumber('clientId')
                ->middleware('throttle:30,1,collectorpush');
            Route::get('collector/clients/{clientId}/push-status', [\App\Http\Controllers\Api\CollectorController::class, 'pushStatus'])
                ->whereNumber('clientId');
            Route::get('collector/clients/{clientId}/reminder-text', [\App\Http\Controllers\Api\CollectorController::class, 'reminderText'])
                ->whereNumber('clientId');
            Route::post('collector/sms-bulk', [\App\Http\Controllers\Api\CollectorController::class, 'smsBulk'])
                ->middleware('throttle:5,1,collectorsmsbulk');
        });
        // Удаление долга/платежа — деструктивная операция, требует отдельного
        // права, а не просто "просмотр" (debts.view). См. аудит удаления.
        Route::middleware('permission:debts.manage')->group(function () {
            Route::delete('accounting/debts/{debt}', [AccountingController::class, 'deleteDebt']);
            Route::delete('accounting/debts/payments/{payment}', [AccountingController::class, 'deleteDebtPayment']);
        });
        Route::middleware('permission:reports.view')->group(function () {
            Route::get('accounting/reports', [AccountingController::class, 'reports']);
        });

        Route::middleware('permission:orders.view')->group(function () {
            Route::get('returns', [ReturnController::class, 'index']);
            Route::get('returns/summary', [ReturnController::class, 'summary']);
        });

        // Печать чеков — рутинное действие кассира при любой продаже, прав не требует
        Route::get('reports/order/{order}/html', [ReportController::class, 'orderHtml']);
        Route::get('reports/order/{order}/thermal', [ReportController::class, 'thermalReceipt']);
        Route::get('reports/order/{order}/thermal/html', [ReportController::class, 'thermalReceiptHtml']);

        Route::middleware('permission:reports.view')->group(function () {
            Route::get('reports/reconciliation/{supplier}', [ReportController::class, 'reconciliation']);
            Route::get('reports/purchase/{purchase}', [ReportController::class, 'purchase']);
            // Страница «Рейтинг продаж»: блоки грузятся независимо (свой скелетон и «Повторить»)
            Route::prefix('reports/sales-ranking')->group(function () {
                Route::get('filters', [SalesRankingController::class, 'filters']);
                Route::get('overview', [SalesRankingController::class, 'overview']);
                Route::get('chart', [SalesRankingController::class, 'chart']);
                Route::get('products', [SalesRankingController::class, 'products']);
                Route::get('self-service', [SalesRankingController::class, 'selfService']);
                Route::get('categories', [SalesRankingController::class, 'categories']);
                Route::get('heatmap', [SalesRankingController::class, 'heatmap']);
                Route::get('no-sales', [SalesRankingController::class, 'noSales']);
                Route::get('export', [SalesRankingController::class, 'export']);
                Route::get('products/{product}', [SalesRankingController::class, 'product'])->whereNumber('product');
            });
            Route::get('reports/products', [ReportController::class, 'products']);
            Route::get('reports/products-excel', [ReportController::class, 'productsExcel']);
            Route::get('reports/debts', [ReportController::class, 'debtsPdf']);
            Route::get('reports/debts-excel', [ReportController::class, 'debtsExcel']);

            // Асинхронная генерация тяжёлых PDF-отчётов (полный каталог/долги) через очередь
            Route::post('reports/exports', [\App\Http\Controllers\Api\ReportExportController::class, 'store']);
            Route::get('reports/exports/{uuid}', [\App\Http\Controllers\Api\ReportExportController::class, 'show']);
            Route::get('reports/exports/{uuid}/download', [\App\Http\Controllers\Api\ReportExportController::class, 'download']);
        });

        Route::middleware('permission:products.view')->group(function () {
            // Очередь печати этикеток (/admin/print-labels) — не только админу
            Route::post('/print-label-queue', [SettingController::class, 'updatePrintQueue']);
            Route::get('reports/products/{product}/barcode', [ReportController::class, 'barcode']);
            Route::post('/barcodes/parse', [\App\Http\Controllers\Api\BarcodeController::class, 'parse']);
        });

        Route::middleware('permission:blog.manage')->group(function () {
            Route::get('/blog-admin/{id}', [BlogController::class, 'adminShow']);
            Route::apiResource('blog-admin', BlogController::class)
                ->except(['index', 'show'])
                ->names('admin.blog')
                ->parameters(['blog-admin' => 'post']);
        });

        Route::middleware('superadmin')->group(function () {
            Route::get('/audit-logs', [\App\Http\Controllers\Api\AuditLogController::class, 'index']);
            // Журнал действий кассиров: читает только администратор
            Route::get('/pos/events', [\App\Http\Controllers\Api\PosEventController::class, 'index']);

            Route::get('/settings', [SettingController::class, 'index']);
            Route::post('/settings', [SettingController::class, 'update']);
            Route::post('/settings/upload-file', [SettingController::class, 'uploadFile']);

            // Кассы, на которых кассиры входят бейджем + PIN
            Route::get('/pos/terminals', [\App\Http\Controllers\Api\PosTerminalController::class, 'index']);
            Route::post('/pos/terminals', [\App\Http\Controllers\Api\PosTerminalController::class, 'register']);
            Route::post('/pos/terminals/{terminal}/revoke', [\App\Http\Controllers\Api\PosTerminalController::class, 'revoke']);

            Route::get('/self-service-devices', [\App\Http\Controllers\Api\SelfServiceDeviceController::class, 'index']);
            Route::post('/self-service-devices', [\App\Http\Controllers\Api\SelfServiceDeviceController::class, 'store']);
            Route::post('/self-service-devices/{device}/pairing-code', [\App\Http\Controllers\Api\SelfServiceDeviceController::class, 'issuePairingCode']);
            Route::post('/self-service-devices/{device}/revoke', [\App\Http\Controllers\Api\SelfServiceDeviceController::class, 'revoke']);
        });

        Route::middleware('permission:alerts.manage')->group(function () {
            Route::get('/alerts', [\App\Http\Controllers\Api\AlertController::class, 'index']);
            Route::get('/alerts/count', [\App\Http\Controllers\Api\AlertController::class, 'count']);
            Route::post('/alerts/{alert}/resolve', [\App\Http\Controllers\Api\AlertController::class, 'resolve']);
            Route::post('/alerts/{alert}/refund-cash', [\App\Http\Controllers\Api\AlertController::class, 'refundCash']);
        });

        Route::middleware('permission:marketing.manage')->group(function () {
            Route::apiResource('coupons', CouponController::class);

            Route::apiResource('banners-admin', BannerController::class)
                ->except(['index'])
                ->names('admin.banners')
                ->parameters(['banners-admin' => 'banner']);
            Route::post('/banners/reorder', [BannerController::class, 'reorder']);
        });

        Route::middleware('superadmin')->group(function () {
            Route::get('/permissions', [PermissionController::class, 'index']);
            Route::get('/permissions/role/{role}', [PermissionController::class, 'getByRole']);
            Route::post('/permissions/role/{role}', [PermissionController::class, 'updateRolePermissions']);

            Route::get('/roles', [RoleController::class, 'index']);
            Route::post('/roles', [RoleController::class, 'store']);
            Route::put('/roles/{role}', [RoleController::class, 'update']);
            Route::delete('/roles/{role}', [RoleController::class, 'destroy']);
        });

        Route::middleware('superadmin')->group(function () {
            Route::get('/analytics/dashboard', [AnalyticsController::class, 'dashboard']);
            Route::get('/analytics/invoices', [AnalyticsController::class, 'invoices']);
        });

        // Финансы: просмотр — по праву finances.view (роль manager и др.),
        // создание/правка/удаление операций — только админу
        Route::middleware('permission:finances.view')->group(function () {
            Route::get('finances/balances', [\App\Http\Controllers\Api\FinancialTransactionController::class, 'balances']);
            Route::get('finances/{id}/history', [\App\Http\Controllers\Api\FinancialTransactionController::class, 'history']);
            Route::get('finances', [\App\Http\Controllers\Api\FinancialTransactionController::class, 'index']);
            Route::get('finances/{finance}', [\App\Http\Controllers\Api\FinancialTransactionController::class, 'show']);
        });

        Route::middleware('superadmin')->group(function () {
            Route::post('finances', [\App\Http\Controllers\Api\FinancialTransactionController::class, 'store']);
            Route::match(['put', 'patch'], 'finances/{finance}', [\App\Http\Controllers\Api\FinancialTransactionController::class, 'update']);
            Route::delete('finances/{finance}', [\App\Http\Controllers\Api\FinancialTransactionController::class, 'destroy']);
        });
    });

    Route::get('/cart', [CartController::class, 'index']);
    Route::post('/cart/items', [CartController::class, 'addItem']);
    Route::put('/cart/items/{itemId}', [CartController::class, 'updateItem']);
    Route::delete('/cart/items/{itemId}', [CartController::class, 'removeItem']);
    Route::delete('/cart', [CartController::class, 'clear']);
    Route::post('/cart/checkout-qr', [CartController::class, 'checkoutQr']);

    Route::get('/addresses', [AddressController::class, 'index']);
    Route::post('/addresses', [AddressController::class, 'store']);
    Route::get('/addresses/{address}', [AddressController::class, 'show']);
    Route::put('/addresses/{address}', [AddressController::class, 'update']);
    Route::delete('/addresses/{address}', [AddressController::class, 'destroy']);

    Route::get('/orders', [OrderController::class, 'index']);
    Route::post('/orders', [OrderController::class, 'store']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    // Накладная PDF: скачивает и покупатель (только по своему заказу —
    // проверка в контроллере), и сотрудник
    Route::get('/reports/order/{order}', [ReportController::class, 'order']);

    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
    Route::post('/orders/{order}/payment-qr', [OrderController::class, 'generatePaymentQr']);

    Route::get('/payments', [PaymentController::class, 'index']);
    Route::post('/payments', [PaymentController::class, 'store']);
    Route::get('/payments/{payment}', [PaymentController::class, 'show']);
    Route::put('/payments/{payment}', [PaymentController::class, 'update']);

    Route::post('/reviews', [ReviewController::class, 'store']);
    Route::put('/reviews/{review}', [ReviewController::class, 'update']);
    Route::delete('/reviews/{review}', [ReviewController::class, 'destroy']);

    Route::middleware('permission:pos.access,cashier.access')->group(function () {
        Route::post('/pos/sales', [\App\Http\Controllers\Api\PosController::class, 'store'])
            ->middleware('idempotency');
        // Продажа с QR-частью ждёт подтверждения банка: статус, отмена, новый
        // QR или наличные вместо QR — всё на том же чеке
        Route::get('/pos/sales/{order}/status', [\App\Http\Controllers\Api\PosController::class, 'saleStatus']);
        Route::post('/pos/sales/{order}/cancel', [\App\Http\Controllers\Api\PosController::class, 'cancelSale']);
        Route::post('/pos/sales/{order}/qr', [\App\Http\Controllers\Api\PosController::class, 'regenerateSaleQr']);
        Route::post('/pos/sales/{order}/cash', [\App\Http\Controllers\Api\PosController::class, 'payCash']);
        Route::get('/pos/products/search', [\App\Http\Controllers\Api\PosController::class, 'searchProducts']);
        Route::get('/pos/summary', [\App\Http\Controllers\Api\PosController::class, 'summary']);
        Route::get('/pos/staff', [\App\Http\Controllers\Api\PosController::class, 'getStaff']);
        Route::get('/pos/customers', [\App\Http\Controllers\Api\PosController::class, 'searchCustomers']);
        Route::post('/pos/customers', [\App\Http\Controllers\Api\PosController::class, 'createCustomer']);
        Route::post('/pos/customers/{user}/photo', [\App\Http\Controllers\Api\PosController::class, 'setCustomerPhoto']);
        Route::get('/pos/products', [\App\Http\Controllers\Api\PosController::class, 'getAllProducts']);
        Route::post('/pos/scan-checkout', [\App\Http\Controllers\Api\PosController::class, 'scanCheckout']);
        // Отмены, очистки и отложенные чеки — касса пишет молча
        Route::post('/pos/events', [\App\Http\Controllers\Api\PosEventController::class, 'store']);

        // Смена денежного ящика: открытие, внесение/изъятие, X- и Z-отчёт
        Route::get('/pos/shift/current', [\App\Http\Controllers\Api\PosShiftController::class, 'current']);
        Route::post('/pos/shift/open', [\App\Http\Controllers\Api\PosShiftController::class, 'open']);
        Route::post('/pos/shift/cash-operations', [\App\Http\Controllers\Api\PosShiftController::class, 'cashOperation'])
            ->middleware('idempotency');
        Route::get('/pos/shift/x-report', [\App\Http\Controllers\Api\PosShiftController::class, 'xReport']);
        Route::post('/pos/shift/close', [\App\Http\Controllers\Api\PosShiftController::class, 'close'])
            ->middleware('idempotency');
    });

    // Печать X/Z-отчёта: кассир — своего ящика, с правом shifts.view — любой смены
    Route::get('/pos/shifts/{shift}/report/html', [\App\Http\Controllers\Api\PosShiftController::class, 'reportHtml'])
        ->whereNumber('shift');

    // Кассовые смены, внесения и изъятия — для администратора
    Route::middleware('permission:shifts.view')->group(function () {
        Route::get('/pos/shifts', [\App\Http\Controllers\Api\PosShiftController::class, 'index']);
        Route::get('/pos/shifts/{shift}', [\App\Http\Controllers\Api\PosShiftController::class, 'show'])->whereNumber('shift');
        Route::get('/pos/cash-operations', [\App\Http\Controllers\Api\PosShiftController::class, 'cashOperations']);
    });
    Route::post('/pos/shifts/{shift}/close', [\App\Http\Controllers\Api\PosShiftController::class, 'adminClose'])
        ->whereNumber('shift')
        ->middleware(['permission:shifts.close', 'idempotency']);
});
