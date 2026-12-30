<?php

declare(strict_types=1);

namespace Liberu\Billing\Subscriptions\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Liberu\Billing\Subscriptions\Models\Subscription;
use Liberu\Billing\Subscriptions\Models\SubscriptionRenewal;

final class SubscriptionRenewalFailed implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(public readonly Subscription $subscription, public readonly SubscriptionRenewal $renewal, public readonly bool $final) {}
}
