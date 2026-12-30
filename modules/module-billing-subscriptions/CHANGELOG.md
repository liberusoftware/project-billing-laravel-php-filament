# Changelog

## 0.2.0

- Renewal charging through Payment Core. `AttachRenewalPayment` records a subscription's renewal amount and saved payment method. It accepts only a gateway that is installed, enabled, configured and able to charge saved payment methods in that currency.
- `ChargeRenewal`, run hourly by `billing-subscriptions:renew`, charges each due renewal off session. Every attempt has its own idempotency key, so a call that got no answer is retried with the same key and never charges twice, and a payment still processing is read back from the ledger.
- A paid renewal extends the period through `RenewSubscription`. A declined one moves the subscription to the new `past_due` status, with entitlements kept, and is retried after `billing-subscriptions.renewals.retry_after_days` ([1, 3, 5]). One more failure than there are retries expires the subscription and switches its entitlements off.
- Each attempt is recorded in `billing_subscription_renewals`. `SubscriptionRenewalFailed`, with `final`, and `SubscriptionRenewalUpcoming`, sent `reminder_days` before a period ends, let an application tell the customer.
- A renewal waiting on a processing payment completes as soon as Payment Core dispatches `PaymentSucceeded` or `PaymentFailed`.
- Subscriptions with no `payment_provider`, which is every existing one, are never charged and behave as before.
- Requires `liberusoftware/payment-core` ^2.1.1.

## Unreleased

- Dispatch subscription lifecycle events only after the surrounding database transaction commits.
- Preserve configurable subscription period lengths during activation and renewal.
- Add customer and status filters to subscription listings.
- Add an idempotent expiry action for due non-renewing subscriptions and expose it through API, Filament, and Livewire.

## 0.1.0

- Add the independent Billing Subscriptions lifecycle boundary.
- Emit domain events for plan changes, pauses, resumes, cancellations, renewals,
  activation, and entitlement updates.
- Preserve the legacy subscription ID-protection value through the domain,
  migration, and API resource boundaries.
