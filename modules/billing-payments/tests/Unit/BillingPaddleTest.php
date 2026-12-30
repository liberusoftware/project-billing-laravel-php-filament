<?php

use Liberu\Billing\Payments\Contracts\GatewayDriver;
use Liberu\Billing\Payments\Models\Payment;
use Liberu\Billing\Payments\Services\GatewayManager;
use Liberu\Payment\Contracts\Contracts\MerchantWebhookVerifierContract;
use Liberu\Payment\Contracts\Contracts\PaymentCaptureAndRefundContract;
use Liberu\Payment\Contracts\Contracts\PaymentIntentServiceContract;
use Liberu\Payment\Contracts\DTOs\MerchantAccountContextDto;
use Liberu\Payment\Paddle\PaddlePaymentAdapter;

it('offers no payment capability through the shared Paddle adapter', function (): void {
    $adapter = app(PaddlePaymentAdapter::class);
    $descriptor = $adapter->descriptor();

    expect($adapter->providerKey())->toBe('paddle')
        ->and($descriptor->supportedMethods)->toBe([])
        ->and($descriptor->supportedCurrencies)->toBe([])
        ->and($adapter)->not->toBeInstanceOf(PaymentIntentServiceContract::class)
        ->and($adapter)->not->toBeInstanceOf(PaymentCaptureAndRefundContract::class)
        ->and($adapter)->not->toBeInstanceOf(MerchantWebhookVerifierContract::class);
});

it('never reports a healthy Paddle connection, even with credentials', function (): void {
    $adapter = app(PaddlePaymentAdapter::class);

    $configured = $adapter->testConnection(new MerchantAccountContextDto('team-1', 'paddle', ['token' => 'pdl_test']));
    $empty = $adapter->testConnection(new MerchantAccountContextDto('team-1', 'paddle', []));

    expect($configured->healthy)->toBeFalse()
        ->and($configured->message)->toBe(PaddlePaymentAdapter::UNAVAILABLE)
        ->and($empty->healthy)->toBeFalse();
});

it('resolves the Paddle gateway without case-sensitive aliases', function (): void {
    $manager = new GatewayManager();
    $driver = new class() implements GatewayDriver
    {
        public function capture(Payment $payment): array
        {
            return [];
        }

        public function refund(Payment $payment, int $amountMinor): array
        {
            return [];
        }
    };
    $manager->register(' Paddle ', $driver);

    expect($manager->driver('PADDLE'))->toBe($driver);
});
