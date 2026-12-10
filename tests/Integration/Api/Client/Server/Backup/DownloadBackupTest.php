<?php

namespace App\Tests\Integration\Api\Client\Server\Backup;

use App\Enums\SubuserPermission;
use App\Events\ActivityLogged;
use App\Models\Backup;
use App\Models\BackupHost;
use App\Models\Role;
use App\Models\Server;
use App\Services\Backups\DownloadLinkService;
use App\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Mockery\MockInterface;

/**
 * LoomNode: a backup download link points at the backup store's LAN address. Customers can't
 * reach it, and the link would show them that address, so only admins are given one. The
 * Backups page has hidden its button from customers since 2026-10-11; these cover the API
 * call behind it (2026-12-10).
 */
class DownloadBackupTest extends ClientApiIntegrationTestCase
{
    private MockInterface $links;

    protected function setUp(): void
    {
        parent::setUp();

        $this->links = $this->mock(DownloadLinkService::class);
    }

    public function test_the_owner_is_not_given_a_download_link(): void
    {
        Event::fake([ActivityLogged::class]);

        [$user, $server] = $this->generateTestAccount();
        $backup = $this->backupFor($server);

        $this->links->expects('handle')->never();

        $this->actingAs($user)->getJson($this->link($server, "/backups/$backup->uuid/download"))
            ->assertForbidden()
            ->assertJsonPath('errors.0.detail', "Backups can't be downloaded. Restore a backup in the game panel, or copy your files over SFTP.");

        // A refused request is not recorded as a download.
        Event::assertNotDispatched(ActivityLogged::class, fn (ActivityLogged $event) => $event->is('server:backup.download'));
    }

    public function test_a_subuser_with_the_download_permission_is_not_given_one_either(): void
    {
        [$user, $server] = $this->generateTestAccount([SubuserPermission::BackupDownload]);
        $backup = $this->backupFor($server);

        $this->links->expects('handle')->never();

        $this->actingAs($user)->getJson($this->link($server, "/backups/$backup->uuid/download"))->assertForbidden();
    }

    public function test_a_subuser_without_the_permission_gets_the_plain_refusal(): void
    {
        [$user, $server] = $this->generateTestAccount([SubuserPermission::BackupRead]);
        $backup = $this->backupFor($server);

        $this->links->expects('handle')->never();

        $response = $this->actingAs($user)->getJson($this->link($server, "/backups/$backup->uuid/download"))->assertForbidden();
        $this->assertStringNotContainsString('SFTP', $response->getContent());
    }

    public function test_an_admin_is_given_the_link(): void
    {
        Event::fake([ActivityLogged::class]);

        [$user, $server] = $this->generateTestAccount();
        $user->syncRoles(Role::getRootAdmin());
        $backup = $this->backupFor($server);

        $this->links->expects('handle')->once()->andReturn('http://store.test/pelican/a/b.tar.gz?signed');

        $this->actingAs($user)->getJson($this->link($server, "/backups/$backup->uuid/download"))
            ->assertOk()
            ->assertJsonPath('object', 'signed_url')
            ->assertJsonPath('attributes.url', 'http://store.test/pelican/a/b.tar.gz?signed');

        Event::assertDispatched(ActivityLogged::class, fn (ActivityLogged $event) => $event->is('server:backup.download'));
    }

    private function backupFor(Server $server): Backup
    {
        return Backup::factory()->create([
            'server_id' => $server->id,
            'backup_host_id' => BackupHost::factory()->create()->id,
            'completed_at' => CarbonImmutable::now(),
            'is_successful' => true,
        ]);
    }
}
