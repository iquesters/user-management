<?php

namespace Iquesters\UserManagement\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Models\OtpAttempt;

/**
 * Deletes the records of sign-in codes older than sign_in_code_keep_days days (user-management
 * setting, 180 by default; 0: never): the email or mobile, IP address and device of each code
 * sent. The codes themselves stop working after minutes. Runs daily through Laravel's scheduler.
 *
 *     php artisan user-management:prune-codes --dry-run
 */
class PruneSignInCodes extends Command
{
    use Loggable;

    protected $signature = 'user-management:prune-codes
        {--dry-run : Count the codes without deleting them}';

    protected $description = 'Delete the records of sign-in codes older than the number of days set in sign_in_code_keep_days';

    public function handle(): int
    {
        $days = (int) ConfProvider::from(Module::USER_MGMT)->sign_in_code_keep_days;
        if ($days <= 0 || ! Schema::hasTable('otp_attempts')) {
            $this->info('Sign-in codes are kept.');

            return self::SUCCESS;
        }
        $old = OtpAttempt::query()->where('created_at', '<', now()->subDays($days));
        if ($this->option('dry-run')) {
            $this->info('Would delete '.$old->count()." sign-in code(s) older than {$days} days.");

            return self::SUCCESS;
        }
        // In parts, so signing in never waits for it; their metas go with them (foreign key).
        $deleted = 0;
        do {
            $deleted += $part = (clone $old)->limit(1000)->delete();
        } while ($part === 1000);
        static::logInfo('Deleted old sign-in codes', ['codes' => $deleted, 'days' => $days]);
        $this->info("Deleted {$deleted} sign-in code(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
