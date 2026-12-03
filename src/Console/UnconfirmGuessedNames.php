<?php

namespace Iquesters\UserManagement\Console;

use Illuminate\Console\Command;
use Iquesters\Foundation\Support\PersonName;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\UserManagement\Models\UserMeta;
use Iquesters\UserManagement\Support\NameConfirmation;

/**
 * Once after updating to 2.5.1: accounts made by sign-in code without a name
 * (user-management 2.5.0) were wrongly marked as having confirmed the name
 * guessed from their email or phone, so forms prefilled "Pritam" for
 * pritam@…. This takes that mark off where the name is still exactly the
 * guess; a name the person changed is left alone.
 *
 *     php artisan user-management:unconfirm-guessed-names --dry-run
 *     php artisan user-management:unconfirm-guessed-names
 *
 * Someone who really did type exactly the guess (e.g. "Pritam") is included;
 * forms then ask for their name once more, and saving it in Settings marks it
 * theirs again. Nothing is deleted: the mark is set to 0.
 */
class UnconfirmGuessedNames extends Command
{
    protected $signature = 'user-management:unconfirm-guessed-names
        {--dry-run : List the accounts without changing them}';

    protected $description = 'Take the "name confirmed" mark off accounts whose name is still the guess from their email or phone';

    public function handle(): int
    {
        $userClass = UserModel::name();
        $marks = UserMeta::query()->where('meta_key', NameConfirmation::META)->where('meta_value', '1')->get();
        $users = $userClass::query()->whereIn('id', $marks->pluck('ref_parent'))->get()->keyBy('id');

        $guessed = $marks->filter(function (UserMeta $mark) use ($users) {
            $user = $users->get($mark->ref_parent);

            return $user && PersonName::isGuessed((string) $user->name, (string) ($user->email ?? ''), (string) ($user->phone ?? ''));
        });

        $this->table(['User id', 'Name', 'Email', 'Phone'], $guessed->map(fn (UserMeta $mark) => [
            $mark->ref_parent,
            $users[$mark->ref_parent]->name,
            $users[$mark->ref_parent]->email,
            $users[$mark->ref_parent]->phone ?? '',
        ])->all());

        if ($this->option('dry-run')) {
            $this->info($guessed->count().' of '.$marks->count().' confirmed names are still the guess; nothing changed (dry run).');

            return self::SUCCESS;
        }

        UserMeta::query()->whereIn('id', $guessed->pluck('id'))->update(['meta_value' => '0']);
        $this->info($guessed->count().' of '.$marks->count().' confirmed names were still the guess: no longer prefilled.');

        return self::SUCCESS;
    }
}
