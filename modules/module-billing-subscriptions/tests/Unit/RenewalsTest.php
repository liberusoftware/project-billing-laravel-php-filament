<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Liberu\Billing\Subscriptions\Actions\ActivateSubscription;
use Liberu\Billing\Subscriptions\Actions\AttachRenewalPayment;
use Liberu\Billing\Subscriptions\Actions\ChargeRenewal;
use Liberu\Billing\Subscriptions\Actions\ProcessDueRenewals;
use Liberu\Billing\Subscriptions\Actions\SendRenewalReminders;
use Liberu\Billing\Subscriptions\Enums\SubscriptionStatus;
use Liberu\Billing\Subscriptions\Events\SubscriptionExpired;
use Liberu\Billing\Subscriptions\Events\SubscriptionRenewalFailed;
use Liberu\Billing\Subscriptions\Events\SubscriptionRenewalUpcoming;
use Liberu\Billing\Subscriptions\Events\SubscriptionRenewed;
use Liberu\Billing\Subscriptions\Models\Subscription;
use Liberu\Billing\Subscriptions\Models\SubscriptionRenewal;
use Liberu\Payment\Contracts\DTOs\MerchantWebhookEventDto;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\Enums\PaymentLifecycleState as S;
use Liberu\Payment\Core\Events\PaymentSucceeded;
use Liberu\Payment\Core\Models\Payment;
use Liberu\Payment\Core\Services\PaymentService;
use Liberu\Payment\Core\Support\ChargeRequest;
use Liberu\Payment\Core\Tests\Support\PaymentCoreTestKit;

require_once __DIR__.'/../../../payment-core/tests/Feature/Support/PaymentCoreTestKit.php';

uses(RefreshDatabase::class);

function chargedSubscription(array $overrides = []): Subscription
{
    $subscription = app(ActivateSubscription::class)->execute(array_merge([
        'team_id' => 10,
        'period_days' => 30,
        'current_period_ends_at' => now()->subMinute(),
    ], $overrides));

    return app(AttachRenewalPayment::class)->execute($subscription, 'fake', 1500, 'gbp', 'pm_saved', 'cus_1');
}

function renewDue(): array
{
    return app(ProcessDueRenewals::class)->execute();
}

beforeEach(function () {
    $this->gateway = PaymentCoreTestKit::ready();
});

it('charges a gateway only when it can charge saved payment methods in the currency', function () {
    $subscription = app(ActivateSubscription::class)->execute(['team_id' => 10]);
    $attach = app(AttachRenewalPayment::class);

    expect(fn () => $attach->execute($subscription, 'fake', 0, 'GBP', 'pm'))->toThrow(InvalidArgumentException::class, 'Renewal amount must be positive.')
        ->and(fn () => $attach->execute($subscription, 'fake', 100, 'EUR', 'pm'))->toThrow(InvalidArgumentException::class, 'cannot charge saved EUR payment methods')
        ->and(fn () => $attach->execute($subscription, 'nobody', 100, 'GBP', 'pm'))->toThrow(InvalidArgumentException::class);

    PaymentCoreTestKit::configure(enabled: false);
    expect(fn () => $attach->execute($subscription, 'fake', 100, 'GBP', 'pm'))->toThrow(InvalidArgumentException::class);
});

it('leaves subscriptions it does not charge alone', function () {
    $subscription = app(ActivateSubscription::class)->execute(['team_id' => 10, 'current_period_ends_at' => now()->subDay()]);

    expect($subscription->chargesRenewals())->toBeFalse()
        ->and(app(ChargeRenewal::class)->execute($subscription))->toBeNull()
        ->and(renewDue())->toBe(['succeeded' => 0, 'failed' => 0, 'requires_action' => 0, 'pending' => 0])
        ->and($this->gateway->calls)->toBe([]);
});

it('charges a due renewal off session, once, and extends the period', function () {
    Event::fake([SubscriptionRenewed::class]);
    $subscription = chargedSubscription();
    $period = $subscription->current_period_ends_at;

    expect(renewDue()['succeeded'])->toBe(1)
        ->and(renewDue()['succeeded'])->toBe(0);

    $command = collect($this->gateway->calls)->firstWhere(0, 'createIntent')[1];
    $renewal = SubscriptionRenewal::query()->sole();
    $subscription->refresh();
    expect($command->offSession)->toBeTrue()
        ->and($command->paymentMethodToken)->toBe('pm_saved')
        ->and($command->customerReference)->toBe('cus_1')
        ->and($command->amount->amountMinor)->toBe(1500)
        ->and($command->idempotencyKey)->toBe('subscription-'.$subscription->id.'-renewal-'.$period->format('YmdHis').'-attempt-1')
        ->and($renewal->status)->toBe(SubscriptionRenewal::SUCCEEDED)
        ->and($renewal->subscription->is($subscription))->toBeTrue()
        ->and(Payment::query()->find($renewal->payment_id)->payable_type)->toBe(ChargeRenewal::PAYABLE_TYPE)
        ->and($subscription->current_period_ends_at->equalTo($period->copy()->addDays(30)))->toBeTrue()
        ->and($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->renewals)->toHaveCount(1);
    Event::assertDispatchedTimes(SubscriptionRenewed::class, 1);
});

it('retries a declined renewal on the schedule, then ends the subscription', function () {
    Event::fake([SubscriptionRenewalFailed::class, SubscriptionExpired::class]);
    config(['billing-subscriptions.renewals.retry_after_days' => [1, 3]]);
    $this->gateway->intentState = S::Failed;
    $subscription = chargedSubscription();

    renewDue();
    $subscription->refresh();
    expect($subscription->status)->toBe(SubscriptionStatus::PastDue)
        ->and($subscription->renewal_attempts)->toBe(1)
        ->and($subscription->entitlement_state['active'] ?? true)->toBeTrue()
        ->and($subscription->next_renewal_attempt_at->equalTo(now()->addDay()->startOfSecond()) || $subscription->next_renewal_attempt_at->gt(now()))->toBeTrue()
        ->and(renewDue()['failed'])->toBe(0);

    $this->travel(1)->days();
    renewDue();
    $this->travel(3)->days();
    renewDue();

    $subscription->refresh();
    expect($subscription->status)->toBe(SubscriptionStatus::Expired)
        ->and($subscription->entitlement_state['active'])->toBeFalse()
        ->and($subscription->renewal_attempts)->toBe(3)
        ->and($subscription->renewals()->pluck('attempt')->all())->toBe([1, 2, 3])
        ->and(collect($this->gateway->calls)->where(0, 'createIntent')->map(fn ($call) => $call[1]->idempotencyKey)->unique())->toHaveCount(3);
    Event::assertDispatchedTimes(SubscriptionRenewalFailed::class, 3);
    Event::assertDispatched(SubscriptionRenewalFailed::class, fn ($event) => $event->final && $event->renewal->attempt === 3);
    Event::assertDispatchedTimes(SubscriptionExpired::class, 1);
});

it('recovers from past due when a retry succeeds', function () {
    $this->gateway->intentState = S::Failed;
    $subscription = chargedSubscription();
    renewDue();

    $this->gateway->intentState = S::Captured;
    $this->travel(1)->days();
    expect(renewDue()['succeeded'])->toBe(1);

    $subscription->refresh();
    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->renewal_attempts)->toBe(0)
        ->and($subscription->past_due_since)->toBeNull()
        ->and($subscription->next_renewal_attempt_at)->toBeNull();
});

it('counts a renewal the customer must authenticate as a failed attempt', function () {
    $this->gateway->intentState = S::RequiresCustomerAction;
    chargedSubscription();

    expect(renewDue()['requires_action'])->toBe(1)
        ->and(SubscriptionRenewal::query()->sole()->failure_message)->toBe('The customer must authenticate this payment.');
});

it('asks again with the same key when the provider did not answer', function () {
    $this->gateway->throw = new RuntimeException('Timed out');
    $subscription = chargedSubscription();

    expect(renewDue()['pending'])->toBe(1);
    $subscription->refresh();
    expect($subscription->renewal_attempts)->toBe(0)
        ->and($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and(renewDue()['pending'])->toBe(0);

    $this->gateway->throw = null;
    $this->travel(61)->minutes();
    expect(renewDue()['succeeded'])->toBe(1);

    $keys = collect($this->gateway->calls)->where(0, 'createIntent')->map(fn ($call) => $call[1]->idempotencyKey);
    expect($keys->unique())->toHaveCount(1)
        ->and(SubscriptionRenewal::query()->sole()->status)->toBe(SubscriptionRenewal::SUCCEEDED);
});

it('completes a processing renewal as soon as Payment Core learns it succeeded', function () {
    $this->gateway->intentState = S::Processing;
    $subscription = chargedSubscription();
    $period = $subscription->current_period_ends_at;
    expect(renewDue()['pending'])->toBe(1);

    $payment = Payment::query()->sole();
    app(PaymentService::class)->applyProviderEvent(new MerchantWebhookEventDto('fake', 'evt_1', 'payment.captured', $payment->provider_intent_id, S::Captured, new MoneyAmount(1500, 'GBP')));

    expect($subscription->refresh()->current_period_ends_at->equalTo($period->copy()->addDays(30)))->toBeTrue()
        ->and(SubscriptionRenewal::query()->sole()->status)->toBe(SubscriptionRenewal::SUCCEEDED)
        ->and(collect($this->gateway->calls)->where(0, 'createIntent'))->toHaveCount(1);
});

it('ignores payments that are not renewals, and renewals of removed subscriptions', function () {
    $order = app(PaymentService::class)->charge(new ChargeRequest('fake', new MoneyAmount(500, 'GBP'), 'order-1', 'order', '1'));
    $orphan = Payment::query()->create($order->replicate()->forceFill(['payable_type' => ChargeRenewal::PAYABLE_TYPE, 'payable_id' => '999999', 'idempotency_key' => 'orphan'])->getAttributes());
    SubscriptionRenewal::query()->create(['subscription_id' => 999999, 'period_ends_at' => now(), 'attempt' => 1, 'payment_id' => $orphan->id, 'status' => SubscriptionRenewal::PENDING, 'amount_minor' => 500, 'currency' => 'GBP']);

    event(new PaymentSucceeded($order));
    event(new PaymentSucceeded($orphan));

    expect(SubscriptionRenewal::query()->count())->toBe(1)
        ->and(collect($this->gateway->calls)->where(0, 'createIntent'))->toHaveCount(1);
});

it('counts a gateway that can no longer charge as a failed attempt', function () {
    chargedSubscription();
    PaymentCoreTestKit::configure(enabled: false);

    expect(renewDue()['failed'])->toBe(1)
        ->and(SubscriptionRenewal::query()->sole()->failure_message)->toContain('disabled')
        ->and(SubscriptionRenewal::query()->sole()->payment_id)->toBeNull();
});

it('announces each upcoming renewal once', function () {
    Event::fake([SubscriptionRenewalUpcoming::class]);
    config(['billing-subscriptions.renewals.reminder_days' => 3]);
    $soon = chargedSubscription(['current_period_ends_at' => now()->addDays(2)]);
    chargedSubscription(['current_period_ends_at' => now()->addDays(10)]);
    app(ActivateSubscription::class)->execute(['team_id' => 10, 'current_period_ends_at' => now()->addDay()]);

    expect(app(SendRenewalReminders::class)->execute())->toBe(1)
        ->and(app(SendRenewalReminders::class)->execute())->toBe(0);
    Event::assertDispatched(SubscriptionRenewalUpcoming::class, fn ($event) => $event->subscription->is($soon));
});

it('runs reminders and renewals hourly from the scheduler', function () {
    chargedSubscription();
    chargedSubscription(['current_period_ends_at' => now()->addDay()]);

    $this->artisan('billing-subscriptions:renew')
        ->expectsOutput('Reminders sent: 1')
        ->expectsOutput('Renewals succeeded: 1')
        ->assertSuccessful();

    $scheduled = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'billing-subscriptions:renew'));
    expect($scheduled)->not->toBeNull()
        ->and($scheduled->expression)->toBe('0 * * * *');
});
