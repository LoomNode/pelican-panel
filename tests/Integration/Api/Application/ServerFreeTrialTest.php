<?php

namespace App\Tests\Integration\Api\Application;

use App\Models\Server;
use App\Services\Acl\Api\AdminAcl;

/**
 * LoomNode's free trial flag on a server, set by the billing app through the Application API.
 */
class ServerFreeTrialTest extends ApplicationApiIntegrationTestCase
{
    private const MESSAGE = "Free servers can't take uploads until something has been paid in.";

    public function test_a_server_starts_without_the_mark_and_shows_it_in_the_api(): void
    {
        $server = $this->createServerModel();

        $this->assertFalse($server->fresh()->free_trial);
        $this->getJson("/api/application/servers/$server->id")
            ->assertOk()
            ->assertJsonPath('attributes.free_trial', false);
    }

    public function test_the_mark_can_be_set_and_cleared_and_is_read_back(): void
    {
        $server = $this->createServerModel();

        $this->patchJson("/api/application/servers/$server->id/free-trial", ['free_trial' => true])->assertNoContent();
        $this->assertTrue($server->fresh()->free_trial);
        $this->assertTrue($server->fresh()->isFreeTrial());
        $this->getJson("/api/application/servers/$server->id")->assertJsonPath('attributes.free_trial', true);

        $this->patchJson("/api/application/servers/$server->id/free-trial", ['free_trial' => false])->assertNoContent();
        $this->assertFalse($server->fresh()->free_trial);
        $this->getJson("/api/application/servers/$server->id")->assertJsonPath('attributes.free_trial', false);
    }

    public function test_it_changes_only_the_flag_and_only_on_that_server(): void
    {
        $server = $this->createServerModel();
        $other = $this->createServerModel();
        $name = $server->name;
        $memory = $server->memory;

        $this->patchJson("/api/application/servers/$server->id/free-trial", ['free_trial' => true])->assertNoContent();

        $this->assertSame($name, $server->fresh()->name);
        $this->assertSame($memory, $server->fresh()->memory);
        $this->assertFalse($other->fresh()->free_trial);
    }

    public function test_the_value_is_required_and_must_be_a_boolean(): void
    {
        $server = $this->createServerModel();

        $this->patchJson("/api/application/servers/$server->id/free-trial", [])->assertUnprocessable();
        $this->patchJson("/api/application/servers/$server->id/free-trial", ['free_trial' => 'maybe'])->assertUnprocessable();
        $this->assertFalse($server->fresh()->free_trial);
    }

    public function test_a_key_without_write_permission_cannot_set_it(): void
    {
        $server = $this->createServerModel();
        $this->createNewDefaultApiKey($this->getApiUser(), [Server::RESOURCE_NAME => AdminAcl::READ]);

        $this->patchJson("/api/application/servers/$server->id/free-trial", ['free_trial' => true])->assertForbidden();
        $this->assertFalse($server->fresh()->free_trial);
    }

    public function test_a_mass_assigned_server_cannot_carry_the_mark(): void
    {
        $server = $this->createServerModel();

        $server->update(['name' => 'renamed', 'free_trial' => true]);

        $this->assertFalse($server->fresh()->free_trial);
    }

    public function test_the_message_is_one_line_in_one_place(): void
    {
        $this->assertSame(self::MESSAGE, trans('server/file.free_trial_uploads'));
    }
}
