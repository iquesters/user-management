<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\UserManagement\Tests\TestCase;

/** Sign-in tokens not used for token_idle_days days (90 by default) end; 0 keeps them. */
class IdleTokensTest extends TestCase
{
    public function test_tokens_not_used_for_90_days_end_and_used_ones_stay(): void
    {
        $user = $this->makeUser('user');
        $make = function (string $name, ?int $usedDaysAgo, int $madeDaysAgo) use ($user) {
            $token = $user->createToken($name)->accessToken;
            DB::table('personal_access_tokens')->where('id', $token->id)->update([
                'last_used_at' => $usedDaysAgo === null ? null : now()->subDays($usedDaysAgo),
                'created_at' => now()->subDays($madeDaysAgo),
            ]);
        };
        $make('used-yesterday', 1, 400);
        $make('used-long-ago', 100, 400);
        $make('never-used-old', null, 91);
        $make('never-used-new', null, 10);

        $this->artisan('user-management:prune-tokens', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(4, $user->tokens()->count());

        $this->artisan('user-management:prune-tokens')->expectsOutputToContain('Ended 2 token(s)')->assertSuccessful();
        $this->assertSame(['never-used-new', 'used-yesterday'], $user->tokens()->orderBy('name')->pluck('name')->all());
    }

    public function test_zero_days_keeps_every_token(): void
    {
        $user = $this->makeUser('user');
        $token = $user->createToken('old')->accessToken;
        DB::table('personal_access_tokens')->where('id', $token->id)->update(['last_used_at' => now()->subYears(3)]);
        ConfProvider::from(Module::USER_MGMT)->update(['token_idle_days' => 0]);
        ConfProvider::forget();

        $this->artisan('user-management:prune-tokens')->assertSuccessful();
        $this->assertSame(1, $user->tokens()->count());
    }
}
