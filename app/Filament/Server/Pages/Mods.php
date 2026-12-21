<?php

namespace App\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Enums\TablerIcon;
use App\Models\Server;
use App\Traits\Filament\CanCustomizeHeaderActions;
use App\Traits\Filament\ManagesMinecraftMods;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\ArrayRecord;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

/**
 * Mods for a Minecraft server (LoomNode, 2026-11-13; before that a button on Game Settings).
 *
 * Browse searches Modrinth for mods that run on a server, for this server's loader and Minecraft
 * version; Add and Remove write the Mods setting (MC_MODS: "slug" or "slug@version", comma-separated).
 * Nothing is downloaded here: "Install changes" reinstalls, and the egg's installer fetches the list
 * and whatever those mods need. Shown only for a server whose egg has the stage 2 Minecraft settings.
 */
class Mods extends Page implements HasTable
{
    use CanCustomizeHeaderActions;
    use InteractsWithTable;
    use ManagesMinecraftMods;

    private const PER_PAGE = 20;

    /** Modrinth's mod categories, without "library": libraries come along when a mod needs them. */
    private const CATEGORIES = [
        'adventure' => 'Adventure', 'decoration' => 'Decoration', 'economy' => 'Economy', 'equipment' => 'Equipment',
        'food' => 'Food', 'game-mechanics' => 'Game mechanics', 'magic' => 'Magic', 'management' => 'Management',
        'minigame' => 'Minigame', 'mobs' => 'Mobs', 'optimization' => 'Optimization', 'social' => 'Social',
        'storage' => 'Storage', 'technology' => 'Technology', 'transportation' => 'Transportation',
        'utility' => 'Utility', 'worldgen' => 'World generation', 'cursed' => 'Cursed',
    ];

    private const SORTS = ['downloads' => 'Most downloaded', 'follows' => 'Most followed', 'newest' => 'Newest', 'updated' => 'Recently updated'];

    private const SLUG = '/^[A-Za-z0-9_.+-]{1,64}$/';

    protected static string|BackedEnum|null $navigationIcon = TablerIcon::Puzzle;

    // right after Game Settings (10); Settings shares 11 and sorts behind it
    protected static ?int $navigationSort = 11;

    public ?string $activeTab = 'browse';

    /** What was searched on each tab, so going back to a tab brings its search back. @var array<string, string> */
    public array $tabSearches = [];

    /** @var array<string, string>|null mods in the list that won't install here, by lowercase slug => why */
    private ?array $listMisfits = null;

    /** Set while the table loads: Modrinth didn't answer. */
    private bool $modrinthDown = false;

    /** What the last pasted list came to, shown at the top until it's closed or the next paste: @var array{added?: string[], skipped?: array<int, array{name: string, why: string}>, loader?: string} */
    public array $lastPaste = [];

    /** The id of the last paste notice, closed when the next one comes so old notices don't stay. */
    public string $pasteNotice = '';

    public static function canAccess(): bool
    {
        /** @var ?Server $server */
        $server = Filament::getTenant();

        return parent::canAccess() && $server !== null && !$server->isInConflictState()
            && user()?->can(SubuserPermission::StartupRead, $server) && self::hasMinecraftMods($server);
    }

    public function mount(): void
    {
        abort_unless(user()?->can(SubuserPermission::StartupRead, $this->getRecord()) && self::hasMinecraftMods($this->getRecord()), 403);
    }

    public function getRecord(): Server
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server;
    }

    public function getTitle(): string
    {
        return 'Mods';
    }

    public static function getNavigationLabel(): string
    {
        return 'Mods';
    }

    private function canEdit(): bool
    {
        return (bool) user()?->can(SubuserPermission::StartupUpdate, $this->getRecord());
    }

    // ---- What the server runs and what the list says ----------------------------------------------------

    /**
     * The loader and Minecraft version mods must fit.
     *  - vanilla: no mod loader is installed yet
     *  - choose:  the loader can still be picked here (vanilla, and nothing has fixed one yet)
     *  - pack:    a modpack is picked but not installed, so its loader isn't known yet
     *
     * @return array{loader: string, minecraft: string, vanilla: bool, choose: bool, pack: bool}
     */
    protected function modTarget(): array
    {
        $info = $this->installInfo();
        $installed = $info['loader'] ?? '';
        $vanilla = $installed === '' || $installed === 'vanilla';
        $wanted = (string) $this->minecraftVariable('MC_LOADER')?->variable_value;
        $choose = $vanilla && !array_key_exists($wanted, self::LOADERS);
        $picked = (string) ($this->tableFilters['loader']['value'] ?? '');

        return [
            'loader' => !$vanilla ? $installed : (!$choose ? $wanted : (array_key_exists($picked, self::LOADERS) ? $picked : 'fabric')),
            'minecraft' => $info['minecraft'] ?? '',
            'vanilla' => $vanilla,
            'choose' => $choose,
            'pack' => $this->wantedPack() !== '' && strtolower($this->wantedPack()) !== strtolower($info['pack_slug'] ?? ''),
        ];
    }

    // ---- The page ----------------------------------------------------------------------------------------

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Callout::make(trans('server/file.free_trial_mods'))
                ->warning()
                ->key('freeTrial')
                ->visible(fn () => $this->modsBlockedOnFreeServer()),
            Callout::make(fn () => $this->aboutHeading())
                ->description(fn () => $this->aboutText())
                ->info()
                ->key('about')
                ->actions([$this->addListAction(), $this->modLoaderAction()]),
            Callout::make(fn () => $this->lastPasteHeading())
                ->description(fn () => $this->lastPasteText())
                ->color(fn () => ($this->lastPaste['skipped'] ?? []) === [] ? 'success' : 'warning')
                ->icon(TablerIcon::ClipboardList)
                ->key('lastPaste')
                ->actions([$this->closePasteAction()])
                ->visible(fn () => $this->lastPaste !== []),
            Callout::make(fn () => count($this->listMisfits()) === 1
                ? '1 mod in your list won\'t install on this server'
                : count($this->listMisfits()) . ' mods in your list won\'t install on this server')
                ->description(fn () => $this->misfitSummary() . '. The install skips them. Remove them, or pick a version that fits with Version on Your mods.')
                ->danger()
                ->key('misfits')
                ->visible(fn () => $this->listMisfits() !== []),
            Callout::make(fn () => $this->pendingCount() === 1 ? '1 change waiting to be installed' : $this->pendingCount() . ' changes waiting to be installed')
                ->description(fn () => $this->pendingSummary() . '. '
                    . ($this->pendingRisk() !== '' ? $this->pendingRisk() . ' ' : '')
                    . ($this->canInstall()
                        ? 'Pick everything you want first, then install it in one go.'
                        : 'Someone who may reinstall this server' . ($this->installNeedsBackup() ? ' and make backups' : '') . ' has to install them; ask the owner.'))
                ->warning()
                ->key('pendingChanges')
                ->actions([$this->installAction(), $this->undoAllAction()])
                ->visible(fn () => $this->pendingCount() > 0),
            Tabs::make('Mods')
                ->key('modTabs')
                ->livewireProperty('activeTab')
                ->tabPanels(false)
                ->contained(false)
                ->tabs([
                    'browse' => Tab::make('browse')->label('Browse')->icon(TablerIcon::Search),
                    'yours' => Tab::make('yours')->label('Your mods')->icon(TablerIcon::Puzzle)->badge(fn () => count($this->currentMods()) ?: null),
                    'pack' => Tab::make('pack')->label('Modpack')->icon(TablerIcon::Package),
                ]),
            Callout::make(fn () => $this->packHeading())
                ->description(fn () => $this->packText())
                ->color('gray')
                ->icon(TablerIcon::Package)
                ->key('pack')
                ->actions([$this->changePackVersionAction(), $this->removePackAction()])
                ->visible(fn () => $this->activeTab === 'pack'),
            EmbeddedTable::make(),
        ]);
    }

    private function packHeading(): string
    {
        $info = $this->installInfo();
        $pack = $this->wantedPack();
        if ($pack === '') {
            return ($info['pack_slug'] ?? '') !== '' ? 'No modpack any more (still installed: ' . (($info['pack'] ?? '') ?: $info['pack_slug']) . ')' : 'No modpack';
        }
        if (strtolower($pack) !== strtolower($info['pack_slug'] ?? '')) {
            return self::packTitle($pack) . ' · waiting for install';
        }

        return (($info['pack'] ?? '') ?: $pack) . ' ' . ($info['pack_version'] ?? '') . ' · Minecraft ' . ($info['minecraft'] ?? '?') . ' · ' . (self::LOADERS[$info['loader'] ?? ''] ?? ($info['loader'] ?? ''));
    }

    private function packText(): string
    {
        if ($this->wantedPack() === '') {
            return 'A modpack is a ready-made set of mods that brings its own Minecraft version and mod loader. Pick one below, or add single mods on the Browse tab. Players install the same pack to join.';
        }

        return 'A server runs one modpack. It keeps its pack version on every reinstall until you press Update modpack (top of the page) or pick another version here. Single mods from the Browse tab go on top of the pack.';
    }

    private function aboutHeading(): string
    {
        $info = $this->installInfo();
        $target = $this->modTarget();
        if ($target['minecraft'] === '') {
            return 'Install this server once first';
        }
        if ($target['pack']) {
            return 'Install the modpack first';
        }
        if (($info['type'] ?? '') === 'modrinth') {
            return 'On top of ' . (($info['pack'] ?? '') ?: 'the modpack') . ': ' . self::LOADERS[$target['loader']] . ' mods for Minecraft ' . $target['minecraft'];
        }
        if ($target['vanilla']) {
            return 'Vanilla Minecraft ' . $target['minecraft'] . ' · adding mods makes it a ' . self::LOADERS[$target['loader']] . ' server';
        }

        return self::LOADERS[$target['loader']] . ' mods for Minecraft ' . $target['minecraft'];
    }

    private function aboutText(): string
    {
        $target = $this->modTarget();
        if ($target['minecraft'] === '') {
            return 'The Panel doesn\'t know yet which Minecraft version this server runs. Press Reinstall in Settings once (your world stays), then pick mods here.';
        }
        if ($target['pack']) {
            return 'A modpack is picked but isn\'t installed yet, so its mod loader isn\'t known. Press Install changes, then add mods on top here.';
        }
        $text = 'Only mods that run on a server are listed. Mods they need come along by themselves. "Players need it too" means everyone who joins must install that mod as well.';
        if ($target['vanilla']) {
            $text .= $target['choose']
                ? ' Fabric has the most mods for recent Minecraft versions; big mods like Create are NeoForge or Forge. Pick the loader under Mod loader before the first mod: a server stays on its loader. Or take a ready-made set on the Modpack tab.'
                : ' To use another loader, remove the mods in the list first.';
            $text .= ' Mods use more memory and CPU than vanilla.';
        }

        return $text;
    }

    public function updatingActiveTab(): void
    {
        $this->tabSearches[(string) $this->activeTab] = mb_substr((string) $this->tableSearch, 0, 100);
    }

    public function updatedActiveTab(): void
    {
        $this->resetPage();
        $this->tableSearch = (string) ($this->tabSearches[(string) $this->activeTab] ?? '');
        $this->flushCachedTableRecords();
        // each tab has its own filters, and the filters form was built before the tab changed
        $this->cacheSchema('tableFiltersForm', $this->getTableFiltersForm(...));
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, int|string $page, ?array $filters): LengthAwarePaginator => match ($this->activeTab) {
                'yours' => $this->yourMods((string) $search, (int) $page),
                'pack' => $this->browsePacks((string) $search, (int) $page, $filters ?? []),
                default => $this->browseMods((string) $search, (int) $page, $filters ?? []),
            })
            ->deferLoading()
            ->paginated([self::PER_PAGE])
            ->defaultPaginationPageOption(self::PER_PAGE)
            ->searchable()
            ->searchPlaceholder(fn () => $this->activeTab === 'pack' ? 'Search modpacks' : 'Search mods')
            ->searchDebounce('600ms')
            ->columns([
                // one card-like row per mod: picture, what it is, tags; it stays readable on a phone
                Split::make([
                    ImageColumn::make('icon')
                        ->imageSize(44)
                        ->checkFileExistence(false)
                        ->extraImgAttributes(['loading' => 'lazy', 'alt' => '', 'class' => 'rounded-lg'])
                        ->grow(false),
                    Stack::make([
                        TextColumn::make('title')
                            ->weight(FontWeight::SemiBold)
                            ->url(fn (array $record) => $record['found'] ? 'https://modrinth.com/' . ($record['pack'] ? 'modpack/' : 'mod/') . $record['slug'] : null, true),
                        TextColumn::make('description')
                            ->color('gray')
                            ->wrap(),
                        TextColumn::make('meta')
                            ->state(fn (array $record) => implode(' · ', array_filter([
                                $record['author'] !== '' ? 'by ' . $record['author'] : null,
                                $record['downloads'] === null ? null : self::short((int) $record['downloads']) . ' downloads',
                                $record['updated'] === null ? null : 'updated ' . self::ago($record['updated']),
                            ])))
                            ->size(TextSize::ExtraSmall)
                            ->color('gray'),
                        TextColumn::make('badges')
                            ->state(fn (array $record) => array_values(array_filter([$record['status'], $record['players']])))
                            ->badge()
                            ->color(fn (string $state) => match ($state) {
                                'Installed' => 'success',
                                'Players need it too' => 'gray',
                                'Waiting for install' => 'warning',
                                default => 'danger',
                            })
                            ->hiddenFrom('md'),
                    ])->space(1),
                    TextColumn::make('categories')
                        ->badge()
                        ->color('gray')
                        ->visibleFrom('lg')
                        ->grow(false),
                    Stack::make([
                        TextColumn::make('status')
                            ->badge()
                            ->color(fn (?string $state) => match ($state) {
                                'Installed' => 'success',
                                'Waiting for install' => 'warning',
                                default => 'danger',
                            }),
                        TextColumn::make('players')
                            ->badge()
                            ->color(fn (?string $state) => $state === 'Players need it too' ? 'warning' : 'gray'),
                    ])->space(1)->alignment(Alignment::End)->grow(false)->visibleFrom('md'),
                ]),
            ])
            ->filters([
                SelectFilter::make('loader')
                    ->label('Mod loader')
                    ->options(self::LOADERS)
                    ->default('fabric')
                    ->selectablePlaceholder(false)
                    ->visible(fn () => $this->activeTab === 'browse' && $this->modTarget()['choose'] && $this->currentMods() === []),
                SelectFilter::make('category')
                    ->label('Kind')
                    ->placeholder('All kinds')
                    ->options(self::CATEGORIES)
                    ->visible(fn () => $this->activeTab === 'browse'),
                SelectFilter::make('minecraft')
                    ->label('Minecraft version')
                    ->placeholder('Any version')
                    ->options(fn () => array_filter(['same' => ($this->installInfo()['minecraft'] ?? '') !== '' ? 'This server\'s (' . $this->installInfo()['minecraft'] . ')' : null]))
                    ->visible(fn () => $this->activeTab === 'pack' && ($this->installInfo()['minecraft'] ?? '') !== ''),
                SelectFilter::make('sort')
                    ->label('Sort by')
                    ->placeholder('Best match')
                    ->options(self::SORTS)
                    ->visible(fn () => $this->activeTab !== 'yours'),
                SelectFilter::make('players')
                    ->label('For players')
                    ->placeholder('Any')
                    ->options(['server' => 'Nothing to install'])
                    ->visible(fn () => $this->activeTab === 'browse'),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(['default' => 2, 'lg' => 4])
            ->deferFilters(false)
            ->recordActions([
                Action::make('add')
                    ->label('Add')
                    ->icon(TablerIcon::Plus)
                    ->button()
                    // On a free server the button looks locked; a click still says the one line (LoomNode's free trial).
                    ->color(fn () => $this->modsBlockedOnFreeServer() ? 'gray' : 'primary')
                    ->tooltip(fn () => $this->modsBlockedOnFreeServer() ? trans('server/file.free_trial_locked') : null)
                    ->extraAttributes(fn () => $this->modsBlockedOnFreeServer() ? ['style' => 'opacity:.45;cursor:not-allowed'] : [])
                    ->visible(fn (array $record) => !$record['pack'] && !$record['in_list'] && ($record['fits'] ?? true) && $this->canEdit())
                    ->action(fn (array $record) => $this->addMod($record['slug'], $record['title'])),
                Action::make('version')
                    ->label(fn (array $record) => $record['pinned'] !== '' ? 'Version ' . $record['pinned'] : 'Version')
                    ->icon(TablerIcon::Versions)
                    ->button()
                    ->outlined()
                    ->color('gray')
                    ->visible(fn (array $record) => !$record['pack'] && $record['in_list'] && $record['found'] && $this->canEdit())
                    ->modalHeading(fn (array $record) => $record['title'] . ': which version')
                    ->modalDescription('Newest is right for almost everyone: each install then fetches the newest version for this server. Pick one only when a newer version gives trouble.')
                    ->modalSubmitActionLabel('Save')
                    ->modalWidth('lg')
                    ->fillForm(fn (array $record) => ['version' => $record['pinned']])
                    ->schema(fn (array $record) => [
                        Select::make('version')
                            ->label('Version')
                            ->placeholder('Newest (recommended)')
                            ->options($this->modVersions($record['slug'], $record['pinned']))
                            ->searchable(),
                    ])
                    ->action(fn (array $record, array $data) => $this->pinMod($record['slug'], $record['title'], (string) ($data['version'] ?? ''))),
                Action::make('remove')
                    ->label('Remove')
                    ->icon(TablerIcon::Trash)
                    ->button()
                    ->outlined()
                    ->color('danger')
                    ->visible(fn (array $record) => !$record['pack'] && $record['in_list'] && $this->canEdit())
                    ->action(fn (array $record) => $this->removeMod($record['slug'], $record['title'])),
                Action::make('usePack')
                    ->label('Use this pack')
                    ->icon(TablerIcon::Package)
                    ->button()
                    ->color(fn () => $this->modsBlockedOnFreeServer() ? 'gray' : 'primary')
                    ->tooltip(fn () => $this->modsBlockedOnFreeServer() ? trans('server/file.free_trial_locked') : null)
                    ->extraAttributes(fn () => $this->modsBlockedOnFreeServer() ? ['style' => 'opacity:.45;cursor:not-allowed'] : [])
                    ->visible(fn (array $record) => $record['pack'] && !$record['in_list'] && $this->canEdit())
                    ->modalHeading(fn (array $record) => 'Use ' . $record['title'])
                    ->modalDescription(fn () => 'The pack brings its own Minecraft version and mod loader'
                        . ($this->wantedPack() !== '' ? ', and it replaces the pack this server has now' : '')
                        . '. A world made with other mods or a newer Minecraft version can break on it, so a backup is made before the install. Nothing changes until you press Install changes.')
                    ->modalSubmitActionLabel('Use this pack')
                    ->modalWidth('lg')
                    ->fillForm(['version' => 'latest'])
                    ->schema(fn (array $record) => [
                        Select::make('version')
                            ->label('Version')
                            ->options(['latest' => 'Newest release (recommended)'] + $this->packVersionOptions($record['slug']))
                            ->selectablePlaceholder(false)
                            ->required()
                            ->searchable(),
                    ])
                    ->action(fn (array $record, array $data) => $this->usePack($record['slug'], $record['title'], (string) ($data['version'] ?? 'latest'))),
            ])
            ->emptyStateIcon(TablerIcon::Puzzle)
            ->emptyStateHeading(fn () => $this->emptyState()[0])
            ->emptyStateDescription(fn () => $this->emptyState()[1]);
    }

    /** @return array{0: string, 1: string} */
    private function emptyState(): array
    {
        $target = $this->modTarget();

        return match (true) {
            $this->activeTab === 'yours' => ['No mods yet', 'Add some from the Browse tab.'],
            $this->modrinthDown => ['Modrinth can\'t be reached right now', 'Try again in a minute.'],
            $this->activeTab === 'pack' => ['No modpacks found', 'Only packs that run on a server with Fabric, NeoForge or Forge are listed. Try another word.'],
            $target['minecraft'] === '' || $target['pack'] => ['Nothing to pick from yet', 'See the note at the top of this page.'],
            default => ['No mods found', 'Only mods that run on a ' . self::LOADERS[$target['loader']] . ' server with Minecraft ' . $target['minecraft'] . ' are listed. Try another word, or clear Kind.'],
        };
    }

    // ---- Rows ----------------------------------------------------------------------------------------------

    /**
     * Modrinth search: mods that run on a server, for the loader and Minecraft version. An empty search
     * lists the most downloaded ones.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<string, array<string, mixed>>
     */
    protected function browseMods(string $search, int $page, array $filters): LengthAwarePaginator
    {
        $page = max(1, min($page, 100));
        $target = $this->modTarget();
        if ($target['minecraft'] === '' || $target['pack']) {
            return new LengthAwarePaginator([], 0, self::PER_PAGE, $page);
        }

        $search = mb_substr(trim($search), 0, 100);
        $facets = [
            ['project_type:mod'],
            ['categories:' . $target['loader']],
            ['versions:' . $target['minecraft']],
            ['server_side:required', 'server_side:optional'],
            // not a client mod with an optional server part (minimaps and the like): no use on its own
            ['server_side:required', 'client_side:optional', 'client_side:unsupported'],
            ['categories!=library'],
            ...array_map(fn ($id) => ['project_id!=' . $id], self::TUNNEL_MODS),
        ];
        $category = (string) ($filters['category']['value'] ?? '');
        if (array_key_exists($category, self::CATEGORIES)) {
            $facets[] = ['categories:' . $category];
        }
        if (($filters['players']['value'] ?? '') === 'server') {
            $facets[] = ['client_side:optional', 'client_side:unsupported'];
        }
        $sort = (string) ($filters['sort']['value'] ?? '');
        $relevance = $search !== '' && !array_key_exists($sort, self::SORTS);

        // the page's own search, and on page 1 the two that add to it, asked side by side
        $requests = ['page' => ['search', [
            'query' => $search,
            'facets' => json_encode($facets),
            'index' => array_key_exists($sort, self::SORTS) ? $sort : ($search === '' ? 'downloads' : 'relevance'),
            'offset' => ($page - 1) * self::PER_PAGE,
            'limit' => self::PER_PAGE,
        ]]];
        if ($relevance && $page === 1 && self::plain($search) !== '') {
            $requests['top'] = ['search', ['query' => $search, 'facets' => json_encode($facets), 'index' => 'downloads', 'limit' => 20]];
        }
        if ($search !== '' && $page === 1) {
            $requests['misfits'] = ['search', self::misfitQuery($search, $facets, $target)];
            if ($category === '' && ($filters['players']['value'] ?? '') !== 'server') {
                $requests['named'] = ['search', self::namedQuery($search, $target)];
            }
        }
        $answers = self::modrinthMany($requests);
        $answer = $answers['page'];
        $this->modrinthDown = $answer === null;

        $list = $this->listBySlug();
        $rows = [];
        foreach ($answer['hits'] ?? [] as $hit) {
            $row = $this->row((string) ($hit['slug'] ?? ''), $hit + ['id' => $hit['project_id'] ?? '', 'updated' => $hit['date_modified'] ?? null], $list);
            if ($row !== null) {
                $rows[$row['slug']] = $row;
            }
        }
        $total = min((int) ($answer['total_hits'] ?? 0), 100 * self::PER_PAGE);
        if (isset($requests['top']) && $answer !== null) {
            // the best-known mods named like the search come first: "create" finds Create Fabric before its add-ons
            $top = $this->topMatches($search, $answers['top'] ?? null, $list);
            $rows = array_map(fn (array $row) => $rows[$row['slug']] ?? $row, $top) + $rows;
        }
        if (isset($requests['named']) && $answer !== null) {
            // a mod searched for by its own name comes first, even a library the browsing leaves out (GeckoLib)
            $rows = $this->namedRows($search, $answers['named'] ?? null, $list) + $rows;
        }

        // an add-on for a mod that has no build here can't run either: say so, and list it after the ones that can
        $open = array_filter($rows, fn (array $row) => !$row['in_list']);
        $gaps = $open === [] ? [] : self::dependencyGaps(self::modrinthMany(array_map(fn (array $row) => ['project/' . $row['slug'] . '/version', self::versionQuery($target)], $open)), $target);
        foreach ($gaps as $slug => [$needs]) {
            $rows[$slug] = ['fits' => false, 'status' => 'Needs ' . $needs . ', which won\'t run here', 'players' => null] + $rows[$slug];
        }
        $rows = array_filter($rows, fn (array $row) => $row['fits']) + $rows;

        // A searched-for mod with no build for this server would just be missing: show the closest few
        // anyway, greyed out with what they run on, so "why isn't it there" has an answer.
        if (isset($requests['misfits']) && $answer !== null) {
            $misfits = $this->misfitRows($answers['misfits'] ?? null, $target, $list, $rows);
            $exact = array_filter($misfits, fn ($row) => self::sameName($row['title'], $search) || self::sameName($row['slug'], $search));
            $rows = $exact + $rows + $misfits;
        }

        return new LengthAwarePaginator($rows, $total, self::PER_PAGE, $page);
    }

    /**
     * The most downloaded mods (up to five) with the search in their name, most downloaded first, from the page's
     * own search sorted by downloads (browseMods() asks it alongside the page's).
     *
     * @param  array<mixed>|null  $answer
     * @param  array<string, string>  $list
     * @return array<string, array<string, mixed>>
     */
    private function topMatches(string $search, ?array $answer, array $list): array
    {
        $term = self::plain($search);
        $hits = array_values(array_filter((array) ($answer['hits'] ?? []), fn ($hit) => is_array($hit) && $term !== '' && str_contains(self::plain((string) ($hit['title'] ?? '')), $term)));
        usort($hits, fn (array $a, array $b) => (int) ($b['downloads'] ?? 0) <=> (int) ($a['downloads'] ?? 0));
        $top = [];
        foreach ($hits as $hit) {
            $row = $this->row((string) ($hit['slug'] ?? ''), $hit + ['id' => $hit['project_id'] ?? '', 'updated' => $hit['date_modified'] ?? null], $list);
            if ($row !== null) {
                $top[$row['slug']] = $row;
            }
            if (count($top) === 5) {
                break;
            }
        }

        return $top;
    }

    /**
     * Mods that need another mod which can't run here, like an add-on for a mod with no build for this loader:
     * key => [that mod's name, why]. Takes each mod's versions for this server, as versionQuery() asks them;
     * the newest one's required mods are looked up side by side. A mod Modrinth doesn't answer for isn't counted.
     *
     * @param  array<string, array<mixed>|null>  $versions
     * @param  array{loader: string, minecraft: string}  $target
     * @return array<string, array{0: string, 1: string}>
     */
    private static function dependencyGaps(array $versions, array $target): array
    {
        $needs = [];
        foreach ($versions as $key => $answer) {
            foreach ((array) (($answer ?? [])[0]['dependencies'] ?? []) as $dependency) {
                $id = is_array($dependency) ? ($dependency['project_id'] ?? null) : null;
                if (($dependency['dependency_type'] ?? '') === 'required' && is_string($id) && preg_match(self::SLUG, $id)) {
                    $needs[$key][] = $id;
                }
            }
        }
        $projects = [];
        $chunks = array_chunk(array_values(array_unique(array_merge([], ...array_values($needs)))), 100);
        $answers = $chunks === [] ? [] : self::modrinthMany(array_map(fn (array $ids) => ['projects', ['ids' => json_encode($ids)]], $chunks));
        foreach ($answers as $answer) {
            foreach ($answer ?? [] as $project) {
                $projects[(string) ($project['id'] ?? '')] = $project;
            }
        }
        $gaps = [];
        foreach ($needs as $key => $ids) {
            foreach ($ids as $id) {
                $project = $projects[$id] ?? null;
                if ($project === null || ($project['project_type'] ?? 'mod') !== 'mod' || ($project['server_side'] ?? '') === 'unsupported') {
                    continue;
                }
                $why = self::whyNot((array) ($project['game_versions'] ?? []), (array) ($project['loaders'] ?? []), $target);
                if ($why !== null) {
                    $gaps[$key] = [mb_substr((string) ($project['title'] ?? $id), 0, 60), $why];

                    break;
                }
            }
        }

        return $gaps;
    }

    /**
     * The question for misfitRows(): the page's search without its loader and Minecraft version.
     *
     * @param  array<int, array<int, string>>  $facets  the search's own facets
     * @param  array{loader: string, minecraft: string}  $target
     * @return array<string, mixed>
     */
    private static function misfitQuery(string $search, array $facets, array $target): array
    {
        $loose = array_values(array_filter($facets, fn (array $facet) => !in_array($facet, [['categories:' . $target['loader']], ['versions:' . $target['minecraft']]], true)));

        return ['query' => $search, 'facets' => json_encode($loose), 'index' => 'relevance', 'limit' => 5];
    }

    /**
     * The search with only what decides whether a mod can run here (loader and Minecraft version): libraries
     * and mods with a part for players' games stay in, so a mod searched for by its own name is found.
     *
     * @param  array{loader: string, minecraft: string}  $target
     * @return array<string, mixed>
     */
    private static function namedQuery(string $search, array $target): array
    {
        $facets = [
            ['project_type:mod'],
            ['categories:' . $target['loader']],
            ['versions:' . $target['minecraft']],
            ['server_side:required', 'server_side:optional'],
            ...array_map(fn ($id) => ['project_id!=' . $id], self::TUNNEL_MODS),
        ];

        return ['query' => $search, 'facets' => json_encode($facets), 'index' => 'relevance', 'limit' => 5];
    }

    /**
     * The mods from namedQuery()'s answer whose name or slug is the search itself. row() still leaves out a
     * mod that's only for players' own games.
     *
     * @param  array<mixed>|null  $answer
     * @param  array<string, string>  $list
     * @return array<string, array<string, mixed>>
     */
    private function namedRows(string $search, ?array $answer, array $list): array
    {
        $named = [];
        foreach ((array) ($answer['hits'] ?? []) as $hit) {
            if (!is_array($hit) || !(self::sameName((string) ($hit['title'] ?? ''), $search) || self::sameName((string) ($hit['slug'] ?? ''), $search))) {
                continue;
            }
            $row = $this->row((string) ($hit['slug'] ?? ''), $hit + ['id' => $hit['project_id'] ?? '', 'updated' => $hit['date_modified'] ?? null], $list);
            if ($row !== null) {
                $named[$row['slug']] = $row;
            }
        }

        return $named;
    }

    /**
     * Mods the search matches that have no version for this server's loader or Minecraft version, from the
     * answer to misfitQuery().
     *
     * @param  array<mixed>|null  $answer
     * @param  array{loader: string, minecraft: string}  $target
     * @param  array<string, string>  $list
     * @param  array<string, array<string, mixed>>  $rows  what the search already shows
     * @return array<string, array<string, mixed>>
     */
    private function misfitRows(?array $answer, array $target, array $list, array $rows): array
    {
        $misfits = [];
        foreach ($answer['hits'] ?? [] as $hit) {
            $why = self::whyNot((array) ($hit['versions'] ?? []), (array) ($hit['categories'] ?? []), $target);
            if ($why === null) {
                continue; // it fits: it's on another page of the search
            }
            $row = $this->row((string) ($hit['slug'] ?? ''), $hit + ['id' => $hit['project_id'] ?? '', 'updated' => $hit['date_modified'] ?? null], $list);
            if ($row !== null && !$row['in_list'] && !isset($rows[$row['slug']])) {
                $misfits[$row['slug']] = ['fits' => false, 'status' => $why, 'players' => null] + $row;
            }
        }

        return $misfits;
    }

    /**
     * Why a mod with these Minecraft versions and loaders can't go on this server; null when it can.
     *
     * @param  array<mixed>  $minecraft
     * @param  array<mixed>  $loaders
     * @param  array{loader: string, minecraft: string}  $target
     */
    private static function whyNot(array $minecraft, array $loaders, array $target): ?string
    {
        $minecraft = array_values(array_filter($minecraft, 'is_string'));
        $loaders = array_values(array_filter($loaders, 'is_string'));
        $hasLoader = in_array($target['loader'], $loaders, true);
        $hasMinecraft = in_array($target['minecraft'], $minecraft, true);
        if ($hasLoader && $hasMinecraft) {
            return null;
        }
        if (!$hasLoader) {
            $others = array_values(array_intersect_key(self::LOADERS, array_flip($loaders)));

            return 'No ' . self::LOADERS[$target['loader']] . ' version' . ($others !== [] ? ' (' . implode(', ', $others) . ')' : '');
        }
        [$older, $newer] = self::nearestMinecraft($minecraft, $target['minecraft']);

        return match (true) {
            $older !== null && $newer !== null => 'Skips ' . $target['minecraft'] . ' (has ' . $older . ' and ' . $newer . ')',
            $older !== null => 'Not for ' . $target['minecraft'] . ' yet (newest ' . $older . ')',
            $newer !== null => 'Only for newer Minecraft (from ' . $newer . ')',
            default => 'Not for ' . $target['minecraft'],
        };
    }

    /**
     * The mod's releases closest to the server's Minecraft version: [nearest older, nearest newer], by number,
     * so 26.1.2 is newer than 1.21.11. Snapshots don't count; nulls when the server's version isn't a release.
     *
     * @param  string[]  $versions
     * @return array{0: ?string, 1: ?string}
     */
    private static function nearestMinecraft(array $versions, string $target): array
    {
        $release = '/^\d+(\.\d+){1,2}$/';
        if (!preg_match($release, $target)) {
            return [null, null];
        }
        $older = $newer = null;
        foreach ($versions as $version) {
            if (!preg_match($release, $version)) {
                continue;
            }
            $order = self::compareMinecraft($version, $target);
            if ($order < 0 && ($older === null || self::compareMinecraft($version, $older) > 0)) {
                $older = $version;
            } elseif ($order > 0 && ($newer === null || self::compareMinecraft($version, $newer) < 0)) {
                $newer = $version;
            }
        }

        return [$older, $newer];
    }

    /** Two release versions by their numbers, part by part: 1.21.11 after 1.21.2, 26.1 after 1.21.11, 1.21 the same as 1.21.0. */
    private static function compareMinecraft(string $a, string $b): int
    {
        $a = array_map('intval', explode('.', $a));
        $b = array_map('intval', explode('.', $b));
        $parts = max(count($a), count($b));

        return array_pad($a, $parts, 0) <=> array_pad($b, $parts, 0);
    }

    private static function sameName(string $a, string $b): bool
    {
        return self::plain($a) !== '' && self::plain($a) === self::plain($b);
    }

    /** A name without case, spaces and punctuation, to compare names: "Farmer's Delight" => "farmersdelight". */
    private static function plain(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', strtolower($text));
    }

    /**
     * The mods in the list, with what Modrinth says about each.
     *
     * @return LengthAwarePaginator<string, array<string, mixed>>
     */
    protected function yourMods(string $search, int $page): LengthAwarePaginator
    {
        $list = $this->listBySlug();
        $projects = [];
        if ($list !== []) {
            $answer = self::modrinth('projects', ['ids' => json_encode(array_keys($list))]);
            foreach ($answer ?? [] as $project) {
                $projects[strtolower((string) ($project['slug'] ?? ''))] = $project;
                $projects[strtolower((string) ($project['id'] ?? ''))] = $project;
            }
        }

        $rows = [];
        foreach ($list as $slug => $entry) {
            $project = $projects[$slug] ?? null;
            $row = $project !== null
                ? $this->row(explode('@', $entry)[0], $project, $list)
                : [
                    ArrayRecord::getKeyName() => explode('@', $entry)[0], 'slug' => explode('@', $entry)[0], 'title' => explode('@', $entry)[0], 'pack' => false,
                    'description' => 'Modrinth has no mod with this name (or can\'t be reached right now). The installer skips it.', 'found' => false,
                    'icon' => null, 'author' => '', 'categories' => [], 'players' => null, 'downloads' => null, 'updated' => null,
                    'in_list' => true, 'pinned' => str_contains($entry, '@') ? explode('@', $entry, 2)[1] : '', 'status' => $this->status($entry), 'fits' => true,
                ];
            if ($row !== null && ($search === '' || str_contains(strtolower($row['title'] . ' ' . $row['slug']), strtolower(trim($search))))) {
                $rows[$row['slug']] = $row;
            }
        }

        return new LengthAwarePaginator(array_slice($rows, (max(1, $page) - 1) * self::PER_PAGE, self::PER_PAGE, true), count($rows), self::PER_PAGE, max(1, $page));
    }

    /**
     * Modrinth search for modpacks that run on a server with a loader the installer knows.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<string, array<string, mixed>>
     */
    protected function browsePacks(string $search, int $page, array $filters): LengthAwarePaginator
    {
        $page = max(1, min($page, 100));
        $search = mb_substr(trim($search), 0, 100);
        $facets = [
            ['project_type:modpack'],
            array_map(fn ($loader) => 'categories:' . $loader, array_keys(self::LOADERS)),
            ['server_side:required', 'server_side:optional'],
        ];
        $minecraft = $this->installInfo()['minecraft'] ?? '';
        if (($filters['minecraft']['value'] ?? '') === 'same' && $minecraft !== '') {
            $facets[] = ['versions:' . $minecraft];
        }
        $sort = (string) ($filters['sort']['value'] ?? '');

        $answer = self::modrinth('search', [
            'query' => $search,
            'facets' => json_encode($facets),
            'index' => array_key_exists($sort, self::SORTS) ? $sort : ($search === '' ? 'downloads' : 'relevance'),
            'offset' => ($page - 1) * self::PER_PAGE,
            'limit' => self::PER_PAGE,
        ]);
        $this->modrinthDown = $answer === null;

        $rows = [];
        foreach ($answer['hits'] ?? [] as $hit) {
            $row = $this->packRow($hit);
            if ($row !== null) {
                $rows[$row['slug']] = $row;
            }
        }

        return new LengthAwarePaginator($rows, min((int) ($answer['total_hits'] ?? 0), 100 * self::PER_PAGE), self::PER_PAGE, $page);
    }

    /**
     * One table row from a Modrinth modpack search hit, in the shape of a mod's row.
     *
     * @param  array<string, mixed>  $hit
     * @return array<string, mixed>|null
     */
    private function packRow(array $hit): ?array
    {
        $slug = (string) ($hit['slug'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $slug)) {
            return null;
        }
        $wanted = strtolower($this->wantedPack());
        $installed = strtolower($this->installInfo()['pack_slug'] ?? '');
        $title = mb_substr((string) ($hit['title'] ?? $slug), 0, 80);
        Cache::put('loomnode:modrinth:title:' . strtolower($slug), $title, now()->addDay());
        $mine = $wanted !== '' && in_array($wanted, [strtolower($slug), strtolower((string) ($hit['project_id'] ?? ''))], true);

        return [
            ArrayRecord::getKeyName() => $slug,
            'slug' => $slug,
            'pack' => true,
            'title' => $title,
            'description' => mb_substr((string) ($hit['description'] ?? ''), 0, 200),
            'found' => true,
            'icon' => self::iconUrl((string) ($hit['icon_url'] ?? '')),
            'author' => mb_substr((string) ($hit['author'] ?? ''), 0, 40),
            // for a pack the tags are the loaders it comes for
            'categories' => array_values(array_intersect_key(self::LOADERS, array_flip(array_filter((array) ($hit['categories'] ?? []), 'is_string')))),
            'players' => null,
            'downloads' => (int) ($hit['downloads'] ?? 0),
            'updated' => is_string($hit['date_modified'] ?? null) ? $hit['date_modified'] : null,
            'in_list' => $mine,
            'pinned' => '',
            'status' => !$mine ? null : ($wanted === $installed && !$this->packVersionWaiting() ? 'Installed' : 'Waiting for install'),
        ];
    }

    private function packVersionWaiting(): bool
    {
        return array_filter($this->pendingChanges()['risky'], fn ($change) => str_contains($change, ' → ')) !== [];
    }

    /**
     * A pack's versions for the loaders the installer knows, newest first: what goes into the Modpack
     * version setting => what the picker shows. The version id stands in for a name the setting can't hold.
     *
     * @return array<string, string>
     */
    protected function packVersionOptions(string $slug): array
    {
        $options = [];
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $slug)) {
            return $options;
        }
        foreach (array_slice(self::modrinth('project/' . $slug . '/version') ?? [], 0, 80) as $version) {
            $loaders = array_intersect_key(self::LOADERS, array_flip(array_filter((array) ($version['loaders'] ?? []), 'is_string')));
            if ($loaders === []) {
                continue;
            }
            $name = (string) ($version['version_number'] ?? '');
            $key = preg_match('/^[A-Za-z0-9._+-]{1,64}$/', $name) && $name !== 'latest' ? $name : (string) ($version['id'] ?? '');
            if ($key !== '') {
                $options[$key] ??= mb_substr($name, 0, 50) . ' · ' . ($version['version_type'] ?? 'release')
                    . ' · Minecraft ' . implode(', ', array_slice(array_filter((array) ($version['game_versions'] ?? []), 'is_string'), 0, 3))
                    . ' · ' . implode('/', $loaders);
            }
        }

        return $options;
    }

    protected function usePack(string $slug, string $title, string $version): void
    {
        abort_unless($this->canEdit(), 403);
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $slug) || ($version !== 'latest' && !array_key_exists($version, $this->packVersionOptions($slug)))) {
            return;
        }
        if ($this->setMinecraftVariable('MC_MODPACK', $slug) && $this->setMinecraftVariable('MC_MODPACK_VERSION', $version)) {
            Notification::make()->title($title . ' picked')->body('Press Install changes to install it.')->success()->send();
        }
        $this->flushCachedTableRecords();
    }

    /** In the Modpack box: another version of the pack the server has. Public so Filament finds it by name. */
    public function changePackVersionAction(): Action
    {
        return Action::make('changePackVersion')
            ->label('Change version')
            ->icon(TablerIcon::Versions)
            ->button()
            ->outlined()
            ->color('gray')
            ->visible(fn () => $this->wantedPack() !== '' && $this->canEdit())
            ->modalHeading('Modpack version')
            ->modalDescription('For the newest version of the same Minecraft version, Update modpack (top of the page) is the easy way. Here you can pick any version. A world can break on another Minecraft version or on an older pack, so a backup is made before the install. Nothing changes until you press Install changes.')
            ->modalSubmitActionLabel('Save')
            ->modalWidth('lg')
            ->fillForm(function () {
                $version = (string) $this->minecraftVariable('MC_MODPACK_VERSION')?->variable_value;
                $info = $this->installInfo();
                $installed = array_key_exists($info['pack_version'] ?? '', $this->packVersionOptions($this->wantedPack())) ? $info['pack_version'] : ($info['pack_version_id'] ?? null);

                return ['version' => $version !== '' && $version !== 'latest' ? $version : $installed];
            })
            ->schema(fn () => [
                Select::make('version')
                    ->label('Version')
                    ->options($this->packVersionOptions($this->wantedPack()))
                    ->required()
                    ->searchable(),
            ])
            ->action(function (array $data) {
                abort_unless($this->canEdit(), 403);
                $version = (string) ($data['version'] ?? '');
                if ($this->wantedPack() === '' || !array_key_exists($version, $this->packVersionOptions($this->wantedPack()))) {
                    return;
                }
                if ($this->setMinecraftVariable('MC_MODPACK_VERSION', $version)) {
                    Notification::make()->title('Modpack version set to ' . $version)->body('Press Install changes to install it.')->success()->send();
                }
                $this->flushCachedTableRecords();
            });
    }

    public function removePackAction(): Action
    {
        return Action::make('removePack')
            ->label('Remove modpack')
            ->icon(TablerIcon::Trash)
            ->button()
            ->outlined()
            ->color('danger')
            ->visible(fn () => $this->wantedPack() !== '' && $this->canEdit())
            ->requiresConfirmation()
            ->modalHeading('Remove the modpack')
            ->modalDescription('The next install takes the pack\'s mods off the server; the mod loader and your own mods stay. Everything the pack\'s mods added to the world goes with them for good, so a backup is made before the install. Nothing changes until you press Install changes.')
            ->modalSubmitActionLabel('Remove modpack')
            ->action(function () {
                abort_unless($this->canEdit(), 403);
                if ($this->setMinecraftVariable('MC_MODPACK', '') && $this->setMinecraftVariable('MC_MODPACK_VERSION', 'latest')) {
                    Notification::make()->title('Modpack removed')->body('Press Install changes to take it off the server.')->success()->send();
                }
                $this->flushCachedTableRecords();
            });
    }

    /** In the box at the top: the mod loader with no mods listed (for your own jars) and its version. */
    public function modLoaderAction(): Action
    {
        return Action::make('modLoader')
            ->label('Mod loader')
            ->icon(TablerIcon::Settings)
            ->button()
            ->outlined()
            ->color('gray')
            ->tooltip(fn () => $this->modsBlockedOnFreeServer() ? trans('server/file.free_trial_locked') : null)
            ->extraAttributes(fn () => $this->modsBlockedOnFreeServer() ? ['style' => 'opacity:.45;cursor:not-allowed'] : [])
            ->visible(fn () => $this->wantedPack() === '' && ($this->installInfo()['type'] ?? '') !== 'modrinth' && $this->installInfo() !== [] && $this->canEdit())
            ->modalHeading('Mod loader')
            ->modalDescription('Adding a mod on the Browse tab sets this for you. Pick a loader here only to get it without any mods from the list, for example to upload your own jars into mods/ (Files).')
            ->modalSubmitActionLabel('Save')
            ->modalWidth('lg')
            ->fillForm(fn () => [
                'loader' => (string) $this->minecraftVariable('MC_LOADER')?->variable_value ?: 'auto',
                'loader_version' => (string) $this->minecraftVariable('MC_LOADER_VERSION')?->variable_value ?: 'latest',
            ])
            ->schema(fn () => [
                Select::make('loader')
                    ->label('Mod loader')
                    ->options(['auto' => 'Automatic: what your mods need, vanilla without mods'] + self::LOADERS)
                    ->selectablePlaceholder(false)
                    ->required()
                    ->disabled(fn () => $this->currentMods() !== [])
                    ->helperText(fn () => $this->currentMods() !== [] ? 'The mods in your list are for this loader. Remove them first to pick another.' : 'A server stays on its loader: changing it later takes out everything the old loader\'s mods added.'),
                TextInput::make('loader_version')
                    ->label('Loader version')
                    ->helperText('latest, or a version number from the loader\'s own site. Leave it on latest unless a mod asks for a certain one.')
                    ->required()
                    ->maxLength(64),
            ])
            ->action(function (array $data) {
                abort_unless($this->canEdit(), 403);
                $saved = true;
                if ($this->currentMods() === [] && array_key_exists((string) ($data['loader'] ?? ''), ['auto' => ''] + self::LOADERS)) {
                    $saved = $this->setMinecraftVariable('MC_LOADER', (string) $data['loader']);
                }
                $saved = $saved && $this->setMinecraftVariable('MC_LOADER_VERSION', trim((string) ($data['loader_version'] ?? 'latest')) ?: 'latest');
                if ($saved) {
                    Notification::make()->title('Mod loader saved')->success()->send();
                    $this->redirect(static::getUrl(), navigate: true);
                }
            });
    }

    private static function iconUrl(string $url): ?string
    {
        if (preg_match('#^https://cdn\.modrinth\.com/data/([A-Za-z0-9]{4,16})/([A-Za-z0-9_-]{1,100}\.(?:png|jpe?g|webp|gif))$#', $url, $m)) {
            return route('loomnode.mod-icon', ['project' => $m[1], 'file' => $m[2]]);
        }

        return null;
    }

    /** @return array<string, string> the list by lowercase slug: "sodium" => "sodium@0.6.0" */
    private function listBySlug(): array
    {
        $list = [];
        foreach ($this->currentMods() as $entry) {
            $list[strtolower(explode('@', $entry)[0])] = $entry;
        }

        return $list;
    }

    private function status(?string $entry): ?string
    {
        if ($entry === null) {
            return null;
        }
        $misfit = $this->listMisfits()[strtolower(explode('@', $entry)[0])] ?? null;
        if ($misfit !== null) {
            return $misfit;
        }

        if (in_array(strtolower($entry), array_map('strtolower', $this->pendingChanges()['add']), true)) {
            return 'Waiting for install';
        }
        // the installer leaves out what it can't use here (no version for this loader or Minecraft, client-only); the Console says why
        $skipped = array_map('strtolower', array_filter(explode(',', $this->installInfo()['mods_skipped'] ?? '')));

        return in_array(strtolower(explode('@', $entry)[0]), $skipped, true) ? 'Skipped at install (see Console)' : 'Installed';
    }

    /**
     * One table row from a Modrinth search hit or project; null for what is never offered.
     *
     * @param  array<string, mixed>  $mod
     * @param  array<string, string>  $list
     * @return array<string, mixed>|null
     */
    private function row(string $slug, array $mod, array $list): ?array
    {
        $id = (string) ($mod['id'] ?? '');
        if (!preg_match(self::SLUG, $slug) || in_array($slug, self::TUNNEL_MODS, true) || in_array($id, self::TUNNEL_MODS, true)) {
            return null;
        }
        $entry = $list[strtolower($slug)] ?? $list[strtolower($id)] ?? null;
        $server = $mod['server_side'] ?? 'unknown';
        $client = $mod['client_side'] ?? 'unknown';
        if ($entry === null && self::playersOnly($server, $client, $mod)) {
            return null;
        }
        $title = mb_substr((string) ($mod['title'] ?? $slug), 0, 80);
        Cache::put('loomnode:modrinth:title:' . strtolower($slug), $title, now()->addDay());

        return [
            ArrayRecord::getKeyName() => $slug,
            'slug' => $slug,
            'pack' => false,
            'title' => $title,
            'description' => mb_substr((string) ($mod['description'] ?? ''), 0, 200),
            'found' => true,
            'icon' => self::iconUrl((string) ($mod['icon_url'] ?? '')),
            'author' => mb_substr((string) ($mod['author'] ?? ''), 0, 40),
            'categories' => array_values(array_map(
                fn ($category) => self::CATEGORIES[$category],
                array_slice(array_filter((array) ($mod['display_categories'] ?? $mod['categories'] ?? []), fn ($category) => is_string($category) && array_key_exists($category, self::CATEGORIES)), 0, 3),
            )),
            'players' => $client === 'required' ? 'Players need it too' : null,
            'downloads' => (int) ($mod['downloads'] ?? 0),
            'updated' => is_string($mod['updated'] ?? null) ? $mod['updated'] : null,
            'in_list' => $entry !== null,
            'pinned' => $entry !== null && str_contains($entry, '@') ? explode('@', $entry, 2)[1] : '',
            'status' => $this->status($entry),
            'fits' => true,
        ];
    }

    /**
     * Optional on the server but required in the game: a client mod with a server part (minimaps), only for
     * players' own games. Not a library like GeckoLib, though: the mods that need it need it on the server too.
     *
     * @param  array<string, mixed>  $mod  a Modrinth project or search hit, for its categories
     */
    private static function playersOnly(string $server, string $client, array $mod): bool
    {
        $categories = array_merge(
            (array) ($mod['categories'] ?? []),
            (array) ($mod['display_categories'] ?? []),
            (array) ($mod['additional_categories'] ?? []),
        );

        return $server === 'optional' && $client === 'required' && !in_array('library', $categories, true);
    }

    private static function short(int $number): string
    {
        return match (true) {
            $number >= 1_000_000 => round($number / 1_000_000, 1) . 'M',
            $number >= 1_000 => round($number / 1_000) . 'k',
            default => (string) $number,
        };
    }

    private static function ago(?string $date): string
    {
        try {
            return $date ? Carbon::parse($date)->diffForHumans() : '';
        } catch (Throwable) {
            return '';
        }
    }

    // ---- Changing the list -----------------------------------------------------------------------------

    /** @param  string[]  $mods */
    private function saveMods(array $mods): bool
    {
        $saved = $this->setMinecraftVariable('MC_MODS', implode(',', $mods));
        $this->listMisfits = null;
        $this->flushCachedTableRecords();

        return $saved;
    }

    protected function addMod(string $slug, string $title): void
    {
        abort_unless($this->canEdit(), 403);
        if (!preg_match(self::SLUG, $slug) || in_array($slug, self::TUNNEL_MODS, true) || array_key_exists(strtolower($slug), $this->listBySlug())) {
            return;
        }

        // The first mod on a vanilla server fixes the loader the list is for.
        $target = $this->modTarget();
        $this->closePasteNotice();
        $gap = self::dependencyGaps([$slug => self::modrinth('project/' . $slug . '/version', self::versionQuery($target))], $target)[$slug] ?? null;
        if ($gap !== null) {
            Notification::make()->title($title . ' wasn\'t added')->body(e('It needs ' . $gap[0] . ', which won\'t run here: ' . lcfirst($gap[1]) . '.'))->danger()->send();

            return;
        }
        if ($target['choose'] && !$this->setMinecraftVariable('MC_LOADER', $target['loader'])) {
            return;
        }

        if ($this->saveMods([...$this->currentMods(), $slug])) {
            Notification::make()->title($title . ' added')->body('Pick more, then press Install changes.')->success()->send();
            if ($target['choose']) {
                // the loader is fixed now: the Mod loader filter goes away
                $this->refreshTable();
            }
        }
    }

    protected function removeMod(string $slug, string $title): void
    {
        abort_unless($this->canEdit(), 403);
        $mods = array_values(array_filter($this->currentMods(), fn ($entry) => strtolower(explode('@', $entry)[0]) !== strtolower($slug)));
        if (!$this->saveMods($mods)) {
            return;
        }

        // An empty list on a server that is still vanilla: back to "auto", so it stays vanilla and the loader can be picked again.
        $installed = $this->installInfo()['loader'] ?? '';
        if ($mods === [] && ($installed === '' || $installed === 'vanilla') && $this->minecraftVariable('MC_LOADER')?->variable_value !== 'auto') {
            $this->setMinecraftVariable('MC_LOADER', 'auto');
            Notification::make()->title($title . ' removed from the list')->body('The list is empty, so the mod loader can be picked again.')->success()->send();
            $this->refreshTable();

            return;
        }

        Notification::make()->title($title . ' removed from the list')->success()->send();
    }

    protected function pinMod(string $slug, string $title, string $version): void
    {
        abort_unless($this->canEdit(), 403);
        if ($version !== '' && !array_key_exists($version, $this->modVersions($slug, ''))) {
            return;
        }
        $mods = array_map(
            fn ($entry) => strtolower(explode('@', $entry)[0]) === strtolower($slug) ? explode('@', $entry)[0] . ($version !== '' ? '@' . $version : '') : $entry,
            $this->currentMods(),
        );
        if ($this->saveMods($mods)) {
            Notification::make()->title($title . ($version !== '' ? ' set to version ' . $version : ' set to the newest version'))->success()->send();
        }
    }

    /**
     * A mod's versions for this server's loader and Minecraft version, newest first: what goes after the
     * "@" => what the picker shows. The version id stands in for a version name the setting can't hold.
     *
     * @return array<string, string>
     */
    protected function modVersions(string $slug, string $pinned): array
    {
        $target = $this->modTarget();
        $options = [];
        if (preg_match(self::SLUG, $slug) && $target['minecraft'] !== '') {
            $versions = self::modrinth('project/' . $slug . '/version', self::versionQuery($target));
            foreach (array_slice($versions ?? [], 0, 60) as $version) {
                $name = (string) ($version['version_number'] ?? '');
                $key = preg_match('/^[A-Za-z0-9_.+-]{1,64}$/', $name) ? $name : (string) ($version['id'] ?? '');
                if ($key !== '') {
                    $options[$key] ??= mb_substr($name, 0, 60) . ' · ' . ($version['version_type'] ?? 'release') . ' · ' . substr((string) ($version['date_published'] ?? ''), 0, 10);
                }
            }
        }
        if ($pinned !== '' && !array_key_exists($pinned, $options)) {
            $options[$pinned] = $pinned . ' · not offered for this server';
        }

        return $options;
    }

    /**
     * The question for a mod's versions on this server; modVersions() and listMisfits() ask it the same way,
     * so they share Modrinth's cached answer.
     *
     * @param  array{loader: string, minecraft: string}  $target
     * @return array<string, string>
     */
    private static function versionQuery(array $target): array
    {
        return ['loaders' => json_encode([$target['loader']]), 'game_versions' => json_encode([$target['minecraft']])];
    }

    /**
     * Mods in the list that Modrinth says won't install here: no version for this loader and Minecraft
     * version, or a pinned version that isn't one of them. Asked before the install, so the list says so
     * instead of the Console afterwards. A mod Modrinth doesn't answer for isn't counted.
     *
     * @return array<string, string> lowercase slug => why
     */
    protected function listMisfits(): array
    {
        if ($this->listMisfits !== null) {
            return $this->listMisfits;
        }
        $target = $this->modTarget();
        $list = array_filter($this->listBySlug(), fn (string $entry) => (bool) preg_match(self::SLUG, explode('@', $entry)[0]));
        if ($target['minecraft'] === '' || $target['pack'] || $list === []) {
            return $this->listMisfits = [];
        }

        $answers = self::modrinthMany(array_map(
            fn (string $entry) => ['project/' . explode('@', $entry)[0] . '/version', self::versionQuery($target)],
            array_slice($list, 0, 120, true),
        ));
        $where = self::LOADERS[$target['loader']] . ' ' . $target['minecraft'];
        $misfits = [];
        foreach ($answers as $slug => $versions) {
            if ($versions === null) {
                continue;
            }
            if ($versions === []) {
                $misfits[$slug] = 'Won\'t install: no ' . $where . ' version';

                continue;
            }
            $pinned = str_contains($list[$slug], '@') ? explode('@', $list[$slug], 2)[1] : '';
            $known = array_merge(array_column($versions, 'version_number'), array_column($versions, 'id'));
            if ($pinned !== '' && !in_array($pinned, $known, true)) {
                $misfits[$slug] = 'Won\'t install: version ' . $pinned . ' isn\'t for ' . $where;
            }
        }

        // name them by title, not slug: look up the ones not seen on this page yet
        $untitled = array_values(array_filter(array_map(fn (string $slug) => explode('@', $list[$slug])[0], array_keys($misfits)), fn (string $slug) => !Cache::has('loomnode:modrinth:title:' . strtolower($slug))));
        foreach ($untitled === [] ? [] : (self::modrinth('projects', ['ids' => json_encode($untitled)]) ?? []) as $project) {
            Cache::put('loomnode:modrinth:title:' . strtolower((string) ($project['slug'] ?? '')), mb_substr((string) ($project['title'] ?? ''), 0, 80), now()->addDay());
        }

        return $this->listMisfits = $misfits;
    }

    private function misfitSummary(): string
    {
        $list = $this->listBySlug();
        $names = [];
        foreach ($this->listMisfits() as $slug => $why) {
            $names[] = self::modTitle(explode('@', $list[$slug] ?? $slug)[0]) . ' (' . lcfirst(str_replace('Won\'t install: ', '', $why)) . ')';
        }

        return implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? ' and ' . (count($names) - 8) . ' more' : '');
    }

    // ---- Pasting a list ----------------------------------------------------------------------------------

    private const LIST_MAX = 120;

    /** In the box at the top: add many mods at once from a pasted list. Public so Filament finds it by name. */
    public function addListAction(): Action
    {
        return Action::make('addList')
            ->label('Paste a mod list')
            ->icon(TablerIcon::ClipboardList)
            ->button()
            ->outlined()
            ->color('gray')
            ->tooltip(fn () => $this->modsBlockedOnFreeServer() ? trans('server/file.free_trial_locked') : null)
            ->extraAttributes(fn () => $this->modsBlockedOnFreeServer() ? ['style' => 'opacity:.45;cursor:not-allowed'] : [])
            ->visible(fn () => $this->canEdit() && $this->modTarget()['minecraft'] !== '' && !$this->modTarget()['pack'])
            ->modalHeading('Paste a mod list')
            ->modalDescription(function () {
                $target = $this->modTarget();

                return 'One mod per line: its name, or its Modrinth link. Notes after a dash or in brackets are left out. '
                    . ($target['choose']
                        ? 'This server has no mod loader yet, so it gets the one most of these mods are made for (Fabric, NeoForge or Forge), for Minecraft ' . $target['minecraft'] . '. '
                        : 'Each one is checked for ' . self::LOADERS[$target['loader']] . ' and Minecraft ' . $target['minecraft'] . '. ')
                    . 'The ones that fit go in your list, and you\'re told why the others didn\'t. Up to ' . self::LIST_MAX . ' at a time; nothing installs until you press Install changes.';
            })
            ->modalSubmitActionLabel('Add the ones that fit')
            ->modalWidth('lg')
            ->schema([
                Textarea::make('mods')->label('Mods')->rows(8)->required()->maxLength(8000)
                    ->placeholder("Sodium\nhttps://modrinth.com/mod/lithium\nFarmer's Delight"),
            ])
            ->action(fn (array $data) => $this->addList((string) ($data['mods'] ?? '')));
    }

    /**
     * The mods in a pasted list: Modrinth links become their slug; bullets, numbers, markdown, notes after a
     * dash, colon or bracket, and table cells after the first are left out.
     *
     * @return string[]
     */
    protected static function listItems(string $text): array
    {
        $items = [];
        foreach (preg_split('/\r?\n/', mb_substr($text, 0, 8000)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || preg_match('/^\|?[\s:|-]+\|?$/', $line)) {
                continue;
            }
            if (preg_match('#modrinth\.com/(?:mod|plugin|datapack|project)/([A-Za-z0-9_.+-]{1,64})#i', $line, $m)) {
                $items[] = $m[1];

                continue;
            }
            if (str_starts_with($line, '|')) {
                $line = trim(explode('|', trim($line, '|'))[0]);
            }
            $line = (string) preg_replace(['/\[([^\]]*)\]\([^)]*\)/', '/[*_`]+/', '/^(?:[-+•]|\d+[.)])\s+/u'], ['$1', '', ''], $line);
            $line = (string) preg_split('/\s+[-–—]\s+|\s*\(|\s*\[/u', $line)[0];
            // "Sodium: makes the game faster" is a note; "Create: Steam 'n' Rails" is a name
            if (preg_match('/^(.+?):\s+(.+)$/u', $line, $m) && str_word_count($m[2]) > 4) {
                $line = $m[1];
            }
            foreach (preg_split('/\s*[,;]\s*/', $line) ?: [] as $name) {
                $name = trim($name, " \t.");
                if ($name !== '' && mb_strlen($name) <= 80 && !in_array(strtolower($name), ['mod', 'mods', 'name', 'mod name', 'mod list'], true)) {
                    $items[] = $name;
                }
            }
        }

        $unique = [];
        foreach ($items as $item) {
            $unique[strtolower($item)] ??= $item;
        }

        return array_values($unique);
    }

    /**
     * Adds what fits from a pasted list. Every line gets an answer: added, or why not. The answer stays at
     * the top of the page until it's closed or the next list comes; the notice only says it's there.
     */
    protected function addList(string $text): void
    {
        abort_unless($this->canEdit(), 403);
        $target = $this->modTarget();
        if ($target['minecraft'] === '' || $target['pack']) {
            return;
        }
        $this->lastPaste = [];
        $items = self::listItems($text);
        $over = count($items) > self::LIST_MAX ? array_slice($items, self::LIST_MAX) : [];
        $items = array_slice($items, 0, self::LIST_MAX);
        if ($items === []) {
            $this->pasteNotice(Notification::make()->title('No mods in what you pasted')->body('Put one mod name or Modrinth link on each line.')->warning());

            return;
        }

        // why each line wasn't added, by the line; a line that ends up with no answer "couldn't be checked"
        $why = [];
        $named = [];

        // 1. find each one: slugs and links in one question, names by searching for them
        $byItem = [];
        $slugLike = array_values(array_filter($items, fn (string $item) => (bool) preg_match(self::SLUG, $item)));
        $projects = $slugLike === [] ? [] : self::modrinthMany(['p' => ['projects', ['ids' => json_encode(array_map('strtolower', $slugLike))]]])['p'];
        if ($projects === null) {
            $this->pasteNotice(Notification::make()->title('Modrinth can\'t be reached right now')->body('Nothing was added. Try again in a minute.')->danger());

            return;
        }
        foreach ($projects ?? [] as $project) {
            foreach ($slugLike as $item) {
                if (in_array(strtolower($item), [strtolower((string) ($project['slug'] ?? '')), strtolower((string) ($project['id'] ?? ''))], true)) {
                    $byItem[$item] = self::listProject($project, (array) ($project['game_versions'] ?? []), (array) ($project['loaders'] ?? []));
                }
            }
        }
        $names = array_values(array_filter($items, fn (string $item) => !isset($byItem[$item])));
        $found = self::modrinthMany(array_combine(
            array_map(fn (int $i) => 'n' . $i, array_keys($names)),
            array_map(fn (string $name) => ['search', ['query' => $name, 'facets' => json_encode([['project_type:mod']]), 'limit' => 5]], $names),
        ) ?: []);
        foreach ($names as $i => $name) {
            $hits = $found['n' . $i]['hits'] ?? null;
            if ($hits === null) {
                $why[$name] = 'Modrinth didn\'t answer, try again';

                continue;
            }
            $match = array_values(array_filter($hits, fn ($hit) => self::sameName((string) ($hit['title'] ?? ''), $name) || self::sameName((string) ($hit['slug'] ?? ''), $name)))[0] ?? null;
            if ($match === null) {
                $why[$name] = 'no mod by that name' . (isset($hits[0]['title']) ? ' (closest: ' . mb_substr((string) $hits[0]['title'], 0, 60) . ')' : '');

                continue;
            }
            $byItem[$name] = self::listProject($match + ['id' => $match['project_id'] ?? '', 'project_type' => 'mod'], (array) ($match['versions'] ?? []), (array) ($match['categories'] ?? []));
        }

        // 2. what can go on a server at all
        $list = $this->listBySlug();
        $candidates = [];
        $from = [];
        foreach ($items as $item) {
            $mod = $byItem[$item] ?? null;
            if ($mod === null) {
                continue;
            }
            $named[$item] = $mod['title'];
            $key = strtolower($mod['slug']);
            $why[$item] = match (true) {
                !preg_match(self::SLUG, $mod['slug']) => 'can\'t be used here',
                $mod['type'] === 'modpack' => 'is a modpack: use the Modpack tab',
                $mod['type'] !== 'mod' => 'isn\'t a mod',
                in_array($mod['slug'], self::TUNNEL_MODS, true) || in_array($mod['id'], self::TUNNEL_MODS, true) => 'can\'t be used here',
                $mod['server'] === 'unsupported' || self::playersOnly($mod['server'], $mod['client'], $mod) => 'is for players\' own games, not servers',
                isset($list[$key]) || isset($list[strtolower($mod['id'])]) => 'already in your list',
                isset($candidates[$key]) => 'same mod as ' . $from[$key] . ' above',
                default => '',
            };
            if ($why[$item] === '') {
                unset($why[$item]);
                $candidates[$key] = $mod;
                $from[$key] = $item;
            }
        }

        // 3. the loader, for a server that has none yet: the one most of them are made for
        $loader = $target['loader'];
        if ($target['choose'] && $candidates !== []) {
            $count = fn (string $loader) => count(array_filter($candidates, fn ($mod) => self::whyNot($mod['minecraft'], $mod['loaders'], ['loader' => $loader, 'minecraft' => $target['minecraft']]) === null));
            $best = array_map($count, array_combine(array_keys(self::LOADERS), array_keys(self::LOADERS)));
            $loader = $best[$loader] >= max($best) ? $loader : (string) array_search(max($best), $best, true);
        }
        $where = ['loader' => $loader, 'minecraft' => $target['minecraft']];

        // 4. which have a version for it (Modrinth's own versions, the way the installer asks), and whether
        //    the mods they need can run here too: an add-on for a mod with no build here can't
        $versions = self::modrinthMany(array_map(fn ($mod) => ['project/' . $mod['slug'] . '/version', self::versionQuery($where)], $candidates));
        $gaps = self::dependencyGaps($versions, $where);
        $add = [];
        $mods = $this->currentMods();
        foreach ($candidates as $key => $mod) {
            $reason = match (true) {
                ($versions[$key] ?? null) === null => 'Modrinth didn\'t answer, try again',
                $versions[$key] === [] => lcfirst(self::whyNot($mod['minecraft'], $mod['loaders'], $where) ?? 'No ' . self::LOADERS[$loader] . ' version for ' . $target['minecraft']),
                isset($gaps[$key]) => 'needs ' . $gaps[$key][0] . ', which won\'t run here: ' . lcfirst($gaps[$key][1]),
                strlen(implode(',', [...$mods, ...$add, $mod['slug']])) > 4000 => 'your list is full',
                default => '',
            };
            if ($reason !== '') {
                $why[$from[$key]] = $reason;

                continue;
            }
            $add[] = $mod['slug'];
            Cache::put('loomnode:modrinth:title:' . strtolower($mod['slug']), $mod['title'], now()->addDay());
        }

        // 5. save, and say what happened to every line
        $saved = $add !== []
            && (!$target['choose'] || $this->setMinecraftVariable('MC_LOADER', $loader))
            && $this->saveMods([...$mods, ...$add]);
        if ($add !== [] && !$saved) {
            return; // the setting's own notice says why
        }
        $skipped = [];
        foreach ($items as $item) {
            $title = $named[$item] ?? $item;
            if (isset($why[$item])) {
                $skipped[] = ['name' => $title, 'why' => $why[$item]];
            } elseif (!in_array(strtolower($byItem[$item]['slug'] ?? ''), array_map('strtolower', $add), true)) {
                $skipped[] = ['name' => $title, 'why' => 'couldn\'t be checked, try again'];
            }
        }
        if ($over !== []) {
            $skipped[] = ['name' => count($over) . ' more (' . implode(', ', array_slice($over, 0, 3)) . (count($over) > 3 ? ', …' : '') . ')', 'why' => 'only ' . self::LIST_MAX . ' at a time, paste them next'];
        }
        $titles = array_map(fn (string $slug) => self::modTitle($slug), $add);
        $this->lastPaste = ['added' => $titles, 'skipped' => $skipped, 'loader' => $target['choose'] && $add !== [] ? self::LOADERS[$loader] : ''];

        $notice = Notification::make()
            ->title($add === [] ? 'No mods added' : (count($add) === 1 ? '1 mod added' : count($add) . ' mods added') . ': press Install changes when you\'re ready')
            ->body($skipped === [] ? null : (count($skipped) === 1 ? '1 wasn\'t added' : count($skipped) . ' weren\'t added') . ': the reasons are at the top of the page.');
        $this->pasteNotice($add === [] ? $notice->danger() : ($skipped === [] ? $notice->success() : $notice->warning()));

        if ($add !== []) {
            $this->listMisfits = null;
            $this->refreshTable();
        }
    }

    /** Sends a paste notice in place of the last one, which closes, so only the newest is on screen. */
    private function pasteNotice(Notification $notification): void
    {
        $this->closePasteNotice();
        $this->pasteNotice = 'loomnode-paste-' . Str::random(8);
        $notification->id($this->pasteNotice)->send();
    }

    private function closePasteNotice(): void
    {
        if ($this->pasteNotice !== '') {
            $this->dispatch('close-notification', id: $this->pasteNotice);
            $this->pasteNotice = '';
        }
    }

    private function lastPasteHeading(): string
    {
        $added = count($this->lastPaste['added'] ?? []);
        $skipped = count($this->lastPaste['skipped'] ?? []);

        return 'Your pasted list: ' . $added . ' added' . ($skipped > 0 ? ', ' . $skipped . ' not added' : '');
    }

    private function lastPasteText(): HtmlString
    {
        $parts = [];
        $added = $this->lastPaste['added'] ?? [];
        if ($added !== []) {
            $parts[] = 'Added: ' . implode(', ', array_map('e', array_slice($added, 0, 15)))
                . (count($added) > 15 ? ' and ' . (count($added) - 15) . ' more' : '') . '.'
                . (($this->lastPaste['loader'] ?? '') !== '' ? ' This is a ' . e($this->lastPaste['loader']) . ' server now.' : '')
                . ' Nothing installs until you press Install changes.';
        }
        $lines = self::skippedLines($this->lastPaste['skipped'] ?? []);
        if ($lines !== []) {
            $parts[] = 'Not added:<br>' . implode('<br>', array_map(fn (string $line) => '• ' . e($line), $lines));
        }

        return new HtmlString(implode('<br><br>', $parts));
    }

    /**
     * What wasn't added, one line per reason: "No Fabric version (23): A, B, C". A reason only one mod has
     * keeps its whole line ("A: no Fabric version (Forge)"). In a group a mod keeps only a closest-name hint,
     * the one detail that helps fix its line.
     *
     * @param  array<int, array{name: string, why: string}>  $skipped
     * @return string[]
     */
    private static function skippedLines(array $skipped): array
    {
        $groups = [];
        foreach ($skipped as $mod) {
            [$reason, $detail] = self::splitReason((string) ($mod['why'] ?? ''));
            $groups[$reason][] = ['name' => (string) ($mod['name'] ?? ''), 'why' => (string) ($mod['why'] ?? ''), 'detail' => $detail];
        }

        $lines = [];
        foreach ($groups as $reason => $mods) {
            if (count($mods) === 1) {
                $lines[] = $mods[0]['name'] . ': ' . $mods[0]['why'];

                continue;
            }
            $names = array_map(fn (array $mod) => $mod['name'] . (str_starts_with($mod['detail'], 'closest: ') ? ' (' . $mod['detail'] . ')' : ''), $mods);
            $lines[] = ucfirst((string) $reason) . ' (' . count($mods) . '): ' . implode(', ', $names);
        }

        return $lines;
    }

    /**
     * A reason and the detail in its closing brackets: "no Fabric version (NeoForge, Forge)" =>
     * ["no Fabric version", "NeoForge, Forge"]. Brackets inside the detail, as in a mod's name, stay in it.
     *
     * @return array{0: string, 1: string}
     */
    private static function splitReason(string $why): array
    {
        if (!str_ends_with($why, ')')) {
            return [$why, ''];
        }
        $depth = 0;
        for ($i = strlen($why) - 1; $i > 0; $i--) {
            $depth += match ($why[$i]) {
                ')' => 1,
                '(' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return $why[$i - 1] === ' ' ? [substr($why, 0, $i - 1), substr($why, $i + 1, -1)] : [$why, ''];
            }
        }

        return [$why, ''];
    }

    /** Closes the pasted list's answer at the top. Public so Filament finds it by name. */
    public function closePasteAction(): Action
    {
        return Action::make('closePaste')
            ->label('Close')
            ->link()
            ->color('gray')
            ->action(function () {
                $this->lastPaste = [];
            });
    }

    /**
     * What addList() needs to know about a mod, from a project or a search hit.
     *
     * @param  array<string, mixed>  $project
     * @param  array<mixed>  $minecraft
     * @param  array<mixed>  $loaders
     * @return array{slug: string, id: string, title: string, type: string, server: string, client: string, minecraft: array<mixed>, loaders: array<mixed>, categories: string[]}
     */
    private static function listProject(array $project, array $minecraft, array $loaders): array
    {
        return [
            'slug' => (string) ($project['slug'] ?? ''),
            'id' => (string) ($project['id'] ?? ''),
            'title' => mb_substr((string) ($project['title'] ?? $project['slug'] ?? ''), 0, 80),
            'type' => (string) ($project['project_type'] ?? 'mod'),
            'server' => (string) ($project['server_side'] ?? 'unknown'),
            'client' => (string) ($project['client_side'] ?? 'unknown'),
            'minecraft' => $minecraft,
            'loaders' => $loaders,
            // for playersOnly(): a library goes on the server too
            'categories' => array_values(array_filter(array_merge(
                (array) ($project['categories'] ?? []),
                (array) ($project['display_categories'] ?? []),
                (array) ($project['additional_categories'] ?? []),
            ), 'is_string')),
        ];
    }

    /** After the list or the loader changed: the filters (the loader one comes and goes) and the rows again, without loading the page again. */
    private function refreshTable(): void
    {
        $this->listMisfits = null;
        $this->cacheSchema('tableFiltersForm', $this->getTableFiltersForm(...));
        $this->flushCachedTableRecords();
    }

    // ---- Installing ---------------------------------------------------------------------------------------

    /** Shown in the "waiting to be installed" box; public so Filament finds it by name. */
    public function installAction(): Action
    {
        return Action::make('install')
            ->label('Install changes')
            ->icon(TablerIcon::Download)
            ->button()
            ->visible(fn () => $this->pendingCount() > 0 && $this->canInstall())
            ->requiresConfirmation()
            ->modalHeading('Install changes')
            ->modalDescription(function () {
                $text = $this->pendingSummary() . '. ' . ($this->pendingRisk() !== '' ? $this->pendingRisk() . ' ' : '') . $this->worldGoesBackNote();
                if ($this->listMisfits() !== []) {
                    $text .= 'These will be skipped: ' . $this->misfitSummary() . '. ';
                }
                $text .= match (true) {
                    !$this->installNeedsBackup() => 'The server stops and reinstalls; your world and configs stay. ',
                    $this->getRecord()->backup_limit <= 0 => 'This server has no backups, so none is made first: download your world (Files) if you\'re not sure. The server stops and reinstalls. ',
                    default => 'A backup is made first; then the server stops and reinstalls by itself. ',
                };

                return $text . 'When the Console says the install is done, press Start: the first start with new mods takes longer.';
            })
            ->modalSubmitActionLabel(fn () => $this->installNeedsBackup() && $this->getRecord()->backup_limit > 0 ? 'Back up and install' : 'Stop and install')
            ->action(function () {
                $server = $this->getRecord();
                abort_unless($this->canInstall() && $this->pendingCount() > 0, 403);
                if ($this->freeServerModsRefused()) {
                    return;
                }
                if ($this->installNeedsBackup()) {
                    $this->backupThenReinstall($server, $this->backupName());

                    return;
                }
                $this->reinstallNow($server);
            });
    }

    /** Mods added, removed or set to another version since the last install: what Undo all takes back. */
    private function modChangesWaiting(): int
    {
        $pending = $this->pendingChanges();

        return count($pending['add']) + count($pending['remove']);
    }

    /**
     * Beside Install changes: the mod list back to what the last install put on the server, version pins
     * included. Only the list: a modpack or loader picked since stays. Public so Filament finds it by name.
     */
    public function undoAllAction(): Action
    {
        return Action::make('undoAll')
            ->label('Undo all')
            ->icon(TablerIcon::ArrowBackUp)
            ->button()
            ->outlined()
            ->color('gray')
            ->visible(fn () => $this->canEdit() && $this->modChangesWaiting() > 0)
            ->requiresConfirmation()
            ->modalHeading(fn () => $this->modChangesWaiting() === 1 ? 'Undo 1 change to your mods' : 'Undo all ' . $this->modChangesWaiting() . ' changes to your mods')
            ->modalDescription(fn () => (array_key_exists('mods', $this->installInfo())
                    ? 'Your mod list goes back to what is installed on the server now'
                    : 'The server has no record of which mods it has, so this empties your mod list')
                . (count($this->pendingChanges()['risky']) + count($this->pendingChanges()['safe']) > 0 ? '; the modpack and mod loader settings stay as they are' : '')
                . '. Nothing on the server changes.')
            ->modalSubmitActionLabel('Undo all')
            ->action(function () {
                abort_unless($this->canEdit(), 403);
                $info = $this->installInfo();
                $count = $this->modChangesWaiting();
                if ($count === 0) {
                    return;
                }
                // no record of the installed mods (an older install, or none yet): every mod counts as waiting
                $installed = array_values(array_unique(array_filter(array_map('trim', explode(',', $info['mods'] ?? '')))));
                if (!$this->saveMods($installed)) {
                    return; // the setting's own notice says why
                }
                // nothing installed on a server that is still vanilla: back to "auto", as when its last mod is removed
                $loader = $info['loader'] ?? '';
                if ($installed === [] && ($loader === '' || $loader === 'vanilla') && $this->minecraftVariable('MC_LOADER')?->variable_value !== 'auto') {
                    $this->setMinecraftVariable('MC_LOADER', 'auto');
                }
                $this->lastPaste = [];
                $this->closePasteNotice();
                Notification::make()->title($count === 1 ? '1 change undone' : $count . ' changes undone')->body(array_key_exists('mods', $info) ? 'Your mod list is what the server has installed.' : 'Your mod list is empty.')->success()->send();
                $this->refreshTable();
            });
    }

    /** @return array<Action> */
    protected function getDefaultHeaderActions(): array
    {
        return [$this->updatePackAction()];
    }
}
