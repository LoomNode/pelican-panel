<?php

namespace App\Tests\Unit\Helpers;

use App\Extensions\Avatar\AvatarService;
use App\Extensions\Avatar\LocalInitialsAvatarProvider;
use App\Extensions\Avatar\Schemas\InitialsSchema;
use App\Models\Server;
use App\Models\User;
use Filament\Facades\Filament;
use App\Tests\TestCase;

/**
 * LoomNode's terms promise that opening the Panel sends a browser nowhere else. These guard the
 * pages that used to load from a CDN or an avatar service (2026-12-04).
 */
class NoOutsideLoadsTest extends TestCase
{
    public function test_the_file_editor_loads_from_the_panel(): void
    {
        $view = file_get_contents(resource_path('views/filament/components/monaco-editor.blade.php'));

        $this->assertStringNotContainsString('cdnjs', $view);
        $this->assertDoesNotMatchRegularExpression('#(src|importScripts|paths)[^\n]{0,40}https?://#', $view);
        foreach (['loader.js', 'base/worker/workerMain.js', 'editor/editor.main.js', 'editor/editor.main.css'] as $file) {
            $this->assertFileExists(public_path('vendor/monaco-editor/0.49.0/min/vs/' . $file));
        }
    }

    public function test_the_api_docs_page_loads_from_the_panel(): void
    {
        $view = file_get_contents(resource_path('views/vendor/scramble/docs.blade.php'));

        $this->assertDoesNotMatchRegularExpression('#(src|href)="https?://#', $view);
        $this->assertFileExists(public_path('vendor/stoplight-elements/8.3.4/web-components.min.js'));
        $this->assertFileExists(public_path('vendor/stoplight-elements/8.3.4/styles.min.css'));
    }

    public function test_the_default_avatar_is_drawn_by_the_panel(): void
    {
        $this->assertSame('initials', config('panel.filament.avatar-provider'));

        $user = new User(['username' => 'wyvern_rider']);
        $url = $this->app->make(AvatarService::class)->getAvatarUrl($user);

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $url);
        $svg = base64_decode(substr($url, strlen('data:image/svg+xml;base64,')));
        $this->assertStringContainsString('>W</text>', $svg);
        $this->assertStringNotContainsString('http://gravatar', $svg);
        $this->assertSame($url, (new InitialsSchema())->get($user));
    }

    public function test_an_odd_username_still_gets_a_safe_picture(): void
    {
        $svg = base64_decode(substr((new InitialsSchema())->get(new User(['username' => '<&>'])), 26));

        $this->assertStringContainsString('>?</text>', $svg);
    }

    public function test_every_panel_draws_its_own_fallback_avatar(): void
    {
        // A server with no icon (and an egg with none) has no avatar of its own, so Filament asked ui-avatars.com
        // for one on every server page until 2026-12-11 (rc.4.2 only covered users).
        foreach (['admin', 'app', 'server'] as $id) {
            $this->assertSame(LocalInitialsAvatarProvider::class, Filament::getPanel($id)->getDefaultAvatarProvider(), $id);
        }

        $server = new Server(['name' => 'Public DST Relaxed']);
        $server->icon = null;
        $url = (new LocalInitialsAvatarProvider())->get($server);

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $url);
        $this->assertStringContainsString('>P</text>', base64_decode(substr($url, strlen('data:image/svg+xml;base64,'))));
        $this->assertStringNotContainsString('ui-avatars', $url);
    }
}
