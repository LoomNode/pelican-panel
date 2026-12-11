<?php

namespace App\Extensions\Avatar;

use App\Extensions\Avatar\Schemas\InitialsSchema;
use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Filament's picture for anything that has none of its own: a server without an icon, for one, which
 * showed an image from ui-avatars.com on every server page (the first letter of its name went there, with
 * the visitor's address). Drawn by the Panel instead, like the initials avatar for users (LoomNode, 2026-12-11).
 */
class LocalInitialsAvatarProvider implements AvatarProvider
{
    public function get(Model|Authenticatable $record): string
    {
        return InitialsSchema::image((string) Filament::getNameForDefaultAvatar($record));
    }
}
