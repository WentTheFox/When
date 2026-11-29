<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Account\AccountExportService;
use App\Services\Crypto\SealedCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipStream\ZipStream;

/** Credentials connected before sealing existed move to the browser-sealed form, and the server's copy goes only once that checks out. */
class SealedCredentialsHandoverTest extends TestCase
{
    use RefreshDatabase;

    private const CK = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    private function legacyOwner(): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'discord_access_token' => 'acc', 'discord_refresh_token' => 'ref',
            'telegram_session' => 'tg-session', 'steam_api_key' => 'ABCDEF0123456789ABCDEF0123456789',
        ])->save();

        return $user->refresh();
    }

    public function test_only_legacy_credentials_are_handed_back_and_never_cached(): void
    {
        $user = $this->legacyOwner();

        $this->actingAs($user)->postJson(route('settings.credentials.legacy'))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'discord' => ['access' => 'acc', 'refresh' => 'ref'],
                'telegram' => ['session' => 'tg-session'],
                'steam' => ['api_key' => 'ABCDEF0123456789ABCDEF0123456789'],
            ]);

        $this->actingAs(User::factory()->create())->postJson(route('settings.credentials.legacy'))->assertOk()->assertExactJson([]);
    }

    public function test_sealed_blobs_that_match_replace_the_legacy_copies(): void
    {
        $user = $this->legacyOwner();

        $this->actingAs($user)->putJson(route('settings.credentials.seal'), [
            'discord' => ['ciphertext' => SealedCredential::sealJson(['access' => 'acc', 'refresh' => 'ref'], self::CK), 'credential_key' => self::CK],
            'telegram' => ['ciphertext' => SealedCredential::seal('tg-session', self::CK), 'credential_key' => self::CK],
            'steam' => ['ciphertext' => SealedCredential::seal('ABCDEF0123456789ABCDEF0123456789', self::CK), 'credential_key' => self::CK],
        ])->assertOk()->assertJson(['sealed' => ['discord', 'telegram', 'steam']]);

        $user->refresh();
        $this->assertNull($user->discord_access_token);
        $this->assertNull($user->discord_refresh_token);
        $this->assertNull($user->telegram_session);
        $this->assertNull($user->steam_api_key);
        $this->assertSame('tg-session', SealedCredential::open($user->telegram_session_ciphertext, self::CK));

        $this->actingAs($user)->postJson(route('settings.credentials.legacy'))->assertOk()->assertExactJson([]);
    }

    public function test_a_blob_that_does_not_hold_what_the_server_held_never_costs_the_owner_their_connection(): void
    {
        $user = $this->legacyOwner();

        $this->actingAs($user)->putJson(route('settings.credentials.seal'), [
            'telegram' => ['ciphertext' => SealedCredential::seal('something else', self::CK), 'credential_key' => self::CK],
        ])->assertOk()->assertJson(['sealed' => []]);
        $this->actingAs($user)->putJson(route('settings.credentials.seal'), [
            'steam' => ['ciphertext' => 'garbage', 'credential_key' => self::CK],
        ])->assertStatus(422);

        $user->refresh();
        $this->assertSame('tg-session', $user->telegram_session);
        $this->assertNull($user->telegram_session_ciphertext);
        $this->assertSame('ABCDEF0123456789ABCDEF0123456789', $user->steam_api_key);
    }

    public function test_no_sealed_blob_or_legacy_secret_is_ever_exported_or_sent_to_the_settings_page(): void
    {
        $user = $this->legacyOwner();
        $user->forceFill([
            'discord_credentials_ciphertext' => SealedCredential::sealJson(['access' => 'a', 'refresh' => 'r'], self::CK),
            'telegram_session_ciphertext' => SealedCredential::seal('tg', self::CK),
            'steam_api_key_ciphertext' => SealedCredential::seal('KEY', self::CK),
        ])->save();

        $files = [];
        $zip = \Mockery::mock(ZipStream::class);
        $zip->shouldReceive('addFile')->andReturnUsing(function (string $name, string $data) use (&$files) {
            $files[$name] = $data;
        });
        app(AccountExportService::class)->build($zip, $user->refresh());
        $props = json_encode($this->actingAs($user)->get(route('settings.edit'))->assertOk()->viewData('page')['props']);

        foreach (['discord_credentials_ciphertext', 'telegram_session_ciphertext', 'steam_api_key_ciphertext', $user->telegram_session_ciphertext, $user->steam_api_key_ciphertext, 'tg-session', 'ABCDEF0123456789ABCDEF0123456789'] as $secret) {
            foreach ($files as $name => $contents) {
                $this->assertStringNotContainsString((string) $secret, $contents, "{$name} leaks {$secret}");
            }
            if (strlen((string) $secret) > 3) {
                $this->assertStringNotContainsString((string) $secret, $props);
            }
        }
    }
}
