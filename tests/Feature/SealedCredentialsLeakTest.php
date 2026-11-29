<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Account\AccountExportService;
use App\Services\Crypto\SealedCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use ZipStream\ZipStream;

/** Sealed credentials stay opaque to everything the server hands out, and the server-encrypted copies no longer exist. */
class SealedCredentialsLeakTest extends TestCase
{
    use RefreshDatabase;

    private const CK = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    public function test_the_server_encrypted_columns_are_gone(): void
    {
        foreach (['discord_access_token', 'discord_refresh_token', 'telegram_session', 'steam_api_key'] as $column) {
            $this->assertFalse(Schema::hasColumn('users', $column), "{$column} should be dropped");
        }
    }

    public function test_no_sealed_blob_is_ever_exported_or_sent_to_the_settings_page(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'discord_credentials_ciphertext' => SealedCredential::sealJson(['access' => 'discord-access-secret', 'refresh' => 'discord-refresh-secret'], self::CK),
            'telegram_session_ciphertext' => SealedCredential::seal('telegram-session-secret', self::CK),
            'steam_api_key_ciphertext' => SealedCredential::seal('ABCDEF0123456789ABCDEF0123456789', self::CK),
            'vrcx_credentials_ciphertext' => SealedCredential::sealJson(['base_url' => 'https://vrcx.example.test', 'api_key' => 'vrcx-secret'], self::CK),
        ])->save();
        $user->refresh();

        $files = [];
        $zip = \Mockery::mock(ZipStream::class);
        $zip->shouldReceive('addFile')->andReturnUsing(function (string $name, string $data) use (&$files) {
            $files[$name] = $data;
        });
        app(AccountExportService::class)->build($zip, $user);

        $props = json_encode($this->actingAs($user)->get(route('settings.edit'))->assertOk()->viewData('page')['props']);
        $blobs = [$user->discord_credentials_ciphertext, $user->telegram_session_ciphertext, $user->steam_api_key_ciphertext];

        foreach (['discord_credentials_ciphertext', 'telegram_session_ciphertext', 'steam_api_key_ciphertext', 'discord-access-secret', 'telegram-session-secret', 'ABCDEF0123456789ABCDEF0123456789', ...$blobs] as $secret) {
            foreach ($files as $name => $contents) {
                $this->assertStringNotContainsString($secret, $contents, "{$name} leaks {$secret}");
            }
            $this->assertStringNotContainsString($secret, $props);
        }

        // The VRCX blob is the one value the owner's own browser needs back to fill its form: it is sent, but never exported.
        // json_encode escapes slashes, which base64 contains.
        $this->assertStringContainsString(str_replace('/', '\\/', $user->vrcx_credentials_ciphertext), $props);
        foreach ($files as $name => $contents) {
            $this->assertStringNotContainsString($user->vrcx_credentials_ciphertext, $contents, "{$name} leaks the VRCX blob");
        }
    }
}
