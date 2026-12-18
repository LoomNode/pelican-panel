<?php

namespace App\Tests\Integration\Repositories\Daemon;

use App\Exceptions\Http\Server\FreeServerUploadException;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Tests\Integration\IntegrationTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * LoomNode's free trial at the one place every file write and pull goes through, so a page or
 * route added later can't forget it. Only the server's own flag decides.
 */
class FreeTrialFileRepositoryTest extends IntegrationTestCase
{
    private function sent(string $needle): bool
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), $needle))->isNotEmpty();
    }

    public function test_a_marked_server_refuses_a_pull_and_binary_or_large_writes_before_asking_the_node(): void
    {
        Http::fake();
        $server = $this->createServerModel();
        $server->free_trial = true;
        $server->save();
        $repository = (new DaemonFileRepository())->setServer($server->fresh());

        foreach ([
            fn () => $repository->pull('https://example.com/world.zip', '/'),
            fn () => $repository->putContent('/level.dat', "\x00\x01"),
            fn () => $repository->putContent('/level.dat', "\xff\xfe"),
            fn () => $repository->putContent('/big.txt', str_repeat('a', 1024 * 1024 + 1)),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A free server took what it should refuse.');
            } catch (FreeServerUploadException $exception) {
                $this->assertSame("Free servers can't take uploads until something has been paid in.", $exception->getMessage());
            }
        }

        $this->assertFalse($this->sent('/files/pull'));
        $this->assertFalse($this->sent('/files/write'));

        // Text, even with other scripts in it, is a config file.
        $repository->putContent('/eula.txt', "eula=true\n# ñ 世界\n");
        $this->assertTrue($this->sent('/files/write'));
    }

    public function test_an_unmarked_server_is_never_refused(): void
    {
        Http::fake();
        $server = $this->createServerModel();
        $repository = (new DaemonFileRepository())->setServer($server->fresh());

        $repository->putContent('/level.dat', "\x00\x01\xff");
        $repository->putContent('/big.bin', str_repeat("\x00", 2 * 1024 * 1024));
        $repository->pull('https://example.com/world.zip', '/');

        $this->assertTrue($this->sent('/files/write'));
        $this->assertTrue($this->sent('/files/pull'));
    }
}
