<?php

namespace App\Providers;

use App\Models\Building;
use App\Models\Unit;
use App\Models\User;
use App\Observers\ProvisionBuildingCashFundObserver;
use App\Observers\ProvisionExpenseCategoriesObserver;
use App\Observers\ProvisionSubscriptionObserver;
use App\Observers\ProvisionWalletObserver;
use App\Services\Web\ManagementHeaderContextService;
use App\Services\Web\ManagementUiContextService;
use App\Services\Web\ResidentWalletHeaderService;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(
            ManagementUiContextService::class
        );

        $this->app->singleton(
            ManagementHeaderContextService::class
        );
    }

    public function boot(): void
    {
        /*
         * Wallet and subscription provisioning are part of the Building domain
         * lifecycle. Both observers are idempotent.
         */
        \App\Services\Subscriptions\ArchivedBuildingVisibility::register();
        User::observe(ProvisionWalletObserver::class);
        Unit::observe(ProvisionWalletObserver::class);
        Building::observe(ProvisionWalletObserver::class);
        Building::observe(ProvisionBuildingCashFundObserver::class);
        Building::observe(ProvisionSubscriptionObserver::class);
        Building::observe(ProvisionExpenseCategoriesObserver::class);

        ResetPasswordNotification::createUrlUsing(
            function (User $user, string $token): string {
                return route(
                    'password.reset',
                    [
                        'token' => $token,
                        'email' => $user->getEmailForPasswordReset(),
                    ]
                );
            }
        );

        ResetPasswordNotification::toMailUsing(function (User $user, string $token): MailMessage {
            $data = [
                'resetUrl' => route('password.reset', [
                    'token' => $token,
                    'email' => $user->getEmailForPasswordReset(),
                ]),
                'expires' => (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60),
                'supportEmail' => config('brand_mail.support_email'),
                'supportPhone' => config('brand_mail.support_phone'),
            ];

            return (new MailMessage)
                ->subject('بازیابی رمز عبور | بیلدینو')
                ->view([
                    'html' => 'emails.auth.reset-password',
                    'text' => 'emails.auth.reset-password-text',
                ], $data);
        });

        View::composer('portal.layouts.app', function ($view): void {
            $user = Auth::guard('web')->user() ?? request()->user();
            if ($user && ($view->getData()['portalData']['area'] ?? 'resident') === 'resident') {
                $unitId = filter_var(request()->query('unit_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $view->with('residentWalletHeader', app(ResidentWalletHeaderService::class)
                    ->context($user, request()->has('unit_id') ? ($unitId ?: 0) : null));
            }
        });

        View::composer(
            'management.*',
            function ($view): void {
                $user = Auth::guard('web')->user()
                    ?? request()->user();

                if (! $user) {
                    return;
                }

                $view->with('user', $user);

                $view->with(
                    'managementUi',
                    app(ManagementUiContextService::class)->context($user)
                );

                $view->with(
                    'managementHeader',
                    $view->name() === 'management.layouts.app'
                        ? app(ManagementHeaderContextService::class)->managementContext($user, request())
                        : app(ManagementHeaderContextService::class)->context($user)
                );
            }
        );
    }
}
