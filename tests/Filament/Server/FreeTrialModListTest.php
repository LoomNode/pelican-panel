<?php

use App\Filament\Server\Pages\Mods;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

require_once __DIR__ . '/MinecraftHelpers.php';

// The mod browser's pasted lists (merged with the free trial in loomnode-1.0.0.3): a free server is unmodded, a paid one is not.

beforeEach(function () {
    Filament::setCurrentPanel('server');
    Cache::flush();
});
afterEach(fn () => Filament::setCurrentPanel(null));

/** A Fabric server with an empty mod list and Modrinth faked with GeckoLib, marked free or not. */
function pasteServer(bool $free): array
{
    [$user, $server] = generateTestAccount();
    $server->free_trial = $free;
    $server->save();
    minecraftServer($server);
    installFile(FABRIC_INSTALL . "mods=\n");
    $geckolib = ['slug' => 'geckolib', 'id' => '8BmcQJ2H', 'title' => 'GeckoLib', 'description' => 'Animation library', 'project_type' => 'mod', 'downloads' => 900,
        'server_side' => 'optional', 'client_side' => 'required', 'categories' => ['library'], 'game_versions' => ['1.21.1'], 'loaders' => ['fabric']];
    Http::fake([
        'api.modrinth.com/v2/search*' => Http::response(['total_hits' => 1, 'hits' => [['project_id' => $geckolib['id'], 'display_categories' => ['library']] + $geckolib]]),
        'api.modrinth.com/v2/projects*' => Http::response([$geckolib]),
        'api.modrinth.com/v2/project/geckolib/version*' => Http::response([['id' => 'GECKO5', 'version_number' => '5.0.0', 'dependencies' => []]]),
        'api.modrinth.com/*' => Http::response([], 404),
    ]);
    test()->actingAs($user);
    Filament::setTenant($server->fresh());

    return [$user, $server->fresh()];
}

it('adds a pasted list on a paid server', function () {
    [, $server] = pasteServer(free: false);

    livewire(Mods::class)->callAction('addList', ['mods' => 'geckolib']);

    expect(mcValue($server, 'MC_MODS'))->toBe('geckolib');
});

it('adds nothing from a pasted list on a free server, and shows the one line', function () {
    [, $server] = pasteServer(free: true);

    livewire(Mods::class)
        ->assertSee("Free servers can't install mods or modpacks until something has been paid in.")
        ->callAction('addList', ['mods' => 'geckolib']);

    expect(mcValue($server, 'MC_MODS'))->toBe('');
});
