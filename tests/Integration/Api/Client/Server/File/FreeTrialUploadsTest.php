<?php

namespace App\Tests\Integration\Api\Client\Server\File;

use App\Enums\SubuserPermission;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * LoomNode's year-round free trial: a server running only on free sats takes no uploads (a
 * signed upload URL, a pull from a link, a binary or large write) until something has been
 * paid in. Everything else on the file manager keeps working, and a server that isn't marked
 * is never touched.
 */
class FreeTrialUploadsTest extends ClientApiIntegrationTestCase
{
    private const MESSAGE = "Free servers can't take uploads until something has been paid in.";

    /** @return array{User, Server} an owner and a server marked as running only on free sats */
    private function freeServer(): array
    {
        [$user, $server] = $this->generateTestAccount();
        $server->free_trial = true;
        $server->save();

        return [$user, $server->fresh()];
    }

    private function url(Server $server, string $path): string
    {
        return "/api/client/servers/$server->uuid/files/$path";
    }

    /** @return array<string, mixed> */
    private function write(User $user, Server $server, string $body, string $file = '/server.properties')
    {
        return $this->actingAs($user)->call('POST', $this->url($server, 'write') . '?file=' . rawurlencode($file), [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'text/plain',
        ], $body);
    }

    private function sentToNode(string $needle): bool
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), $needle))->isNotEmpty();
    }

    public function test_a_free_server_is_given_no_upload_url(): void
    {
        [$user, $server] = $this->freeServer();

        $this->actingAs($user)->getJson($this->url($server, 'upload'))
            ->assertForbidden()
            ->assertJsonPath('errors.0.detail', self::MESSAGE);
    }

    public function test_a_paid_server_is_given_an_upload_url(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->actingAs($user)->getJson($this->url($server, 'upload'))
            ->assertOk()
            ->assertJsonPath('object', 'signed_url');
    }

    public function test_a_server_that_was_marked_and_then_cleared_takes_uploads_at_once(): void
    {
        [$user, $server] = $this->freeServer();

        $this->actingAs($user)->getJson($this->url($server, 'upload'))->assertForbidden();

        $server->free_trial = false;
        $server->save();

        $this->actingAs($user)->getJson($this->url($server, 'upload'))->assertOk();
    }

    public function test_a_free_server_does_not_pull_a_file_from_a_link(): void
    {
        Http::fake();
        [$user, $server] = $this->freeServer();

        $this->actingAs($user)->postJson($this->url($server, 'pull'), ['url' => 'https://example.com/world.zip', 'directory' => '/'])
            ->assertForbidden()
            ->assertJsonPath('errors.0.detail', self::MESSAGE);

        $this->assertFalse($this->sentToNode('/files/pull'));
    }

    public function test_a_paid_server_pulls_a_file_from_a_link(): void
    {
        Http::fake();
        [$user, $server] = $this->generateTestAccount();

        $this->actingAs($user)->postJson($this->url($server, 'pull'), ['url' => 'https://example.com/world.zip', 'directory' => '/'])
            ->assertNoContent();

        $this->assertTrue($this->sentToNode('/files/pull'));
    }

    public function test_a_free_server_saves_plain_text(): void
    {
        Http::fake();
        [$user, $server] = $this->freeServer();

        $this->write($user, $server, "motd=Hello\nmax-players=10\n")->assertNoContent();
        // Non-ASCII text is still text.
        $this->write($user, $server, "motd=Grüße, 世界\n")->assertNoContent();

        $this->assertTrue($this->sentToNode('/files/write'));
    }

    public function test_a_free_server_refuses_binary_content(): void
    {
        Http::fake();
        [$user, $server] = $this->freeServer();

        // A NUL byte, and bytes that aren't UTF-8 (what a region file or a zip looks like).
        $this->write($user, $server, "PK\x03\x04\x00\x00data", '/world.zip')
            ->assertForbidden()
            ->assertJsonPath('errors.0.detail', self::MESSAGE);
        $this->write($user, $server, "\xff\xfe\xfd not utf-8", '/level.dat')->assertForbidden();

        $this->assertFalse($this->sentToNode('/files/write'));
    }

    public function test_a_free_server_refuses_a_write_over_one_mebibyte(): void
    {
        Http::fake();
        [$user, $server] = $this->freeServer();

        $this->write($user, $server, str_repeat('a', 1024 * 1024))->assertNoContent();
        $this->write($user, $server, str_repeat('a', 1024 * 1024 + 1))
            ->assertForbidden()
            ->assertJsonPath('errors.0.detail', self::MESSAGE);
    }

    public function test_a_paid_server_writes_binary_and_large_files(): void
    {
        Http::fake();
        [$user, $server] = $this->generateTestAccount();

        $this->write($user, $server, "PK\x03\x04\x00\x00data", '/world.zip')->assertNoContent();
        $this->write($user, $server, str_repeat('a', 2 * 1024 * 1024), '/big.txt')->assertNoContent();
    }

    public function test_everything_else_on_the_file_manager_still_works_on_a_free_server(): void
    {
        Http::fake();
        [$user, $server] = $this->freeServer();

        // Downloads (the signed URL), a read, and the changes inside the server's own folder.
        $this->actingAs($user)->getJson($this->url($server, 'download') . '?file=/world/level.dat')->assertOk()->assertJsonPath('object', 'signed_url');
        $this->actingAs($user)->postJson($this->url($server, 'create-folder'), ['root' => '/', 'name' => 'mods'])->assertNoContent();
        $this->actingAs($user)->putJson($this->url($server, 'rename'), ['root' => '/', 'files' => [['from' => 'a.txt', 'to' => 'b.txt']]])->assertNoContent();
        $this->actingAs($user)->postJson($this->url($server, 'copy'), ['location' => '/a.txt'])->assertNoContent();
        $this->actingAs($user)->postJson($this->url($server, 'decompress'), ['root' => '/', 'file' => 'world.tar.gz'])->assertNoContent();
        $this->actingAs($user)->postJson($this->url($server, 'chmod'), ['root' => '/', 'files' => [['file' => 'a.txt', 'mode' => '644']]])->assertNoContent();
        $this->actingAs($user)->postJson($this->url($server, 'delete'), ['root' => '/', 'files' => ['a.txt']])->assertNoContent();
    }

    public function test_a_subuser_with_file_permissions_is_held_to_it_too(): void
    {
        [$user, $server] = $this->generateTestAccount([SubuserPermission::FileCreate, SubuserPermission::FileRead]);
        $server->free_trial = true;
        $server->save();

        $this->actingAs($user)->getJson($this->url($server, 'upload'))->assertForbidden()->assertJsonPath('errors.0.detail', self::MESSAGE);
    }

    public function test_a_root_admin_is_not_held_to_it(): void
    {
        Http::fake();
        [, $server] = $this->freeServer();

        $admin = User::factory()->create();
        $admin->assignRole(Role::getRootAdmin());

        $this->actingAs($admin)->getJson($this->url($server, 'upload'))->assertOk();
        $this->write($admin, $server, "PK\x03\x04\x00\x00data", '/world.zip')->assertNoContent();
    }
}
