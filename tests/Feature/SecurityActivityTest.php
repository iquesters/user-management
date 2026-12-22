<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Models\Activity;
use Iquesters\UserManagement\Database\Seeders\UserManagementSeeder;
use Iquesters\UserManagement\Support\AccountDeletion;
use Iquesters\UserManagement\Support\AccountMerge;
use Iquesters\UserManagement\Support\EmailProof;
use Iquesters\UserManagement\Tests\Fixtures\User;
use Iquesters\UserManagement\Tests\TestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** What happens to accounts and access is in the activity log, once, without personal details. */
class SecurityActivityTest extends TestCase
{
    protected function tearDown(): void
    {
        // Whatever a test did: no name, email, mobile, password or token of anyone in the log.
        $kept = DB::table('activity_metas')->whereNotIn('meta_key', ['ip', 'device'])->pluck('meta_value')->implode("\n");
        $people = DB::table('users')->get()->flatMap(fn ($u) => [$u->name, $u->email, $u->phone, $u->password])->filter()->all();
        foreach ([...$people, 'asha@', 'new@', '9800000', 'Secret'] as $personal) {
            $this->assertStringNotContainsString((string) $personal, $kept);
        }
        foreach (DB::table('activities')->get() as $entry) {
            $this->assertTrue((int) $entry->created_by === 0 && $entry->created_by !== null || DB::table('users')->where('id', $entry->created_by)->exists(), 'created_by is a real person, or 0 for the system');
            $this->assertArrayHasKey($entry->action, ActivityLog::texts());
        }
        parent::tearDown();
    }

    /** @return array<int, string> this module's entries, oldest first */
    private function actions(): array
    {
        return Activity::query()->where('action', 'like', 'user-management.%')->orderBy('id')->pluck('action')
            ->map(fn ($a) => substr($a, strlen('user-management.')))->all();
    }

    private function details(string $action): array
    {
        return Activity::query()->where('action', 'user-management.'.$action)->latest('id')->firstOrFail()->metaValues();
    }

    public function test_a_password_set_changed_and_reset(): void
    {
        $user = $this->makeUser('user', ['password' => Hash::make('Old#Secret1')]);
        $this->actingAs($user)->putJson('/password', ['current_password' => 'Old#Secret1', 'password' => 'New#Secret1', 'password_confirmation' => 'New#Secret1'])->assertOk();
        $user->refresh()->setMeta('password_generated', '1');
        $this->actingAs($user)->putJson('/password', ['password' => 'New#Secret2', 'password_confirmation' => 'New#Secret2'])->assertOk();
        $this->assertSame(['password_changed', 'password_set'], $this->actions());

        auth()->guard('web')->logout();
        $this->postJson('/setup', ['app_name' => 'Gate', 'logo' => UploadedFile::fake()->image('logo.png')]);
        $this->postJson('/reset-password', [
            'token' => Password::createToken($user->fresh()), 'email' => $user->email, 'password' => 'New#Secret3', 'password_confirmation' => 'New#Secret3',
        ])->assertOk();
        $this->assertSame(['password_changed', 'password_set', 'password_reset'], $this->actions());
        $this->assertDatabaseHas('activities', ['action' => 'user-management.password_reset', 'user_id' => $user->id, 'record_type' => 'users', 'record_uid' => $user->uid, 'source' => 'host']);
    }

    public function test_an_admin_changes_a_person_on_the_users_screen(): void
    {
        $this->seed(UserManagementSeeder::class);
        $admin = $this->makeUser('super-admin');
        [$editor, $viewer] = [Role::findOrCreate('editor', 'web'), Role::findOrCreate('viewer', 'web')];
        $api = '/api/foundation/v1/business-entity';
        $this->actingAs($admin);

        $this->postJson("{$api}/store/user-account", ['user__name' => 'Asha Roy', 'user__email' => 'asha@example.test', 'user__password' => 'Secret#123', 'roles' => [(string) $editor->id]])->assertCreated();
        $user = User::where('email', 'asha@example.test')->firstOrFail();
        $this->assertSame(['role_given'], $this->actions());

        $this->putJson("{$api}/update/user-account/{$user->uid}", ['user__name' => 'Asha Roy', 'user__email' => 'new@example.test', 'user__password' => 'Secret#456', 'roles' => [(string) $viewer->id]])->assertOk();
        $this->assertSame(['role_given', 'password_changed', 'email_changed', 'role_given', 'role_taken'], $this->actions());
        $this->assertSame((string) $editor->id, $this->details('role_taken')['role_ids']);
        $this->assertDatabaseHas('activities', ['action' => 'user-management.role_taken', 'user_id' => $admin->id, 'role' => 'super-admin', 'record_uid' => $user->uid]);

        // Saved again without a change: nothing.
        $this->putJson("{$api}/update/user-account/{$user->uid}", ['user__name' => 'Asha Roy', 'roles' => [(string) $viewer->id]])->assertOk();
        $this->assertCount(5, $this->actions());

        $this->deleteJson("{$api}/delete/user-account/{$user->uid}")->assertOk();
        $this->assertSame('account_status_changed', $this->actions()[5]);
        $details = $this->details('account_status_changed');
        $this->assertSame(['active', 'deleted'], [$details['old.status'], $details['new.status']]);
        $this->assertCount(6, $this->actions());
    }

    public function test_the_older_users_pages(): void
    {
        $admin = $this->makeUser('super-admin');
        $user = $this->makeUser('user');
        Role::findOrCreate('editor', 'web');
        $this->actingAs($admin)->put("/admin/users/{$user->id}", ['name' => 'Asha Roy', 'email' => $user->email, 'roles' => ['user', 'editor']])->assertRedirect();
        $this->delete("/admin/users/{$user->id}")->assertRedirect();

        $this->assertSame(['role_given', 'account_status_changed'], $this->actions());
    }

    public function test_roles_and_permissions(): void
    {
        $this->actingAs($this->makeUser('super-admin'));
        $this->post('/admin/permissions', ['name' => 'see-things'])->assertRedirect();
        $permission = Permission::findByName('see-things', 'web');
        $this->put("/admin/permissions/{$permission->id}", ['name' => 'see-all'])->assertRedirect();

        $this->postJson('/admin/roles/details', ['name' => 'editor', 'permissions' => []])->assertCreated();
        $role = Role::findByName('editor', 'web');
        $save = fn () => $this->putJson("/admin/roles/{$role->id}/details", ['name' => 'writer', 'permissions' => ['see-all']])->assertOk();
        $save();
        $save(); // no change: no entry
        $changed = $this->details('role_changed');
        $this->assertSame(['name', (string) $permission->id], [$changed['changed'], $changed['permission_ids_added']]);

        $this->delete("/admin/roles/{$role->id}")->assertRedirect();
        $this->delete("/admin/permissions/{$permission->id}")->assertRedirect();
        $this->assertSame(['permission_created', 'permission_changed', 'role_created', 'role_changed', 'role_deleted', 'permission_deleted'], $this->actions());
        $this->assertDatabaseHas('activities', ['action' => 'user-management.role_deleted', 'record_type' => 'roles', 'record_uid' => (string) $role->id]);
    }

    public function test_an_email_or_mobile_added_replaced_and_removed(): void
    {
        $user = $this->makeUser('user', ['phone' => null]);
        $user->update(['phone' => '+919800000001']);
        $this->assertSame('added', $this->details('mobile_changed')['done']);
        $user->update(['phone' => '+919800000002', 'email' => 'new@example.test']);
        $this->assertSame('replaced', $this->details('mobile_changed')['done']);
        $user->update(['phone' => null]);
        $this->assertSame('removed', $this->details('mobile_changed')['done']);
        $user->update(['name' => 'Asha Roy']); // not a security event
        $this->assertSame(['mobile_changed', 'email_changed', 'mobile_changed', 'mobile_changed'], $this->actions());
    }

    public function test_merging_two_accounts_is_one_entry(): void
    {
        $keep = $this->makeUser('user', ['phone' => null]);
        $other = $this->makeUser('editor', ['email' => null, 'email_verified_at' => null, 'phone' => '+919800000001', 'phone_verified_at' => now()]);
        $this->actingAs($keep);
        AccountMerge::merge($keep, AccountMerge::offer($keep, $other, 'phone', '+919800000001'));

        $this->assertSame(['accounts_merged'], $this->actions());
        $details = $this->details('accounts_merged');
        $this->assertSame([$other->uid, (string) Role::findByName('editor', 'web')->id], [$details['other_account'], $details['role_ids_added']]);
    }

    public function test_deleting_an_account_asked_stopped_and_done(): void
    {
        $user = $this->makeUser('user');
        AccountDeletion::request($user);
        AccountDeletion::request($user); // asked again: still the first one
        AccountDeletion::cancel($user);
        AccountDeletion::cancel($user);
        AccountDeletion::request($user);
        AccountDeletion::erase($user);

        $this->assertSame(['account_deletion_asked', 'account_deletion_stopped', 'account_deletion_asked', 'account_deleted'], $this->actions());
        $this->assertDatabaseHas('activities', ['action' => 'user-management.account_deleted', 'user_id' => null, 'created_by' => 0, 'role' => 'system', 'record_uid' => $user->uid]);
    }

    public function test_a_password_stopped_because_the_email_is_now_proved(): void
    {
        $user = $this->makeUser('user', ['email_verified_at' => null]);
        EmailProof::proved($user);

        $this->assertSame(['password_stopped'], $this->actions());
        $this->assertSame('password', $this->details('password_stopped')['changed']);
    }
}
