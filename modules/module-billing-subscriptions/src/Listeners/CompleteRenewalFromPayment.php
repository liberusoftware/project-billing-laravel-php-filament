<?php

declare(strict_types=1);

namespace Liberu\Billing\Subscriptions\Listeners;

use Liberu\Billing\Subscriptions\Actions\ChargeRenewal;
use Liberu\Billing\Subscriptions\Models\Subscription;
use Liberu\Billing\Subscriptions\Models\SubscriptionRenewal;
use Liberu\Payment\Core\Events\PaymentFailed;
use Liberu\Payment\Core\Events\PaymentSucceeded;

/** A renewal that was still processing completes as soon as Payment Core learns the outcome. */
final readonly class CompleteRenewalFromPayment
{
    public function __construct(private ChargeRenewal $charge) {}

    public function handle(PaymentSucceeded|PaymentFailed $event): void
    {
        // Only a renewal left waiting on this very payment; a charge's own outcome is handled by ChargeRenewal.
        $waiting = $event->payment->payable_type === ChargeRenewal::PAYABLE_TYPE && SubscriptionRenewal::query()
            ->where('payment_id', $event->payment->getKey())
            ->where('status', SubscriptionRenewal::PENDING)
            ->exists();
        $subscription = $waiting ? Subscription::query()->find((int) $event->payment->payable_id) : null;

        if ($subscription !== null) {
            $this->charge->execute($subscription, ignoreSchedule: true);
        }
    }
}
