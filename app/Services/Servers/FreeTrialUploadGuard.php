<?php

namespace App\Services\Servers;

use App\Enums\SubuserPermission;
use App\Exceptions\Http\Server\FreeServerModsException;
use App\Exceptions\Http\Server\FreeServerUploadException;
use App\Models\Server;
use App\Models\User;

/**
 * LoomNode's year-round free trial: a server running only on free sats starts as a fresh world
 * and takes no files in until something has been paid into it, so nothing carries from one
 * trial to the next. The billing app sets Server::$free_trial (Application API) and clears it on
 * the first payment; this is the only place that decides what that means:
 *
 *  - an upload (a signed upload URL) and a pull from a link are refused;
 *  - a file write is refused unless it is plain text: valid UTF-8, no NUL byte, at most 1 MiB,
 *    so config files can still be edited but a binary world can't be written through an API key;
 *  - SFTP gets only read permissions (download-only, not switched off);
 *  - the server is unmodded: a change to any of MOD_VARIABLES is refused (installing mods and modpacks
 *    is a paid feature), an unchanged value passes so a page that re-sends every value keeps working.
 *
 * Downloads, renames, copies, deletes, archives and everything else stay as they are. A server
 * that isn't marked is never touched: the one condition is Server::isFreeTrial().
 * Root admins are not held to it: only customers cycle trials, and an admin can help one.
 */
class FreeTrialUploadGuard
{
    /** The largest text file a free server accepts through a write. */
    public const MAX_TEXT_BYTES = 1048576;

    /**
     * The egg variables that install or change mods, modpacks or a mod loader, by env name: the one list
     * a free server may not change. Every writer a customer can reach (the Mods and DST Mods pages, the
     * Startup page, the client API) asks blocksModVariableChange().
     *
     *  - Minecraft: only the Mods page writes them (the egg hides them from Game Settings and the API).
     *  - Don't Starve Together: DST_MODS, DST_MOD_COLLECTION and DST_MOD_OPTIONS only through the DST Mods
     *    page; DST_MODS_OWN is user-editable (it only stops the start script rewriting modoverrides.lua).
     *  - ARK: MOD_ID (Steam Workshop ids), user-editable on the Startup page and the client API.
     *
     * Not on the list: PAL_ALLOW_MODS (Palworld: whether players running mods may join, installs nothing)
     * and MC_RESOURCE_PACK (a link clients fetch). Admin-only writers (the Application API's startup route,
     * server creation, the config importer) are not guarded.
     */
    public const MOD_VARIABLES = [
        'MC_MODPACK', 'MC_MODPACK_VERSION', 'MC_MODS', 'MC_LOADER', 'MC_LOADER_VERSION',
        'DST_MODS', 'DST_MOD_COLLECTION', 'DST_MOD_OPTIONS', 'DST_MODS_OWN',
        'MOD_ID',
    ];

    /**
     * Whether the block applies to this server for this user (the request's user when none is
     * given).
     */
    public function applies(Server $server, ?User $user = null): bool
    {
        if (!$server->isFreeTrial()) {
            return false;
        }

        $user ??= request()?->user();

        return !($user instanceof User && $user->isRootAdmin());
    }

    /**
     * @throws FreeServerUploadException
     */
    public function assertCanUpload(Server $server, ?User $user = null): void
    {
        if ($this->applies($server, $user)) {
            throw new FreeServerUploadException();
        }
    }

    /**
     * @throws FreeServerUploadException
     */
    public function assertCanWrite(Server $server, string $content, ?User $user = null): void
    {
        if (!$this->applies($server, $user)) {
            return;
        }

        if (strlen($content) > self::MAX_TEXT_BYTES || str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
            throw new FreeServerUploadException();
        }
    }

    /**
     * Whether this server may not install or change mods for this user: the same test as the upload block
     * (a marked server, and not a root admin).
     */
    public function modsBlocked(Server $server, ?User $user = null): bool
    {
        return $this->applies($server, $user);
    }

    /**
     * Whether setting `$env` to `$new` is a change to a mod variable on a server that may not have any.
     * `$current` is what the server has now (null when nothing is stored: the caller passes the egg
     * default then), so a value that is already there passes.
     */
    public function blocksModVariableChange(Server $server, string $env, ?string $current, ?string $new, ?User $user = null): bool
    {
        return in_array($env, self::MOD_VARIABLES, true)
            && (string) $current !== (string) $new
            && $this->modsBlocked($server, $user);
    }

    /**
     * @throws FreeServerModsException
     */
    public function assertCanChangeModVariable(Server $server, string $env, ?string $current, ?string $new, ?User $user = null): void
    {
        if ($this->blocksModVariableChange($server, $env, $current, $new, $user)) {
            throw new FreeServerModsException();
        }
    }

    /**
     * What the node is told this user may do over SFTP: on a free server only what a download
     * needs (connect, list, read), whatever else the user holds.
     *
     * @param  string[]  $permissions
     * @return string[]
     */
    public function sftpPermissions(Server $server, User $user, array $permissions): array
    {
        if (!$this->applies($server, $user)) {
            return $permissions;
        }

        $all = in_array('*', $permissions, true);

        return array_values(array_filter(
            [SubuserPermission::FileSftp->value, SubuserPermission::FileRead->value, SubuserPermission::FileReadContent->value],
            fn (string $permission) => $all || in_array($permission, $permissions, true),
        ));
    }
}
