<?php

namespace App\Traits\Filament;

use App\Enums\SubuserPermission;
use App\Enums\TablerIcon;
use App\Facades\Activity;
use App\Filament\Server\Pages\Console;
use App\Filament\Server\Pages\Mods;
use App\Models\Backup;
use App\Models\EggVariable;
use App\Models\Server;
use App\Models\ServerVariable;
use App\Models\User;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Services\Backups\InitiateBackupService;
use App\Services\Servers\FreeTrialUploadGuard;
use App\Services\Servers\ReinstallServerService;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Minecraft mods and modpacks (LoomNode, 2026-11-10; used by the Mods page and, for its Reinstall
 * button, by Settings). Only for a server whose egg has the stage 2 Minecraft settings (MC_MODS, MC_MODPACK).
 * The Panel only writes settings and starts a reinstall: the egg's installer does the downloading
 * (eggs/minecraft-install.sh) and records what it installed in .loomnode/install.
 */
trait ManagesMinecraftMods
{
    public const MODRINTH = 'https://api.modrinth.com/v2/';

    /** Mods the installer never installs: they tunnel the server through someone else's relay (Kyle, 11-10). */
    public const TUNNEL_MODS = ['e4mc', 'qANg5Jrr'];

    public const LOADERS = ['fabric' => 'Fabric', 'neoforge' => 'NeoForge', 'forge' => 'Forge'];

    public const MOD_SETTINGS = ['MC_MODPACK', 'MC_MODPACK_VERSION', 'MC_MODS', 'MC_LOADER', 'MC_LOADER_VERSION'];

    /** @var array<string, string>|null */
    private ?array $installInfo = null;

    abstract public function getRecord(): Server;

    protected static function hasMinecraftMods(Server $server): bool
    {
        $env = $server->egg->variables()->pluck('env_variable')->all();

        return in_array('MC_MODS', $env, true) && in_array('MC_MODPACK', $env, true);
    }

    /**
     * One of the mod settings. Since 2026-11-13 the egg hides them from Game Settings (not viewable, not
     * editable there or through the client API): the Mods page is the one place that changes them, behind
     * the same permissions, so nothing skips its backup step.
     */
    protected function minecraftVariable(string $env): ?ServerVariable
    {
        abort_unless(in_array($env, self::MOD_SETTINGS, true), 403);

        $server = $this->getRecord();
        $server->ensureVariablesExist();

        /** @var ?ServerVariable $variable */
        $variable = $server->serverVariables()
            ->whereHas('variable', fn (Builder $query) => $query->where('env_variable', $env))
            ->first();

        return $variable;
    }

    /** A server running only on free sats may not install or change mods (LoomNode's free trial); root admins may. */
    protected function modsBlockedOnFreeServer(): bool
    {
        return (new FreeTrialUploadGuard())->modsBlocked($this->getRecord(), user());
    }

    /** Says why (the one line) and returns true when this server may not install or change mods. */
    protected function freeServerModsRefused(): bool
    {
        if (!$this->modsBlockedOnFreeServer()) {
            return false;
        }

        Notification::make()->title(trans('server/file.free_trial_mods'))->danger()->send();

        return true;
    }

    /**
     * Saves one of the Minecraft settings the way Game Settings does (the setting's own rules, the
     * activity log), without the "old -> new" notice. False when it didn't pass; the reason is shown.
     */
    protected function setMinecraftVariable(string $env, string $value): bool
    {
        $server = $this->getRecord();
        abort_unless(user()?->can(SubuserPermission::StartupUpdate, $server), 403);
        $variable = $this->minecraftVariable($env);
        abort_unless($variable !== null, 403);

        $original = (string) $variable->variable_value;
        if ($original === $value) {
            return true;
        }

        // The one place every Mods page save goes through: a server running only on free sats is unmodded
        // (LoomNode's free trial), so a change is refused here, whatever called it.
        if ($this->freeServerModsRefused()) {
            return false;
        }

        $validator = Validator::make(['variable_value' => $value], ['variable_value' => $variable->variable->rules]);
        if ($validator->fails()) {
            Notification::make()
                ->title(trans('server/startup.validation_fail', ['variable' => $variable->variable->shortName()]))
                ->body(implode(', ', $validator->errors()->all()))
                ->danger()
                ->send();

            return false;
        }

        $variable->forceFill(['variable_value' => $value])->saveOrFail();
        Activity::event('server:startup.edit')
            ->property([
                'variable' => $env,
                'old' => EggVariable::forActivity($env, $original),
                'new' => EggVariable::forActivity($env, $value),
            ])
            ->log();

        return true;
    }

    /**
     * What the egg's installer recorded in .loomnode/install: type, loader, minecraft, pack, pack_slug,
     * pack_version, pack_version_id, mods. Empty when the server hasn't been installed by the stage 2 egg
     * or the node can't be reached. Kept for 20 seconds, so a page that asks on every click stays quick.
     *
     * @return array<string, string>
     */
    protected function installInfo(): array
    {
        if ($this->installInfo !== null) {
            return $this->installInfo;
        }

        $server = $this->getRecord();

        return $this->installInfo = Cache::remember('loomnode:install:' . $server->id, now()->addSeconds(20), function () use ($server) {
            $info = [];
            try {
                $content = Container::getInstance()->make(DaemonFileRepository::class)->setServer($server)->getContent('.loomnode/install', 4096);
                foreach (preg_split('/\r?\n/', $content) ?: [] as $line) {
                    if (preg_match('/^([a-z_]+)=(.*)$/', $line, $m)) {
                        $info[$m[1]] = trim($m[2]);
                    }
                }
            } catch (Throwable) {
                // not installed by the stage 2 egg, or the node is unreachable: the page explains it
            }

            return $info;
        });
    }

    /**
     * Modrinth's answer, cached for 10 minutes; null when it can't be reached.
     *
     * @param  array<string, mixed>  $query
     * @return array<mixed>|null
     */
    protected static function modrinth(string $path, array $query = []): ?array
    {
        return Cache::remember(self::modrinthKey($path, $query), now()->addMinutes(10), function () use ($path, $query) {
            try {
                $response = Http::withUserAgent('LoomNode/1.0 (support@loomnode.cloud)')->timeout(10)->get(self::MODRINTH . $path, $query);

                return $response->successful() ? $response->json() : null;
            } catch (Throwable) {
                return null;
            }
        }) ?: null;
    }

    /** @param  array<string, mixed>  $query */
    private static function modrinthKey(string $path, array $query): string
    {
        return 'loomnode:modrinth:' . md5($path . '?' . http_build_query($query));
    }

    /**
     * Several Modrinth answers at once, asked side by side (ten at a time) and cached like modrinth(), so a
     * list of mods costs about as long as one question. Unlike modrinth(), an empty answer stays an empty
     * array: "no versions" is an answer here. Null for one that can't be reached.
     *
     * @param  array<string, array{0: string, 1: array<string, mixed>}>  $requests  key => [path, query]
     * @return array<string, array<mixed>|null>
     */
    protected static function modrinthMany(array $requests): array
    {
        $answers = [];
        $missing = [];
        foreach ($requests as $key => [$path, $query]) {
            $cached = Cache::get(self::modrinthKey($path, $query));
            if (is_array($cached)) {
                $answers[$key] = $cached;
            } else {
                $missing[$key] = [$path, $query];
            }
        }

        foreach (array_chunk($missing, 10, true) as $chunk) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($chunk) {
                    foreach ($chunk as $key => [$path, $query]) {
                        $pool->as((string) $key)->withUserAgent('LoomNode/1.0 (support@loomnode.cloud)')->timeout(10)->get(self::MODRINTH . $path, $query);
                    }
                });
            } catch (Throwable) {
                $responses = [];
            }
            foreach ($chunk as $key => [$path, $query]) {
                $response = $responses[(string) $key] ?? null;
                $json = $response instanceof Response && $response->successful() ? $response->json() : null;
                if (is_array($json)) {
                    Cache::put(self::modrinthKey($path, $query), $json, now()->addMinutes(10));
                }
                $answers[$key] = is_array($json) ? $json : null;
            }
        }

        return $answers;
    }

    // ---- What is set against what is installed ----------------------------------------------------------

    /** @return string[] the Mods setting as a list ("slug" or "slug@version") */
    protected function currentMods(): array
    {
        $value = (string) $this->minecraftVariable('MC_MODS')?->variable_value;

        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;]/', $value) ?: []))));
    }

    /** The Modpack setting as the installer reads it: a Modrinth slug, also when a link was typed. */
    protected function wantedPack(): string
    {
        $value = (string) $this->minecraftVariable('MC_MODPACK')?->variable_value;
        $value = (string) preg_replace('#/.*#', '', (string) preg_replace('#^https?://modrinth\.com/modpack/#', '', trim($value)));

        return (string) preg_replace('/[^A-Za-z0-9_-]/', '', $value);
    }

    /**
     * How the mod settings differ from what the last install put on the server.
     *  - add / remove: mods in the list ("slug" or "slug@version")
     *  - safe:  other changes that leave the world alone, as text (a loader on a vanilla server, a loader version)
     *  - risky: changes that can take things out of the world or change its Minecraft version, as text
     *           (another modpack or pack version, no modpack any more, another loader)
     *
     * @return array{add: string[], remove: string[], safe: string[], risky: string[]}
     */
    protected function pendingChanges(): array
    {
        $info = $this->installInfo();
        $want = $this->currentMods();
        $changes = ['add' => $want, 'remove' => [], 'safe' => [], 'risky' => []];
        if (array_key_exists('mods', $info)) {
            $have = array_values(array_filter(explode(',', $info['mods'])));
            $lower = fn (array $list) => array_map('strtolower', $list);
            $slugs = fn (array $list) => array_map(fn ($mod) => strtolower(explode('@', $mod)[0]), $list);
            // another version of a mod that stays is a change ("+ Lithium 0.14"), not a removal
            $changes['add'] = array_values(array_filter($want, fn ($mod) => !in_array(strtolower($mod), $lower($have), true)));
            $changes['remove'] = array_values(array_filter($have, fn ($mod) => !in_array(strtolower(explode('@', $mod)[0]), $slugs($want), true)));
        }
        // installed before the installer recorded its mod list: the whole list counts as waiting

        $pack = $this->wantedPack();
        $hadPack = $info['pack_slug'] ?? '';
        $hadName = ($info['pack'] ?? '') ?: $hadPack;
        if (strtolower($pack) !== strtolower($hadPack)) {
            $changes['risky'][] = match (true) {
                $pack === '' => '− modpack ' . $hadName,
                $hadPack === '' => '+ modpack ' . self::packTitle($pack),
                default => 'modpack ' . $hadName . ' → ' . self::packTitle($pack),
            };
        } elseif ($pack !== '') {
            $version = (string) $this->minecraftVariable('MC_MODPACK_VERSION')?->variable_value;
            if ($version !== '' && $version !== 'latest' && !in_array($version, [$info['pack_version'] ?? '', $info['pack_version_id'] ?? ''], true)) {
                $changes['risky'][] = $hadName . ' ' . ($info['pack_version'] ?? '') . ' → ' . $version;
            }
        }

        if ($pack === '' && $info !== []) {
            $loader = (string) $this->minecraftVariable('MC_LOADER')?->variable_value;
            $had = $info['loader'] ?? '';
            if (array_key_exists($loader, self::LOADERS) && $had !== '' && $had !== $loader) {
                if ($had === 'vanilla') {
                    if ($want === []) {
                        $changes['safe'][] = '+ ' . self::LOADERS[$loader] . ' mod loader';
                    }
                } else {
                    $changes['risky'][] = 'mod loader ' . (self::LOADERS[$had] ?? $had) . ' → ' . self::LOADERS[$loader];
                }
            }
            $loaderVersion = (string) $this->minecraftVariable('MC_LOADER_VERSION')?->variable_value;
            if ($loaderVersion !== '' && $loaderVersion !== 'latest' && $had !== 'vanilla' && $had !== '' && $loaderVersion !== ($info['loader_version'] ?? '')) {
                $changes['safe'][] = 'loader version ' . ($info['loader_version'] ?? '') . ' → ' . $loaderVersion;
            }
        }

        return $changes;
    }

    protected function pendingCount(): int
    {
        return array_sum(array_map('count', $this->pendingChanges()));
    }

    /**
     * The waiting changes in one line. A long pasted list doesn't fill the page: past 12 added mods only the
     * first 10 are named (Your mods has them all); changes to the modpack or loader and removals are always named.
     */
    protected function pendingSummary(): string
    {
        $pending = $this->pendingChanges();
        $named = count($pending['add']) > 12 ? array_slice($pending['add'], 0, 10) : $pending['add'];
        self::rememberTitles([...$named, ...$pending['remove']]);
        $added = array_map(fn ($mod) => '+ ' . self::modTitle($mod), $named);
        if (count($pending['add']) > 12) {
            $added[] = 'and ' . (count($pending['add']) - 10) . ' more (see Your mods)';
        }

        return implode(', ', [
            ...$pending['risky'],
            ...$pending['safe'],
            ...$added,
            ...array_map(fn ($mod) => '− ' . self::modTitle($mod), $pending['remove']),
        ]);
    }

    /** Why the next install could cost something in the world; '' when it can't. */
    protected function pendingRisk(): string
    {
        $pending = $this->pendingChanges();

        return match (true) {
            $pending['risky'] !== [] => 'Changing the modpack or the mod loader takes out the blocks, machines and items of every mod that goes, for good, and a world can break on another Minecraft version.',
            $pending['remove'] !== [] => 'Removing a mod takes everything it added (blocks, machines, items in chests) out of the world for good; putting the mod back later doesn\'t bring them back.',
            default => '',
        };
    }

    /**
     * The Minecraft version(s) the next install would put on the server, chosen the way the installer chooses;
     * [] when it stays the same or isn't known. A pack version can list several; the installer uses its index.
     *
     * @return string[]
     */
    protected function nextMinecraft(): array
    {
        $info = $this->installInfo();
        $pack = $this->wantedPack();
        if ($pack !== '') {
            $version = (string) $this->minecraftVariable('MC_MODPACK_VERSION')?->variable_value ?: 'latest';
            // the installer keeps the installed pack version on "latest" (Update modpack moves it)
            if ($version === 'latest' && strtolower($pack) === strtolower($info['pack_slug'] ?? '')) {
                return [];
            }
            $versions = collect(self::modrinth('project/' . $pack . '/version') ?? []);
            $pick = $version === 'latest'
                ? ($versions->firstWhere('version_type', 'release') ?? $versions->first())
                : $versions->first(fn ($v) => ($v['version_number'] ?? null) === $version || ($v['id'] ?? null) === $version);

            return array_values(array_filter((array) ($pick['game_versions'] ?? []), 'is_string'));
        }
        // read only here: Minecraft version is a Game Settings setting, not one of the mod settings
        /** @var ?ServerVariable $setting */
        $setting = $this->getRecord()->serverVariables()
            ->whereHas('variable', fn (Builder $query) => $query->where('env_variable', 'VANILLA_VERSION'))
            ->first();
        $minecraft = (string) $setting?->variable_value ?: 'latest';
        if ($minecraft === 'latest' || $minecraft === 'snapshot') {
            $newest = collect(self::modrinth('tag/game_version') ?? [])
                ->first(fn ($tag) => $minecraft === 'snapshot' || ($tag['version_type'] ?? '') === 'release');

            return $newest ? [(string) $newest['version']] : [];
        }

        return [$minecraft];
    }

    /**
     * [saved by, next] when the next install moves to an older Minecraft than the one that saved the world.
     * Worlds can't go back, so the installer then keeps the world in its own folder and the server starts a new
     * one (Kyle 11-14: "go automatic"). null when not, or when the versions aren't known.
     *
     * @return array{0: string, 1: string}|null
     */
    protected function worldGoesBack(): ?array
    {
        $old = $this->installInfo()['minecraft'] ?? '';
        $next = $this->nextMinecraft();
        if ($old === '' || $next === [] || in_array($old, $next, true)) {
            return null;
        }
        $dates = collect(self::modrinth('tag/game_version') ?? [])->mapWithKeys(fn ($tag) => [(string) ($tag['version'] ?? '') => (string) ($tag['date'] ?? '')]);
        if (!$dates->has($old)) {
            return null;
        }
        foreach ($next as $version) {
            if (!$dates->has($version) || $dates[$version] >= $dates[$old]) {
                return null;
            }
        }

        return [$old, $next[0]];
    }

    /** The sentence for the install dialogs; '' when the world stays. */
    protected function worldGoesBackNote(): string
    {
        $back = $this->worldGoesBack();

        return $back === null ? '' : 'This goes from Minecraft ' . $back[0] . ' to the older ' . $back[1] . ', and a world can\'t go back to an older version: '
            . 'your world is kept in its own folder (its name ends in -' . $back[0] . ') and the server starts a new world. '
            . 'Going back to Minecraft ' . $back[0] . ' later brings it back (Files: rename the folder). ';
    }

    /**
     * Installs that can take things out of the world back up first. Also when the install record has no
     * mod list yet: then nobody knows what would be removed. A server that was never installed has no world.
     */
    protected function installNeedsBackup(): bool
    {
        $info = $this->installInfo();

        return $info !== [] && ($this->pendingRisk() !== '' || !array_key_exists('mods', $info));
    }

    /** May this user start the install that is waiting? One that backs up first also needs the right to back up. */
    protected function canInstall(): bool
    {
        $server = $this->getRecord();

        return (bool) user()?->can(SubuserPermission::SettingsReinstall, $server)
            && (!$this->installNeedsBackup() || $server->backup_limit <= 0 || user()->can(SubuserPermission::BackupCreate, $server));
    }

    protected function backupName(): string
    {
        return mb_substr('Before: ' . ($this->pendingSummary() ?: 'reinstall'), 0, 120);
    }

    /**
     * Looks up, in one question to Modrinth, the names of the mods no page has shown yet (after a cache clear
     * the list would read "jei, terrablender"), so modTitle() has them. Nothing when Modrinth can't be reached.
     *
     * @param  string[]  $entries  "slug" or "slug@version"
     */
    protected static function rememberTitles(array $entries): void
    {
        $untitled = array_values(array_unique(array_filter(
            array_map(fn (string $entry) => strtolower(explode('@', $entry)[0]), $entries),
            fn (string $slug) => $slug !== '' && !Cache::has('loomnode:modrinth:title:' . $slug),
        )));
        foreach (array_chunk($untitled, 100) as $chunk) {
            foreach (self::modrinth('projects', ['ids' => json_encode($chunk)]) ?? [] as $project) {
                $title = is_array($project) ? mb_substr((string) ($project['title'] ?? ''), 0, 80) : '';
                if ($title === '') {
                    continue;
                }
                // the list can hold a mod by its slug or by its id
                foreach (array_filter([(string) ($project['slug'] ?? ''), (string) ($project['id'] ?? '')]) as $key) {
                    Cache::put('loomnode:modrinth:title:' . strtolower($key), $title, now()->addDay());
                }
            }
        }
    }

    protected static function modTitle(string $entry): string
    {
        $slug = explode('@', $entry)[0];

        return (Cache::get('loomnode:modrinth:title:' . strtolower($slug)) ?? $slug) . ($slug !== $entry ? ' ' . explode('@', $entry, 2)[1] : '');
    }

    protected static function packTitle(string $slug): string
    {
        return Cache::get('loomnode:modrinth:title:' . strtolower($slug)) ?? $slug;
    }

    protected function reinstallNow(Server $server): void
    {
        try {
            Container::getInstance()->make(ReinstallServerService::class)->handle($server);
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title(trans('server/setting.reinstall.notification_fail'))->body($exception->getMessage())->danger()->send();

            return;
        }
        Cache::forget('loomnode:install:' . $server->id);
        Activity::event('server:settings.reinstall')->log();
        Notification::make()->title(trans('server/setting.reinstall.notification_start'))->body('Watch it in the Console, then press Start.')->success()->send();
        redirect(Console::getUrl());
    }

    /**
     * A backup first, then the reinstall once the backup is done (the queue watches it). For installs that
     * can take things out of the world, like removing a mod. Without backup slots it reinstalls right away.
     */
    protected function backupThenReinstall(Server $server, string $backupName): void
    {
        if ($server->backup_limit <= 0) {
            $this->reinstallNow($server);

            return;
        }
        try {
            $backup = Container::getInstance()->make(InitiateBackupService::class)->setIgnoredFiles([])->handle($server, $backupName, true);
            Activity::event('server:backup.start')->subject($backup)->property(['name' => $backup->name, 'locked' => false])->log();
        } catch (Throwable $exception) {
            Notification::make()->title('The backup couldn\'t start, so nothing was installed')->body($exception->getMessage())->danger()->send();

            return;
        }
        $serverId = $server->id;
        $backupId = $backup->id;
        $userId = user()?->id;
        dispatch(static fn () => Mods::continueInstallAfterBackup($serverId, $backupId, $userId, 0))->delay(now()->addSeconds(20));
        Notification::make()->title('Backing up first')->body('The install starts by itself when the backup is done, usually within a few minutes. Watch the Console.')->success()->send();
        redirect(Console::getUrl());
    }

    /**
     * Runs on the queue every 20 s after backupThenReinstall() until the backup is done (at most 30 minutes):
     * a good backup starts the reinstall; after a failed or stuck one nothing is installed and the user is told.
     */
    public static function continueInstallAfterBackup(int $serverId, int $backupId, ?int $userId, int $attempt): void
    {
        $server = Server::query()->find($serverId);
        $backup = Backup::query()->find($backupId);
        if (!$server) {
            return;
        }

        if ($backup && $backup->completed_at === null && $attempt < 90) {
            dispatch(static fn () => Mods::continueInstallAfterBackup($serverId, $backupId, $userId, $attempt + 1))->delay(now()->addSeconds(20));

            return;
        }

        if ($backup && $backup->completed_at !== null && $backup->is_successful) {
            Container::getInstance()->make(ReinstallServerService::class)->handle($server);
            Cache::forget('loomnode:install:' . $server->id);
            self::logQueued(fn () => Activity::event('server:settings.reinstall')->subject($server)->property(['reason' => 'mods changed'])->log());

            return;
        }

        // The backup failed, vanished or took too long: install nothing, the changes stay waiting.
        $user = $userId ? User::query()->find($userId) : null;
        if ($user) {
            self::logQueued(fn () => Notification::make()
                ->title('Mods were not installed on ' . $server->name)
                ->body('The backup didn\'t complete, so nothing was changed. Your changes are still waiting on the Mods page; press Install changes to try again.')
                ->danger()
                ->sendToDatabase($user));
        }
    }

    /**
     * The pack's newest release for this server's Minecraft version and loader, and the newest of all.
     *
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null}
     */
    protected function packVersions(): array
    {
        $info = $this->installInfo();
        $slug = $info['pack_slug'] ?? '';
        if ($slug === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $slug)) {
            return [null, null];
        }
        $pick = fn (array $versions) => collect($versions)->firstWhere('version_type', 'release') ?? ($versions[0] ?? null);
        $same = self::modrinth('project/' . $slug . '/version', array_filter([
            'game_versions' => ($info['minecraft'] ?? '') !== '' ? json_encode([$info['minecraft']]) : null,
            'loaders' => ($info['loader'] ?? '') !== '' ? json_encode([$info['loader']]) : null,
        ]));
        $all = self::modrinth('project/' . $slug . '/version');

        return [$same ? $pick($same) : null, $all ? $pick($all) : null];
    }

    protected function packUpdateAvailable(): bool
    {
        $info = $this->installInfo();
        [$same] = $this->packVersions();

        return ($info['pack_slug'] ?? '') !== '' && $same !== null && $same['id'] !== ($info['pack_version_id'] ?? '');
    }

    protected function updatePackAction(): Action
    {
        return Action::make('loomnode_update_pack')
            ->label('Update modpack')
            ->icon(TablerIcon::Refresh)
            ->visible(fn () => self::hasMinecraftMods($this->getRecord())
                && filled($this->minecraftVariable('MC_MODPACK')?->variable_value)
                && user()?->can(SubuserPermission::StartupUpdate, $this->getRecord())
                && user()->can(SubuserPermission::SettingsReinstall, $this->getRecord())
                && user()->can(SubuserPermission::BackupCreate, $this->getRecord()))
            ->modalHeading('Update modpack')
            ->modalSubmitActionLabel('Back up and update')
            ->modalSubmitAction(fn (Action $action) => $action->disabled(!$this->packUpdateAvailable()))
            ->schema(fn () => [
                TextEntry::make('loomnode_pack_state')
                    ->hiddenLabel()
                    ->state(function () {
                        $info = $this->installInfo();
                        if (($info['pack_slug'] ?? '') === '') {
                            return ['The pack isn\'t installed yet: press Install changes on the Mods page first.'];
                        }
                        [$same, $all] = $this->packVersions();
                        $lines = ['Installed: ' . ($info['pack'] ?? '') . ' ' . ($info['pack_version'] ?? '') . ' (Minecraft ' . ($info['minecraft'] ?? '?') . ').'];
                        if ($same === null) {
                            $lines[] = 'Modrinth can\'t be reached right now, or it lists no version for this Minecraft version.';
                        } elseif ($same['id'] === ($info['pack_version_id'] ?? '')) {
                            $lines[] = 'This is the newest release for Minecraft ' . ($info['minecraft'] ?? '') . '. Nothing to update.';
                        } else {
                            $lines[] = 'Newest for Minecraft ' . ($info['minecraft'] ?? '') . ': ' . $same['version_number'] . '.';
                            $backup = $this->getRecord()->backup_limit > 0
                                ? 'First a backup is made (when all backup slots are used, the oldest unlocked one is replaced).'
                                : 'This server has no backup slots, so no backup is made first.';
                            $lines[] = $backup . ' Then the server stops and reinstalls at the new version. Your world stays, and configs you changed are kept unless the new version replaces them. Press Start when the install is done.';
                        }
                        if ($all !== null && $same !== null && $all['id'] !== $same['id'] && !in_array($info['minecraft'] ?? '', $all['game_versions'] ?? [], true)) {
                            $lines[] = 'There is also ' . $all['version_number'] . ' for Minecraft ' . implode(', ', $all['game_versions'] ?? []) . '. Moving to another Minecraft version can break a world, so that isn\'t done here: use Change version on the Modpack tab for it.';
                        }

                        return $lines;
                    })
                    ->listWithLineBreaks(),
            ])
            ->action(function () {
                $server = $this->getRecord();
                abort_unless(user()?->can(SubuserPermission::StartupUpdate, $server)
                    && user()->can(SubuserPermission::SettingsReinstall, $server)
                    && user()->can(SubuserPermission::BackupCreate, $server), 403);
                if ($this->freeServerModsRefused()) {
                    return;
                }
                if (!$this->packUpdateAvailable()) {
                    return;
                }
                [$same] = $this->packVersions();
                $variable = $this->minecraftVariable('MC_MODPACK_VERSION');
                abort_unless($variable !== null, 403);
                $old = $variable->variable_value;
                $version = preg_match('/^[A-Za-z0-9._+-]{1,64}$/', $same['version_number']) ? $same['version_number'] : $same['id'];

                $backup = null;
                if ($server->backup_limit > 0) {
                    try {
                        $backup = Container::getInstance()->make(InitiateBackupService::class)->setIgnoredFiles([])
                            ->handle($server, 'Before modpack update to ' . mb_substr($version, 0, 60), true);
                        Activity::event('server:backup.start')->subject($backup)->property(['name' => $backup->name, 'locked' => false])->log();
                    } catch (Throwable $exception) {
                        Notification::make()->title('The backup couldn\'t start, so nothing was updated')->body($exception->getMessage())->danger()->send();

                        return;
                    }
                }

                if (!$this->setMinecraftVariable('MC_MODPACK_VERSION', $version)) {
                    return;
                }

                if ($backup === null) {
                    $this->reinstallNow($server);

                    return;
                }
                $serverId = $server->id;
                $backupId = $backup->id;
                $oldVersion = $old ?? '';
                dispatch(static fn () => Mods::continuePackUpdate($serverId, $backupId, $oldVersion, 0))->delay(now()->addSeconds(20));
                Notification::make()->title('Backing up first')->body('The update starts by itself when the backup is done, usually within a few minutes. Watch the Console.')->success()->send();
                redirect(Console::getUrl());
            });
    }

    /**
     * Runs on the queue every 20 s after "Update modpack" until the backup is done (at most 30 minutes):
     * a good backup starts the reinstall; a failed or stuck one puts the old pack version back, so nothing changes.
     */
    public static function continuePackUpdate(int $serverId, int $backupId, string $oldVersion, int $attempt): void
    {
        $server = Server::query()->find($serverId);
        $backup = Backup::query()->find($backupId);
        if (!$server) {
            return;
        }

        if ($backup && $backup->completed_at === null && $attempt < 90) {
            dispatch(static fn () => Mods::continuePackUpdate($serverId, $backupId, $oldVersion, $attempt + 1))->delay(now()->addSeconds(20));

            return;
        }

        if ($backup && $backup->completed_at !== null && $backup->is_successful) {
            Container::getInstance()->make(ReinstallServerService::class)->handle($server);
            Cache::forget('loomnode:install:' . $server->id);
            self::logQueued(fn () => Activity::event('server:settings.reinstall')->subject($server)->property(['reason' => 'modpack update'])->log());

            return;
        }

        // The backup failed, vanished or took too long: undo the version change.
        $server->serverVariables()
            ->whereHas('variable', fn (Builder $query) => $query->where('env_variable', 'MC_MODPACK_VERSION'))
            ->update(['variable_value' => $oldVersion]);
        self::logQueued(fn () => Activity::event('server:startup.edit')->subject($server)->property(['variable' => 'MC_MODPACK_VERSION', 'old' => null, 'new' => $oldVersion, 'reason' => 'modpack update cancelled: the backup did not complete'])->log());
    }

    /** Activity from the queue has no request (and so no IP); the log entry is a bonus, never a reason to fail. */
    private static function logQueued(callable $log): void
    {
        try {
            $log();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
