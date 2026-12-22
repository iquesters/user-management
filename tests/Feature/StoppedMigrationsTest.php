<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Testing\StopsMigrations;
use Iquesters\UserManagement\Tests\TestCase;

/** The data conversions of 22 Dec run again after they stopped halfway: nothing lost, nothing twice. */
class StoppedMigrationsTest extends TestCase
{
    use StopsMigrations;

    public function test_sign_in_codes(): void
    {
        $migration = $this->migration('2026_12_22_000001_otp_attempt_metas_to_columns');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('otp_attempts', 'delivery_status'));
        $code = $this->oldRow('otp_attempts', []);
        foreach (['request_ip' => '10.0.0.1', 'delivery_status' => 'sent', 'user_agent' => str_repeat('x', 2000)] as $key => $value) {
            $this->oldRow('otp_attempt_metas', ['ref_parent' => $code, 'meta_key' => $key, 'meta_value' => $value]);
        }

        $this->stopAndRunAgain($migration, '/delete from `otp_attempt_metas`/');
        $row = DB::table('otp_attempts')->where('id', $code)->first();
        $this->assertSame(['10.0.0.1', 'sent', 1000], [$row->request_ip, $row->delivery_status, strlen($row->user_agent)]);
        $this->assertSame(0, DB::table('otp_attempt_metas')->where('ref_parent', $code)->count());

        $this->stopAndRunAgain($migration, '/alter table `otp_attempts` drop/', 'down');
        $this->assertSame(3, DB::table('otp_attempt_metas')->where('ref_parent', $code)->count());
        $migration->up();
    }

    public function test_terms_agreements(): void
    {
        $migration = $this->migration('2026_12_22_000002_create_user_terms_agreements_table');
        $user = $this->makeUser();
        $migration->down();
        foreach (['terms_version' => 'v1', 'terms_accepted_at' => '2026-12-01 04:30:00'] as $key => $value) {
            DB::table('user_metas')->where('ref_parent', $user->id)->where('meta_key', $key)->delete();
            $this->oldRow('user_metas', ['ref_parent' => $user->id, 'meta_key' => $key, 'meta_value' => $value]);
        }

        // Stopped with the table made and nobody in it, and once more when all are in it.
        $this->stopAndRunAgain($migration, '/insert into `user_terms_agreements`/');
        $migration->up();
        $rows = DB::table('user_terms_agreements')->where('user_id', $user->id)->get();
        $this->assertSame([['v1', '2026-12-01 04:30:00']], $rows->map(fn ($r) => [$r->version, (string) $r->accepted_at])->all());
    }

    private function migration(string $name): object
    {
        return require __DIR__."/../../database/migrations/{$name}.php";
    }
}
