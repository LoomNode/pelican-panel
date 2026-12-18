<?php

namespace App\Services\Servers;

use App\Enums\SubuserPermission;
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
 *  - SFTP gets only read permissions (download-only, not switched off).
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
