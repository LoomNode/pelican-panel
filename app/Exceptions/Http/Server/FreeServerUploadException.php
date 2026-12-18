<?php

namespace App\Exceptions\Http\Server;

use App\Exceptions\Http\HttpForbiddenException;
use Throwable;

/**
 * A server running only on free sats (LoomNode's free trial) was asked to take a file in. The
 * message is the one line the customer reads, wherever it was refused.
 */
class FreeServerUploadException extends HttpForbiddenException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(trans('server/file.free_trial_uploads'), $previous);
    }
}
