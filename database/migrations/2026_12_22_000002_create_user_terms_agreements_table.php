<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every agreement to the Terms and Privacy policy, not only the last (the user metas
 * terms_version / terms_accepted_at keep only the latest): one row each time someone agrees,
 * with the version and when. Existing agreements are copied from the metas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_terms_agreements')) {
            Schema::create('user_terms_agreements', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('version', 64);
                $table->timestamp('accepted_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'accepted_at']);
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }

        $now = now();
        $versions = DB::table('user_metas')->where('meta_key', 'terms_version')->whereNotNull('meta_value')->where('meta_value', '!=', '')
            ->whereIn('ref_parent', DB::table('users')->select('id'))
            // Again after a stop halfway: only who isn't in it yet.
            ->whereNotIn('ref_parent', DB::table('user_terms_agreements')->select('user_id'))->get(['ref_parent', 'meta_value', 'updated_at']);
        $times = DB::table('user_metas')->where('meta_key', 'terms_accepted_at')->pluck('meta_value', 'ref_parent');
        foreach ($versions->chunk(500) as $chunk) {
            DB::table('user_terms_agreements')->insert($chunk->map(function ($row) use ($times, $now) {
                $at = $times[$row->ref_parent] ?? null;
                $at = $at !== null && strtotime($at) !== false ? date('Y-m-d H:i:s', strtotime($at)) : $row->updated_at;

                return ['user_id' => $row->ref_parent, 'version' => mb_substr($row->meta_value, 0, 64), 'accepted_at' => $at, 'created_at' => $now, 'updated_at' => $now];
            })->values()->all());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_terms_agreements');
    }
};
