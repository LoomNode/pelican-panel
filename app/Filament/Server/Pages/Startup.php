<?php

namespace App\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Enums\TablerIcon;
use App\Facades\Activity;
use App\Filament\Components\Actions\PreviewStartupAction;
use App\Filament\Components\Forms\Fields\StartupVariable;
use App\Models\EggVariable;
use App\Models\Server;
use App\Models\ServerVariable;
use App\Services\Servers\FreeTrialUploadGuard;
use BackedEnum;
use Exception;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

class Startup extends ServerFormPage
{
    protected static string|BackedEnum|null $navigationIcon = TablerIcon::PlayerPlay;

    protected static ?int $navigationSort = 10;

    public function mount(): void
    {
        // Once per page load, not every time the variables repeater builds its query.
        $this->getRecord()->ensureVariablesExist();

        parent::mount();
    }

    /**
     * @throws Exception
     */
    public function form(Schema $schema): Schema
    {
        return parent::form($schema)
            ->columns([
                'default' => 1,
                'md' => 2,
            ])
            ->components([
                Hidden::make('previewing')
                    ->default(false),
                // Game Settings shows only the game's settings, to admins too (LoomNode, 2026-10-21): the
                // start command and the image are plumbing, edited in the admin area (Servers > Edit).
                TextInput::make('custom_startup')
                    ->label(trans('server/startup.command'))
                    ->readOnly()
                    ->hidden()
                    ->formatStateUsing(fn () => 'Custom Startup')
                    ->hintAction(PreviewStartupAction::make()->visible(fn () => user()?->isAdmin())),
                Select::make('startup_select')
                    ->label(trans('server/startup.command'))
                    ->live()
                    ->hidden()
                    ->disabled(fn (Server $server) => !user()?->can(SubuserPermission::StartupUpdate, $server))
                    ->formatStateUsing(fn (Server $server) => $server->startup)
                    ->afterStateUpdated(function ($state, Server $server, Set $set) {
                        abort_unless(user()?->can(SubuserPermission::StartupUpdate, $server), 403);
                        abort_unless(in_array($state, $server->egg->startup_commands, true), 422);
                        $original = $server->startup;
                        $server->forceFill(['startup' => $state])->saveOrFail();

                        $set('startup', $state);
                        $set('previewing', false);

                        if ($original !== $server->startup) {
                            $startups = array_flip($server->egg->startup_commands);
                            Activity::event('server:startup.command')
                                ->property(['old' => $startups[$original], 'new' => $startups[$state]])
                                ->log();
                        }

                        Notification::make()
                            ->title(trans('server/startup.notification_startup'))
                            ->body(trans('server/startup.notification_startup_body'))
                            ->success()
                            ->send();
                    })
                    ->options(fn (Server $server) => array_flip($server->egg->startup_commands))
                    ->selectablePlaceholder(false)
                    ->hintAction(PreviewStartupAction::make()->visible(fn () => user()?->isAdmin())),
                TextInput::make('custom_image')
                    ->label(trans('server/startup.docker_image'))
                    ->readOnly()
                    ->hidden()
                    ->formatStateUsing(fn (Server $server) => $server->image),
                Select::make('image')
                    ->label(trans('server/startup.docker_image'))
                    ->live()
                    // Only a game with a choice of images shows the picker (Minecraft's Java versions).
                    ->visible(fn (Server $server) => count($server->egg->docker_images) > 1 && in_array($server->image, $server->egg->docker_images))
                    ->disabled(fn (Server $server) => !user()?->can(SubuserPermission::StartupDockerImage, $server))
                    ->afterStateUpdated(function ($state, Server $server) {
                        abort_unless(user()?->can(SubuserPermission::StartupDockerImage, $server), 403);
                        abort_unless(in_array($state, $server->egg->docker_images, true), 422);
                        $original = $server->image;
                        $server->forceFill(['image' => $state])->saveOrFail();

                        if ($original !== $server->image) {
                            Activity::event('server:startup.image')
                                ->property(['old' => $original, 'new' => $state])
                                ->log();
                        }

                        Notification::make()
                            ->title(trans('server/startup.notification_docker'))
                            ->body(trans('server/startup.notification_docker_body'))
                            ->success()
                            ->send();
                    })
                    ->options(function (Server $server) {
                        $images = $server->egg->docker_images;

                        return array_flip($images);
                    }),
                Textarea::make('startup')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->autosize()
                    ->readOnly()
                    ->hidden(),
                ...$this->variableSections(),
            ]);
    }

    /**
     * One tab of settings per group, in the order the groups first appear: a name "Group · Setting"
     * puts a setting in Group (EggVariable::groupName). An egg without groups gets the single
     * Variables section it always had (LoomNode, 2026-11-01; tabs instead of fold-out sections 2026-11-20).
     *
     * @return array<Section|Tabs>
     */
    protected function variableSections(): array
    {
        $groups = EggVariable::query()
            ->where('egg_id', $this->getRecord()->egg_id)
            ->where('user_viewable', true)
            ->orderBy('sort')
            ->get()
            ->groupBy(fn (EggVariable $variable) => $variable->groupName() ?? '');

        if ($groups->keys()->all() === [''] || $groups->isEmpty()) {
            return [
                Section::make(trans('server/startup.variables'))
                    ->columnSpanFull()
                    ->schema([$this->variableRepeater('server_variables')]),
            ];
        }

        return [
            Tabs::make('setting_groups')
                ->columnSpanFull()
                ->persistTabInQueryString('group')
                ->tabs($groups->values()->map(fn ($variables, int $index) => Tab::make($variables->first()->groupName() ?? trans('server/startup.variables'))
                    ->schema([$this->variableRepeater('server_variables_' . $index, $variables->pluck('id')->all())])
                )->all()),
        ];
    }

    /**
     * The server's settings, or only those of the given egg variables.
     *
     * @param  int[]|null  $variableIds
     */
    protected function variableRepeater(string $name, ?array $variableIds = null): Repeater
    {
        return Repeater::make($name)
            ->hiddenLabel()
            ->relationship('serverVariables', function (Builder $query) use ($variableIds) {
                // mount() has already made sure every variable has its row (upstream, rc.3).
                $query->with('variable')->where('egg_variables.user_viewable', true);

                if ($variableIds !== null) {
                    $query->whereIn('server_variables.variable_id', $variableIds);
                }

                return $query->orderByPowerJoins('variable.sort');
            })
            ->grid()
            ->disabled(fn (Server $server) => !user()?->can(SubuserPermission::StartupUpdate, $server))
            ->reorderable(false)->addable(false)->deletable(false)
            ->schema([
                StartupVariable::make('variable_value')
                    ->fromRecord()
                    ->afterStateUpdated(function ($state, ServerVariable $serverVariable, StartupVariable $component) {
                        // Show the stored value again when the new one is refused, rather than leaving the refused value in the field.
                        if (!$this->update($state, $serverVariable)) {
                            // Read what is stored now, it may have changed since the page loaded; if the database
                            // can't be read, the value the page loaded is the best there is.
                            try {
                                $stored = $serverVariable->refresh()->variable_value;
                            } catch (Throwable) {
                                $stored = $serverVariable->variable_value;
                            }

                            $component->state($stored);
                        }
                    }),
            ])
            ->columnSpan(6);
    }

    protected function authorizeAccess(): void
    {
        abort_unless(user()?->can(SubuserPermission::StartupRead, Filament::getTenant()), 403);
    }

    protected function fillForm(): void
    {
        $this->form->fill($this->getRecord()->only(['image', 'startup']));
    }

    public static function canAccess(): bool
    {
        return parent::canAccess() && user()?->can(SubuserPermission::StartupRead, Filament::getTenant());
    }

    /**
     * Stores the new value of a startup variable, returns whether it was stored.
     */
    public function update(null|string|bool $state, ServerVariable $serverVariable): bool
    {
        abort_unless(user()?->can(SubuserPermission::StartupUpdate, $this->getRecord()), 403);
        abort_unless($serverVariable->server_id === $this->getRecord()->id, 403);
        abort_unless($serverVariable->variable->user_viewable, 403);

        if (!$serverVariable->variable->user_editable) {
            return false;
        }

        if (is_bool($state)) {
            $state = $state ? '1' : '0';
        }

        // The validator only runs implicit rules (like "required") on a blank string, so validate it as null like the client api does.
        if (blank($state)) {
            $state = null;
        }

        $original = $serverVariable->variable_value;

        // A server running only on free sats is unmodded: a change to a mod variable is refused, the value it
        // already has passes (LoomNode's free trial).
        if ((new FreeTrialUploadGuard())->blocksModVariableChange($this->getRecord(), $serverVariable->variable->env_variable, $original ?? $serverVariable->variable->default_value, $state, user())) {
            Notification::make()->title(trans('server/file.free_trial_mods'))->danger()->send();

            return false;
        }

        try {
            $validator = Validator::make(
                ['variable_value' => $state],
                ['variable_value' => $serverVariable->variable->rules]
            );

            if ($validator->fails()) {
                Notification::make()
                    ->title(trans('server/startup.validation_fail', ['variable' => $serverVariable->variable->shortName()]))
                    ->body(implode(', ', $validator->errors()->all()))
                    ->danger()
                    ->send();

                return false;
            }

            // A blank value is validated as null but stored as an empty string.
            $new = $state ?? '';

            // Together, so a failure leaves nothing stored and the result matches the database.
            DB::transaction(function () use ($serverVariable, $original, $new) {
                ServerVariable::query()->updateOrCreate([
                    'server_id' => $this->getRecord()->id,
                    'variable_id' => $serverVariable->variable->id,
                ], [
                    'variable_value' => $new,
                ]);

                if ($original !== $new) {
                    Activity::event('server:startup.edit')
                        ->property([
                            'variable' => $serverVariable->variable->env_variable,
                            'old' => EggVariable::forActivity($serverVariable->variable->env_variable, $original),
                            'new' => EggVariable::forActivity($serverVariable->variable->env_variable, $new),
                        ])
                        ->log();
                }
            });

            Notification::make()
                ->title(trans('server/startup.update', ['variable' => $serverVariable->variable->shortName()]))
                ->body(fn () => $original . ' -> ' . $new)
                ->success()
                ->send();

            return true;
        } catch (Exception $e) {
            Notification::make()
                ->title(trans('server/startup.fail', ['variable' => $serverVariable->variable->shortName()]))
                ->body($e->getMessage())
                ->danger()
                ->send();

            return false;
        }
    }

    public function getTitle(): string
    {
        return trans('server/startup.title');
    }

    public static function getNavigationLabel(): string
    {
        return trans('server/startup.title');
    }
}
