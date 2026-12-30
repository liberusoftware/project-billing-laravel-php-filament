<?php

declare(strict_types=1);

return [
    'renewals' => [
        // Days to wait after each failed renewal charge. One more failure than there are entries
        // ends the subscription: [1, 3, 5] makes four attempts over nine days.
        'retry_after_days' => [1, 3, 5],

        // SubscriptionRenewalUpcoming is dispatched this many days before a period ends.
        'reminder_days' => (int) env('BILLING_SUBSCRIPTION_REMINDER_DAYS', 3),

        // Run billing-subscriptions:renew hourly from the scheduler.
        'schedule' => (bool) env('BILLING_SUBSCRIPTION_RENEWALS_SCHEDULE', true),
    ],
];
