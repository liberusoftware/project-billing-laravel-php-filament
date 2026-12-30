<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('billing_subscriptions', function (Blueprint $table): void {
            // Set only for subscriptions this engine charges through Payment Core.
            $table->string('payment_provider', 32)->nullable()->after('auto_renew');
            $table->string('payment_customer_reference')->nullable()->after('payment_provider');
            $table->string('payment_method_reference')->nullable()->after('payment_customer_reference');
            $table->unsignedBigInteger('renewal_amount_minor')->nullable()->after('payment_method_reference');
            $table->char('renewal_currency', 3)->nullable()->after('renewal_amount_minor');
            $table->unsignedSmallInteger('renewal_attempts')->default(0)->after('renewal_currency');
            $table->timestamp('next_renewal_attempt_at')->nullable()->index()->after('renewal_attempts');
            $table->timestamp('past_due_since')->nullable()->after('next_renewal_attempt_at');
            $table->timestamp('renewal_reminded_for')->nullable()->after('past_due_since');
        });

        Schema::create('billing_subscription_renewals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('subscription_id')->index();
            $table->timestamp('period_ends_at');
            $table->unsignedSmallInteger('attempt');
            $table->unsignedBigInteger('payment_id')->nullable()->index();
            $table->string('status', 24);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->text('failure_message')->nullable();
            $table->timestamps();
            $table->unique(['subscription_id', 'period_ends_at', 'attempt'], 'billing_subscription_renewals_attempt_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_subscription_renewals');
        Schema::table('billing_subscriptions', function (Blueprint $table): void {
            $table->dropIndex(['next_renewal_attempt_at']);
            $table->dropColumn(['payment_provider', 'payment_customer_reference', 'payment_method_reference', 'renewal_amount_minor', 'renewal_currency', 'renewal_attempts', 'next_renewal_attempt_at', 'past_due_since', 'renewal_reminded_for']);
        });
    }
};
