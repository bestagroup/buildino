<?php

use App\Http\Controllers\Web\ManagementAuthController;
use App\Http\Controllers\Web\InitialPasswordChangeController;
use App\Http\Controllers\Web\BuildingSetupController;
use App\Http\Controllers\Web\ManagementDashboardController;
use App\Http\Controllers\Web\ManagementLookupController;
use App\Http\Controllers\Web\ManagementOperationsController;
use App\Http\Controllers\Web\ManagementPasswordResetController;
use App\Http\Controllers\Web\ManagementSubscriptionController;
use App\Http\Controllers\Web\ManagementUserDataController;
use App\Http\Controllers\Web\PortalAuthController;
use App\Http\Controllers\Web\PortalDashboardController;
use App\Http\Controllers\Web\PortalOperationsController;
use App\Http\Controllers\Web\RegistrationController;
use App\Http\Controllers\Web\WebDataTableController;
use App\Http\Middleware\EnsureManagementWebAccess;
use App\Http\Middleware\EnsurePortalWebAccess;
use Illuminate\Support\Facades\Route;

Route::view(
    '/',
    'public.home'
)->name('public.home');

Route::get(
    '/invitations/accept',
    [
        RegistrationController::class,
        'invitation',
    ]
)
    ->middleware('throttle:auth')
    ->name('invitations.accept');

Route::middleware('guest')
    ->group(function (): void {
        Route::get(
            '/register',
            [
                RegistrationController::class,
                'create',
            ]
        )->name('register');

        Route::post(
            '/register',
            [
                RegistrationController::class,
                'store',
            ]
        )
            ->middleware([
                'throttle:auth',
                'throttle:otp-request',
            ])
            ->name('register.store');

        Route::get(
            '/register/verify',
            [
                RegistrationController::class,
                'verifyForm',
            ]
        )->name('register.verify');

        Route::post(
            '/register/verify',
            [
                RegistrationController::class,
                'verify',
            ]
        )
            ->middleware('throttle:auth')
            ->name('register.verify.store');

        Route::post(
            '/register/otp/resend',
            [
                RegistrationController::class,
                'resend',
            ]
        )
            ->middleware('throttle:otp-request')
            ->name('register.otp.resend');

        Route::get(
            '/management/login',
            [
                ManagementAuthController::class,
                'create',
            ]
        )->name('login');

        Route::post(
            '/management/login',
            [
                ManagementAuthController::class,
                'store',
            ]
        )
            ->middleware('throttle:auth')
            ->name(
                'management.login.store'
            );

        Route::post(
            '/management/login/otp/request',
            [
                ManagementAuthController::class,
                'requestOtp',
            ]
        )
            ->middleware('throttle:otp-request')
            ->name(
                'management.login.otp.request'
            );

        Route::post(
            '/management/login/otp/verify',
            [
                ManagementAuthController::class,
                'verifyOtp',
            ]
        )
            ->middleware('throttle:auth')
            ->name(
                'management.login.otp.verify'
            );

        /*
        |--------------------------------------------------------------------------
        | Management Password Reset
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/management/forgot-password',
            [
                ManagementPasswordResetController::class,
                'requestForm',
            ]
        )->name('password.request');

        Route::post(
            '/management/forgot-password',
            [
                ManagementPasswordResetController::class,
                'sendResetLink',
            ]
        )
            ->middleware('throttle:auth')
            ->name('password.email');

        Route::get(
            '/management/reset-password/{token}',
            [
                ManagementPasswordResetController::class,
                'resetForm',
            ]
        )->name('password.reset');

        Route::post(
            '/management/reset-password',
            [
                ManagementPasswordResetController::class,
                'reset',
            ]
        )
            ->middleware('throttle:auth')
            ->name('password.update');
    });

Route::middleware('auth')->group(function (): void {
    Route::get(
        '/account/change-initial-password',
        [InitialPasswordChangeController::class, 'edit']
    )->name('password.first-change');

    Route::post(
        '/account/change-initial-password',
        [InitialPasswordChangeController::class, 'update']
    )->middleware('throttle:auth')->name('password.first-change.update');
});

Route::middleware([
    'auth',
    EnsureManagementWebAccess::class,
])
    ->prefix('management')
    ->name('management.')
    ->group(function (): void {
        Route::get(
            '/',
            [
                ManagementDashboardController::class,
                'index',
            ]
        )->name('dashboard');

        Route::get('/release-notes/{release}', [\App\Http\Controllers\Web\SystemReleaseController::class, 'notes'])->name('releases.notes');
        Route::get('/system-releases', [\App\Http\Controllers\Web\SystemReleaseController::class, 'index'])->name('releases.index');
        Route::post('/system-releases', [\App\Http\Controllers\Web\SystemReleaseController::class, 'store'])->middleware('throttle:10,1')->name('releases.store');
        Route::post('/system-releases/{release}/step', [\App\Http\Controllers\Web\SystemReleaseController::class, 'step'])->middleware('throttle:30,1')->name('releases.step');

        Route::get('/user-import', [\App\Http\Controllers\Web\BuildingUserImportController::class, 'index'])->name('user-import.index');
        Route::get('/user-import/{building}/template', [\App\Http\Controllers\Web\BuildingUserImportController::class, 'template'])->name('user-import.template');
        Route::post('/user-import/{building}/preview', [\App\Http\Controllers\Web\BuildingUserImportController::class, 'preview'])->middleware('throttle:api-v1')->name('user-import.preview');
        Route::post('/user-import/{building}/commit', [\App\Http\Controllers\Web\BuildingUserImportController::class, 'commit'])->middleware('throttle:api-v1')->name('user-import.commit');

        Route::post('/buildings/{building}/invitations/send', [\App\Http\Controllers\Web\BuildingInvitationPageController::class, 'send'])
            ->middleware('throttle:api-v1')->name('building-invitations.send');

        Route::get('/units/{unit}/invoices', [\App\Http\Controllers\Web\UnitStatementController::class, 'index'])->name('unit-statements');
        Route::post('/units/{unit}/wallet-deposits', [\App\Http\Controllers\Web\UnitStatementController::class, 'deposit'])->middleware('throttle:api-v1')->name('unit-deposits');

        Route::post('/buildings/{building}/staff', [\App\Http\Controllers\Web\BuildingStaffController::class, 'store'])->name('building-staff.store');
        Route::patch('/buildings/{building}/staff/{staff}', [\App\Http\Controllers\Web\BuildingStaffController::class, 'update'])->name('building-staff.update');

        Route::post('/charge-periods/{period}/sms', [\App\Http\Controllers\Web\ChargeSmsController::class,'send'])->middleware('throttle:api-v1')->name('charge-sms.send');

        Route::get('/wallet-cash', [\App\Http\Controllers\Web\WalletCashController::class, 'index'])->name('wallet-cash.index');
        Route::post('/wallet-cash/{building}', [\App\Http\Controllers\Web\WalletCashController::class, 'store'])->middleware('throttle:api-v1')->name('wallet-cash.store');
        Route::get('/wallet-cash-documents/{document}/image', [\App\Http\Controllers\Web\WalletCashController::class, 'image'])->name('wallet-cash.image');
        Route::get('/fund-cash-documents/{document}/image', [\App\Http\Controllers\Web\WalletCashController::class, 'fundImage'])->name('fund-cash.image');

        Route::get('/at-a-glance', \App\Http\Controllers\Web\BuildingAtGlanceController::class)
            ->name('at-a-glance');

        Route::get('/building-setup', BuildingSetupController::class)
            ->name('building-setup');

        Route::post('/building-setup/standalone', [\App\Http\Controllers\Web\BuildingSetupActionsController::class, 'standalone'])
            ->middleware('throttle:10,1')->name('building-setup.standalone');
        Route::post('/building-setup/floors/{floor}/units', [\App\Http\Controllers\Web\BuildingSetupActionsController::class, 'storeUnits'])
            ->middleware('throttle:api-v1')->name('building-setup.units');
        Route::post('/building-setup/{building}/complete', [\App\Http\Controllers\Web\BuildingSetupActionsController::class, 'complete'])
            ->middleware('throttle:api-v1')->name('building-setup.complete');
        Route::post('/building-setup/{building}/connect', [\App\Http\Controllers\Web\BuildingSetupActionsController::class, 'connect'])
            ->middleware('throttle:api-v1')->name('building-setup.connect');
        Route::post('/building-setup/connections/{connection}', [\App\Http\Controllers\Web\BuildingSetupActionsController::class, 'review'])
            ->middleware('throttle:api-v1')->name('building-setup.review');

        /*
        |--------------------------------------------------------------------------
        | Server-side Dashboard DataTables
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/datatables/{table}',
            [
                WebDataTableController::class,
                'management',
            ]
        )
            ->middleware('throttle:api-v1')
            ->name('datatables');

        /*
        |--------------------------------------------------------------------------
        | Operational CRUD Center
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/operations',
            [
                ManagementOperationsController::class,
                'index',
            ]
        )->name('operations.index');

        Route::get(
            '/operations/{resource}',
            [
                ManagementOperationsController::class,
                'show',
            ]
        )->name('operations.show');

        Route::get(
            '/lookups/{type}',
            ManagementLookupController::class
        )
            ->middleware('throttle:api-v1')
            ->name('lookups');

        /*
        |--------------------------------------------------------------------------
        | Web-only administration endpoints
        |--------------------------------------------------------------------------
        |
        | User / Role CRUD did not have a dedicated API controller in the
        | stabilized backend. These endpoints reuse the same PermissionChecker
        | and are protected by the authenticated web management middleware.
        |
        */

        Route::prefix('data')
            ->middleware('throttle:api-v1')
            ->group(function (): void {
                Route::get(
                    'users',
                    [
                        ManagementUserDataController::class,
                        'users',
                    ]
                );

                Route::post(
                    'users',
                    [
                        ManagementUserDataController::class,
                        'storeUser',
                    ]
                );

                Route::patch(
                    'users/{user}',
                    [
                        ManagementUserDataController::class,
                        'updateUser',
                    ]
                );

                Route::delete(
                    'users/{user}',
                    [
                        ManagementUserDataController::class,
                        'destroyUser',
                    ]
                );

                Route::get(
                    'roles',
                    [
                        ManagementUserDataController::class,
                        'roles',
                    ]
                );

                Route::post(
                    'roles',
                    [
                        ManagementUserDataController::class,
                        'storeRole',
                    ]
                );

                Route::patch(
                    'roles/{role}',
                    [
                        ManagementUserDataController::class,
                        'updateRole',
                    ]
                );

                Route::delete(
                    'roles/{role}',
                    [
                        ManagementUserDataController::class,
                        'destroyRole',
                    ]
                );

                Route::get(
                    'role-assignments',
                    [
                        ManagementUserDataController::class,
                        'assignments',
                    ]
                );

                Route::post(
                    'role-assignments',
                    [
                        ManagementUserDataController::class,
                        'storeAssignment',
                    ]
                );

                Route::patch(
                    'role-assignments/{assignment}',
                    [
                        ManagementUserDataController::class,
                        'updateAssignment',
                    ]
                );

                Route::delete(
                    'role-assignments/{assignment}',
                    [
                        ManagementUserDataController::class,
                        'destroyAssignment',
                    ]
                );
            });

        Route::get(
            '/subscriptions',
            [ManagementSubscriptionController::class, 'index']
        )->name('subscriptions.index');

        Route::delete('/subscriptions/buildings/{building}', [ManagementSubscriptionController::class, 'destroy'])
            ->name('subscriptions.destroy');
        Route::post('/subscriptions/buildings/{archived}/restore', [ManagementSubscriptionController::class, 'restore'])
            ->whereNumber('archived')->name('subscriptions.restore');

        Route::post(
            '/subscriptions/buildings/{building}/activate',
            [ManagementSubscriptionController::class, 'activate']
        )->name('subscriptions.activate');

        Route::post(
            '/subscriptions/{buildingSubscription}/renew',
            [ManagementSubscriptionController::class, 'renew']
        )->name('subscriptions.renew');

        Route::post(
            '/subscriptions/{buildingSubscription}/suspend',
            [ManagementSubscriptionController::class, 'suspend']
        )->name('subscriptions.suspend');

        Route::post(
            '/subscriptions/{buildingSubscription}/cancel',
            [ManagementSubscriptionController::class, 'cancel']
        )->name('subscriptions.cancel');

        Route::post(
            '/logout',
            [
                ManagementAuthController::class,
                'destroy',
            ]
        )->name('logout');
    });

/*
|--------------------------------------------------------------------------
| Resident / Provider Portal
|--------------------------------------------------------------------------
|
| The portal deliberately uses the same web session guard but a separate
| access boundary from the management dashboard. Resident access is derived
| from active UnitOwnership / UnitOccupancy relationships. Provider access
| is derived from the service_provider role or assigned service requests.
|
*/

Route::get(
    '/portal/login',
    [
        PortalAuthController::class,
        'create',
    ]
)->name('portal.login');

Route::post(
    '/portal/login',
    [
        PortalAuthController::class,
        'store',
    ]
)
    ->middleware('throttle:auth')
    ->name('portal.login.store');

Route::post(
    '/portal/login/otp/request',
    [
        PortalAuthController::class,
        'requestOtp',
    ]
)
    ->middleware([
        'guest',
        'throttle:otp-request',
    ])
    ->name('portal.login.otp.request');

Route::post(
    '/portal/login/otp/verify',
    [
        PortalAuthController::class,
        'verifyOtp',
    ]
)
    ->middleware([
        'guest',
        'throttle:auth',
    ])
    ->name('portal.login.otp.verify');

Route::post('/portal/resident/statements/{invoice}/settle', [\App\Http\Controllers\Web\UnitStatementController::class, 'settle'])->middleware([EnsurePortalWebAccess::class.':resident', 'throttle:api-v1'])->name('portal.resident.statements.settle');
Route::post('/portal/resident/statements/{invoice}/pay', [\App\Http\Controllers\Web\UnitStatementController::class, 'pay'])->middleware([EnsurePortalWebAccess::class.':resident', 'throttle:api-v1'])->name('portal.resident.statements.pay');

Route::prefix('portal')
    ->name('portal.')
    ->group(function (): void {
        Route::get(
            '/',
            [
                PortalDashboardController::class,
                'index',
            ]
        )
            ->middleware(
                EnsurePortalWebAccess::class
            )
            ->name('dashboard');

        Route::get(
            '/resident',
            [
                PortalDashboardController::class,
                'resident',
            ]
        )
            ->middleware(
                EnsurePortalWebAccess::class
                .':resident'
            )
            ->name(
                'resident.dashboard'
            );

        Route::get(
            '/resident/datatables/{table}',
            [
                WebDataTableController::class,
                'resident',
            ]
        )
            ->middleware([
                EnsurePortalWebAccess::class
                .':resident',
                'throttle:api-v1',
            ])
            ->name(
                'resident.datatables'
            );

        Route::get(
            '/resident/operations/{resource}',
            [
                PortalOperationsController::class,
                'residentIndex',
            ]
        )
            ->middleware(
                EnsurePortalWebAccess::class
                .':resident'
            )
            ->name(
                'resident.operations.index'
            );

        Route::get(
            '/resident/operations/{resource}/{id}',
            [
                PortalOperationsController::class,
                'residentShow',
            ]
        )
            ->whereNumber('id')
            ->middleware(
                EnsurePortalWebAccess::class
                .':resident'
            )
            ->name(
                'resident.operations.show'
            );

        Route::get(
            '/provider',
            [
                PortalDashboardController::class,
                'provider',
            ]
        )
            ->middleware(
                EnsurePortalWebAccess::class
                .':provider'
            )
            ->name(
                'provider.dashboard'
            );

        Route::get(
            '/provider/datatables/{table}',
            [
                WebDataTableController::class,
                'provider',
            ]
        )
            ->middleware([
                EnsurePortalWebAccess::class
                .':provider',
                'throttle:api-v1',
            ])
            ->name(
                'provider.datatables'
            );

        Route::get(
            '/provider/operations/{resource}',
            [
                PortalOperationsController::class,
                'providerIndex',
            ]
        )
            ->middleware(
                EnsurePortalWebAccess::class
                .':provider'
            )
            ->name(
                'provider.operations.index'
            );

        Route::get(
            '/provider/operations/{resource}/{id}',
            [
                PortalOperationsController::class,
                'providerShow',
            ]
        )
            ->whereNumber('id')
            ->middleware(
                EnsurePortalWebAccess::class
                .':provider'
            )
            ->name(
                'provider.operations.show'
            );

        Route::post(
            '/logout',
            [
                PortalAuthController::class,
                'destroy',
            ]
        )
            ->middleware(
                EnsurePortalWebAccess::class
            )
            ->name('logout');
    });
