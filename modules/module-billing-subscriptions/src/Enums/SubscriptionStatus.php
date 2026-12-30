<?php

declare(strict_types=1);

namespace Liberu\Billing\Subscriptions\Enums;

enum SubscriptionStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    // A renewal charge failed and is being retried; entitlements stay until the last retry fails.
    case PastDue = 'past_due';
    case Paused = 'paused';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
}
