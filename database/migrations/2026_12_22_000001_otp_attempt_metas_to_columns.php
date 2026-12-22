<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Database\SchemaHardening;

/**
 * Fixed metas become columns (team rule: a field the module knows is a column): the five keys
 * every sign-in code gets (request_ip, user_agent, delivery_status, delivery_status_updated_at,
 * provider_message_id) move from otp_attempt_metas to otp_attempts. otp_attempt_metas stays for
 * anything added later. down() puts them back as metas.
 */
return new class extends Migration
{
    private const KEYS = ['request_ip', 'user_agent', 'delivery_status', 'delivery_status_updated_at', 'provider_message_id'];

    public function up(): void
    {
        // Run again after a stop halfway: the metas not deleted yet are read once more.
        SchemaHardening::addColumns('otp_attempts', function (Blueprint $table) {
            $table->string('request_ip', 45)->nullable()->after('last_sent_at');
            $table->string('user_agent', 1000)->nullable()->after('request_ip');
            $table->string('delivery_status', 30)->nullable()->after('user_agent');
            $table->timestamp('delivery_status_updated_at')->nullable()->after('delivery_status');
            $table->string('provider_message_id', 191)->nullable()->after('delivery_status_updated_at');
        });
        // The newest value of each key (setMetaValue updated one row, but older copies may exist).
        DB::table('otp_attempt_metas')->whereIn('meta_key', self::KEYS)->orderBy('id')->chunkById(1000, function ($rows) {
            $values = [];
            foreach ($rows as $row) {
                $value = $row->meta_value;
                $values[$row->ref_parent][$row->meta_key] = match ($row->meta_key) {
                    'request_ip' => $value === null || $value === '' ? null : mb_substr($value, 0, 45),
                    'user_agent' => $value === null || $value === '' ? null : mb_substr($value, 0, 1000),
                    'delivery_status' => $value === null || $value === '' ? null : mb_substr($value, 0, 30),
                    'provider_message_id' => $value === null || $value === '' ? null : mb_substr($value, 0, 191),
                    'delivery_status_updated_at' => $value === null || $value === '' || strtotime($value) === false ? null : date('Y-m-d H:i:s', strtotime($value)),
                };
            }
            foreach ($values as $id => $columns) {
                DB::table('otp_attempts')->where('id', $id)->update($columns);
            }
        });
        DB::table('otp_attempt_metas')->whereIn('meta_key', self::KEYS)->delete();
    }

    /** Can run again after it stopped halfway: the new columns and tables go only when the JSON is complete. */
    public function down(): void
    {
        if (! Schema::hasColumn('otp_attempts', 'delivery_status')) {
            return;
        }
        $now = now();
        DB::table('otp_attempts')->orderBy('id')->chunkById(1000, function ($attempts) use ($now) {
            $rows = [];
            foreach ($attempts as $attempt) {
                foreach (self::KEYS as $key) {
                    if ($attempt->{$key} !== null) {
                        $rows[] = ['ref_parent' => $attempt->id, 'meta_key' => $key, 'meta_value' => (string) $attempt->{$key}, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now];
                    }
                }
            }
            if ($rows) {
                DB::table('otp_attempt_metas')->insertOrIgnore($rows);
            }
        });
        Schema::table('otp_attempts', fn (Blueprint $table) => $table->dropColumn(self::KEYS));
    }
};
