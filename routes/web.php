<?php

use App\Http\Controllers\BrandController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\DoorCameraSettingsController;
use App\Http\Controllers\MailSettingsController;
use App\Http\Controllers\Setup\InstallerController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BackupCloudOAuthController;
use App\Http\Controllers\CategoryAttributeController;
use App\Http\Controllers\CategoryAttributeValueController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DataCenterController;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Controllers\DebtPaymentController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\TaxDeclarationController;
use App\Http\Controllers\TradeAdjustmentController;
use App\Http\Controllers\TradeReturnController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\WorkShiftController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\CustomerVisitController;
use App\Http\Controllers\PortalAdminController;
use App\Http\Controllers\Portal\PortalController;
use App\Http\Controllers\ProductImageController;
use App\Http\Controllers\ProductImeiController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RepairController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RecordDetailController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SaleReceiptController;
use App\Http\Controllers\ServerNetworkController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\SoftwareUpdateController;
use App\Http\Controllers\SystemCleanupController;
use App\Http\Controllers\StockImportController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\RoleManagementController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Trang gốc: điều hướng thẳng, không dùng trang Welcome mặc định của Laravel
|--------------------------------------------------------------------------
*/
Route::get('/setup', [InstallerController::class, 'index'])->name('setup.index');
Route::post('/setup/prepare', [InstallerController::class, 'prepare'])->name('setup.prepare');
Route::post('/setup/test', [InstallerController::class, 'test'])->name('setup.test');
Route::post('/setup/install', [InstallerController::class, 'install'])->name('setup.install');
Route::get('/setup/complete', [InstallerController::class, 'complete'])->name('setup.complete');

Route::get('/', HomeController::class);

// Trang Cài đặt hỏi địa chỉ MỚI sau khi đổi IP: chỉ chuyển trang khi máy chủ ở đó thật sự chạy được (CSDL + giao diện đã build).
Route::get('/network-ping', [ServerNetworkController::class, 'ping'])->name('network.ping');

Route::get('/product-images/{filename}', [ProductImageController::class, 'show'])
    ->where('filename', '[A-Za-z0-9._-]+')
    ->name('product-images.show');

/*
|--------------------------------------------------------------------------
| Authenticated Routes (Yêu cầu đăng nhập)
|--------------------------------------------------------------------------
*/
// Cổng khách hàng công khai (không cần đăng nhập nhân viên). Có giới hạn tốc độ; mọi hành động được ghi nhật ký.
Route::prefix('khach')->name('portal.')->group(function () {
    Route::get('/', [PortalController::class, 'page'])->name('page');
    Route::prefix('api')->group(function () {
        Route::get('/state', [PortalController::class, 'state'])->middleware('throttle:120,1,portal_state');
        Route::post('/ping', [PortalController::class, 'ping'])->middleware('throttle:30,1,portal_ping');
        Route::post('/login', [PortalController::class, 'login'])->middleware('throttle:10,1,portal_login');
        Route::post('/face-login', [PortalController::class, 'faceLogin'])->middleware('throttle:10,1,portal_face_login');
        Route::post('/logout', [PortalController::class, 'logout'])->middleware('throttle:30,1,portal_logout');
        Route::post('/register', [PortalController::class, 'register'])->middleware('throttle:6,10,portal_register');
        Route::post('/pin', [PortalController::class, 'setPin'])->middleware('throttle:10,1,portal_pin');
        Route::post('/reserve', [PortalController::class, 'reserve'])->middleware('throttle:20,1,portal_reserve');
        Route::post('/cancel', [PortalController::class, 'cancel'])->middleware('throttle:20,1,portal_cancel');
    });
});

Route::middleware(['auth'])->group(function () {

    Route::get('/records/{type}/{id}', [RecordDetailController::class, 'show'])
        ->where('type', 'product|imei|customer|supplier|sale|stock-import|repair|category|brand|unit|user')
        ->whereNumber('id')->name('records.show');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy'])->name('notifications.destroy');

    // Dashboard
    Route::get(
        '/dashboard',
        [DashboardController::class, 'index']
    )->middleware(['verified', 'permission:dashboard.view'])->name('dashboard');

    Route::get('/dashboard/chart', [DashboardController::class, 'chart'])
        ->middleware(['verified', 'permission:dashboard.view'])
        ->name('dashboard.chart');

    // Settings
    Route::get('/settings', [SettingController::class, 'index'])->middleware('permission:settings.view')->name('settings.index');
    Route::get('/settings/software-update/status', [SoftwareUpdateController::class, 'status'])->middleware(['permission:settings.edit', 'throttle:12,1'])->name('settings.software-update.status');
    Route::post('/settings/software-update', [SoftwareUpdateController::class, 'save'])->middleware(['permission:settings.edit', 'throttle:12,1'])->name('settings.software-update.save');
    Route::post('/settings/software-update/upload', [SoftwareUpdateController::class, 'uploadAndApply'])->middleware(['permission:settings.edit', 'throttle:3,1'])->name('settings.software-update.upload');
    Route::post('/settings/software-update/apply-latest', [SoftwareUpdateController::class, 'applyLatest'])->middleware(['permission:settings.edit', 'throttle:3,1'])->name('settings.software-update.apply-latest');
    Route::get('/settings/software-update/jobs/{operation}', [SoftwareUpdateController::class, 'job'])->middleware(['permission:settings.edit', 'throttle:60,1'])->whereUuid('operation')->name('settings.software-update.job');
    Route::post('/settings', [SettingController::class, 'update'])->middleware('permission:settings.edit|payment_accounts.manage|units.manage')->name('settings.update');
    Route::post('/settings/mail', [MailSettingsController::class, 'update'])->middleware('permission:settings.edit')->name('settings.mail.update');
    Route::delete('/settings/mail', [MailSettingsController::class, 'destroy'])->middleware('permission:settings.edit')->name('settings.mail.destroy');
    Route::post('/settings/mail/test', [MailSettingsController::class, 'test'])->middleware('permission:settings.edit')->name('settings.mail.test');
    Route::get('/settings/door-camera/status', [DoorCameraSettingsController::class, 'status'])->middleware('permission:settings.edit')->name('settings.door-camera.status');
    Route::post('/settings/cameras', [DoorCameraSettingsController::class, 'save'])->middleware('permission:settings.edit')->name('settings.cameras.save');
    Route::delete('/settings/cameras/{camera}', [DoorCameraSettingsController::class, 'destroy'])->middleware('permission:settings.edit')->where('camera', '[a-z][a-z0-9_-]{1,63}')->name('settings.cameras.destroy');
    Route::post('/settings/door-camera/test', [DoorCameraSettingsController::class, 'test'])->middleware(['permission:settings.edit', 'throttle:12,1'])->name('settings.door-camera.test');
    Route::get('/settings/network/scan', [ServerNetworkController::class, 'scan'])->middleware('permission:settings.edit')->name('settings.network.scan');
    Route::get('/settings/network/remote-access', [ServerNetworkController::class, 'remoteAccess'])->middleware('permission:settings.edit')->name('settings.network.remote-access');
    Route::post('/settings/network/remote-access', [ServerNetworkController::class, 'remoteAccessApply'])->middleware('permission:settings.edit')->name('settings.network.remote-access.apply');
    Route::post('/settings/network/check', [ServerNetworkController::class, 'check'])->middleware('permission:settings.edit')->name('settings.network.check');
    Route::post('/settings/network/apply', [ServerNetworkController::class, 'apply'])->middleware('permission:settings.edit')->name('settings.network.apply');
    Route::get('/settings/network/power/backup-status', [ServerNetworkController::class, 'powerBackupStatus'])->middleware('permission:settings.edit')->name('settings.network.power.backupStatus');
    Route::post('/settings/network/power', [ServerNetworkController::class, 'power'])->middleware('permission:settings.edit')->name('settings.network.power');
    Route::get('/settings/network/status', [ServerNetworkController::class, 'status'])->middleware('permission:settings.edit')->name('settings.network.status');
    Route::get('/settings/system-cleanup/scan', [SystemCleanupController::class, 'scan'])->middleware('permission:settings.edit')->name('settings.cleanup.scan');
    Route::delete('/settings/system-cleanup', [SystemCleanupController::class, 'destroy'])->middleware('permission:settings.edit')->name('settings.cleanup.destroy');
    Route::get('/backups', [BackupController::class, 'index'])->middleware('permission:backups.manage')->name('backups.index');
    Route::post('/backups', [BackupController::class, 'store'])->middleware('permission:backups.manage')->name('backups.store');
    Route::post('/backups/clear-data', [BackupController::class, 'clearData'])->middleware('permission:backups.manage')->name('backups.clear-data');
    Route::get('/backups/cloud/oauth/{provider}/start', [BackupCloudOAuthController::class, 'start'])->middleware('permission:backups.manage')->name('backups.cloud.oauth.start');
    Route::get('/backups/cloud/oauth/{provider}/callback', [BackupCloudOAuthController::class, 'callback'])->middleware('permission:backups.manage')->name('backups.cloud.oauth.callback');
    Route::delete('/backups/cloud-connections/{connection}', [BackupController::class, 'destroyCloudConnection'])->middleware('permission:backups.manage')->name('backups.cloud-connections.destroy');
    Route::patch('/backups/cloud-connections/{connection}/toggle', [BackupController::class, 'toggleCloudConnection'])->middleware('permission:backups.manage')->name('backups.cloud-connections.toggle');
    Route::post('/backups/cloud/{connection}/inspect', [BackupController::class, 'inspectCloudBackup'])->middleware('permission:backups.manage')->name('backups.cloud.inspect');
    Route::delete('/backups/cloud/{connection}', [BackupController::class, 'destroyCloudBackup'])->middleware('permission:backups.manage')->name('backups.cloud.destroy');
    Route::post('/backups/import', [BackupController::class, 'import'])->middleware('permission:backups.manage')->name('backups.import');
    Route::post('/backups/location/check', [BackupController::class, 'checkLocation'])->middleware('permission:backups.manage')->name('backups.location.check');
    Route::put('/backups/location', [BackupController::class, 'updateLocation'])->middleware('permission:backups.manage')->name('backups.location');
    Route::get('/backups/state', [BackupController::class, 'liveState'])->middleware('permission:backups.manage')->name('backups.state');
    Route::post('/backups/progress/{operation}/cancel', [BackupController::class, 'cancel'])->middleware('permission:backups.manage')->name('backups.progress.cancel');
    Route::post('/backups/missed/dismiss', [BackupController::class, 'dismissMissed'])->middleware('permission:backups.manage')->name('backups.missed.dismiss');
    Route::get('/backups/progress/{operation}', [BackupController::class, 'progress'])->middleware('permission:backups.manage')->name('backups.progress');
    Route::post('/backups/{backup}/inspect', [BackupController::class, 'inspect'])->middleware('permission:backups.manage')->name('backups.inspect');
    Route::post('/backups/{backup}/restore', [BackupController::class, 'restore'])->middleware('permission:backups.manage')->name('backups.restore');
    Route::get('/backups/{backup}/download', [BackupController::class, 'download'])->middleware('permission:backups.manage')->name('backups.download');
    Route::delete('/backups/bulk', [BackupController::class, 'destroyMany'])->middleware('permission:backups.manage')->name('backups.bulk-destroy');
    Route::delete('/backups/{backup}', [BackupController::class, 'destroy'])->middleware('permission:backups.manage')->name('backups.destroy');
    Route::put('/backups/schedule', [BackupController::class, 'updateSchedule'])->middleware('permission:backups.manage')->name('backups.schedule');
    Route::get('/units', [UnitController::class, 'index'])->middleware('permission:units.manage')->name('units.index');
    Route::post('/units', [UnitController::class, 'store'])->middleware('permission:units.manage')->name('units.store');
    Route::put('/units/{unit}', [UnitController::class, 'update'])->middleware('permission:units.manage')->name('units.update');
    Route::patch('/units/{unit}/toggle-status', [UnitController::class, 'toggleStatus'])->middleware('permission:units.manage')->name('units.toggleStatus');
    Route::delete('/units/{unit}', [UnitController::class, 'destroy'])->middleware('permission:units.manage')->name('units.destroy');

    // Profile
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    /*
    |--------------------------------------------------------------------------
    | Products & Inventory
    |--------------------------------------------------------------------------
    */
    Route::prefix('products')->name('products.')->group(function () {

        /* Static Routes (Đặt lên trước Dynamic Parameters) */
        Route::get('/template', [ProductController::class, 'template'])->middleware('permission:products.import')->name('template');
        Route::post('/import', [ProductController::class, 'import'])->middleware('permission:products.import')->name('import');
        Route::post('/validate', [ProductController::class, 'previewImport'])->middleware('permission:products.import')->name('validate');
        Route::post('/import-images', [ProductController::class, 'uploadImportImages'])->middleware('permission:products.import')->name('import.images');
        Route::get('/list-import', [ProductController::class, 'listForImport'])->middleware('permission:products.view|stock_imports.view|stock_imports.create')->name('listImport');

        // Export
        Route::post('/export-start', [ProductController::class, 'startExport'])->middleware('permission:products.export')->name('export.start');
        Route::get('/export-check/{id}', [ProductController::class, 'checkExport'])->middleware('permission:products.export')->name('export.check');
        Route::get('/export-download/{id}', [ProductController::class, 'downloadExport'])->middleware('permission:products.export')->name('export.download');
        Route::post('/export-errors', [ProductController::class, 'exportErrors'])->middleware('permission:products.export')->name('export.errors');

        // Trash & Bulk
        Route::get('/trash', [ProductController::class, 'trash'])->middleware('permission:products.view')->name('trash');
        Route::post('/bulk-delete', [ProductController::class, 'bulkDelete'])->middleware('permission:products.delete')->name('bulkDelete');
        Route::patch('/bulk-price', [ProductController::class, 'bulkUpdatePrice'])->middleware('permission:products.edit')->name('bulk-price');
        Route::post('/bulk-restore', [ProductController::class, 'bulkRestore'])->middleware('permission:products.edit')->name('bulkRestore');
        Route::post('/bulk-force-delete', [ProductController::class, 'bulkForceDelete'])->middleware('permission:products.delete')->name('bulkForceDelete');

        // Preview SKU
        Route::get('/preview-sku', [ProductController::class, 'previewSku'])->middleware('permission:products.create|stock_imports.create')->name('previewSku');

        // Standard CRUD
        Route::get('/', [ProductController::class, 'index'])->middleware('permission:products.view')->name('index');
        Route::get('/create', [ProductController::class, 'create'])->middleware('permission:products.create')->name('create');
        Route::post('/', [ProductController::class, 'store'])->middleware('permission:products.create|stock_imports.create')->name('store');

        /* Dynamic Routes (Các route có tham số ID/{product} đặt ở cuối) */
        Route::get('/{product}', [ProductController::class, 'show'])->whereNumber('product')->middleware('permission:products.view')->name('show');
        Route::get('/{product}/edit', [ProductController::class, 'edit'])->middleware('permission:products.edit')->name('edit');
        Route::put('/{product}', [ProductController::class, 'update'])->middleware('permission:products.edit')->name('update');
        Route::delete('/{product}', [ProductController::class, 'destroy'])->middleware('permission:products.delete')->name('destroy');

        Route::post('/{id}/restore', [ProductController::class, 'restore'])->middleware('permission:products.edit')->name('restore');
        Route::delete('/{id}/force', [ProductController::class, 'forceDelete'])->middleware('permission:products.delete')->name('forceDelete');
        Route::patch('/{product}/toggle-status', [ProductController::class, 'toggleStatus'])->middleware('permission:products.edit')->name('toggleStatus');
    });

    // Attributes & Variants
    Route::prefix('category-attributes')->group(function () {
        Route::post('/', [CategoryAttributeController::class, 'store'])->middleware('permission:categories.edit')->name('attributes.store');
        Route::put('/{attribute}', [CategoryAttributeController::class, 'update'])->middleware('permission:categories.edit')->name('attributes.update');
        Route::delete('/{attribute}', [CategoryAttributeController::class, 'destroy'])->middleware('permission:categories.edit')->name('attributes.destroy');
    });

    Route::prefix('category-attribute-values')->group(function () {
        Route::get('/{attributeId}', [CategoryAttributeValueController::class, 'index'])->middleware('permission:categories.view');
        Route::post('/', [CategoryAttributeValueController::class, 'store'])->middleware('permission:categories.edit');
        Route::put('/{id}', [CategoryAttributeValueController::class, 'update'])->middleware('permission:categories.edit');
        Route::delete('/{id}', [CategoryAttributeValueController::class, 'destroy'])->middleware('permission:categories.edit');
    });

    // Stock Import (Nhập hàng)
    Route::get(
        '/stock-import',
        [StockImportController::class, 'index']
    )->middleware('permission:stock_imports.view')->name('stock.index');

    Route::get(
        '/stock-import/replenishment-products',
        [StockImportController::class, 'replenishmentProducts']
    )->middleware('permission:stock_imports.view')->name('stock.replenishment-products');

    Route::get(
        '/stock-import/suppliers/{supplier}/outstanding-orders',
        [StockImportController::class, 'supplierOutstandingOrders']
    )->middleware('permission:stock_imports.create')->name('stock.import.suppliers.outstanding-orders');

    Route::post(
        '/stock-import',
        [StockImportController::class, 'store']
    )->middleware('permission:stock_imports.create')->name('stock.import');

    Route::get(
        '/stock-import/customers/search',
        [StockImportController::class, 'searchCustomers']
    )->middleware('permission:stock_imports.create')->name('stock.import.customers.search');

    Route::get(
        '/stock-import/{stockImport}/contract',
        [StockImportController::class, 'contract']
    )->middleware('permission:stock_imports.view')->name('stock.import.contract');

    Route::post(
        '/stock-import/{stockImport}/cancel',
        [StockImportController::class, 'cancel']
    )->middleware('permission:stock_imports.create')->name('stock.import.cancel');

    Route::post(
        '/stock-import/{stockImport}/items/cancel',
        [StockImportController::class, 'cancelItems']
    )->middleware('permission:stock_imports.create')->name('stock.import.items.cancel');

    Route::put(
        '/stock-import/{stockImport}',
        [StockImportController::class, 'update']
    )->middleware('permission:stock_imports.create')->name('stock.import.update');

    Route::get(
        '/stock-import/{stockImport}',
        [StockImportController::class, 'show']
    )->middleware('permission:stock_imports.view')->name('stock.show');

    /*
    |--------------------------------------------------------------------------
    | Users, Categories & Brands
    |--------------------------------------------------------------------------
    */
    // Trung tâm dữ liệu: chỉ Super Admin (xóa toàn bộ dữ liệu có kiểm tra ràng buộc, công tắc thời gian, ẩn/hiện báo cáo)
    Route::middleware(EnsureSuperAdmin::class)->prefix('data-center')->name('data-center.')->group(function () {
        Route::get('/', [DataCenterController::class, 'index'])->name('index');
        Route::get('/search', [DataCenterController::class, 'search'])->name('search');
        Route::get('/inspect', [DataCenterController::class, 'inspect'])->name('inspect');
        Route::delete('/purge', [DataCenterController::class, 'destroy'])->name('purge');
        Route::post('/settings', [DataCenterController::class, 'settings'])->name('settings');
    });

    // Users
    Route::get('/users', [UserController::class, 'index'])->middleware('permission:users.view')->name('users.index');
    Route::post('/users', [UserController::class, 'store'])->middleware('permission:users.create')->name('users.store');
    Route::put('/users/{user}', [UserController::class, 'update'])->middleware('permission:users.edit')->name('users.update');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->middleware('permission:users.delete')->name('users.destroy');
    Route::get('/roles/options', [RoleManagementController::class, 'options'])->middleware('permission:roles.manage')->name('roles.options');
    Route::post('/roles', [RoleManagementController::class, 'store'])->middleware('permission:roles.manage')->name('roles.store');
    Route::put('/roles/{role}', [RoleManagementController::class, 'update'])->middleware('permission:roles.manage')->name('roles.update');
    Route::delete('/roles/{role}', [RoleManagementController::class, 'destroy'])->middleware('permission:roles.manage')->name('roles.destroy');

    // Categories
    Route::get('/categories/trash', [CategoryController::class, 'trash'])->middleware('permission:categories.view')->name('categories.trash');
    Route::post('/categories/bulk-restore', [CategoryController::class, 'bulkRestore'])->middleware('permission:categories.edit')->name('categories.bulkRestore');
    Route::post('/categories/bulk-force-delete', [CategoryController::class, 'bulkForceDelete'])->middleware('permission:categories.delete')->name('categories.bulkForceDelete');
    Route::post('/categories/{id}/restore', [CategoryController::class, 'restore'])->middleware('permission:categories.edit')->name('categories.restore');
    Route::delete('/categories/{id}/force', [CategoryController::class, 'forceDelete'])->middleware('permission:categories.delete')->name('categories.forceDelete');
    Route::patch('/categories/{id}/toggle-status', [CategoryController::class, 'toggleStatus'])->middleware('permission:categories.edit')->name('categories.toggleStatus');
    Route::resource('categories', CategoryController::class)->only(['index', 'store', 'update', 'destroy'])
        ->middlewareFor('index', 'permission:categories.view')
        ->middlewareFor('store', 'permission:categories.create')
        ->middlewareFor('update', 'permission:categories.edit')
        ->middlewareFor('destroy', 'permission:categories.delete');

    // Brands
    Route::get('/brands/trash', [BrandController::class, 'trash'])->middleware('permission:brands.view')->name('brands.trash');
    Route::post('/brands/bulk-restore', [BrandController::class, 'bulkRestore'])->middleware('permission:brands.edit')->name('brands.bulkRestore');
    Route::post('/brands/bulk-force-delete', [BrandController::class, 'bulkForceDelete'])->middleware('permission:brands.delete')->name('brands.bulkForceDelete');
    Route::post('/brands/{id}/restore', [BrandController::class, 'restore'])->middleware('permission:brands.edit')->name('brands.restore');
    Route::delete('/brands/{id}/force', [BrandController::class, 'forceDelete'])->middleware('permission:brands.delete')->name('brands.forceDelete');
    Route::patch('/brands/{id}/toggle-status', [BrandController::class, 'toggleStatus'])->middleware('permission:brands.edit')->name('brands.toggleStatus');
    Route::resource('brands', BrandController::class)->only(['index', 'store', 'update', 'destroy'])
        ->middlewareFor('index', 'permission:brands.view')
        ->middlewareFor('store', 'permission:brands.create')
        ->middlewareFor('update', 'permission:brands.edit')
        ->middlewareFor('destroy', 'permission:brands.delete');

    /*
    |--------------------------------------------------------------------------
    | POS, Sales & Repairs
    |--------------------------------------------------------------------------
    */
    // POS
    Route::get('/work-shifts', [WorkShiftController::class, 'index'])->middleware('permission:pos.access')->name('work-shifts.index');
    Route::prefix('pos/shifts')->name('pos.shifts.')->controller(WorkShiftController::class)->middleware('permission:pos.access')->group(function () {
        Route::get('/current', 'current')->name('current');
        Route::post('/dismiss-prompt', 'dismissPrompt')->name('dismiss-prompt');
        Route::get('/history', 'history')->name('history');
        Route::post('/', 'open')->name('open');
        Route::post('/close', 'close')->name('close');
    });
    Route::prefix('pos')->name('pos.')->controller(PosController::class)->group(function () {
        Route::get('/', 'index')->middleware('permission:pos.access')->name('index');
        Route::get('/payment-settings', 'paymentSettings')->middleware('permission:pos.access')->name('payment-settings');
        Route::post('/checkout', 'checkout')->middleware('permission:pos.access')->name('checkout');
        Route::post('/bank-payments', 'startBankPayment')->middleware('permission:pos.access')->name('bank-payments.start');
        Route::get('/bank-payments/{intent}', 'bankPaymentStatus')->middleware('permission:pos.access')->name('bank-payments.status');
        Route::delete('/bank-payments/{intent}', 'cancelBankPayment')->middleware('permission:pos.access')->name('bank-payments.cancel');
    });

    // Sales Management
    Route::prefix('sales')->name('sales.')->controller(SaleController::class)->group(function () {
        Route::get('/', 'index')->middleware('permission:sales.view')->name('index');
        Route::get('/products/search', 'searchProducts')->middleware('permission:sales.edit')->name('products.search');
        Route::get('/products/{product}/imeis', 'searchAvailableImeis')->middleware('permission:sales.edit')->name('products.imeis');
        Route::get('/customers/search', 'searchCustomers')->middleware('permission:sales.edit')->name('customers.search');
        Route::get('/{sale}/edit', 'edit')->middleware('permission:sales.edit')->name('edit');
        Route::put('/{sale}', 'update')->middleware('permission:sales.edit')->name('update');
        Route::get('/{sale}', 'show')->middleware('permission:sales.view')->name('show');
        // Hủy hóa đơn
        Route::post('/{sale}/cancel', 'cancel')->middleware('permission:sales.cancel')->name('cancel');
        // Hủy riêng từng sản phẩm của hóa đơn
        Route::post('/{sale}/items/cancel', 'cancelItems')->middleware('permission:sales.cancel')->name('items.cancel');
    });
    Route::get('/sales/{sale}/receipt', [SaleReceiptController::class, 'show'])->middleware('permission:sales.view')->name('sales.receipt');

    // Repairs (Đã đưa các Route tĩnh lên TRƯỚC Resource)
    Route::get('/repairs/suggestions', [RepairController::class, 'suggestions'])->middleware('permission:repairs.view')->name('repairs.suggestions');
    Route::get('/repairs/customers/{customer}/devices', [RepairController::class, 'customerDevices'])->middleware('permission:repairs.view')->name('repairs.customer-devices');
    Route::get('/repairs/customer-by-phone', [RepairController::class, 'customerByPhone'])->middleware('permission:repairs.create|repairs.edit')->name('repairs.customer-by-phone');
    Route::get('/repairs/{repair}/images/{image}', [RepairController::class, 'image'])->whereNumber('repair')->whereNumber('image')->middleware('permission:repairs.view|repairs.create|repairs.edit|repairs.complete')->name('repairs.images.show');
    Route::delete('/repairs/{repair}/images/{image}', [RepairController::class, 'destroyImage'])->whereNumber('repair')->whereNumber('image')->middleware('permission:repairs.edit|repairs.create')->name('repairs.images.destroy');
    Route::get('/repairs/sale-credentials', [RepairController::class, 'saleCredentials'])->middleware('permission:repairs.create|repairs.edit|repairs.complete')->name('repairs.sale-credentials');
    Route::get('/sale-items/{saleItem}/credentials', [SaleController::class, 'itemCredentials'])->middleware('permission:pos.access|sales.view|products.view|repairs.create|repairs.edit|repairs.complete')->name('sale-items.credentials');
    Route::get('/repairs/{repair}/credentials', [RepairController::class, 'credentials'])->middleware('permission:repairs.create|repairs.edit|repairs.complete')->name('repairs.credentials');
    Route::patch('/repairs/{repair}/status', [RepairController::class, 'updateStatus'])->middleware('permission:repairs.edit')->name('repairs.update-status');
    Route::patch('/repairs/{repair}/warranty/decline', [RepairController::class, 'declineWarranty'])->middleware('permission:repairs.edit')->name('repairs.warranty-decline');
    Route::get('/repairs/{repair}/draft-parts', [RepairController::class, 'draftParts'])->middleware('permission:repairs.edit|repairs.complete')->name('repairs.draft-parts');
    Route::put('/repairs/{repair}/draft-parts', [RepairController::class, 'saveDraftParts'])->middleware('permission:repairs.edit|repairs.complete')->name('repairs.draft-parts.save');
    Route::post('/repairs/{repair}/reopen', [RepairController::class, 'reopen'])->middleware('permission:repairs.edit')->name('repairs.reopen');
    Route::patch('/repairs/{repair}/timelines/{timeline}', [RepairController::class, 'updateTimeline'])->middleware('permission:repairs.edit')->name('repairs.timelines.update');
    Route::post('/repairs/{repair}/complete', [RepairController::class, 'complete'])->middleware('permission:repairs.complete')->name('repairs.complete');
    Route::post('/repairs/{repair}/return', [RepairController::class, 'returnToCustomer'])->middleware('permission:repairs.return')->name('repairs.return');
    Route::post('/repairs/{repair}/cancel-completed', [RepairController::class, 'cancelCompleted'])->middleware('permission:repairs.edit')->name('repairs.cancel-completed');
    Route::get('/repairs/{repair}/print', [RepairController::class, 'print'])->middleware('permission:repairs.view')->name('repairs.print');
    Route::get('/repairs', [RepairController::class, 'index'])->middleware('permission:repairs.view')->name('repairs.index');
    Route::post('/repairs', [RepairController::class, 'store'])->middleware('permission:repairs.create')->name('repairs.store');
    Route::match(['put', 'patch'], '/repairs/{repair}', [RepairController::class, 'update'])->middleware('permission:repairs.edit')->name('repairs.update');
    Route::delete('/repairs/{repair}', [RepairController::class, 'destroy'])->name('repairs.destroy');
    // IMEIs, Customers, Suppliers
    Route::get('/api/imeis/lookup', [ProductImeiController::class, 'lookup'])->middleware('permission:products.view')->name('api.imeis.lookup');
    Route::patch('/product-imeis/imei/{imei}/price', [ProductImeiController::class, 'updatePrice'])->middleware('permission:products.edit')->name('product-imeis.update-price');

    Route::prefix('product-imeis')->name('product-imeis.')->controller(ProductImeiController::class)->group(function () {
        Route::get('/{product}', 'index')->middleware('permission:products.view')->name('index');
        Route::post('/{product}', 'store')->middleware('permission:products.edit')->name('store');
    });
    Route::get('/lookup', [ProductImeiController::class, 'lookupPage'])->middleware('permission:products.view')->name('product-imeis.lookup');
    // Link cũ của trang Tra cứu — phải đặt trước /imeis/{imei} để không bị hiểu là một IMEI.
    Route::redirect('/imeis/lookup', '/lookup');
    Route::get('/imeis/{imei}', [ProductImeiController::class, 'show'])->middleware('permission:products.view')->name('product-imeis.show');

    Route::get('/customers/{customer}/photos', [CustomerController::class, 'photos'])->middleware('permission:customers.view|customers.edit')->name('customers.photos');
    Route::get('/customers/{customer}/photos/{image}', [CustomerController::class, 'photo'])->middleware('permission:customers.view|customers.edit')->name('customers.photos.show');
    Route::resource('customers', CustomerController::class)->only(['index', 'store', 'update', 'destroy'])
        ->middlewareFor('index', 'permission:customers.view')
        ->middlewareFor('store', 'permission:customers.create')
        ->middlewareFor('update', 'permission:customers.edit')
        ->middlewareFor('destroy', 'permission:customers.delete');
    Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])->name('customers.destroy');

    // Thống kê lượt khách ra vào (camera POS) và gán tên cho khách lạ.
    // Quản trị cổng khách hàng
    Route::get('/portal', [PortalAdminController::class, 'index'])->middleware('permission:customers.view')->name('portal.admin');
    Route::get('/portal/registrations/{registration}/photo/{index}', [PortalAdminController::class, 'photo'])->middleware('permission:customers.view')->whereNumber('index')->name('portal.admin.photo');
    Route::get('/portal/customers/{customer}/samples', [PortalAdminController::class, 'customerSamples'])->middleware('permission:customers.view')->name('portal.admin.samples');
    Route::middleware('permission:customers.edit')->prefix('portal')->name('portal.admin.')->group(function () {
        Route::post('/registrations/{registration}/approve', [PortalAdminController::class, 'approve'])->name('approve');
        Route::post('/registrations/{registration}/reject', [PortalAdminController::class, 'reject'])->name('reject');
        Route::post('/redemptions/{redemption}/fulfil', [PortalAdminController::class, 'fulfil'])->name('fulfil');
        Route::post('/redemptions/{redemption}/cancel', [PortalAdminController::class, 'cancelRedemption'])->name('cancel');
        Route::post('/gifts', [PortalAdminController::class, 'saveGift'])->name('gifts.create');
        Route::put('/gifts/{gift}', [PortalAdminController::class, 'saveGift'])->name('gifts.update');
        Route::delete('/gifts/{gift}', [PortalAdminController::class, 'deleteGift'])->name('gifts.delete');
        Route::post('/promotions', [PortalAdminController::class, 'savePromotion'])->name('promotions.create');
        Route::put('/promotions/{promotion}', [PortalAdminController::class, 'savePromotion'])->name('promotions.update');
        Route::delete('/promotions/{promotion}', [PortalAdminController::class, 'deletePromotion'])->name('promotions.delete');
        Route::put('/settings', [PortalAdminController::class, 'saveSettings'])->name('settings');
        Route::post('/customers/{customer}/reset-pin', [PortalAdminController::class, 'resetPin'])->name('reset-pin');
        Route::post('/devices/unlock', [PortalAdminController::class, 'unlockDevice'])->name('unlock');
    });
    Route::get('/customer-visits', [CustomerVisitController::class, 'index'])->middleware('permission:customers.view')->name('customer-visits.index');
    Route::get('/customer-visits/{visit}/image', [CustomerVisitController::class, 'image'])->middleware('permission:customers.view')->name('customer-visits.image');
    Route::get('/customer-visits/{visit}/history', [CustomerVisitController::class, 'history'])->middleware('permission:customers.view')->name('customer-visits.history');
    Route::delete('/customer-visits/{visit}', [CustomerVisitController::class, 'destroy'])->middleware('permission:customers.edit')->name('customer-visits.destroy');
    Route::patch('/customers/{customer}/block', [CustomerController::class, 'toggleBlock'])->name('customers.block');

    Route::get('/debts/customers', [DebtPaymentController::class, 'customers'])->middleware('permission:customer_debts.view')->name('debts.customers');
    Route::get('/debts/customers/orders/{sale}', [DebtPaymentController::class, 'customerOrderDetail'])->middleware('permission:customer_debts.view')->name('debts.customers.orders.show');
    Route::post('/debts/customers/{customer}/payments', [DebtPaymentController::class, 'receiveCustomerPayment'])->middleware('permission:customer_debts.pay')->name('debts.customers.payments');
    Route::get('/debts/suppliers', [DebtPaymentController::class, 'suppliers'])->middleware('permission:supplier_debts.view')->name('debts.suppliers');
    Route::get('/debts/suppliers/orders/{stockImport}', [DebtPaymentController::class, 'supplierOrderDetail'])->middleware('permission:supplier_debts.view')->name('debts.suppliers.orders.show');
    Route::post('/debts/suppliers/{supplier}/payments', [DebtPaymentController::class, 'paySupplier'])->middleware('permission:supplier_debts.pay')->name('debts.suppliers.payments');
    Route::get('/trade-adjustments', [TradeAdjustmentController::class, 'index'])->middleware('permission:stock_imports.view')->name('trade-adjustments.index');
    Route::get('/trade-adjustments/devices', [TradeAdjustmentController::class, 'devices'])->middleware('permission:stock_imports.view')->name('trade-adjustments.devices');
    Route::get('/trade-adjustments/lookup', [TradeAdjustmentController::class, 'lookup'])->middleware('permission:stock_imports.view')->name('trade-adjustments.lookup');
    Route::get('/trade-adjustments/products/{product}/imeis', [TradeAdjustmentController::class, 'availableImeis'])->middleware('permission:stock_imports.create')->name('trade-adjustments.product-imeis');
    Route::get('/trade-adjustments/sales', [TradeReturnController::class, 'sales'])->middleware('permission:stock_imports.view')->name('trade-adjustments.sales');
    Route::post('/trade-adjustments/returns', [TradeReturnController::class, 'store'])->middleware('permission:stock_imports.create')->name('trade-adjustments.returns');
    Route::post('/trade-adjustments/{tradeAdjustment}/transition', [TradeAdjustmentController::class, 'transition'])->middleware('permission:stock_imports.create')->name('trade-adjustments.transition');
    Route::post('/trade-adjustments/loans', [\App\Http\Controllers\TradeLoanController::class, 'store'])->middleware('permission:stock_imports.create')->name('trade-adjustments.loans.store');
    Route::post('/trade-adjustments/{tradeAdjustment}/loan-returns', [\App\Http\Controllers\TradeLoanController::class, 'settle'])->middleware('permission:stock_imports.create')->name('trade-adjustments.loans.settle');
    Route::post('/trade-adjustments/{tradeAdjustment}/loan-imeis', [\App\Http\Controllers\TradeLoanController::class, 'addImeis'])->middleware('permission:stock_imports.create')->name('trade-adjustments.loans.imeis');
    Route::post('/trade-adjustments', [TradeAdjustmentController::class, 'store'])->middleware('permission:stock_imports.create')->name('trade-adjustments.store');
    Route::post('/trade-adjustments/{tradeAdjustment}/settlements', [TradeAdjustmentController::class, 'settle'])->middleware('permission:stock_imports.create')->name('trade-adjustments.settle');
    Route::get('/expenses', [ExpenseController::class, 'index'])->middleware('permission:expenses.view')->name('expenses.index');
    Route::post('/expenses', [ExpenseController::class, 'store'])->middleware('permission:expenses.manage')->name('expenses.store');
    Route::put('/expenses/{expense}', [ExpenseController::class, 'update'])->middleware('permission:expenses.manage')->name('expenses.update');
    Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy'])->middleware('permission:expenses.manage')->name('expenses.destroy');
    Route::post('/expenses/recurring', [ExpenseController::class, 'storeRecurring'])->middleware('permission:expenses.manage')->name('expenses.recurring.store');
    Route::put('/expenses/recurring/{recurringExpense}', [ExpenseController::class, 'updateRecurring'])->middleware('permission:expenses.manage')->name('expenses.recurring.update');
    Route::delete('/expenses/recurring/{recurringExpense}', [ExpenseController::class, 'destroyRecurring'])->middleware('permission:expenses.manage')->name('expenses.recurring.destroy');
    Route::post('/expenses/recurring/{recurringExpense}/paid', [ExpenseController::class, 'markRecurringPaid'])->middleware('permission:expenses.manage')->name('expenses.recurring.paid');
    Route::get('/tax-declaration', [TaxDeclarationController::class, 'index'])->middleware('permission:reports.view')->name('tax-declaration.index');
    Route::get('/api/suppliers/search', [SupplierController::class, 'search'])->middleware('permission:suppliers.view|stock_imports.view|stock_imports.create')->name('api.suppliers.search');
    Route::resource('suppliers', SupplierController::class)->only(['index', 'store', 'update', 'destroy'])
        ->middlewareFor('index', 'permission:suppliers.view')
        ->middlewareFor('store', 'permission:suppliers.create')
        ->middlewareFor('update', 'permission:suppliers.edit')
        ->middlewareFor('destroy', 'permission:suppliers.delete');

    /*
    |--------------------------------------------------------------------------
    | Reports (Báo cáo & Thống kê)
    |--------------------------------------------------------------------------
    */
    Route::prefix('reports')->name('reports.')->controller(ReportController::class)->group(function () {
        Route::get('/', 'index')->middleware('permission:reports.view')->name('index');
        Route::get('/revenue', 'revenue')->middleware('permission:reports.view')->name('revenue');
        Route::get('/best-sellers', 'bestSellers')->middleware('permission:reports.view')->name('bestSellers');
        Route::get('/inventory', 'inventory')->middleware('permission:reports.view')->name('inventory');
        Route::get('/debts', 'debts')->middleware('permission:reports.view')->name('debts');
        Route::get('/profit', 'profit')->middleware('permission:reports.view')->name('profit');
    });
});

require __DIR__ . '/auth.php';
