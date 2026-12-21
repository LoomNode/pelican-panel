<?php

use App\Filament\Server\Pages\DstMods;
use App\Filament\Server\Pages\Mods;
use App\Filament\Server\Pages\Startup;
use App\Models\EggVariable;
use App\Models\Role;
use App\Models\Server;
use App\Models\ServerVariable;
use App\Models\User;
use App\Services\Backups\InitiateBackupService;
use App\Services\Servers\FreeTrialUploadGuard;
use App\Services\Servers\ReinstallServerService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;

use function Pest\Livewire\livewire;

require_once __DIR__ . '/MinecraftHelpers.php';

beforeEach(function () {
    Filament::setCurrentPanel('server');
    Cache::flush();
});
afterEach(fn () => Filament::setCurrentPanel(null));

const FREE_MODS_MESSAGE = "Free servers can't install mods or modpacks until something has been paid in.";

/** A server marked as running only on free sats, or not, with Minecraft's mod settings (and lithium installed). */
function modsServer(bool $free, array $values = ['MC_MODS' => 'lithium'], ?string $install = null): array
{
    [$user, $server] = generateTestAccount();
    $server->free_trial = $free;
    $server->save();
    minecraftServer($server, $values);
    installFile($install ?? FABRIC_INSTALL . "mods=lithium\n");
    fakeModrinth();
    test()->actingAs($user);
    Filament::setTenant($server->fresh());

    return [$user, $server->fresh()];
}

/** The same for Don't Starve Together's mod settings. */
function dstTrialServer(bool $free, array $values = []): array
{
    [$user, $server] = generateTestAccount();
    $server->free_trial = $free;
    $server->save();
    foreach (['DST_MODS' => ['nullable', 'string', 'max:2000', 'regex:/^[0-9, ]*\z/'], 'DST_MOD_COLLECTION' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]*\z/']] as $env => $rule) {
        // Servers made by generateTestAccount() share one egg, so a second server finds the variable there.
        EggVariable::query()->firstOrCreate(['egg_id' => $server->egg_id, 'name' => $env], [
            'description' => '', 'env_variable' => $env,
            'default_value' => '', 'user_viewable' => true, 'user_editable' => true, 'rules' => $rule, 'sort' => 50,
        ]);
    }
    $server->ensureVariablesExist();
    foreach ($values as $env => $value) {
        $server->serverVariables()->whereHas('variable', fn ($q) => $q->where('env_variable', $env))->update(['variable_value' => $value]);
    }
    test()->actingAs($user);
    Filament::setTenant($server->fresh());

    return [$user, $server->fresh()];
}

// ---- Minecraft Mods page ----------------------------------------------------------------------------

it('shows the one line on the Mods page of a free server and refuses to add a mod', function () {
    [, $server] = modsServer(free: true);

    livewire(Mods::class)
        ->loadTable()
        ->assertSee(FREE_MODS_MESSAGE)
        ->callTableAction('add', 'chunky')
        ->assertNotified(FREE_MODS_MESSAGE);

    expect(mcValue($server, 'MC_MODS'))->toBe('lithium');
});

it('refuses to remove a mod or a modpack on a free server', function () {
    [, $server] = modsServer(free: true, values: ['MC_MODS' => 'lithium', 'MC_MODPACK' => 'create_plus', 'MC_MODPACK_VERSION' => '6.0.0']);

    $page = livewire(Mods::class)->loadTable();
    $page->set('activeTab', 'yours')->callTableAction('remove', 'lithium')->assertNotified(FREE_MODS_MESSAGE);
    $page->callAction('removePack')->assertNotified(FREE_MODS_MESSAGE);

    expect(mcValue($server, 'MC_MODS'))->toBe('lithium')
        ->and(mcValue($server, 'MC_MODPACK'))->toBe('create_plus')
        ->and(mcValue($server, 'MC_MODPACK_VERSION'))->toBe('6.0.0');
});

it('refuses to pick a mod loader on a free server', function () {
    [, $server] = modsServer(free: true, values: ['MC_MODS' => ''], install: VANILLA_INSTALL);

    livewire(Mods::class)
        ->callAction('modLoader', ['loader' => 'forge', 'loader_version' => 'latest'])
        ->assertNotified(FREE_MODS_MESSAGE);

    expect(mcValue($server, 'MC_LOADER'))->toBe('auto')
        ->and(mcValue($server, 'MC_LOADER_VERSION'))->toBe('latest');
});

it('refuses the install and the reinstall it would start on a free server', function () {
    // Changes that were waiting (the list differs from what is installed), however they got there.
    [, $server] = modsServer(free: true, values: ['MC_MODS' => 'lithium,chunky']);
    $this->mock(ReinstallServerService::class)->shouldNotReceive('handle');
    $this->mock(InitiateBackupService::class)->shouldNotReceive('handle');

    livewire(Mods::class)
        ->mountAction('install')
        ->callMountedAction()
        ->assertNotified(FREE_MODS_MESSAGE);
});

it('never touches a paid server: mods are added, removed and installed as before', function () {
    [, $server] = modsServer(free: false);
    $this->mock(ReinstallServerService::class)->shouldReceive('handle')->once()->andReturn($server);
    $this->mock(InitiateBackupService::class)->shouldNotReceive('handle');

    $page = livewire(Mods::class)->loadTable()->assertDontSee(FREE_MODS_MESSAGE)->callTableAction('add', 'chunky');
    expect(mcValue($server, 'MC_MODS'))->toBe('lithium,chunky');

    $page->mountAction('install')->callMountedAction();
});

it('does not hold a root admin to it', function () {
    [, $server] = modsServer(free: true);
    $admin = User::factory()->create();
    $admin->assignRole(Role::getRootAdmin());
    $this->actingAs($admin);

    livewire(Mods::class)->loadTable()->assertDontSee(FREE_MODS_MESSAGE)->callTableAction('add', 'chunky');

    expect(mcValue($server, 'MC_MODS'))->toBe('lithium,chunky');
});

it('opens at once on the same server when the mark is cleared', function () {
    [, $server] = modsServer(free: true);

    $page = livewire(Mods::class)->loadTable()->callTableAction('add', 'chunky')->assertNotified(FREE_MODS_MESSAGE);
    expect(mcValue($server, 'MC_MODS'))->toBe('lithium');

    $server->free_trial = false;
    $server->save();
    Filament::setTenant($server->fresh());

    livewire(Mods::class)->loadTable()->assertDontSee(FREE_MODS_MESSAGE)->callTableAction('add', 'chunky');
    expect(mcValue($server, 'MC_MODS'))->toBe('lithium,chunky');
});

// ---- Don't Starve Together Mods page ------------------------------------------------------------------

function trialDstValue(Server $server, string $env): ?string
{
    return trialVariable($server, $env)->variable_value;
}

/** Calls the page's one private write, as a Livewire call that reaches it would. */
function dstWrite($page, string $env, string $value): bool
{
    $method = new ReflectionMethod(DstMods::class, 'setVariable');

    return $method->invoke($page->instance(), $env, $value);
}

it('shows the one line on the DST Mods page of a free server and refuses to change the collection', function () {
    [, $server] = dstTrialServer(free: true, values: ['DST_MOD_COLLECTION' => '2942929819']);

    livewire(DstMods::class)
        ->assertSee(FREE_MODS_MESSAGE)
        ->callAction('removeCollection')
        ->assertNotified(FREE_MODS_MESSAGE);

    expect(trialDstValue($server, 'DST_MOD_COLLECTION'))->toBe('2942929819');
});

it('refuses the mod list and the mod options on a free server, not on a paid one or for a root admin', function () {
    [, $free] = dstTrialServer(free: true, values: ['DST_MODS' => '375859599']);
    $page = livewire(DstMods::class);
    expect(dstWrite($page, 'DST_MODS', '375859599,501385076'))->toBeFalse()
        // the value it already has passes
        ->and(dstWrite($page, 'DST_MODS', '375859599'))->toBeTrue();
    expect(trialDstValue($free, 'DST_MODS'))->toBe('375859599');

    [, $paid] = dstTrialServer(free: false, values: ['DST_MOD_COLLECTION' => '2942929819']);
    livewire(DstMods::class)->assertDontSee(FREE_MODS_MESSAGE)->callAction('removeCollection');
    expect(trialDstValue($paid, 'DST_MOD_COLLECTION'))->toBe('');

    [, $other] = dstTrialServer(free: true, values: ['DST_MOD_COLLECTION' => '2942929819']);
    $admin = User::factory()->create();
    $admin->assignRole(Role::getRootAdmin());
    $this->actingAs($admin);
    livewire(DstMods::class)->assertDontSee(FREE_MODS_MESSAGE)->callAction('removeCollection');
    expect(trialDstValue($other, 'DST_MOD_COLLECTION'))->toBe('');
});

it('opens the DST Mods page at once when the mark is cleared', function () {
    [, $server] = dstTrialServer(free: true, values: ['DST_MOD_COLLECTION' => '2942929819']);
    livewire(DstMods::class)->callAction('removeCollection')->assertNotified(FREE_MODS_MESSAGE);

    $server->free_trial = false;
    $server->save();
    Filament::setTenant($server->fresh());
    livewire(DstMods::class)->callAction('removeCollection');

    expect(trialDstValue($server, 'DST_MOD_COLLECTION'))->toBe('');
});

// ---- Startup page: variables that are the customer's to edit ---------------------------------------------

/** A server with a user-editable mod variable (ARK's MOD_ID, DST's DST_MODS_OWN) and an ordinary one. */
function startupTrialServer(bool $free): array
{
    [$user, $server] = generateTestAccount();
    $server->free_trial = $free;
    $server->save();
    foreach ([['MOD_ID', '', ['nullable', 'string', 'regex:/^[0-9,]*\z/']], ['DST_MODS_OWN', '0', ['required', 'boolean']], ['MC_MOTD_LIKE', 'Hello', ['nullable', 'string', 'max:40']]] as [$env, $default, $rules]) {
        EggVariable::query()->firstOrCreate(['egg_id' => $server->egg_id, 'name' => $env], [
            'description' => '', 'env_variable' => $env,
            'default_value' => $default, 'user_viewable' => true, 'user_editable' => true, 'rules' => $rules, 'sort' => 60,
        ]);
    }
    $server->ensureVariablesExist();
    test()->actingAs($user);
    Filament::setTenant($server->fresh());

    return [$user, $server->fresh()];
}

function trialVariable(Server $server, string $env): ServerVariable
{
    return $server->serverVariables()->whereHas('variable', fn ($q) => $q->where('env_variable', $env))->firstOrFail();
}

it('refuses to change MOD_ID or DST_MODS_OWN on a free server\'s Startup page, and lets an ordinary variable and an unchanged value through', function () {
    [, $server] = startupTrialServer(free: true);
    $modId = trialVariable($server, 'MOD_ID');
    $own = trialVariable($server, 'DST_MODS_OWN');
    $motd = trialVariable($server, 'MC_MOTD_LIKE');

    livewire(Startup::class)
        ->call('update', '731604991', $modId->id)
        ->assertNotified(FREE_MODS_MESSAGE)
        ->call('update', true, $own->id)
        ->assertNotified(FREE_MODS_MESSAGE)
        // not a mod variable
        ->call('update', 'Welcome', $motd->id)
        // what it already has: a page that sends every value again keeps working
        ->call('update', '', $modId->id)
        ->call('update', false, $own->id);

    expect($modId->refresh()->variable_value)->toBe('')
        ->and($own->refresh()->variable_value)->toBe('0')
        ->and($motd->refresh()->variable_value)->toBe('Welcome');
});

it('lets a paid server and a root admin change them, and a cleared mark opens it at once', function () {
    [, $paid] = startupTrialServer(free: false);
    livewire(Startup::class)->call('update', '731604991', trialVariable($paid, 'MOD_ID')->id);
    expect(trialVariable($paid, 'MOD_ID')->variable_value)->toBe('731604991');

    [, $free] = startupTrialServer(free: true);
    livewire(Startup::class)->call('update', '731604991', trialVariable($free, 'MOD_ID')->id)->assertNotified(FREE_MODS_MESSAGE);
    expect(trialVariable($free, 'MOD_ID')->variable_value)->toBe('');

    $free->free_trial = false;
    $free->save();
    Filament::setTenant($free->fresh());
    livewire(Startup::class)->call('update', '731604991', trialVariable($free, 'MOD_ID')->id);
    expect(trialVariable($free, 'MOD_ID')->variable_value)->toBe('731604991');

    [, $marked] = startupTrialServer(free: true);
    $admin = User::factory()->create();
    $admin->assignRole(Role::getRootAdmin());
    $this->actingAs($admin);
    livewire(Startup::class)->call('update', '42', trialVariable($marked, 'MOD_ID')->id);
    expect(trialVariable($marked, 'MOD_ID')->variable_value)->toBe('42');
});

it('keeps the mod variable list in one place and out of reach of a paid server', function () {
    expect(FreeTrialUploadGuard::MOD_VARIABLES)->toBe([
        'MC_MODPACK', 'MC_MODPACK_VERSION', 'MC_MODS', 'MC_LOADER', 'MC_LOADER_VERSION',
        'DST_MODS', 'DST_MOD_COLLECTION', 'DST_MOD_OPTIONS', 'DST_MODS_OWN',
        'MOD_ID',
    ]);

    [, $paid] = generateTestAccount();
    $guard = new FreeTrialUploadGuard();
    foreach (FreeTrialUploadGuard::MOD_VARIABLES as $env) {
        expect($guard->blocksModVariableChange($paid, $env, '', 'x'))->toBeFalse();
    }
});

// ---- The mod browser's pasted lists and Undo all (merged with the free trial in loomnode-1.0.0.3) ------

it('refuses Undo all on a free server (a free server changes no mod settings)', function () {
    [, $server] = modsServer(free: true, values: ['MC_MODS' => 'lithium,chunky']);

    livewire(Mods::class)->callAction('undoAll');

    expect(mcValue($server, 'MC_MODS'))->toBe('lithium,chunky');
});

// ---- The Add buttons look locked on a free server (2026-12-19) ----------------------------------------

it('greys the Add buttons on a free server, and the server still refuses a click', function () {
    [, $server] = modsServer(free: true);

    livewire(Mods::class)->loadTable()
        ->assertSeeHtml('opacity:.45;cursor:not-allowed')
        ->callTableAction('add', 'chunky')
        ->assertNotified(FREE_MODS_MESSAGE);

    expect(mcValue($server, 'MC_MODS'))->toBe('lithium');
});

it('leaves the Add buttons alone on a paid server', function () {
    modsServer(free: false);

    livewire(Mods::class)->loadTable()->assertDontSeeHtml('opacity:.45;cursor:not-allowed');
});

// ---- The Mod loader button looks locked on a free server (2026-12-21) ----------------------------------

it('greys the Mod loader button on a free server, and the dialog still ends in the refusal', function () {
    [, $server] = modsServer(free: true, values: ['MC_MODS' => ''], install: VANILLA_INSTALL);

    livewire(Mods::class)
        ->assertActionExists('modLoader', fn (Action $action) => $action->getTooltip() === trans('server/file.free_trial_locked')
            && ($action->getExtraAttributes()['style'] ?? '') === 'opacity:.45;cursor:not-allowed')
        ->callAction('modLoader', ['loader' => 'forge', 'loader_version' => 'latest'])
        ->assertNotified(FREE_MODS_MESSAGE);

    expect(mcValue($server, 'MC_LOADER'))->toBe('auto');
});

it('leaves the Mod loader button exactly as it was on a paid server', function () {
    modsServer(free: false, values: ['MC_MODS' => ''], install: VANILLA_INSTALL);

    livewire(Mods::class)
        ->assertActionExists('modLoader', fn (Action $action) => $action->getTooltip() === null && $action->getExtraAttributes() === []);
});
