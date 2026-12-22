<?php

use App\Modules\Catalog\Http\Controllers\ServiceCategoryController;
use App\Modules\Catalog\Http\Controllers\ServiceController;
use App\Modules\Customers\Http\Controllers\CustomerAddressController;
use App\Modules\Customers\Http\Controllers\CustomerAssetController;
use App\Modules\Customers\Http\Controllers\CustomerContactController;
use App\Modules\Customers\Http\Controllers\CustomerController;
use App\Modules\Customers\Http\Controllers\CustomerDocumentController;
use App\Modules\Identity\Http\Controllers\ChangePasswordController;
use App\Modules\Identity\Http\Controllers\CompanyController;
use App\Modules\Identity\Http\Controllers\CompanyLogoController;
use App\Modules\Identity\Http\Controllers\ForgotPasswordController;
use App\Modules\Identity\Http\Controllers\InvitationController;
use App\Modules\Identity\Http\Controllers\InvitationTokenController;
use App\Modules\Identity\Http\Controllers\KeepAliveController;
use App\Modules\Identity\Http\Controllers\LoginController;
use App\Modules\Identity\Http\Controllers\LogoutController;
use App\Modules\Identity\Http\Controllers\MeController;
use App\Modules\Identity\Http\Controllers\RegisterCompanyController;
use App\Modules\Identity\Http\Controllers\ResetPasswordController;
use App\Modules\Identity\Http\Controllers\RoleController;
use App\Modules\Identity\Http\Controllers\UserController;
use App\Modules\Reporting\Http\Controllers\DashboardController;
use App\Modules\Workforce\Http\Controllers\TechnicianController;
use App\Modules\WorkOrders\Http\Controllers\CustomerWorkOrderController;
use App\Modules\WorkOrders\Http\Controllers\TechnicianWorkOrderController;
use App\Modules\WorkOrders\Http\Controllers\WorkOrderAttachmentController;
use App\Modules\WorkOrders\Http\Controllers\WorkOrderBoardController;
use App\Modules\WorkOrders\Http\Controllers\WorkOrderCommentController;
use App\Modules\WorkOrders\Http\Controllers\WorkOrderController;
use App\Modules\WorkOrders\Http\Controllers\WorkOrderHistoryController;
use App\Modules\WorkOrders\Http\Controllers\WorkOrderMaterialController;
use App\Modules\WorkOrders\Http\Controllers\WorkOrderWorkflowController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Controllers\CsrfCookieController;

// Loaded inside the "stateful" middleware group (bootstrap/app.php): cookies, session and CSRF protection.

// Sanctum SPA step 1 (conventions.md 8.2). Registered here, not by the package, so that it runs in this group.
Route::get('sanctum/csrf-cookie', [CsrfCookieController::class, 'show'])->name('getCsrfCookie');

Route::prefix('api/v1/auth')->group(function (): void {
    // Public routes (BR-PER-01): the closed list of auth-authz.md 1 that belongs to this package.
    Route::post('login', LoginController::class)->name('login');
    Route::post('register-company', RegisterCompanyController::class)->name('registerCompany');
    Route::post('forgot-password', ForgotPasswordController::class)->name('forgotPassword');
    Route::post('reset-password', ResetPasswordController::class)->name('resetPassword');

    // Signed in, no specific permission: `auth` (401), `limit` (per user 429), `tenant` (active link, role, context).
    Route::middleware(['auth', 'limit:api-authenticated', 'tenant'])->group(function (): void {
        Route::post('logout', LogoutController::class)->name('logout');
        Route::get('me', [MeController::class, 'show'])->name('getMe');
        Route::patch('me', [MeController::class, 'update'])->name('updateMe');
        Route::put('me/password', ChangePasswordController::class)->name('changePassword');
        Route::post('session/keep-alive', KeepAliveController::class)->name('keepSessionAlive');
    });
});

// MVP: company, roles, users and invitations. Operations are named by their operationId (RouteConformanceTest).
Route::prefix('api/v1')->group(function (): void {
    // The two public routes of the invitation link (BR-PER-01): the 429 by IP comes first (rate_limit_routes), then CSRF on the accept.
    Route::get('invitations/{token}', [InvitationTokenController::class, 'show'])->name('getInvitationByToken');
    Route::post('invitations/{token}/accept', [InvitationTokenController::class, 'accept'])->name('acceptInvitation');

    Route::middleware(['auth', 'limit:api-authenticated', 'tenant'])->group(function (): void {
        // Any member of the company may read it (name, time zone and currency are on every screen) and its logo
        Route::get('companies/current', [CompanyController::class, 'show'])->name('getCurrentCompany');
        Route::get('companies/current/logo', [CompanyLogoController::class, 'show'])->name('getCompanyLogo');

        Route::middleware('permission:company.settings')->group(function (): void {
            Route::patch('companies/current', [CompanyController::class, 'update'])->name('updateCurrentCompany');
            Route::get('companies/current/onboarding', [CompanyController::class, 'onboarding'])->name('getOnboarding');
            Route::delete('companies/current/logo', [CompanyLogoController::class, 'destroy'])->name('deleteCompanyLogo');
            Route::middleware('limit:upload-url')->group(function (): void {
                Route::post('companies/current/logo/upload-url', [CompanyLogoController::class, 'uploadUrl'])->name('createCompanyLogoUploadUrl');
                Route::post('companies/current/logo/confirm', [CompanyLogoController::class, 'confirm'])->name('confirmCompanyLogoUpload');
            });
        });

        Route::middleware('permission:users.view')->group(function (): void {
            Route::get('permissions', [RoleController::class, 'permissions'])->name('listPermissions');
            Route::get('roles', [RoleController::class, 'roles'])->name('listRoles');
            Route::get('users', [UserController::class, 'index'])->name('listUsers');
            Route::get('users/{user_id}', [UserController::class, 'show'])->name('getUser');
            Route::get('invitations', [InvitationController::class, 'index'])->name('listInvitations');
        });

        Route::middleware('permission:users.manage')->group(function (): void {
            Route::put('users/{user_id}/role', [UserController::class, 'changeRole'])->name('changeUserRole');
            Route::post('users/{user_id}/deactivate', [UserController::class, 'deactivate'])->name('deactivateUser');
            Route::post('users/{user_id}/reactivate', [UserController::class, 'reactivate'])->name('reactivateUser');
            Route::post('invitations/{invitation_id}/revoke', [InvitationController::class, 'revoke'])->name('revokeInvitation');
            // 50 messages per hour per company, counted after the tenant is known (BR-SEC-02)
            Route::middleware('limit-company:invitation-send')->group(function (): void {
                Route::post('invitations', [InvitationController::class, 'store'])->name('createInvitation');
                Route::post('invitations/{invitation_id}/resend', [InvitationController::class, 'resend'])->name('resendInvitation');
            });
        });
    });
});

// MVP: customers, with their contacts, addresses and equipment. The Technician holds none of these permissions (BR-PER-06).
Route::prefix('api/v1')->middleware(['auth', 'limit:api-authenticated', 'tenant'])->group(function (): void {
    Route::middleware('permission:customers.view')->group(function (): void {
        Route::get('customers', [CustomerController::class, 'index'])->name('listCustomers');
        Route::post('customers/search', [CustomerDocumentController::class, 'search'])->middleware('limit-company:customer-search')->name('searchCustomersByDocument');
        Route::get('customers/{customer_id}', [CustomerController::class, 'show'])->name('getCustomer');
        Route::get('customers/{customer_id}/contacts', [CustomerContactController::class, 'index'])->name('listCustomerContacts');
        Route::get('customers/{customer_id}/addresses', [CustomerAddressController::class, 'index'])->name('listCustomerAddresses');
        Route::get('customers/{customer_id}/assets', [CustomerAssetController::class, 'index'])->name('listCustomerAssets');
    });

    Route::post('customers', [CustomerController::class, 'store'])->middleware(['limit-document-write', 'permission:customers.create'])->name('createCustomer');

    Route::middleware('permission:customers.update')->group(function (): void {
        Route::patch('customers/{customer_id}', [CustomerController::class, 'update'])->middleware('limit-document-write')->name('updateCustomer');
        Route::post('customers/{customer_id}/contacts', [CustomerContactController::class, 'store'])->name('createCustomerContact');
        Route::patch('customers/{customer_id}/contacts/{contact_id}', [CustomerContactController::class, 'update'])->name('updateCustomerContact');
        Route::delete('customers/{customer_id}/contacts/{contact_id}', [CustomerContactController::class, 'destroy'])->name('deleteCustomerContact');
        Route::post('customers/{customer_id}/addresses', [CustomerAddressController::class, 'store'])->name('createCustomerAddress');
        Route::patch('customers/{customer_id}/addresses/{address_id}', [CustomerAddressController::class, 'update'])->name('updateCustomerAddress');
        Route::post('customers/{customer_id}/addresses/{address_id}/archive', [CustomerAddressController::class, 'archive'])->name('archiveCustomerAddress');
    });

    Route::middleware('permission:customers.assets')->group(function (): void {
        Route::post('customers/{customer_id}/assets', [CustomerAssetController::class, 'store'])->name('createCustomerAsset');
        Route::patch('customers/{customer_id}/assets/{asset_id}', [CustomerAssetController::class, 'update'])->name('updateCustomerAsset');
        Route::post('customers/{customer_id}/assets/{asset_id}/archive', [CustomerAssetController::class, 'archive'])->name('archiveCustomerAsset');
    });

    Route::post('customers/{customer_id}/archive', [CustomerController::class, 'archive'])->middleware('permission:customers.delete')->name('archiveCustomer');
    Route::post('customers/{customer_id}/document/reveal', [CustomerDocumentController::class, 'reveal'])->middleware('permission:customers.view_sensitive')->name('revealCustomerDocument');
});

// MVP: the service catalog (Catalog) and the technician profiles (Workforce). Every role of the company reads the catalog
// (the Technician too, without the price); only Owner and Administrator change it. The Technician reads only his own profile
// (scope `own`, a 404 for any other).
Route::prefix('api/v1')->middleware(['auth', 'limit:api-authenticated', 'tenant'])->group(function (): void {
    Route::middleware('permission:services.view')->group(function (): void {
        Route::get('service-categories', [ServiceCategoryController::class, 'index'])->name('listServiceCategories');
        Route::get('services', [ServiceController::class, 'index'])->name('listServices');
        Route::get('services/{service_id}', [ServiceController::class, 'show'])->name('getService');
    });

    Route::middleware('permission:services.manage')->group(function (): void {
        Route::post('service-categories', [ServiceCategoryController::class, 'store'])->name('createServiceCategory');
        Route::patch('service-categories/{category_id}', [ServiceCategoryController::class, 'update'])->name('updateServiceCategory');
        Route::post('service-categories/{category_id}/archive', [ServiceCategoryController::class, 'archive'])->name('archiveServiceCategory');
        Route::post('services', [ServiceController::class, 'store'])->name('createService');
        Route::patch('services/{service_id}', [ServiceController::class, 'update'])->name('updateService');
        Route::post('services/{service_id}/archive', [ServiceController::class, 'archive'])->name('archiveService');
    });

    Route::middleware('permission:technicians.view')->group(function (): void {
        Route::get('technicians', [TechnicianController::class, 'index'])->name('listTechnicians');
        Route::get('technicians/{technician_id}', [TechnicianController::class, 'show'])->name('getTechnician');
    });

    Route::middleware('permission:technicians.manage')->group(function (): void {
        Route::post('technicians', [TechnicianController::class, 'store'])->name('createTechnician');
        Route::patch('technicians/{technician_id}', [TechnicianController::class, 'update'])->name('updateTechnician');
        Route::post('technicians/{technician_id}/archive', [TechnicianController::class, 'archive'])->name('archiveTechnician');
        Route::post('technicians/{technician_id}/deactivate', [TechnicianController::class, 'deactivate'])->name('deactivateTechnician');
        Route::post('technicians/{technician_id}/reactivate', [TechnicianController::class, 'reactivate'])->name('reactivateTechnician');
    });
});

// MVP: work orders, part 1 (create, list, board, detail, edit) and the order histories of a customer and of a technician. The
// Technician reads only the orders that are his (scope `own`, a 404 for any other); the board, the creation and the edition are the office's.
// `work-orders/board` comes before `work-orders/{work_order_id}` so that the word is not taken for an id. The route carries the one permission
// of the contract; the second one the contract names for the two histories (`work_orders.view`) is asked by their controllers.
Route::prefix('api/v1')->middleware(['auth', 'limit:api-authenticated', 'tenant'])->group(function (): void {
    Route::middleware('permission:work_orders.view')->group(function (): void {
        Route::get('work-orders', [WorkOrderController::class, 'index'])->name('listWorkOrders');
        Route::get('work-orders/board', [WorkOrderBoardController::class, 'board'])->name('getWorkOrderBoard');
        Route::get('work-orders/board/{status}', [WorkOrderBoardController::class, 'column'])->name('getWorkOrderBoardColumn');
        Route::get('work-orders/{work_order_id}', [WorkOrderController::class, 'show'])->name('getWorkOrder');
    });

    Route::post('work-orders', [WorkOrderController::class, 'store'])->middleware('permission:work_orders.create')->name('createWorkOrder');
    Route::patch('work-orders/{work_order_id}', [WorkOrderController::class, 'update'])->middleware('permission:work_orders.update')->name('updateWorkOrder');

    // MVP: the workflow. `transitions` has one permission per action (`Workflow::routePermission`, and the Technician reaches four of them in
    // his own orders) and `result` is `work_orders.update_status` OR `work_orders.update`: their routes only keep out whoever holds none of those
    // (`permission-any`), and the Policy of the order asks for the exact one AFTER the 404 of the visibility, which the contract puts before the 403.
    Route::post('work-orders/{work_order_id}/transitions', [WorkOrderWorkflowController::class, 'transition'])
        ->middleware('permission-any:work_orders.assign,schedule.manage,work_orders.update_status,work_orders.close,work_orders.reopen,work_orders.cancel')->name('transitionWorkOrder');
    Route::post('work-orders/{work_order_id}/reassign', [WorkOrderWorkflowController::class, 'reassign'])->middleware('permission:work_orders.assign')->name('reassignWorkOrder');
    Route::post('work-orders/{work_order_id}/reschedule', [WorkOrderWorkflowController::class, 'reschedule'])->middleware('permission:schedule.manage')->name('rescheduleWorkOrder');
    Route::put('work-orders/{work_order_id}/result', [WorkOrderWorkflowController::class, 'result'])->middleware('permission-any:work_orders.update_status,work_orders.update')->name('updateWorkOrderResult');
    Route::get('work-orders/{work_order_id}/history', [WorkOrderHistoryController::class, 'index'])->middleware('permission:work_orders.view')->name('listWorkOrderHistory');

    // MVP: the comments, the attachments and the materials of an order. Reading is `work_orders.view`; each write has its own permission, and
    // the Policy of the order asks for it again AFTER the 404 of the visibility (the Technician: only the orders that are his). The two steps of the
    // upload that the browser asks the API for have the limit of 30 per minute (BR-SEC-02, `upload-url`) on top of the general one.
    Route::middleware('permission:work_orders.view')->group(function (): void {
        Route::get('work-orders/{work_order_id}/comments', [WorkOrderCommentController::class, 'index'])->name('listWorkOrderComments');
        Route::get('work-orders/{work_order_id}/attachments', [WorkOrderAttachmentController::class, 'index'])->name('listWorkOrderAttachments');
        Route::get('work-orders/{work_order_id}/attachments/{attachment_id}', [WorkOrderAttachmentController::class, 'show'])->name('getWorkOrderAttachment');
        Route::get('work-orders/{work_order_id}/attachments/{attachment_id}/content', [WorkOrderAttachmentController::class, 'content'])->name('getWorkOrderAttachmentContent');
        Route::get('work-orders/{work_order_id}/materials', [WorkOrderMaterialController::class, 'index'])->name('listWorkOrderMaterials');
    });
    Route::post('work-orders/{work_order_id}/comments', [WorkOrderCommentController::class, 'store'])->middleware('permission:work_orders.comment')->name('createWorkOrderComment');
    Route::middleware(['permission:work_orders.attach', 'limit:upload-url'])->group(function (): void {
        Route::post('work-orders/{work_order_id}/attachments', [WorkOrderAttachmentController::class, 'store'])->name('createWorkOrderAttachment');
        Route::post('work-orders/{work_order_id}/attachments/{attachment_id}/confirm', [WorkOrderAttachmentController::class, 'confirm'])->name('confirmWorkOrderAttachment');
    });
    Route::delete('work-orders/{work_order_id}/attachments/{attachment_id}', [WorkOrderAttachmentController::class, 'destroy'])
        ->middleware('permission-any:work_orders.attach,work_orders.update')->name('deleteWorkOrderAttachment');
    Route::middleware('permission:work_orders.materials')->group(function (): void {
        Route::post('work-orders/{work_order_id}/materials', [WorkOrderMaterialController::class, 'store'])->name('createWorkOrderMaterial');
        Route::patch('work-orders/{work_order_id}/materials/{material_id}', [WorkOrderMaterialController::class, 'update'])->name('updateWorkOrderMaterial');
        Route::delete('work-orders/{work_order_id}/materials/{material_id}', [WorkOrderMaterialController::class, 'destroy'])->name('deleteWorkOrderMaterial');
    });

    Route::get('customers/{customer_id}/work-orders', [CustomerWorkOrderController::class, 'index'])->middleware('permission:customers.view')->name('listCustomerWorkOrders');
    Route::get('technicians/{technician_id}/work-orders', [TechnicianWorkOrderController::class, 'index'])->middleware('permission:technicians.view')->name('listTechnicianWorkOrders');
});

// MVP: the panel of SCR-07. The Technician has the permission too (with the scope `own`); the Customer has none.
Route::prefix('api/v1')->middleware(['auth', 'limit:api-authenticated', 'tenant', 'permission:dashboard.view'])->group(function (): void {
    Route::get('dashboard', [DashboardController::class, 'show'])->name('getDashboard');
});
