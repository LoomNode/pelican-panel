<?php

use App\Enums\SubuserPermission;
use App\Filament\Server\Resources\Files\Pages\ListFiles;
use App\Models\File;
use App\Models\Server;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

beforeEach(fn () => Filament::setCurrentPanel('server'));
afterEach(fn () => Filament::setCurrentPanel(null));

const FREE_TRIAL_MESSAGE = "Free servers can't take uploads until something has been paid in.";

/**
 * The file manager of a server, as its owner, empty as far as the node says.
 *
 * @return array{Testable, Server}
 */
function openFiles(bool $free): array
{
    [$user, $server] = generateTestAccount([SubuserPermission::FileRead, SubuserPermission::FileCreate, SubuserPermission::FileUpdate]);
    $server->free_trial = $free;
    $server->save();

    Http::fake(fn (Request $request) => str($request->url())->contains('/files/list-directory') ? Http::response([]) : Http::response());

    File::clearBootedModels();
    test()->actingAs($user);
    Filament::setTenant($server->fresh());

    return [livewire(ListFiles::class)->loadTable(), $server];
}

function sentToNode(string $needle): bool
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), $needle))->isNotEmpty();
}

it('says why on the upload button of a free server and starts no upload', function () {
    [$page] = openFiles(free: true);

    $page->callAction('fileUpload')->assertNotified(FREE_TRIAL_MESSAGE);
});

it('does not pull a file from a link into a free server and says why', function () {
    [$page] = openFiles(free: true);

    $page->callAction(TestAction::make('uploadURL')->table(), ['url' => 'https://example.com/world.zip'])->assertNotified(FREE_TRIAL_MESSAGE);

    expect(sentToNode('/files/pull'))->toBeFalse();
});

it('pulls a file from a link into a paid server', function () {
    [$page] = openFiles(free: false);

    $page->callAction(TestAction::make('uploadURL')->table(), ['url' => 'https://example.com/world.zip']);

    expect(sentToNode('/files/pull'))->toBeTrue();
});

it('creates a text file on a free server but not one with binary content', function () {
    [$page] = openFiles(free: true);

    $page->callAction(TestAction::make('new_file')->table(), ['name' => 'motd.txt', 'editor' => 'Hello']);
    expect(sentToNode('/files/write'))->toBeTrue();

    Http::fake();
    $page->callAction(TestAction::make('new_file')->table(), ['name' => 'level.dat', 'editor' => "MZ\x00\x01 binary"])->assertNotified(FREE_TRIAL_MESSAGE);
    expect(sentToNode('/files/write'))->toBeFalse();
});

it('still lists, and offers the other actions, on a free server', function () {
    [$page] = openFiles(free: true);

    $page->assertOk()->assertActionExists(TestAction::make('new_file')->table())->assertActionExists(TestAction::make('uploadURL')->table());
});

it('says up front that uploads unlock after a payment and greys the upload buttons on a free server', function () {
    [$page] = openFiles(free: true);

    $page->assertSee('Uploads and mods unlock after any payment.')
        ->assertSeeHtml('opacity:.45;cursor:not-allowed');
    // The server-side refusal is unchanged: a click still says the one line.
    $page->callAction('fileUpload')->assertNotified(FREE_TRIAL_MESSAGE);
});

it('shows no lock note and no greyed upload buttons on a paid server', function () {
    [$page] = openFiles(free: false);

    $page->assertDontSee('Uploads and mods unlock after any payment.')
        ->assertDontSeeHtml('opacity:.45;cursor:not-allowed');
});
