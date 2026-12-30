<?php

declare(strict_types=1);

namespace Liberu\Billing\Subscriptions\Actions;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Config\Repository as Config;
use Liberu\Billing\Subscriptions\Enums\SubscriptionStatus;
use Liberu\Billing\Subscriptions\Events\SubscriptionRenewalUpcoming;
use Liberu\Billing\Subscriptions\Models\Subscription;

/** Announces each charged renewal once per period, ahead of the charge, so an application can remind the customer. */
final readonly class SendRenewalReminders
{
    public function __construct(private Config $config) {}

    public function execute(?CarbonInterface $asOf = null): int
    {
        $asOf ??= now();
        $horizon = $asOf->copy()->addDays(max(0, (int) $this->config->get('billing-subscriptions.renewals.reminder_days', 3)));
        $sent = 0;

        Subscription::query()
            ->whereNotNull('payment_provider')
            ->where('auto_renew', true)
            ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Trialing])
            ->where('current_period_ends_at', '>', $asOf)
            ->where('current_period_ends_at', '<=', $horizon)
            ->orderBy('id')
            ->each(function (Subscription $subscription) use (&$sent): void {
                if ($subscription->renewal_reminded_for?->equalTo($subscription->current_period_ends_at)) {
                    return;
                }
                $subscription->update(['renewal_reminded_for' => $subscription->current_period_ends_at]);
                SubscriptionRenewalUpcoming::dispatch($subscription);
                $sent++;
            });

        return $sent;
    }
}
