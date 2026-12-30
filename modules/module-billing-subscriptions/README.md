# Liberu Billing Subscriptions

Provider-neutral subscription lifecycle for activation, renewal, trials,
plan changes, pause, cancellation, and entitlement state.

The package owns the billing_subscriptions table and never depends on
application classes or a provider SDK. Presentation adapters consume its
actions, queries, policies, and events.

## Renewal charging

The engine owns recurring billing: when to charge, retries, reminders and the
subscription lifecycle. Payment Core executes each charge through the gateway's
adapter.

```php
app(AttachRenewalPayment::class)->execute($subscription, 'stripe', 1500, 'GBP', $paymentMethodId, $stripeCustomerId);
```

From then on, `billing-subscriptions:renew`, which the module schedules hourly, does the following:

1. Dispatches `SubscriptionRenewalUpcoming` once per period, `reminder_days` (3) before it ends.
2. Charges each due renewal off session, with the idempotency key
   `subscription-{id}-renewal-{period end}-attempt-{n}`, and records the attempt in
   `billing_subscription_renewals`.
3. Handles the result:

| Charge result | What happens |
| --- | --- |
| Paid | The period is extended (`SubscriptionRenewed`), and the attempt count and past-due state reset |
| Declined, or needs the customer to authenticate | `past_due`; retried after 1, 3 and 5 days (`retry_after_days`); `SubscriptionRenewalFailed` |
| The last retry fails | `expired`, entitlements off; `SubscriptionRenewalFailed` with `final: true`, then `SubscriptionExpired` |
| No answer, or still processing | Not counted. The next run reads the same key back from Payment Core's ledger, and `PaymentSucceeded` or `PaymentFailed` completes it at once |

Entitlements stay on while a subscription is `past_due`. An application that
wants a shorter grace period can act on `SubscriptionRenewalFailed`.

Subscriptions without a `payment_provider` are never charged by the engine.

Set `BILLING_SUBSCRIPTION_RENEWALS_SCHEDULE=false` to run the command yourself
instead of scheduling it.
