<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Tests\TestCase;

/** The records of sign-in codes go after sign_in_code_keep_days days (180 by default); 0 keeps them. */
class OldSignInCodesTest extends TestCase
{
    public function test_codes_older_than_the_setting_are_deleted_with_their_metas(): void
    {
        $this->makeCode('new@example.test', 1);
        $this->makeCode('edge@example.test', 179);
        $old = $this->makeCode('old@example.test', 181);
        $old->setMetaValue('note', 'x');

        $this->artisan('user-management:prune-codes', ['--dry-run' => true])->expectsOutputToContain('Would delete 1 ')->assertSuccessful();
        $this->assertSame(3, OtpAttempt::query()->count());

        $this->artisan('user-management:prune-codes')->expectsOutputToContain('Deleted 1 ')->assertSuccessful();
        $this->assertSame(['edge@example.test', 'new@example.test'], OtpAttempt::query()->orderBy('identifier_value')->pluck('identifier_value')->all());
        $this->assertSame(0, DB::table('otp_attempt_metas')->count());
    }

    public function test_zero_days_keeps_every_code(): void
    {
        $this->makeCode('old@example.test', 2000);
        ConfProvider::from(Module::USER_MGMT)->update(['sign_in_code_keep_days' => 0]);
        ConfProvider::forget();

        $this->artisan('user-management:prune-codes')->assertSuccessful();
        $this->assertSame(1, OtpAttempt::query()->count());
    }

    private function makeCode(string $email, int $daysAgo): OtpAttempt
    {
        $code = OtpAttempt::query()->create([
            'identifier_type' => 'email', 'identifier_value' => $email, 'delivery_channel' => 'email',
            'code_hash' => 'x', 'expires_at' => now(), 'max_attempts' => 5,
        ]);
        OtpAttempt::query()->whereKey($code->id)->update(['created_at' => now()->subDays($daysAgo)]);

        return $code;
    }
}
