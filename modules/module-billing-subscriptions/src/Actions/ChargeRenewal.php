<?php

declare(strict_types=1);

namespace Liberu\Billing\Subscriptions\Actions;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;
use Liberu\Billing\Subscriptions\Enums\SubscriptionStatus;
use Liberu\Billing\Subscriptions\Events\SubscriptionExpired;
use Liberu\Billing\Subscriptions\Events\SubscriptionRenewalFailed;
use Liberu\Billing\Subscriptions\Models\Subscription;
use Liberu\Billing\Subscriptions\Models\SubscriptionRenewal;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Core\Models\Payment;
use Liberu\Payment\Core\Services\PaymentService;
use Liberu\Payment\Core\Support\ChargeRequest;
use Throwable;

/**
 * Charges one due renewal through Payment Core. Each attempt has its own idempotency
 * key, so a retry after no answer asks the provider again without charging twice,
 * and a payment still processing is only ever read back from the ledger.
 */
final readonly class ChargeRenewal
{
    public const PAYABLE_TYPE = 'billing_subscription';

    private const RECHECK_AFTER_HOURS = 1;

    public function __construct(
        private DatabaseManager $database,
        private PaymentService $payments,
        private RenewSubscription $renew,
        private Config $config,
    ) {}

    public function execute(Subscription $subscription, ?CarbonInterface $asOf = null, bool $ignoreSchedule = false): ?SubscriptionRenewal
    {
        $asOf ??= now();
        $subscription = $subscription->fresh() ?? $subscription;
        if (! $this->isDue($subscription, $asOf, $ignoreSchedule)) {
            return null;
        }

        $period = $subscription->current_period_ends_at;
        $attempt = $subscription->renewal_attempts + 1;
        $amount = new MoneyAmount((int) $subscription->renewal_amount_minor, (string) $subscription->renewal_currency);

        try {
            $payment = $this->payments->charge(new ChargeRequest(
                providerKey: (string) $subscription->payment_provider,
                amount: $amount,
                idempotencyKey: sprintf('subscription-%d-renewal-%s-attempt-%d', $subscription->getKey(), $period->format('YmdHis'), $attempt),
                payableType: self::PAYABLE_TYPE,
                payableId: (string) $subscription->getKey(),
                paymentMethodToken: $subscription->payment_method_reference,
                customerReference: $subscription->payment_customer_reference,
                offSession: true,
                description: 'Subscription renewal',
                metadata: ['subscription_id' => (string) $subscription->getKey()],
            ));
        } catch (Throwable $e) {
            // The gateway can no longer charge (disabled, unconfigured, removed): a failed attempt.
            return $this->failed($subscription, $period, $attempt, $amount, null, SubscriptionRenewal::FAILED, $e->getMessage(), $asOf);
        }

        return match (true) {
            $payment->isPaid() => $this->succeeded($subscription, $period, $attempt, $amount, $payment),
            $payment->hasFailed() => $this->failed($subscription, $period, $attempt, $amount, $payment, SubscriptionRenewal::FAILED, $payment->failure_message, $asOf),
            $payment->requiresAction() => $this->failed($subscription, $period, $attempt, $amount, $payment, SubscriptionRenewal::REQUIRES_ACTION, 'The customer must authenticate this payment.', $asOf),
            default => $this->pending($subscription, $period, $attempt, $amount, $payment, $asOf),
        };
    }

    private function isDue(Subscription $subscription, CarbonInterface $asOf, bool $ignoreSchedule): bool
    {
        return $subscription->chargesRenewals()
            && $subscription->auto_renew
            && in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing, SubscriptionStatus::PastDue], true)
            && $subscription->current_period_ends_at !== null
            && $subscription->current_period_ends_at->lte($asOf)
            && ($ignoreSchedule || $subscription->next_renewal_attempt_at === null || $subscription->next_renewal_attempt_at->lte($asOf));
    }

    private function succeeded(Subscription $subscription, CarbonInterface $period, int $attempt, MoneyAmount $amount, Payment $payment): SubscriptionRenewal
    {
        return $this->database->transaction(function () use ($subscription, $period, $attempt, $amount, $payment): SubscriptionRenewal {
            // The scheduled run and the payment listener can both see the same success: renew once.
            $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->getKey());
            $renewal = $this->record($locked, $period, $attempt, $amount, $payment, SubscriptionRenewal::SUCCEEDED, null);
            if ($locked->current_period_ends_at?->equalTo($period)) {
                $locked->update(['renewal_attempts' => 0, 'next_renewal_attempt_at' => null, 'past_due_since' => null]);
                $this->renew->execute($locked);
            }

            return $renewal;
        });
    }

    private function pending(Subscription $subscription, CarbonInterface $period, int $attempt, MoneyAmount $amount, Payment $payment, CarbonInterface $asOf): SubscriptionRenewal
    {
        // Not an attempt yet: the next run reads the same key back from the ledger.
        $subscription->update(['next_renewal_attempt_at' => $asOf->copy()->addHours(self::RECHECK_AFTER_HOURS)]);

        return $this->record($subscription, $period, $attempt, $amount, $payment, SubscriptionRenewal::PENDING, $payment->failure_message);
    }

    private function failed(Subscription $subscription, CarbonInterface $period, int $attempt, MoneyAmount $amount, ?Payment $payment, string $status, ?string $message, CarbonInterface $asOf): SubscriptionRenewal
    {
        $schedule = array_values(array_map('intval', (array) $this->config->get('billing-subscriptions.renewals.retry_after_days', [1, 3, 5])));
        $final = $attempt > count($schedule);

        [$renewal, $subscription] = $this->database->transaction(function () use ($subscription, $period, $attempt, $amount, $payment, $status, $message, $asOf, $schedule, $final): array {
            $renewal = $this->record($subscription, $period, $attempt, $amount, $payment, $status, $message);
            $subscription->update($final ? [
                'status' => SubscriptionStatus::Expired,
                'renewal_attempts' => $attempt,
                'next_renewal_attempt_at' => null,
                'entitlement_state' => array_merge($subscription->entitlement_state ?? [], ['active' => false]),
            ] : [
                'status' => SubscriptionStatus::PastDue,
                'renewal_attempts' => $attempt,
                'next_renewal_attempt_at' => $asOf->copy()->addDays(max(0, $schedule[$attempt - 1])),
                'past_due_since' => $subscription->past_due_since ?? $asOf,
            ]);

            return [$renewal, $subscription->refresh()];
        });

        SubscriptionRenewalFailed::dispatch($subscription, $renewal, $final);
        if ($final) {
            SubscriptionExpired::dispatch($subscription);
        }

        return $renewal;
    }

    private function record(Subscription $subscription, CarbonInterface $period, int $attempt, MoneyAmount $amount, ?Payment $payment, string $status, ?string $message): SubscriptionRenewal
    {
        return SubscriptionRenewal::query()->updateOrCreate(
            ['subscription_id' => $subscription->getKey(), 'period_ends_at' => $period, 'attempt' => $attempt],
            ['payment_id' => $payment?->getKey(), 'status' => $status, 'amount_minor' => $amount->amountMinor, 'currency' => $amount->currency, 'failure_message' => $message],
        );
    }
}
