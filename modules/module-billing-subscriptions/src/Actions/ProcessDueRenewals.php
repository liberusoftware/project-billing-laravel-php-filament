<?php

declare(strict_types=1);

namespace Liberu\Billing\Subscriptions\Actions;

use Carbon\CarbonInterface;
use Liberu\Billing\Subscriptions\Enums\SubscriptionStatus;
use Liberu\Billing\Subscriptions\Models\Subscription;
use Liberu\Billing\Subscriptions\Models\SubscriptionRenewal;

final readonly class ProcessDueRenewals
{
    public function __construct(private ChargeRenewal $charge) {}

    /** @return array<string, int> renewal status => count */
    public function execute(?CarbonInterface $asOf = null): array
    {
        $asOf ??= now();
        $counts = [SubscriptionRenewal::SUCCEEDED => 0, SubscriptionRenewal::FAILED => 0, SubscriptionRenewal::REQUIRES_ACTION => 0, SubscriptionRenewal::PENDING => 0];

        Subscription::query()
            ->whereNotNull('payment_provider')
            ->where('auto_renew', true)
            ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Trialing, SubscriptionStatus::PastDue])
            ->where('current_period_ends_at', '<=', $asOf)
            ->where(fn ($query) => $query->whereNull('next_renewal_attempt_at')->orWhere('next_renewal_attempt_at', '<=', $asOf))
            ->orderBy('id')
            ->each(function (Subscription $subscription) use ($asOf, &$counts): void {
                $renewal = $this->charge->execute($subscription, $asOf);
                if ($renewal !== null) {
                    $counts[$renewal->status]++;
                }
            });

        return $counts;
    }
}
