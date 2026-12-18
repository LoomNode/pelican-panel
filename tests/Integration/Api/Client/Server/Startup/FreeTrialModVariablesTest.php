<?php

namespace App\Tests\Integration\Api\Client\Server\Startup;

use App\Models\EggVariable;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;
use Illuminate\Testing\TestResponse;

/**
 * LoomNode's free trial: a server running only on free sats is unmodded, so a CHANGE to a mod variable
 * (ARK's MOD_ID, DST's DST_MODS_OWN and the rest of FreeTrialUploadGuard::MOD_VARIABLES) through the client
 * API is refused with one line. The value it already has passes, other variables are not touched by it, and
 * a server that isn't marked is never affected.
 */
class FreeTrialModVariablesTest extends ClientApiIntegrationTestCase
{
    private const MESSAGE = "Free servers can't install mods or modpacks until something has been paid in.";

    /** @return array{User, Server} */
    private function account(bool $free): array
    {
        [$user, $server] = $this->generateTestAccount();
        $server->free_trial = $free;
        $server->save();

        foreach ([['MOD_ID', '', ['nullable', 'string', 'regex:/^[0-9,]*\z/']], ['DST_MODS_OWN', '0', ['required', 'boolean']], ['MOTD', 'Hi', ['nullable', 'string', 'max:40']]] as [$env, $default, $rules]) {
            EggVariable::query()->firstOrCreate(['egg_id' => $server->egg_id, 'name' => $env], [
                'description' => '', 'env_variable' => $env, 'default_value' => $default,
                'user_viewable' => true, 'user_editable' => true, 'rules' => $rules, 'sort' => 70,
            ]);
        }

        return [$user, $server->fresh()];
    }

    private function setVar(User $user, Server $server, string $key, string $value): TestResponse
    {
        return $this->actingAs($user)->putJson("/api/client/servers/$server->uuid/startup/variable", ['key' => $key, 'value' => $value]);
    }

    private function stored(Server $server, string $env): ?string
    {
        return $server->serverVariables()->whereHas('variable', fn ($query) => $query->where('env_variable', $env))->first()?->variable_value;
    }

    public function test_a_free_server_refuses_a_change_to_a_mod_variable_with_the_one_line(): void
    {
        [$user, $server] = $this->account(free: true);

        $this->setVar($user, $server, 'MOD_ID', '731604991')->assertForbidden()->assertJsonPath('errors.0.detail', self::MESSAGE);
        $this->setVar($user, $server, 'DST_MODS_OWN', '1')->assertForbidden()->assertJsonPath('errors.0.detail', self::MESSAGE);

        $this->assertNotSame('731604991', $this->stored($server, 'MOD_ID'));
        $this->assertNotSame('1', $this->stored($server, 'DST_MODS_OWN'));
    }

    public function test_the_value_it_already_has_passes_and_other_variables_are_untouched(): void
    {
        [$user, $server] = $this->account(free: true);

        // The egg default is what the server has when nothing is stored: sending it again is not a change.
        $this->setVar($user, $server, 'MOD_ID', '')->assertOk();
        $this->setVar($user, $server, 'DST_MODS_OWN', '0')->assertOk();
        $this->setVar($user, $server, 'MOTD', 'Welcome')->assertOk();

        $this->assertSame('Welcome', $this->stored($server, 'MOTD'));
        // And it holds once the value is stored: the same value again is still no change.
        $this->setVar($user, $server, 'MOTD', 'Welcome')->assertOk();
        $this->setVar($user, $server, 'MOD_ID', '')->assertOk();
    }

    public function test_a_paid_server_is_never_refused(): void
    {
        [$user, $server] = $this->account(free: false);

        $this->setVar($user, $server, 'MOD_ID', '731604991')->assertOk();
        $this->setVar($user, $server, 'DST_MODS_OWN', '1')->assertOk();

        $this->assertSame('731604991', $this->stored($server, 'MOD_ID'));
        $this->assertSame('1', $this->stored($server, 'DST_MODS_OWN'));
    }

    public function test_clearing_the_mark_opens_it_at_once_on_the_same_server(): void
    {
        [$user, $server] = $this->account(free: true);
        $this->setVar($user, $server, 'MOD_ID', '731604991')->assertForbidden();

        $server->free_trial = false;
        $server->save();

        $this->setVar($user, $server, 'MOD_ID', '731604991')->assertOk();
        $this->assertSame('731604991', $this->stored($server, 'MOD_ID'));
    }

    public function test_a_root_admin_is_not_held_to_it(): void
    {
        [, $server] = $this->account(free: true);
        $admin = User::factory()->create();
        $admin->assignRole(Role::getRootAdmin());

        $this->setVar($admin, $server, 'MOD_ID', '42')->assertOk();
        $this->assertSame('42', $this->stored($server, 'MOD_ID'));
    }
}
