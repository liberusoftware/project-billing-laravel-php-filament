<?php

declare(strict_types=1);

namespace Liberu\Billing\Subscriptions\Actions;

use Liberu\Billing\Subscriptions\Models\Subscription;
use Liberu\Payment\Core\Services\GatewayAvailability;

/** Makes this engine charge the subscription's renewals: the amount, and the saved payment method to charge. */
final readonly class AttachRenewalPayment
{
    public function __construct(private GatewayAvailability $availability) {}

    public function execute(Subscription $subscription, string $provider, int $amountMinor, string $currency, string $paymentMethodReference, ?string $customerReference = null): Subscription
    {
        $currency = strtoupper($currency);
        if ($amountMinor < 1) {
            throw new \InvalidArgumentException('Renewal amount must be positive.');
        }
        if (! $this->availability->isAvailable($provider, GatewayAvailability::OFF_SESSION, $currency)) {
            throw new \InvalidArgumentException("Payment gateway [{$provider}] cannot charge saved {$currency} payment methods.");
        }

        $subscription->update([
            'payment_provider' => strtolower($provider),
            'payment_customer_reference' => $customerReference,
            'payment_method_reference' => $paymentMethodReference,
            'renewal_amount_minor' => $amountMinor,
            'renewal_currency' => $currency,
        ]);

        return $subscription->refresh();
    }
}
