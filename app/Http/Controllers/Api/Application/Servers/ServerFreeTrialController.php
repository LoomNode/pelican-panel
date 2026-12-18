<?php

namespace App\Http\Controllers\Api\Application\Servers;

use App\Http\Controllers\Api\Application\ApplicationApiController;
use App\Http\Requests\Api\Application\Servers\UpdateServerFreeTrialRequest;
use App\Models\Server;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;

#[Group('Server', weight: 5)]
class ServerFreeTrialController extends ApplicationApiController
{
    /**
     * Set free trial
     *
     * LoomNode's free trial: mark a server as running only on free sats, or clear the mark once
     * something has been paid into it. A marked server takes no uploads (the file manager,
     * pulling a file from a link, binary writes) and is download-only over SFTP; everything else
     * works as usual. A server that was never marked is never affected.
     */
    public function update(UpdateServerFreeTrialRequest $request, Server $server): Response
    {
        // A plain update of the one column: no model events, so no capacity check or subuser
        // sync runs for a flag change, and it can't fail because the node is full.
        $server->newQuery()->whereKey($server->getKey())->update(['free_trial' => $request->boolean('free_trial')]);

        return $this->returnNoContent();
    }
}
