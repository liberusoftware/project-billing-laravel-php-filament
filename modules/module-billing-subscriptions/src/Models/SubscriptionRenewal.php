<?php

declare(strict_types=1);

namespace Liberu\Billing\Subscriptions\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One renewal charge attempt for one period. */
#[Fillable(['subscription_id', 'period_ends_at', 'attempt', 'payment_id', 'status', 'amount_minor', 'currency', 'failure_message'])]
class SubscriptionRenewal extends Model
{
    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const REQUIRES_ACTION = 'requires_action';

    public const PENDING = 'pending';

    protected $table = 'billing_subscription_renewals';

    protected function casts(): array
    {
        return [
            'period_ends_at' => 'datetime',
            'attempt' => 'integer',
            'amount_minor' => 'integer',
        ];
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
