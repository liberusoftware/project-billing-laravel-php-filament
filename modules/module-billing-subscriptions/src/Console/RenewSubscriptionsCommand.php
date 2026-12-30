<?php

declare(strict_types=1);

namespace Liberu\Billing\Subscriptions\Console;

use Illuminate\Console\Command;
use Liberu\Billing\Subscriptions\Actions\ProcessDueRenewals;
use Liberu\Billing\Subscriptions\Actions\SendRenewalReminders;

final class RenewSubscriptionsCommand extends Command
{
    protected $signature = 'billing-subscriptions:renew';

    protected $description = 'Send renewal reminders and charge due subscription renewals through Payment Core.';

    public function handle(SendRenewalReminders $reminders, ProcessDueRenewals $renewals): int
    {
        $reminded = $reminders->execute();
        $counts = $renewals->execute();

        $this->info("Reminders sent: {$reminded}");
        foreach ($counts as $status => $count) {
            $this->info("Renewals {$status}: {$count}");
        }

        return self::SUCCESS;
    }
}
