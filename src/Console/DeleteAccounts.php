<?php

namespace Iquesters\UserManagement\Console;

use Iquesters\Foundation\Support\Deploying;
use Illuminate\Console\Command;
use Iquesters\UserManagement\Support\AccountDeletion;

/**
 * Deletes the accounts whose wait is over (Support\AccountDeletion::erase): runs daily by
 * itself through Laravel's scheduler (the server's cron runs `php artisan schedule:run`
 * every minute). By hand:
 *
 *     php artisan user-management:delete-accounts --dry-run
 *     php artisan user-management:delete-accounts
 *
 * An account with something unsettled (e.g. a payment being checked) waits for the next run.
 */
class DeleteAccounts extends Command
{
    protected $signature = 'user-management:delete-accounts
        {--dry-run : List the accounts without deleting them}';

    protected $description = 'Delete the accounts whose waiting period is over (their details blanked, the records kept as "Deleted user")';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = Deploying::work('accounts being deleted', fn () => AccountDeletion::deleteDue($dryRun));

        foreach ($result['waiting'] as $userId => $blockers) {
            $this->warn("User {$userId} waits: ".implode(' ', $blockers));
        }
        foreach ($result['failed'] as $userId => $error) {
            $this->error("User {$userId} could not be deleted: {$error}");
        }
        $count = count($result['deleted']);
        $this->info(($dryRun ? 'Would delete' : 'Deleted').' '.$count.' account'.($count === 1 ? '' : 's').($count ? ': '.implode(', ', $result['deleted']) : '').'.');

        // A failure doesn't stop the others; it still shows (and is tried again next run).
        return $result['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
