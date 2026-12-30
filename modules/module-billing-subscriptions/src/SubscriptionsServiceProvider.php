<?php

declare(strict_types=1);

namespace Liberu\Billing\Subscriptions;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Liberu\Billing\Subscriptions\Console\RenewSubscriptionsCommand;
use Liberu\Billing\Subscriptions\Listeners\CompleteRenewalFromPayment;
use Liberu\Billing\Subscriptions\Models\Subscription;
use Liberu\Billing\Subscriptions\Policies\SubscriptionPolicy;
use Liberu\Payment\Core\Events\PaymentFailed;
use Liberu\Payment\Core\Events\PaymentSucceeded;

final class SubscriptionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/billing-subscriptions.php', 'billing-subscriptions');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        Gate::policy(Subscription::class, SubscriptionPolicy::class);
        Event::listen([PaymentSucceeded::class, PaymentFailed::class], CompleteRenewalFromPayment::class);

        $this->commands([RenewSubscriptionsCommand::class]);
        $this->publishes([__DIR__.'/../config/billing-subscriptions.php' => config_path('billing-subscriptions.php')], 'billing-subscriptions-config');

        if (config('billing-subscriptions.renewals.schedule')) {
            $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('billing-subscriptions:renew')->hourly()->withoutOverlapping());
        }
    }
}
