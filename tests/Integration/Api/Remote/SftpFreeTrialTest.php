<?php

namespace App\Tests\Integration\Api\Remote;

use App\Enums\SubuserPermission;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Tests\Integration\IntegrationTestCase;
use Illuminate\Testing\TestResponse;

/**
 * LoomNode's year-round free trial: over SFTP a server running only on free sats is
 * download-only (connect, list, read), not switched off. A server that isn't marked gets the
 * permissions it always did.
 */
class SftpFreeTrialTest extends IntegrationTestCase
{
    private const DOWNLOAD_ONLY = ['file.sftp', 'file.read', 'file.read-content'];

    private function auth(User $user, Server $server): TestResponse
    {
        $node = $server->node;

        return $this->withHeader('Authorization', 'Bearer ' . $node->daemon_token_id . '.' . $node->daemon_token)->postJson('/api/remote/sftp/auth', [
            'username' => $user->username . '.' . $server->uuid_short,
            'password' => 'foobar',
        ]);
    }

    private function account(array $permissions = [], bool $free = false): array
    {
        [$user, $server] = $this->generateTestAccount($permissions);
        $user->update(['password' => password_hash('foobar', PASSWORD_DEFAULT)]);
        if ($free) {
            $server->free_trial = true;
            $server->save();
        }

        return [$user, $server->fresh()];
    }

    public function test_an_owner_on_a_free_server_gets_download_only_not_everything(): void
    {
        [$user, $server] = $this->account(free: true);

        $this->auth($user, $server)
            ->assertOk()
            ->assertJsonPath('server', $server->uuid)
            ->assertJsonPath('permissions', self::DOWNLOAD_ONLY);
    }

    public function test_an_owner_on_a_paid_server_still_gets_everything(): void
    {
        [$user, $server] = $this->account();

        $this->auth($user, $server)->assertOk()->assertJsonPath('permissions', ['*']);
    }

    public function test_clearing_the_mark_gives_everything_back_at_the_next_login(): void
    {
        [$user, $server] = $this->account(free: true);

        $this->auth($user, $server)->assertOk()->assertJsonPath('permissions', self::DOWNLOAD_ONLY);

        $server->free_trial = false;
        $server->save();

        $this->auth($user, $server)->assertOk()->assertJsonPath('permissions', ['*']);
    }

    public function test_a_subuser_keeps_only_the_read_permissions_it_holds(): void
    {
        [$user, $server] = $this->account([
            SubuserPermission::FileSftp, SubuserPermission::FileRead, SubuserPermission::FileCreate,
            SubuserPermission::FileUpdate, SubuserPermission::FileDelete, SubuserPermission::ControlConsole,
        ], free: true);

        $this->auth($user, $server)->assertOk()->assertJsonPath('permissions', ['file.sftp', 'file.read']);
    }

    public function test_a_subuser_without_sftp_permission_is_still_refused_on_a_free_server(): void
    {
        [$user, $server] = $this->account([SubuserPermission::FileRead], free: true);

        $this->auth($user, $server)->assertForbidden();
    }

    public function test_a_root_admin_is_not_held_to_it(): void
    {
        [$user, $server] = $this->account(free: true);
        $admin = User::factory()->create(['password' => password_hash('foobar', PASSWORD_DEFAULT)]);
        $admin->assignRole(Role::getRootAdmin());

        $this->auth($admin, $server)->assertOk();
        $permissions = $this->auth($admin, $server)->json('permissions');
        $this->assertContains('*', $permissions);
    }
}
