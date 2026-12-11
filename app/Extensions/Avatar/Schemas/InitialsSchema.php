<?php

namespace App\Extensions\Avatar\Schemas;

use App\Extensions\Avatar\AvatarSchemaInterface;
use App\Models\User;

/**
 * A picture made by the Panel itself: the first letter of the username on a colour picked from
 * the name (LoomNode, 2026-12-04). Nothing is fetched from another site, so opening the Panel
 * doesn't tell Gravatar or UI Avatars who is signed in or from where.
 */
class InitialsSchema implements AvatarSchemaInterface
{
    public function getId(): string
    {
        return 'initials';
    }

    public function getName(): string
    {
        return 'Initials (no outside service)';
    }

    public function get(User $user): ?string
    {
        return self::image((string) $user->username);
    }

    /** The picture for any name, as a data: address (also used for servers, see LocalInitialsAvatarProvider). */
    public static function image(string $name): string
    {
        $letter = preg_match('/[\p{L}\p{N}]/u', $name, $m) ? mb_strtoupper($m[0]) : '?';
        $hue = hexdec(substr(md5($name), 0, 4)) % 360;

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            . '<rect width="64" height="64" fill="hsl(' . $hue . ',45%,38%)"/>'
            . '<text x="32" y="33" font-family="sans-serif" font-size="30" font-weight="600" fill="#fff"'
            . ' text-anchor="middle" dominant-baseline="central">' . htmlspecialchars($letter, ENT_XML1) . '</text>'
            . '</svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
