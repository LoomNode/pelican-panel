<?php

use App\Enums\SubuserPermission;
use App\Filament\Server\Pages\Mods;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

require_once __DIR__ . '/MinecraftHelpers.php';

beforeEach(function () {
    Filament::setCurrentPanel('server');
    Cache::flush();
});
afterEach(fn () => Filament::setCurrentPanel(null));

/** The query of a faked Modrinth request, as an array. */
function modrinthQuery(Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    return $query;
}

function modrinthDown(): void
{
    Http::fake(['api.modrinth.com/*' => Http::response([], 404)]);
}

it('names the first 10 of a long waiting list, but always the risky, safe and removed changes', function () {
    [$user, $server] = generateTestAccount();
    $added = array_map(fn (int $i) => sprintf('mod%02d', $i), range(1, 15));
    minecraftServer($server, ['MC_MODS' => implode(',', ['lithium', ...$added]), 'MC_LOADER' => 'neoforge', 'MC_LOADER_VERSION' => '0.21.0']);
    installFile(FABRIC_INSTALL . "mods=lithium,chunky\n");
    modrinthDown();
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Mods::class)
        ->assertSee('18 changes waiting to be installed')
        ->assertSee('mod loader Fabric → NeoForge, loader version 0.20.1 → 0.21.0, + mod01, + mod02')
        ->assertSee('+ mod10, and 5 more (see Your mods), − chunky')
        ->assertDontSee('+ mod11');

    // 12 added still fit
    $server->serverVariables()->whereHas('variable', fn ($q) => $q->where('env_variable', 'MC_MODS'))->update(['variable_value' => implode(',', ['lithium', 'chunky', ...array_slice($added, 0, 12)])]);
    livewire(Mods::class)
        ->assertSee('+ mod12')
        ->assertDontSee('more (see Your mods)');
});

it('cuts the pasted list\'s Added to 15 names and groups Not added by reason', function () {
    [$user, $server] = generateTestAccount();
    minecraftServer($server);
    installFile(FABRIC_INSTALL . "mods=\n");
    modrinthDown();
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Mods::class)
        ->set('lastPaste', [
            'added' => array_map(fn (int $i) => 'Mod ' . $i, range(1, 18)),
            'skipped' => [
                ['name' => 'Alpha', 'why' => 'no Fabric version (NeoForge, Forge)'],
                ['name' => 'Typo', 'why' => 'no mod by that name (closest: Sodium (Fabric))'],
                ['name' => 'Beta', 'why' => 'no Fabric version (Forge)'],
                ['name' => 'Lithium', 'why' => 'already in your list'],
                ['name' => 'Gamma', 'why' => 'no Fabric version'],
                ['name' => 'Nope', 'why' => 'no mod by that name'],
                ['name' => 'Delta', 'why' => 'not for 1.21.1 yet (newest 1.20.1)'],
            ],
            'loader' => '',
        ])
        ->assertSee('Your pasted list: 18 added, 7 not added')
        ->assertSee('Added: Mod 1, Mod 2,')
        ->assertSee('Mod 15 and 3 more.')
        ->assertDontSee('Mod 16')
        ->assertSee('No Fabric version (3): Alpha, Beta, Gamma')
        ->assertSee('No mod by that name (2): Typo (closest: Sodium (Fabric)), Nope')
        ->assertSee('Lithium: already in your list')
        ->assertSee('Delta: not for 1.21.1 yet (newest 1.20.1)')
        ->assertDontSee('Alpha: no Fabric version');
});

it('words a mod\'s Minecraft versions by number: skips, not yet, only newer', function () {
    $why = fn (array $versions) => (new ReflectionMethod(Mods::class, 'whyNot'))->invoke(null, $versions, ['fabric'], ['loader' => 'fabric', 'minecraft' => '1.21.11']);

    expect($why(['1.21.1', '26.1.2']))->toBe('Skips 1.21.11 (has 1.21.1 and 26.1.2)')
        ->and($why(['1.20.1', '1.21.1', '1.21.9', '26.1', '26.1.2', '25w14a']))->toBe('Skips 1.21.11 (has 1.21.9 and 26.1)')
        ->and($why(['1.21.9', '1.21.10', '1.20.1']))->toBe('Not for 1.21.11 yet (newest 1.21.10)')
        ->and($why(['26.2', '26.1.2']))->toBe('Only for newer Minecraft (from 26.1.2)')
        ->and($why(['25w14a']))->toBe('Not for 1.21.11')
        ->and($why(['1.21.11']))->toBeNull();

    // and so it shows on a search
    [$user, $server] = generateTestAccount();
    minecraftServer($server);
    installFile(str_replace("minecraft=1.21.1\n", "minecraft=1.21.11\n", FABRIC_INSTALL) . "mods=\n");
    Http::fake(function (Request $request) {
        if (!str_contains($request->url(), '/search')) {
            return Http::response([], 404);
        }

        // only the search without the server's loader and version (the misfits one) finds it
        return Http::response(str_contains(urldecode($request->url()), 'versions:1.21.11') ? ['total_hits' => 0, 'hits' => []] : ['total_hits' => 1, 'hits' => [
            ['slug' => 'old-mod', 'project_id' => 'OLDMOD01', 'title' => 'Old Mod', 'description' => 'Old', 'downloads' => 10, 'server_side' => 'required', 'client_side' => 'optional',
                'categories' => ['fabric'], 'versions' => ['1.21.1', '26.1.2']],
        ]]);
    });
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Mods::class)->loadTable()->searchTable('old mod')
        ->assertSee('Old Mod')
        ->assertSee('Skips 1.21.11 (has 1.21.1 and 26.1.2)')
        ->assertTableActionHidden('add', 'old-mod');
});

it('takes a library like GeckoLib as a server mod, though players need it too', function () {
    [$user, $server] = generateTestAccount();
    minecraftServer($server);
    installFile(FABRIC_INSTALL . "mods=\n");
    $geckolib = ['slug' => 'geckolib', 'id' => '8BmcQJ2H', 'title' => 'GeckoLib', 'description' => 'Animation library', 'project_type' => 'mod', 'downloads' => 900,
        'server_side' => 'optional', 'client_side' => 'required', 'categories' => ['library'], 'game_versions' => ['1.21.1'], 'loaders' => ['fabric']];
    $minimap = ['slug' => 'xaeros-minimap', 'id' => '1bokaNcj', 'title' => 'Minimap', 'description' => 'A minimap', 'project_type' => 'mod', 'downloads' => 800,
        'server_side' => 'optional', 'client_side' => 'required', 'categories' => ['utility'], 'game_versions' => ['1.21.1'], 'loaders' => ['fabric']];
    Http::fake([
        'api.modrinth.com/v2/search*' => Http::response(['total_hits' => 2, 'hits' => [
            ['project_id' => $geckolib['id'], 'display_categories' => ['library']] + $geckolib,
            ['project_id' => $minimap['id']] + $minimap,
        ]]),
        'api.modrinth.com/v2/projects*' => Http::response([$geckolib, $minimap]),
        'api.modrinth.com/v2/project/geckolib/version*' => Http::response([['id' => 'GECKO5', 'version_number' => '5.0.0', 'dependencies' => []]]),
        'api.modrinth.com/*' => Http::response([], 404),
    ]);
    $this->actingAs($user);
    Filament::setTenant($server);

    // Browse: the library stays, the client mod goes
    $page = livewire(Mods::class)
        ->loadTable()
        ->assertSee('GeckoLib')
        ->assertSee('Players need it too')
        ->assertDontSee('A minimap');

    // a pasted list: the library goes in, the client mod is for players' own games
    $page->callAction('addList', ['mods' => "geckolib\nxaeros-minimap"]);

    expect(mcValue($server, 'MC_MODS'))->toBe('geckolib');
    $page->assertSee('Your pasted list: 1 added, 1 not added')
        ->assertSee('Minimap: is for players\' own games, not servers');
});

it('undoes all waiting mod changes back to the installed list, pins included', function () {
    [$user, $server] = generateTestAccount();
    minecraftServer($server, ['MC_MODS' => 'lithium,chunky,create']);
    installFile(FABRIC_INSTALL . "mods=lithium,sodium@0.6.0\n");
    modrinthDown();
    $this->actingAs($user);
    Filament::setTenant($server);

    $page = livewire(Mods::class)
        ->assertSee('3 changes waiting to be installed')
        ->assertActionVisible('undoAll')
        ->mountAction('undoAll')
        ->assertMountedActionModalSee('Undo all 3 changes to your mods')
        ->callMountedAction()
        ->assertNotified('3 changes undone');

    expect(mcValue($server, 'MC_MODS'))->toBe('lithium,sodium@0.6.0');
    $page->assertDontSee('waiting to be installed')->assertActionHidden('undoAll');
});

it('puts a vanilla server\'s loader back to automatic when Undo all empties the list', function () {
    [$user, $server] = generateTestAccount();
    minecraftServer($server, ['MC_MODS' => 'chunky', 'MC_LOADER' => 'fabric']);
    installFile(VANILLA_INSTALL . "mods=\n");
    modrinthDown();
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Mods::class)->callAction('undoAll')->assertNotified('1 change undone');

    expect(mcValue($server, 'MC_MODS'))->toBe('')
        ->and(mcValue($server, 'MC_LOADER'))->toBe('auto');

});

it('has Undo all empty the list when the server has no record of its mods', function () {
    [$user, $server] = generateTestAccount();
    minecraftServer($server, ['MC_MODS' => 'chunky,lithium']);
    installFile(FABRIC_INSTALL);
    modrinthDown();
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Mods::class)
        ->assertSee('2 changes waiting to be installed')
        ->assertActionVisible('undoAll')
        ->mountAction('undoAll')
        ->assertMountedActionModalSee('The server has no record of which mods it has, so this empties your mod list')
        ->callMountedAction()
        ->assertNotified('2 changes undone')
        ->assertDontSee('waiting to be installed');

    expect(mcValue($server, 'MC_MODS'))->toBe('');
});

it('names waiting mods by title after the cache is cleared, in one question to Modrinth', function () {
    [$user, $server] = generateTestAccount();
    minecraftServer($server, ['MC_MODS' => 'jei,terrablender@4.1.0']);
    installFile(FABRIC_INSTALL . "mods=chunky\n");
    Http::fake([
        'api.modrinth.com/v2/projects*' => Http::response([
            ['slug' => 'jei', 'id' => 'u6dRKJwZ', 'title' => 'Just Enough Items'],
            ['slug' => 'terrablender', 'id' => 'kkmrDlKT', 'title' => 'TerraBlender'],
            ['slug' => 'chunky', 'id' => 'fALzjamp', 'title' => 'Chunky'],
        ]),
        'api.modrinth.com/*' => Http::response([], 404),
    ]);
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Mods::class)->assertSee('+ Just Enough Items, + TerraBlender 4.1.0, − Chunky');

    $asked = Http::recorded(fn (Request $request) => str_contains($request->url(), '/v2/projects'))->values();
    expect($asked)->toHaveCount(1)
        ->and(json_decode(modrinthQuery($asked[0][0])['ids'], true))->toBe(['jei', 'terrablender', 'chunky']);
});

it('finds a library searched for by its own name, though browsing leaves libraries out', function () {
    [$user, $server] = generateTestAccount();
    minecraftServer($server);
    installFile(FABRIC_INSTALL . "mods=\n");
    $geckolib = ['slug' => 'geckolib', 'project_id' => '8BmcQJ2H', 'title' => 'GeckoLib', 'description' => 'Animation library', 'downloads' => 900,
        'server_side' => 'optional', 'client_side' => 'required', 'categories' => ['library', 'fabric'], 'display_categories' => ['library']];
    $addon = ['slug' => 'gecko-addon', 'project_id' => 'GECKOADD', 'title' => 'Gecko Addon', 'description' => 'Uses geckolib', 'downloads' => 50,
        'server_side' => 'required', 'client_side' => 'optional', 'categories' => ['fabric']];
    Http::fake(function (Request $request) use ($geckolib, $addon) {
        if (!str_contains($request->url(), '/search')) {
            return Http::response([], 404);
        }
        // the browsing search leaves libraries out, as Modrinth does with categories!=library
        $browsing = str_contains(modrinthQuery($request)['facets'] ?? '', 'categories!=library');

        return Http::response(['total_hits' => $browsing ? 1 : 2, 'hits' => $browsing ? [$addon] : [$geckolib, $addon]]);
    });
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Mods::class)->loadTable()->searchTable('geckolib')
        ->assertSeeInOrder(['GeckoLib', 'Gecko Addon'])
        ->assertSee('Players need it too');

    // a filtered search doesn't add it
    livewire(Mods::class)->loadTable()->searchTable('geckolib')->filterTable('players', 'server')
        ->assertDontSee('Animation library');
});

it('has no Undo all for a subuser who may only look', function () {
    [$viewer, $server] = generateTestAccount([SubuserPermission::StartupRead]);
    minecraftServer($server, ['MC_MODS' => 'chunky']);
    installFile(FABRIC_INSTALL . "mods=\n");
    modrinthDown();
    $this->actingAs($viewer);
    Filament::setTenant($server);

    livewire(Mods::class)->assertSee('1 change waiting to be installed')->assertActionHidden('undoAll');
});

it('puts up to 5 mods with the search in their name first, most downloaded first, asked alongside the page\'s search', function () {
    [$user, $server] = generateTestAccount();
    minecraftServer($server);
    installFile(FABRIC_INSTALL . "mods=\n");
    $hit = fn (string $slug, string $title, int $downloads) => ['slug' => $slug, 'project_id' => strtoupper(str_pad($slug, 8, 'x')), 'title' => $title, 'description' => $title,
        'downloads' => $downloads, 'server_side' => 'required', 'client_side' => 'optional', 'categories' => ['fabric']];
    Http::fake(function (Request $request) use ($hit) {
        if (!str_contains($request->url(), '/search')) {
            return Http::response([], 404);
        }
        $query = modrinthQuery($request);

        return Http::response(match (true) {
            // the search sorted by downloads, which topMatches() picks from (not in download order here)
            ($query['index'] ?? '') === 'downloads' => ['total_hits' => 8, 'hits' => [
                $hit('create-deco', 'Create Deco', 100),
                $hit('big-machines', 'Big Machines', 9999),
                $hit('create-fabric', 'Create Fabric', 500),
                $hit('mechanical-six', 'Mechanical Create Six', 50),
                $hit('aero-islands', 'Aero Islands [for Create Aeronautics]', 200),
                $hit('steam-rails', 'Create: Steam \'n\' Rails', 300),
                $hit('copycats', 'Copycats+ CreateFly Port', 150),
            ]],
            ($query['limit'] ?? '') === '5' => ['total_hits' => 0, 'hits' => []],
            default => ['total_hits' => 1, 'hits' => [$hit('kinetic', 'Kinetic Stuff', 70)]],
        });
    });
    $sent = [];
    Event::listen(RequestSending::class, function (RequestSending $event) use (&$sent) {
        if (str_contains($event->request->url(), '/search')) {
            $sent[] = 'ask';
        }
    });
    Event::listen(ResponseReceived::class, function (ResponseReceived $event) use (&$sent) {
        if (str_contains($event->request->url(), '/search')) {
            $sent[] = 'answer';
        }
    });
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Mods::class)->loadTable()->searchTable('create')
        ->assertSeeInOrder(['Create Fabric', 'Create: Steam \'n\' Rails', 'Aero Islands [for Create Aeronautics]', 'Copycats+ CreateFly Port', 'Create Deco', 'Kinetic Stuff'])
        ->assertDontSee('Mechanical Create Six')
        ->assertDontSee('Big Machines');

    // the page's search, the top matches, the misfits and the mod by its own name went out together
    expect(array_slice($sent, -8))->toBe(['ask', 'ask', 'ask', 'ask', 'answer', 'answer', 'answer', 'answer']);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/search') && (modrinthQuery($request)['index'] ?? '') === 'downloads' && (modrinthQuery($request)['limit'] ?? '') === '20');
});

it('looks up the mods that search results need in one go', function () {
    [$user, $server] = generateTestAccount();
    minecraftServer($server);
    installFile(FABRIC_INSTALL . "mods=\n");
    $hit = fn (string $slug) => ['slug' => $slug, 'project_id' => strtoupper(str_pad($slug, 8, 'x')), 'title' => ucfirst($slug), 'description' => $slug,
        'downloads' => 10, 'server_side' => 'required', 'client_side' => 'optional', 'categories' => ['fabric']];
    Http::fake([
        'api.modrinth.com/v2/search*' => Http::response(['total_hits' => 2, 'hits' => [$hit('addona'), $hit('addonb')]]),
        'api.modrinth.com/v2/project/addona/version*' => Http::response([['id' => 'A1', 'version_number' => '1', 'dependencies' => [['project_id' => 'BASEMODA', 'dependency_type' => 'required']]]]),
        'api.modrinth.com/v2/project/addonb/version*' => Http::response([['id' => 'B1', 'version_number' => '1', 'dependencies' => [['project_id' => 'BASEMODB', 'dependency_type' => 'required']]]]),
        'api.modrinth.com/v2/projects*' => Http::response([
            ['id' => 'BASEMODA', 'slug' => 'basea', 'title' => 'Base A', 'project_type' => 'mod', 'server_side' => 'required', 'game_versions' => ['1.21.1'], 'loaders' => ['forge']],
            ['id' => 'BASEMODB', 'slug' => 'baseb', 'title' => 'Base B', 'project_type' => 'mod', 'server_side' => 'required', 'game_versions' => ['1.21.1'], 'loaders' => ['fabric']],
        ]),
        'api.modrinth.com/*' => Http::response([], 404),
    ]);
    $this->actingAs($user);
    Filament::setTenant($server);

    livewire(Mods::class)->loadTable()
        ->assertSee('Needs Base A, which won\'t run here')
        ->assertTableActionHidden('add', 'addona')
        ->assertTableActionVisible('add', 'addonb');

    Http::assertSentCount(4); // the search, the two add-ons' versions, and one projects lookup for both
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/projects') && str_contains(urldecode($request->url()), '["BASEMODA","BASEMODB"]'));
});
