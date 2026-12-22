<?php

namespace Iquesters\UserManagement\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Helpers\LoginHelper;
use Iquesters\UserManagement\Models\UserMeta;

/**
 * Ends sign-in tokens (the app's, the website's API token) not used for token_idle_days days
 * (user-management setting, 90 by default; 0: never). Runs daily by itself through Laravel's
 * scheduler. A token never used counts from when it was made. Signing in again makes a new one.
 *
 * It also ends the admin pages' full-rights tokens of older versions, whatever the setting: the
 * pages use the session now (LoginHelper).
 *
 *     php artisan user-management:prune-tokens --dry-run
 */
class PruneIdleTokens extends Command
{
    use Loggable;

    protected $signature = 'user-management:prune-tokens
        {--dry-run : Count the tokens without ending them}';

    protected $description = 'End sign-in tokens that were not used for the number of days set in token_idle_days';

    public function handle(): int
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            $this->info('There are no tokens.');

            return self::SUCCESS;
        }
        $this->endWebTokens((bool) $this->option('dry-run'));
        $days = (int) ConfProvider::from(Module::USER_MGMT)->token_idle_days;
        if ($days <= 0) {
            $this->info('Tokens are kept (token_idle_days is 0).');

            return self::SUCCESS;
        }
        $before = now()->subDays($days);
        $idle = DB::table('personal_access_tokens')->where(fn ($q) => $q->where('last_used_at', '<', $before)
            ->orWhere(fn ($q) => $q->whereNull('last_used_at')->where('created_at', '<', $before)));
        if ($this->option('dry-run')) {
            $this->info('Would end '.$idle->count()." token(s) not used for {$days} days.");

            return self::SUCCESS;
        }
        $ended = $idle->delete();
        static::logInfo('Ended sign-in tokens not used for a while', ['tokens' => $ended, 'days' => $days]);
        $this->info("Ended {$ended} token(s) not used for {$days} days.");

        return self::SUCCESS;
    }

    /** The admin pages' tokens of older versions, and their stored copies. */
    private function endWebTokens(bool $dryRun): void
    {
        $tokens = DB::table('personal_access_tokens')->where('name', LoginHelper::WEB_TOKEN);
        $metas = UserMeta::query()->whereIn('meta_key', LoginHelper::WEB_TOKEN_METAS);
        if ($dryRun) {
            $this->info('Would end '.$tokens->count().' admin page token(s) of older versions.');

            return;
        }
        $ended = $tokens->delete();
        $forgotten = $metas->delete();
        if ($ended || $forgotten) {
            static::logInfo('Ended the admin pages\' tokens of older versions', ['tokens' => $ended]);
            $this->info("Ended {$ended} admin page token(s) of older versions.");
        }
    }
}
