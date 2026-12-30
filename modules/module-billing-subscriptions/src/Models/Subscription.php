<?php

declare(strict_types=1);

namespace Liberu\Billing\Subscriptions\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Liberu\Billing\Subscriptions\Enums\SubscriptionStatus;

#[Fillable(['team_id', 'customer_id', 'pricing_plan_id', 'status', 'starts_at', 'trial_ends_at', 'current_period_ends_at', 'period_days', 'cancelled_at', 'paused_at', 'auto_renew', 'id_protection', 'entitlement_state', 'metadata', 'payment_provider', 'payment_customer_reference', 'payment_method_reference', 'renewal_amount_minor', 'renewal_currency', 'renewal_attempts', 'next_renewal_attempt_at', 'past_due_since', 'renewal_reminded_for'])]
class Subscription extends Model
{
    protected $table = 'billing_subscriptions';

    /** @return HasMany<SubscriptionRenewal, $this> */
    public function renewals(): HasMany
    {
        return $this->hasMany(SubscriptionRenewal::class);
    }

    /** Whether this engine charges the renewals itself, through Payment Core. */
    public function chargesRenewals(): bool
    {
        return filled($this->payment_provider) && (int) $this->renewal_amount_minor > 0 && filled($this->renewal_currency);
    }

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'starts_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'current_period_ends_at' => 'datetime',
            'period_days' => 'integer',
            'cancelled_at' => 'datetime',
            'paused_at' => 'datetime',
            'auto_renew' => 'boolean',
            'id_protection' => 'boolean',
            'entitlement_state' => 'array',
            'metadata' => 'array',
            'renewal_amount_minor' => 'integer',
            'renewal_attempts' => 'integer',
            'next_renewal_attempt_at' => 'datetime',
            'past_due_since' => 'datetime',
            'renewal_reminded_for' => 'datetime',
        ];
    }
}
