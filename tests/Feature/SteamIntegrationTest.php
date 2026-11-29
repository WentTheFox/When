<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionAttributeDefinition;
use App\Models\ConnectionAttributeValue;
use App\Models\SteamFriend;
use App\Models\User;
use App\Services\Account\AccountExportService;
use App\Services\Crypto\SealedCredential;
use App\Services\Steam\SteamClient;
use App\Services\Steam\SteamOpenId;
use App\Services\Steam\SteamSyncService;
use App\Support\FieldFeatures;
use App\Support\SteamUserId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipStream\ZipStream;

/** The Steam friends import: the owner's own API key, connecting, sync, and the linking endpoints. */
class SteamIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const ME = '76561190000000001';

    private const OLD = '76561190000000002';

    private const LINKED = '76561190000000003';

    private const NEW = '76561190000000004';

    private const KEY = 'ABCDEF0123456789ABCDEF0123456789';

    /** What the browser would send with a request: the 32-byte key of this credential, base64. */
    private const CK = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    private const AVATAR = 'https://avatars.steamstatic.com/abc_full.jpg';

    protected function setUp(): void
    {
        parent::setUp();

        // No test may reach the real Steam API: an unfaked request fails the test instead of going out.
        Http::preventStrayRequests();
    }

    /** @return array{api_key_ciphertext: string, credential_key: string} the key as the browser seals it */
    private function sealedBody(string $key = self::KEY): array
    {
        return ['api_key_ciphertext' => SealedCredential::seal($key, self::CK), 'credential_key' => self::CK];
    }

    private function owner(bool $connected = true): User
    {
        $user = User::factory()->create();
        $definition = ConnectionAttributeDefinition::create([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'label_ciphertext' => 'opaque', 'type' => 'identifier_list',
        ]);
        $user->forceFill(['steam_user_id_definition_id' => $definition->id])->save();

        if ($connected) {
            $user->forceFill(['steam_api_key_ciphertext' => SealedCredential::seal(self::KEY, self::CK), 'steam_id' => self::ME, 'steam_account_name' => 'Owner'])->save();
        }

        return $user->refresh();
    }

    private function connectionWith(User $user, string $steamId): Connection
    {
        $connection = Connection::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'name_ciphertext' => 'opaque']);
        ConnectionAttributeValue::create([
            'connection_id' => $connection->id, 'attribute_definition_id' => $user->steam_user_id_definition_id, 'identifier_list_value' => [$steamId],
        ]);

        return $connection;
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, mixed>  $extra  Further Steam routes to fake, overriding the defaults.
     */
    private function fakeSteam(array $ids, array $extra = []): Factory
    {
        $friends = array_map(fn (string $id) => ['steamid' => $id, 'relationship' => 'friend', 'friend_since' => 1700000000], $ids);
        $players = array_map(fn (string $id) => ['steamid' => $id, 'personaname' => 'Persona'.substr($id, -2), 'avatarfull' => self::AVATAR], [...$ids, self::ME]);
        // A hostile avatar URL must never be kept.
        $players[] = ['steamid' => '76561190000000099', 'personaname' => 'Evil', 'avatarfull' => 'https://evil.example/track.gif'];

        Http::swap($factory = new Factory);
        $factory->preventStrayRequests();
        $factory->fake($extra + [
            'api.steampowered.com/ISteamUser/GetFriendList/*' => Http::response(['friendslist' => ['friends' => $friends]]),
            'api.steampowered.com/ISteamUser/GetPlayerSummaries/*' => Http::response(['response' => ['players' => $players]]),
            'api.steampowered.com/ISteamUser/ResolveVanityURL/*' => Http::response(['response' => ['success' => 1, 'steamid' => self::ME]]),
        ]);

        return $factory;
    }

    /** @return array<string, string> */
    private function statuses(User $user): array
    {
        return SteamFriend::where('user_id', $user->id)->get()->mapWithKeys(fn ($f) => [$f->steam_user_id => $f->status])->sortKeys()->all();
    }

    public function test_profile_input_is_understood_in_every_form_people_type_it(): void
    {
        $this->assertSame(['id' => self::ME, 'vanity' => null], SteamUserId::parseProfile(' '.self::ME.' '));
        $this->assertSame(['id' => self::ME, 'vanity' => null], SteamUserId::parseProfile('https://steamcommunity.com/profiles/'.self::ME.'/'));
        $this->assertSame(['id' => null, 'vanity' => 'went-the_fox'], SteamUserId::parseProfile('steamcommunity.com/id/went-the_fox/friends'));
        $this->assertSame(['id' => null, 'vanity' => 'wentthefox'], SteamUserId::parseProfile('wentthefox'));
        $this->assertSame(['id' => null, 'vanity' => null], SteamUserId::parseProfile('not a profile!'));
        $this->assertSame(['id' => null, 'vanity' => null], SteamUserId::parseProfile('https://evil.example/id/x'));
    }

    public function test_connecting_checks_the_key_then_stores_it_encrypted_and_never_returns_it(): void
    {
        $user = $this->owner(connected: false);
        $factory = $this->fakeSteam([self::OLD]);

        $response = $this->actingAs($user)->postJson(route('settings.steam.connect'), $this->sealedBody(strtolower(self::KEY)) + ['profile' => self::ME])
            ->assertOk()->assertJson(['connected' => true, 'account_name' => 'Persona01', 'steam_id' => self::ME]);

        $this->assertStringNotContainsString(self::KEY, $response->getContent());
        $factory->assertSent(fn (Request $r) => str_contains($r->url(), 'GetFriendList') && $r['key'] === self::KEY);

        $raw = DB::table('users')->where('id', $user->id)->value('steam_api_key_ciphertext');
        $this->assertNotSame(self::KEY, $raw);
        $this->assertStringNotContainsString(self::KEY, (string) $raw);
        $this->assertStringNotContainsString(strtolower(self::KEY), (string) $raw);
        // Sealed in the browser: APP_KEY does not open it, only the credential key does.
        // The blob is stored exactly as the browser sealed it (it upper-cases before sealing; this test sent lowercase).
        $this->assertSame(strtolower(self::KEY), SealedCredential::open($user->refresh()->steam_api_key_ciphertext, self::CK));
        $this->assertArrayNotHasKey('steam_api_key', $user->toArray());
        $this->assertArrayNotHasKey('steam_api_key_ciphertext', $user->toArray());
    }

    public function test_a_vanity_name_is_resolved_before_connecting(): void
    {
        $user = $this->owner(connected: false);
        $factory = $this->fakeSteam([]);

        $this->actingAs($user)->postJson(route('settings.steam.connect'), $this->sealedBody(self::KEY) + ['profile' => 'https://steamcommunity.com/id/wentthefox'])
            ->assertOk();

        $factory->assertSent(fn (Request $r) => str_contains($r->url(), 'ResolveVanityURL') && $r['vanityurl'] === 'wentthefox');
        $this->assertSame(self::ME, $user->refresh()->steam_id);
    }

    public function test_a_rejected_key_a_private_list_and_bad_input_store_nothing_and_say_why(): void
    {
        $user = $this->owner(connected: false);

        $this->fakeSteam([], ['api.steampowered.com/ISteamUser/GetPlayerSummaries/*' => Http::response('Forbidden', 403)]);
        $this->actingAs($user)->postJson(route('settings.steam.connect'), $this->sealedBody(self::KEY) + ['profile' => self::ME])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'rejected the API key'));

        $this->fakeSteam([], ['api.steampowered.com/ISteamUser/GetFriendList/*' => Http::response('Unauthorized', 401)]);
        $this->actingAs($user)->postJson(route('settings.steam.connect'), $this->sealedBody(self::KEY) + ['profile' => self::ME])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'private'));

        $this->fakeSteam([], ['api.steampowered.com/ISteamUser/ResolveVanityURL/*' => Http::response(['response' => ['success' => 42]])]);
        $this->actingAs($user)->postJson(route('settings.steam.connect'), $this->sealedBody(self::KEY) + ['profile' => 'nobodyhere'])
            ->assertStatus(422);

        // A blob that does not open with the key the request carries is refused, never stored.
        $this->actingAs($user)->postJson(route('settings.steam.connect'), ['api_key_ciphertext' => SealedCredential::seal(self::KEY, str_repeat('B', 43).'='), 'credential_key' => self::CK, 'profile' => self::ME])
            ->assertStatus(422);
        $this->actingAs($user)->postJson(route('settings.steam.connect'), ['api_key_ciphertext' => 'x', 'profile' => self::ME])
            ->assertStatus(422)->assertJsonValidationErrors('credential_key');
        $this->actingAs($user)->postJson(route('settings.steam.connect'), $this->sealedBody(self::KEY) + ['profile' => 'not a profile!'])
            ->assertStatus(422);

        $this->assertNull($user->refresh()->steam_api_key_ciphertext);
    }

    public function test_the_key_never_reaches_an_error_message_or_the_log(): void
    {
        Log::spy();
        $user = $this->owner();
        $this->fakeSteam([], ['api.steampowered.com/ISteamUser/GetFriendList/*' => fn () => throw new ConnectionException('cURL error: https://api.steampowered.com/?key='.self::KEY)]);

        $response = $this->actingAs($user)->postJson(route('settings.steam.sync'), ['credential_key' => self::CK])->assertStatus(422);

        $this->assertStringNotContainsString(self::KEY, $response->getContent());
        Log::shouldNotHaveReceived('warning');
    }

    public function test_the_first_sync_makes_friends_pending_unless_they_already_have_a_connection(): void
    {
        $user = $this->owner();
        $this->connectionWith($user, self::LINKED);
        $this->fakeSteam([self::OLD, self::LINKED, self::NEW]);

        $this->assertTrue(app(SteamSyncService::class)->sync($user, credentialKey: self::CK));

        $this->assertSame([self::OLD => 'pending', self::LINKED => 'created', self::NEW => 'pending'], $this->statuses($user));
        $row = SteamFriend::where('user_id', $user->id)->get()->firstWhere('steam_user_id', self::OLD);
        $this->assertSame('Persona02', $row->persona_name);
        $this->assertSame(self::AVATAR, $row->avatar_url);
        $this->assertSame(1700000000, $row->friend_since->getTimestamp());
        $this->assertNotNull($user->refresh()->steam_synced_at);
    }

    public function test_avatars_outside_steams_cdn_are_never_stored(): void
    {
        $this->assertSame(self::AVATAR, SteamClient::safeAvatar(self::AVATAR));
        $this->assertSame('https://avatars.akamai.steamstatic.com/x.jpg', SteamClient::safeAvatar('https://avatars.akamai.steamstatic.com/x.jpg'));
        $this->assertNull(SteamClient::safeAvatar('http://avatars.steamstatic.com/x.jpg'));
        $this->assertNull(SteamClient::safeAvatar('https://evil.example/steamstatic.com/x.jpg'));
        $this->assertNull(SteamClient::safeAvatar('javascript:alert(1)'));
        $this->assertNull(SteamClient::safeAvatar(null));
    }

    public function test_the_stored_fields_are_encrypted_at_rest(): void
    {
        $user = $this->owner();
        $this->fakeSteam([self::OLD]);
        app(SteamSyncService::class)->sync($user, credentialKey: self::CK);

        $row = (array) DB::table('steam_friends')->where('user_id', $user->id)->first();

        foreach (['steam_user_id', 'persona_name', 'avatar_url'] as $column) {
            $this->assertNotNull($row[$column]);
            $this->assertStringNotContainsString(self::OLD, $row[$column]);
            $this->assertStringNotContainsString('Persona02', $row[$column]);
        }
        $this->assertSame(SteamUserId::hash(self::OLD), $row['steam_user_id_hash']);

        $account = DB::table('users')->where('id', $user->id)->first();
        $this->assertStringNotContainsString(self::ME, (string) $account->steam_id);
        $this->assertStringNotContainsString('Owner', (string) $account->steam_account_name);
    }

    public function test_a_background_sync_only_adds_new_friends_and_asks_steam_only_about_them(): void
    {
        $user = $this->owner();
        $this->fakeSteam([self::OLD]);
        app(SteamSyncService::class)->sync($user, credentialKey: self::CK);
        SteamFriend::where('user_id', $user->id)->update(['status' => SteamFriend::DISMISSED]);

        $factory = $this->fakeSteam([self::OLD, self::NEW]);
        app(SteamSyncService::class)->sync($user, onlyNew: true, credentialKey: self::CK);

        $this->assertSame([self::OLD => 'dismissed', self::NEW => 'pending'], $this->statuses($user));
        $factory->assertSent(fn (Request $r) => str_contains($r->url(), 'GetPlayerSummaries') && $r['steamids'] === self::NEW);
    }

    public function test_a_full_sync_refreshes_names_but_a_dismissed_friend_stays_dismissed_and_nobody_is_deleted(): void
    {
        $user = $this->owner();
        $this->fakeSteam([self::OLD, self::NEW]);
        app(SteamSyncService::class)->sync($user, credentialKey: self::CK);
        SteamFriend::where('user_id', $user->id)->get()->firstWhere('steam_user_id', self::OLD)->forceFill(['status' => SteamFriend::DISMISSED, 'persona_name' => 'Stale'])->save();

        // NEW has unfriended the owner: still remembered.
        $this->fakeSteam([self::OLD]);
        app(SteamSyncService::class)->sync($user, credentialKey: self::CK);

        $this->assertSame([self::OLD => 'dismissed', self::NEW => 'pending'], $this->statuses($user));
        $this->assertSame('Persona02', SteamFriend::where('user_id', $user->id)->get()->firstWhere('steam_user_id', self::OLD)->persona_name);
    }

    public function test_a_rejected_key_is_forgotten_so_the_owner_supplies_a_new_one(): void
    {
        $user = $this->owner();
        $this->fakeSteam([], ['api.steampowered.com/ISteamUser/GetFriendList/*' => Http::response('Forbidden', 403)]);

        $this->actingAs($user)->postJson(route('settings.steam.sync'), ['credential_key' => self::CK])->assertStatus(422)->assertJson(['reauth' => true]);

        $this->assertNull($user->refresh()->steam_api_key_ciphertext);
    }

    public function test_a_private_list_after_connecting_keeps_the_key_and_says_so(): void
    {
        $user = $this->owner();
        $this->fakeSteam([], ['api.steampowered.com/ISteamUser/GetFriendList/*' => Http::response('Unauthorized', 401)]);

        $this->actingAs($user)->postJson(route('settings.steam.sync'), ['credential_key' => self::CK])->assertStatus(422)->assertJson(['reauth' => false]);

        $this->assertSame(self::KEY, SealedCredential::open($user->refresh()->steam_api_key_ciphertext, self::CK));
    }

    public function test_a_sealed_key_needs_the_credential_key_to_sync(): void
    {
        $user = $this->owner();
        $this->fakeSteam([self::OLD]);

        $this->actingAs($user)->postJson(route('settings.steam.sync'))->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Unlock your vault'))->assertJson(['reauth' => false]);
        $this->actingAs($user)->postJson(route('settings.steam.sync'), ['credential_key' => str_repeat('B', 43).'='])->assertStatus(422)->assertJson(['reauth' => false]);

        $this->assertSame(0, SteamFriend::where('user_id', $user->id)->count());
        $this->assertNotNull($user->refresh()->steam_api_key_ciphertext, 'a locked vault must not cost the owner the connection');
    }

    public function test_sync_needs_a_connection_and_the_field_chosen(): void
    {
        $this->owner(connected: false);
        $user = $this->owner();
        $user->forceFill(['steam_user_id_definition_id' => null])->save();

        $this->actingAs($user)->postJson(route('settings.steam.sync'), ['credential_key' => self::CK])->assertStatus(422);
        $this->actingAs($this->owner(connected: false))->postJson(route('settings.steam.sync'), ['credential_key' => self::CK])->assertStatus(422);
    }

    public function test_pending_friends_are_listed_and_completing_links_or_dismisses_them(): void
    {
        $user = $this->owner();
        $this->fakeSteam([self::OLD, self::NEW]);
        app(SteamSyncService::class)->sync($user, credentialKey: self::CK);

        $friends = $this->actingAs($user)->getJson(route('dashboard.steam.friends'))->assertOk()->json('friends');
        $this->assertSame([self::OLD, self::NEW], collect($friends)->pluck('steam_user_id')->sort()->values()->all());
        $this->assertSame('Persona02', collect($friends)->firstWhere('steam_user_id', self::OLD)['name']);

        $ids = collect($friends)->pluck('id', 'steam_user_id');
        $this->actingAs($user)->postJson(route('dashboard.steam.friends.complete'), ['ids' => [$ids[self::OLD]], 'skipped' => [$ids[self::NEW]]])
            ->assertOk()->assertJson(['completed' => 1]);

        $this->assertSame([self::OLD => 'created', self::NEW => 'dismissed'], $this->statuses($user));
        $this->actingAs($user)->getJson(route('dashboard.steam.friends'))->assertJson(['friends' => []]);
    }

    public function test_one_owner_cannot_complete_anothers_friends(): void
    {
        $owner = $this->owner();
        $this->fakeSteam([self::OLD]);
        app(SteamSyncService::class)->sync($owner, credentialKey: self::CK);
        $id = SteamFriend::where('user_id', $owner->id)->value('id');

        $this->actingAs($this->owner())->postJson(route('dashboard.steam.friends.complete'), ['ids' => [$id]])->assertOk()->assertJson(['completed' => 0]);

        $this->assertSame([self::OLD => 'pending'], $this->statuses($owner));
    }

    public function test_the_field_must_be_an_own_identifier_field_and_different_from_the_other_id_fields(): void
    {
        $user = $this->owner();
        $other = $this->owner();

        $this->actingAs($user)->put(route('settings.steam.update'), ['steam_user_id_definition_id' => $other->steam_user_id_definition_id])->assertSessionHasErrors('steam_user_id_definition_id');

        $user->forceFill(['telegram_user_id_definition_id' => $user->steam_user_id_definition_id, 'steam_user_id_definition_id' => null])->save();
        $this->actingAs($user)->put(route('settings.steam.update'), ['steam_user_id_definition_id' => $user->telegram_user_id_definition_id])->assertSessionHasErrors('steam_user_id_definition_id');

        $this->actingAs($user)->put(route('settings.steam.update'), ['steam_user_id_definition_id' => null])->assertSessionHasNoErrors();
    }

    public function test_the_chosen_field_cannot_be_deleted_while_selected(): void
    {
        $user = $this->owner();

        $this->assertSame(['Steam user ID'], FieldFeatures::labelsFor($user, (string) $user->steam_user_id_definition_id));
    }

    public function test_disconnecting_forgets_the_key_and_keeps_the_friends(): void
    {
        $user = $this->owner();
        $this->fakeSteam([self::OLD]);
        app(SteamSyncService::class)->sync($user, credentialKey: self::CK);

        $this->actingAs($user)->delete(route('settings.steam.destroy'))->assertRedirect();

        $user->refresh();
        $this->assertNull($user->steam_api_key_ciphertext);
        $this->assertNull($user->steam_id);
        $this->assertSame([self::OLD => 'pending'], $this->statuses($user));
    }

    public function test_the_summary_gives_each_connection_its_linked_friends(): void
    {
        $user = $this->owner();
        $connection = $this->connectionWith($user, self::OLD);
        $this->connectionWith($user, self::NEW);
        $this->fakeSteam([self::OLD]);
        app(SteamSyncService::class)->sync($user, credentialKey: self::CK);

        $summary = app(SteamSyncService::class)->summary($user->refresh());

        $profile = $summary['profiles'][$connection->id][0];
        $this->assertSame(['steam_user_id' => self::OLD, 'known' => true, 'name' => 'Persona02', 'picture_url' => self::AVATAR], array_diff_key($profile, ['synced_at' => 1]));
        $this->assertNotNull($profile['synced_at']);
        $this->assertArrayNotHasKey('api_key', $summary);
        $this->assertStringNotContainsString(self::KEY, json_encode($summary));
    }

    public function test_the_export_includes_friends_and_the_profile_but_never_the_key(): void
    {
        $user = $this->owner();
        $this->fakeSteam([self::OLD]);
        app(SteamSyncService::class)->sync($user, credentialKey: self::CK);

        $files = [];
        $zip = \Mockery::mock(ZipStream::class);
        $zip->shouldReceive('addFile')->andReturnUsing(function (string $name, string $data) use (&$files) {
            $files[$name] = $data;
        });
        app(AccountExportService::class)->build($zip, $user->refresh());

        $friends = json_decode($files['connections/steam-friends.json'], true);
        $this->assertSame('server-decrypted', $friends['tier']);
        $this->assertSame(self::OLD, $friends['records'][0]['steam_user_id']);
        $this->assertSame('Persona02', $friends['records'][0]['persona_name']);
        $profile = json_decode($files['account/profile.json'], true)['records'][0];
        $this->assertTrue($profile['steam_connected']);
        $this->assertSame(self::ME, $profile['steam_id']);

        foreach ($files as $contents) {
            $this->assertStringNotContainsString(self::KEY, $contents);
        }
    }

    public function test_the_key_never_appears_in_the_settings_page_props(): void
    {
        $user = $this->owner();

        $props = $this->actingAs($user)->get(route('settings.edit'))->assertOk()->viewData('page')['props'];

        $this->assertSame(['connected' => true, 'sealed' => true, 'account_name' => 'Owner', 'steam_id' => self::ME, 'synced_at' => null, 'user_id_definition_id' => $user->steam_user_id_definition_id], $props['steam']);
        $this->assertStringNotContainsString(self::KEY, json_encode($props));
    }

    /** Where Steam would send the owner back to, from the sign-in URL the server handed out. */
    private function beginSignIn(User $user): string
    {
        $response = $this->actingAs($user)->get(route('settings.steam.openid.start'))->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query['openid_return_to'] ?? $query['openid.return_to'];
    }

    /** @param array<string, string> $override */
    private function steamReturn(string $returnTo, array $override = []): string
    {
        $params = $override + [
            'openid.ns' => 'http://specs.openid.net/auth/2.0',
            'openid.mode' => 'id_res',
            'openid.op_endpoint' => 'https://steamcommunity.com/openid/login',
            'openid.claimed_id' => 'https://steamcommunity.com/openid/id/'.self::ME,
            'openid.identity' => 'https://steamcommunity.com/openid/id/'.self::ME,
            'openid.return_to' => $returnTo,
            'openid.response_nonce' => '2026-11-29T00:00:00Zabc',
            'openid.assoc_handle' => '1234567890',
            'openid.signed' => 'signed,op_endpoint,claimed_id,identity,return_to,response_nonce,assoc_handle',
            'openid.sig' => 'c2ln',
        ];

        // The way Steam appends them to the return_to we gave: state first, then the openid.* parameters, dots intact.
        return parse_url($returnTo, PHP_URL_PATH).'?'.parse_url($returnTo, PHP_URL_QUERY).'&'.http_build_query($params);
    }

    private function fakeSteamLogin(bool $valid = true): Factory
    {
        return $this->fakeSteam([self::OLD], ['steamcommunity.com/openid/login' => Http::response($valid ? "ns:http://specs.openid.net/auth/2.0\nis_valid:true\n" : "ns:http://specs.openid.net/auth/2.0\nis_valid:false\n")]);
    }

    public function test_signing_in_sends_the_owner_to_steam_with_a_return_address_that_carries_a_one_time_state(): void
    {
        $user = $this->owner(connected: false);

        $response = $this->actingAs($user)->get(route('settings.steam.openid.start'));

        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://steamcommunity.com/openid/login?', $location);
        $this->assertStringContainsString('openid.mode=checkid_setup', $location);
        $this->assertStringContainsString(urlencode(route('settings.steam.openid.callback')), $location);
        $this->assertStringContainsString(urlencode(url('/')), $location);
    }

    public function test_coming_back_from_steam_stores_the_verified_id_without_a_key_and_the_key_step_finishes_the_connection(): void
    {
        $user = $this->owner(connected: false);
        $factory = $this->fakeSteamLogin();
        $returnTo = $this->beginSignIn($user);

        $this->actingAs($user)->get($this->steamReturn($returnTo))
            ->assertRedirect(route('settings.edit', ['tab' => 'steam']))->assertSessionHas('status');

        $user->refresh();
        $this->assertSame(self::ME, $user->steam_id);
        $this->assertNull($user->steam_api_key_ciphertext);
        $factory->assertSent(fn (Request $r) => $r->url() === 'https://steamcommunity.com/openid/login' && $r['openid.mode'] === 'check_authentication' && $r['openid.sig'] === 'c2ln');

        $summary = $this->actingAs($user)->getJson(route('dashboard.steam'))->assertOk()->json();
        $this->assertTrue($summary['awaiting_key']);
        $this->assertFalse($summary['connected']);

        $this->actingAs($user)->postJson(route('settings.steam.key'), $this->sealedBody())
            ->assertOk()->assertJson(['connected' => true, 'awaiting_key' => false, 'account_name' => 'Persona01']);

        $this->assertSame(self::KEY, SealedCredential::open($user->refresh()->steam_api_key_ciphertext, self::CK));
        $this->assertStringNotContainsString(self::KEY, (string) DB::table('users')->where('id', $user->id)->value('steam_api_key_ciphertext'));
    }

    public function test_the_key_step_needs_a_sign_in_first_and_a_good_key(): void
    {
        $user = $this->owner(connected: false);
        $this->fakeSteam([self::OLD]);

        $this->actingAs($user)->postJson(route('settings.steam.key'), $this->sealedBody())->assertStatus(422);
        $this->assertNull($user->refresh()->steam_api_key_ciphertext);

        $user->forceFill(['steam_id' => self::ME])->save();
        $this->actingAs($user)->postJson(route('settings.steam.key'), ['api_key_ciphertext' => 'junk', 'credential_key' => self::CK])->assertStatus(422);

        $this->fakeSteam([], ['api.steampowered.com/ISteamUser/GetPlayerSummaries/*' => Http::response('Forbidden', 403)]);
        $this->actingAs($user)->postJson(route('settings.steam.key'), $this->sealedBody())
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'rejected the API key'));
        $this->assertNull($user->refresh()->steam_api_key_ciphertext);
        $this->assertSame(self::ME, $user->steam_id, 'a bad key keeps the sign-in, so the owner can just retry');
    }

    public function test_a_return_that_steam_does_not_confirm_connects_nothing(): void
    {
        $user = $this->owner(connected: false);
        $this->fakeSteamLogin(valid: false);

        $this->actingAs($user)->get($this->steamReturn($this->beginSignIn($user)))
            ->assertRedirect(route('settings.edit', ['tab' => 'steam']))->assertSessionHasErrors('steam_openid');

        $this->assertNull($user->refresh()->steam_id);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function forgedReturns(): iterable
    {
        yield 'another site\'s return_to' => [['openid.return_to' => 'https://evil.example/callback']];
        yield 'not from Steam\'s endpoint' => [['openid.op_endpoint' => 'https://evil.example/openid/login']];
        yield 'a claimed id on another host' => [['openid.claimed_id' => 'https://evil.example/openid/id/'.self::ME, 'openid.identity' => 'https://evil.example/openid/id/'.self::ME]];
        yield 'identity different from the claimed id' => [['openid.identity' => 'https://steamcommunity.com/openid/id/'.self::OLD]];
        yield 'not a SteamID64' => [['openid.claimed_id' => 'https://steamcommunity.com/openid/id/12345', 'openid.identity' => 'https://steamcommunity.com/openid/id/12345']];
        yield 'a cancelled sign-in' => [['openid.mode' => 'cancel']];
    }

    #[DataProvider('forgedReturns')]
    public function test_a_forged_or_cancelled_return_is_refused_before_steam_is_even_asked(array $override): void
    {
        $user = $this->owner(connected: false);
        $factory = $this->fakeSteamLogin();

        $this->actingAs($user)->get($this->steamReturn($this->beginSignIn($user), $override))->assertSessionHasErrors('steam_openid');

        $this->assertNull($user->refresh()->steam_id);
        $factory->assertNotSent(fn (Request $r) => $r->url() === 'https://steamcommunity.com/openid/login');
    }

    public function test_a_return_without_the_state_we_issued_is_refused_and_one_state_counts_once(): void
    {
        $user = $this->owner(connected: false);
        $this->fakeSteamLogin();
        $returnTo = $this->beginSignIn($user);

        $this->actingAs($user)->get(str_replace('state=', 'state=wrong', $this->steamReturn($returnTo)))->assertSessionHasErrors('steam_openid');
        $this->assertNull($user->refresh()->steam_id);

        // The failed attempt used the state up: the genuine return can no longer be replayed either.
        $this->actingAs($user)->get($this->steamReturn($returnTo))->assertSessionHasErrors('steam_openid');
        $this->assertNull($user->refresh()->steam_id);

        $returnTo = $this->beginSignIn($user);
        $this->actingAs($user)->get($this->steamReturn($returnTo))->assertSessionHasNoErrors();
        $this->actingAs($user)->get($this->steamReturn($returnTo))->assertSessionHasErrors('steam_openid');
    }

    public function test_one_owners_sign_in_cannot_be_completed_by_another(): void
    {
        $victim = $this->owner(connected: false);
        $attacker = $this->owner(connected: false);
        $this->fakeSteamLogin();
        $returnTo = $this->beginSignIn($attacker);

        // The attacker lures the victim into opening the attacker's return link.
        $this->actingAs($victim)->get($this->steamReturn($returnTo))->assertSessionHasErrors('steam_openid');

        $this->assertNull($victim->refresh()->steam_id);
    }

    public function test_the_return_parameters_are_read_with_their_dots_intact(): void
    {
        $this->assertSame(
            ['state' => 'abc', 'openid.mode' => 'id_res', 'openid.return_to' => 'https://x.test/a?b=c'],
            SteamOpenId::parse('state=abc&openid.mode=id_res&openid.return_to=https%3A%2F%2Fx.test%2Fa%3Fb%3Dc'),
        );
    }

    public function test_the_awaiting_key_state_is_not_connected_and_disconnecting_clears_it(): void
    {
        $user = $this->owner(connected: false);
        $user->forceFill(['steam_id' => self::ME])->save();

        $this->assertFalse(app(SteamSyncService::class)->isConnected($user));
        $this->actingAs($user)->postJson(route('settings.steam.sync'), ['credential_key' => self::CK])->assertStatus(422);

        $this->actingAs($user)->delete(route('settings.steam.destroy'))->assertRedirect();
        $this->assertNull($user->refresh()->steam_id);
    }

    public function test_a_connections_steam_id_can_be_looked_up_on_its_own_even_for_a_non_friend(): void
    {
        $user = $this->owner();
        $connection = $this->connectionWith($user, self::NEW);
        $factory = $this->fakeSteam([self::NEW]);

        $response = $this->actingAs($user)->postJson(route('dashboard.connections.steam.lookup', $connection->id), ['credential_key' => self::CK])->assertOk();

        $profile = $response->json('profiles.0');
        $this->assertSame(['steam_user_id' => self::NEW, 'known' => true, 'name' => 'Persona04', 'picture_url' => self::AVATAR], array_diff_key($profile, ['synced_at' => 1]));
        $this->assertNotNull($profile['synced_at']);
        $this->assertStringNotContainsString(self::KEY, $response->getContent());

        // One call about that id alone: the friends list is not read, and nobody else is asked about.
        $factory->assertSent(fn (Request $r) => str_contains($r->url(), 'GetPlayerSummaries') && $r['steamids'] === self::NEW && $r['key'] === self::KEY);
        $factory->assertNotSent(fn (Request $r) => str_contains($r->url(), 'GetFriendList'));

        // Remembered, but never offered as a friend to add.
        $this->assertSame([self::NEW => 'lookup'], $this->statuses($user));
        $this->actingAs($user)->getJson(route('dashboard.steam.friends'))->assertJson(['friends' => []]);
        $this->assertSame(0, app(SteamSyncService::class)->summary($user)['pending_friends']);
    }

    public function test_a_lookup_refreshes_a_known_friend_without_changing_their_status(): void
    {
        $user = $this->owner();
        $connection = $this->connectionWith($user, self::OLD);
        $this->fakeSteam([self::OLD]);
        app(SteamSyncService::class)->sync($user, credentialKey: self::CK);
        SteamFriend::where('user_id', $user->id)->get()->each(fn (SteamFriend $f) => $f->forceFill(['status' => SteamFriend::DISMISSED, 'persona_name' => 'Stale'])->save());

        $this->actingAs($user)->postJson(route('dashboard.connections.steam.lookup', $connection->id), ['credential_key' => self::CK])
            ->assertOk()->assertJsonPath('profiles.0.name', 'Persona02');

        $this->assertSame([self::OLD => 'dismissed'], $this->statuses($user));
    }

    public function test_a_looked_up_person_who_turns_out_to_be_a_friend_becomes_a_linked_friend_at_the_next_full_sync(): void
    {
        $user = $this->owner();
        $connection = $this->connectionWith($user, self::OLD);
        $this->fakeSteam([self::OLD]);
        $this->actingAs($user)->postJson(route('dashboard.connections.steam.lookup', $connection->id), ['credential_key' => self::CK])->assertOk();
        $this->assertSame([self::OLD => 'lookup'], $this->statuses($user));

        $this->fakeSteam([self::OLD]);
        app(SteamSyncService::class)->sync($user, credentialKey: self::CK);

        $this->assertSame([self::OLD => 'created'], $this->statuses($user));
        $this->assertSame(1700000000, SteamFriend::where('user_id', $user->id)->first()->friend_since->getTimestamp());
    }

    public function test_a_lookup_keeps_a_hostile_avatar_out(): void
    {
        $user = $this->owner();
        $connection = $this->connectionWith($user, '76561190000000099');
        $this->fakeSteam([self::OLD]);

        $this->actingAs($user)->postJson(route('dashboard.connections.steam.lookup', $connection->id), ['credential_key' => self::CK])
            ->assertOk()->assertJsonPath('profiles.0.name', 'Evil')->assertJsonPath('profiles.0.picture_url', null);
    }

    public function test_a_lookup_says_so_when_steam_has_no_such_profile_or_the_connection_has_no_id(): void
    {
        $user = $this->owner();
        $connection = $this->connectionWith($user, self::NEW);
        $this->fakeSteam([], ['api.steampowered.com/ISteamUser/GetPlayerSummaries/*' => Http::response(['response' => ['players' => []]])]);

        $this->actingAs($user)->postJson(route('dashboard.connections.steam.lookup', $connection->id), ['credential_key' => self::CK])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'no profile'));
        $this->assertSame([], $this->statuses($user));

        $empty = Connection::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'name_ciphertext' => 'opaque']);
        $this->actingAs($user)->postJson(route('dashboard.connections.steam.lookup', $empty->id), ['credential_key' => self::CK])
            ->assertStatus(422)->assertJsonPath('message', 'This connection has no Steam user ID.');
    }

    public function test_a_lookup_needs_the_vault_key_and_forgets_a_key_steam_rejects(): void
    {
        $user = $this->owner();
        $connection = $this->connectionWith($user, self::NEW);
        $this->fakeSteam([self::NEW]);

        $this->actingAs($user)->postJson(route('dashboard.connections.steam.lookup', $connection->id))
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Unlock your vault'));
        $this->actingAs($user)->postJson(route('dashboard.connections.steam.lookup', $connection->id), ['credential_key' => str_repeat('B', 43).'='])
            ->assertStatus(422)->assertJson(['reauth' => false]);
        $this->assertNotNull($user->refresh()->steam_api_key_ciphertext);

        $this->fakeSteam([], ['api.steampowered.com/ISteamUser/GetPlayerSummaries/*' => Http::response('Forbidden', 403)]);
        $this->actingAs($user)->postJson(route('dashboard.connections.steam.lookup', $connection->id), ['credential_key' => self::CK])
            ->assertStatus(422)->assertJson(['reauth' => true]);
        $this->assertNull($user->refresh()->steam_api_key_ciphertext);
    }

    public function test_one_owner_cannot_look_up_anothers_connection_and_a_lookup_asks_about_at_most_ten_ids(): void
    {
        $user = $this->owner();
        $theirs = $this->connectionWith($this->owner(), self::NEW);
        $this->fakeSteam([self::NEW]);

        $this->actingAs($user)->postJson(route('dashboard.connections.steam.lookup', $theirs->id), ['credential_key' => self::CK])->assertNotFound();

        $many = Connection::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'name_ciphertext' => 'opaque']);
        $ids = array_map(fn (int $i) => '765611900000001'.sprintf('%02d', $i), range(1, 14));
        ConnectionAttributeValue::create(['connection_id' => $many->id, 'attribute_definition_id' => $user->steam_user_id_definition_id, 'identifier_list_value' => $ids]);
        $factory = $this->fakeSteam($ids);

        $this->actingAs($user)->postJson(route('dashboard.connections.steam.lookup', $many->id), ['credential_key' => self::CK])->assertOk();

        $factory->assertSent(fn (Request $r) => str_contains($r->url(), 'GetPlayerSummaries') && count(explode(',', $r['steamids'])) === 10);
    }

    /**
     * Fakes Steam's name lookup: vanity => SteamID64; anything else is "no match".
     *
     * @param  array<string, string>  $names
     */
    private function fakeVanities(array $names): Factory
    {
        return $this->fakeSteam([], ['api.steampowered.com/ISteamUser/ResolveVanityURL/*' => fn (Request $r) => isset($names[$r['vanityurl']])
            ? Http::response(['response' => ['success' => 1, 'steamid' => $names[$r['vanityurl']]]])
            : Http::response(['response' => ['success' => 42]])]);
    }

    /** @param  list<array<string, mixed>>  $values */
    private function saveConnection(User $user, Connection $connection, array $values, bool $withKey = true): TestResponse
    {
        return $this->actingAs($user)->patchJson(route('dashboard.connections.update', $connection->id), [
            'attribute_values' => $values,
        ] + ($withKey ? ['credential_key' => self::CK] : []));
    }

    /** @return list<string> */
    private function storedList(User $user, Connection $connection): array
    {
        return ConnectionAttributeValue::where('connection_id', $connection->id)->where('attribute_definition_id', $user->steam_user_id_definition_id)->first()->identifier_list_value;
    }

    public function test_saving_resolves_profile_links_and_custom_names_into_steam_ids(): void
    {
        $user = $this->owner();
        $connection = Connection::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'name_ciphertext' => 'opaque']);
        $factory = $this->fakeVanities(['dan543' => self::NEW, 'other_name' => self::OLD]);

        $this->saveConnection($user, $connection, [['attribute_definition_id' => $user->steam_user_id_definition_id, 'identifier_list_value' => [
            'https://steamcommunity.com/id/dan543',
            'dan543',
            'other_name',
            'https://steamcommunity.com/profiles/'.self::LINKED.'/',
            self::ME,
            'free text with spaces',
        ]]])->assertOk();

        // Each name is asked once, however often it was typed, and with the owner's own key.
        $this->assertSame([self::NEW, self::OLD, self::LINKED, self::ME, 'free text with spaces'], $this->storedList($user, $connection));
        $factory->assertSentCount(2);
        $factory->assertSent(fn (Request $r) => str_contains($r->url(), 'ResolveVanityURL') && $r['vanityurl'] === 'dan543' && $r['key'] === self::KEY);
    }

    public function test_a_single_identifier_field_is_resolved_too(): void
    {
        $user = $this->owner();
        $single = ConnectionAttributeDefinition::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'label_ciphertext' => 'opaque', 'type' => 'identifier']);
        $user->forceFill(['steam_user_id_definition_id' => $single->id])->save();
        $connection = Connection::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'name_ciphertext' => 'opaque']);
        $this->fakeVanities(['dan543' => self::NEW]);

        $this->saveConnection($user, $connection, [['attribute_definition_id' => $single->id, 'identifier_value' => 'steamcommunity.com/id/dan543']])->assertOk();

        $this->assertSame(self::NEW, ConnectionAttributeValue::where('connection_id', $connection->id)->first()->identifier_value);
    }

    public function test_a_name_steam_cannot_resolve_refuses_the_save_and_stores_nothing(): void
    {
        $user = $this->owner();
        $connection = Connection::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'name_ciphertext' => 'opaque']);
        $this->fakeVanities([]);

        $this->saveConnection($user, $connection, [['attribute_definition_id' => $user->steam_user_id_definition_id, 'identifier_list_value' => [self::OLD, 'nobodyhere']]])
            ->assertStatus(422)->assertJsonValidationErrors('attribute_values.0.identifier_list_value.1')
            ->assertJsonPath('errors', fn ($errors) => str_contains(json_encode($errors), 'nobodyhere'));

        $this->assertSame(0, ConnectionAttributeValue::where('connection_id', $connection->id)->count());
    }

    public function test_a_name_needs_the_vault_key_but_ids_and_stored_names_do_not(): void
    {
        $user = $this->owner();
        $connection = $this->connectionWith($user, 'dan543');
        $this->fakeVanities(['fresh' => self::NEW]);
        $field = $user->steam_user_id_definition_id;

        // What is already stored (even if it was typed as a name before) and plain IDs save without a lookup.
        $this->saveConnection($user, $connection, [['attribute_definition_id' => $field, 'identifier_list_value' => ['dan543', self::OLD]]], withKey: false)->assertOk();
        $this->assertSame(['dan543', self::OLD], $this->storedList($user, $connection));

        // A new name cannot be resolved without the key the browser holds.
        $this->saveConnection($user, $connection, [['attribute_definition_id' => $field, 'identifier_list_value' => ['dan543', 'fresh']]], withKey: false)
            ->assertStatus(422)->assertJsonPath('errors', fn ($errors) => str_contains(json_encode($errors), 'Unlock your vault'));
        $this->assertSame(['dan543', self::OLD], $this->storedList($user, $connection));
    }

    public function test_a_name_without_a_steam_connection_or_field_is_left_as_typed_or_refused_clearly(): void
    {
        // Steam not connected: a new name cannot be resolved, and the owner is told why.
        $user = $this->owner(connected: false);
        $connection = Connection::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'name_ciphertext' => 'opaque']);
        $this->fakeVanities(['dan543' => self::NEW]);

        $this->saveConnection($user, $connection, [['attribute_definition_id' => $user->steam_user_id_definition_id, 'identifier_list_value' => ['dan543']]])
            ->assertStatus(422)->assertJsonPath('errors', fn ($errors) => str_contains(json_encode($errors), 'Connect your Steam account'));

        // No Steam ID field chosen at all: nothing about this field is Steam's, so nothing is touched or asked.
        $user->forceFill(['steam_user_id_definition_id' => null])->save();
        $other = ConnectionAttributeDefinition::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'label_ciphertext' => 'opaque', 'type' => 'identifier_list']);
        $factory = $this->fakeVanities(['dan543' => self::NEW]);

        $this->saveConnection($user, $connection, [['attribute_definition_id' => $other->id, 'identifier_list_value' => ['dan543']]])->assertOk();

        $factory->assertNothingSent();
    }

    public function test_a_rejected_key_while_resolving_a_name_is_forgotten_and_too_many_names_are_refused(): void
    {
        $user = $this->owner();
        $connection = Connection::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'name_ciphertext' => 'opaque']);
        $field = $user->steam_user_id_definition_id;

        $names = array_map(fn (int $i) => "name_$i", range(1, 11));
        $this->fakeVanities(array_fill_keys($names, self::NEW));
        $this->saveConnection($user, $connection, [['attribute_definition_id' => $field, 'identifier_list_value' => $names]])
            ->assertStatus(422)->assertJsonPath('errors', fn ($errors) => str_contains(json_encode($errors), 'Too many Steam names'));

        $this->fakeSteam([], ['api.steampowered.com/ISteamUser/ResolveVanityURL/*' => Http::response('Forbidden', 403)]);
        $this->saveConnection($user, $connection, [['attribute_definition_id' => $field, 'identifier_list_value' => ['dan543']]])->assertStatus(422);
        $this->assertNull($user->refresh()->steam_api_key_ciphertext);
    }
}
