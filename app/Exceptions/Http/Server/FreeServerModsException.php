<?php

namespace App\Exceptions\Http\Server;

use App\Exceptions\Http\HttpForbiddenException;
use Throwable;

/**
 * A server running only on free sats (LoomNode's free trial) was asked to install or change mods or a
 * modpack. The message is the one line the customer reads, wherever it was refused.
 */
class FreeServerModsException extends HttpForbiddenException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(trans('server/file.free_trial_mods'), $previous);
    }
}
