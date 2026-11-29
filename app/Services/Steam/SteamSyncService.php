<?php

namespace App\Services\Steam;

use App\Models\ConnectionAttributeValue;
use App\Models\SteamFriend;
use App\Models\User;
use App\Services\Calendar\HighlightWordsResolver;
use App\Services\Crypto\SealedCredential;
use App\Services\Crypto\SealedCredentialException;
use App\Support\SteamUserId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Pulls the owner's Steam friends list and remembers it (§0.2 tier) so friends without a connection can be linked
 * or turned into one. The browser does that part: it alone can read and encrypt connection names. Steam has no
 * login for this: every owner supplies their own Web API key (steamcommunity.com/dev/apikey), kept APP_KEY-encrypted
 * and decrypted only inside a call to Steam. The friends list must be public, which Steam enforces.
 *
 * One way in, like Discord and Telegram: the owner's "Sync now" (it also refreshes names and avatars of everyone
 * already tracked). The key is sealed in the browser (§0.1), so a sync only runs on a request that carries the key,
 * never in the background. Every friend is remembered, so deleting a connection never turns its friend "new" again,
 * and a sync never deletes anything, not even someone who has since unfriended the owner.
 */
class SteamSyncService
{
    /** How long a half-finished sign-in (key stored, Steam not yet visited) is kept. */
    private const OPENID_TTL_MINUTES = 10;

    public function __construct(private readonly SteamClient $client, private readonly SteamOpenId $openId) {}

    public function isConnected(User $user): bool
    {
        return $this->hasKey($user) && $user->steam_id !== null;
    }

    /** The key is stored sealed in the browser (§0.1): the server cannot open it without the key a request carries. */
    public function hasKey(User $user): bool
    {
        return $user->steam_api_key_ciphertext !== null;
    }

    /**
     * The API key for this request, opened with the credential key the browser sent.
     *
     * @throws SteamException
     */
    private function keyFor(User $user, ?string $credentialKey): string
    {
        if ($user->steam_api_key_ciphertext === null) {
            throw new SteamException('Connect your Steam account in Settings first.');
        }

        if ($credentialKey === null || $credentialKey === '') {
            throw new SteamException('Unlock your vault to use your Steam connection.');
        }

        try {
            return SealedCredential::open($user->steam_api_key_ciphertext, $credentialKey);
        } catch (SealedCredentialException) {
            throw new SteamException('Your vault could not unlock the Steam connection. Reconnect Steam in Settings.');
        }
    }

    public function isConfigured(User $user): bool
    {
        return $this->isConnected($user) && $user->steam_user_id_definition_id !== null;
    }

    /**
     * Checks the key and the profile against Steam, and only then stores them. `$profile` is a SteamID64, a profile
     * URL or a vanity name.
     *
     * @throws SteamException
     */
    public function connect(User $user, string $sealedKey, string $credentialKey, string $profile): void
    {
        $parsed = SteamUserId::parseProfile($profile);

        if ($parsed['id'] === null && $parsed['vanity'] === null) {
            throw new SteamException('Enter your SteamID64, your steamcommunity.com profile URL or your custom profile name.');
        }

        $apiKey = $this->openSealed($sealedKey, $credentialKey);
        $id = $parsed['id'] ?? $this->client->resolveVanity($apiKey, (string) $parsed['vanity']);

        if ($id === null) {
            throw new SteamException('No Steam profile with that custom name.');
        }

        $this->storeConnection($user, $apiKey, $sealedKey, $id);
    }

    /** @throws SteamException */
    private function openSealed(string $sealedKey, string $credentialKey): string
    {
        try {
            // Steam accepts either case; one canonical form is what gets compared and sent.
            return strtoupper(SealedCredential::open($sealedKey, $credentialKey));
        } catch (SealedCredentialException) {
            throw new SteamException('Your vault could not seal the Steam key. Unlock it and try again.');
        }
    }

    /**
     * Checks the key against Steam for this profile (it must exist and its friends list must be readable), and only then
     * stores them.
     *
     * @throws SteamException
     */
    private function storeConnection(User $user, string $apiKey, string $sealedKey, string $id): void
    {
        $me = $this->client->summaries($apiKey, [$id])[$id] ?? null;

        if ($me === null) {
            throw new SteamException('No Steam profile with that ID.');
        }

        // Fails with a clear message when the friends list is private, before anything is stored.
        $this->client->friends($apiKey, $id);

        $user->forceFill([
            'steam_api_key_ciphertext' => $sealedKey,
            'steam_id' => $id,
            'steam_account_name' => $me['name'],
            'steam_synced_at' => null,
        ])->save();
    }

    /**
     * Step 1 of "Sign in through Steam": a one-time `state` (kept for a few minutes) ties the return to this owner, and
     * the answer is where to send the browser. Nothing secret is involved yet: the API key comes after.
     */
    public function beginOpenId(User $user): string
    {
        $state = Str::random(40);

        Cache::put($this->openIdKey($user), $state, now()->addMinutes(self::OPENID_TTL_MINUTES));

        return $this->openId->loginUrl($this->openIdReturnTo($state), url('/'));
    }

    /**
     * Step 2: Steam sent the owner back. The pending state is used up first, so a return can only ever count once. The
     * verified SteamID is stored without a key: the owner is "signed in" and the card asks for the key next (saveKey).
     * Signing in again replaces any earlier account and its key.
     *
     * @throws SteamException
     */
    public function finishOpenId(User $user, string $state, string $rawQuery): void
    {
        $expected = Cache::pull($this->openIdKey($user));

        if (! is_string($expected) || ! hash_equals($expected, $state)) {
            throw new SteamException('That sign-in expired. Sign in through Steam again.');
        }

        $id = $this->openId->verify($rawQuery, $this->openIdReturnTo($state));

        $user->forceFill([
            'steam_id' => $id,
            'steam_api_key_ciphertext' => null,
            'steam_account_name' => null,
            'steam_synced_at' => null,
        ])->save();
    }

    /** Signed in through Steam but no key yet: the next step is saveKey. */
    public function awaitsKey(User $user): bool
    {
        return $user->steam_id !== null && ! $this->hasKey($user);
    }

    /**
     * Step 3: the owner's API key, checked against the profile they signed in as, then stored.
     *
     * @throws SteamException
     */
    public function saveKey(User $user, string $sealedKey, string $credentialKey): void
    {
        if (! $this->awaitsKey($user)) {
            throw new SteamException('Sign in through Steam first.');
        }

        $this->storeConnection($user, $this->openSealed($sealedKey, $credentialKey), $sealedKey, (string) $user->steam_id);
    }

    private function openIdReturnTo(string $state): string
    {
        return route('settings.steam.openid.callback', ['state' => $state]);
    }

    private function openIdKey(User $user): string
    {
        return "steam-openid:{$user->id}";
    }

    /** Forgets the key. Friends already seen are kept. */
    public function disconnect(User $user): void
    {
        $this->forgetKey($user);
    }

    /**
     * @param  bool  $onlyNew  Add people not tracked yet and leave every existing row (names, avatar, status) as it is.
     * @return bool False when another sync of this owner was already running (nothing was done).
     *
     * @throws SteamException
     */
    public function sync(User $user, bool $onlyNew = false, ?string $credentialKey = null): bool
    {
        if (! $this->isConnected($user)) {
            throw new SteamException('Connect your Steam account in Settings first.');
        }

        if ($user->steam_user_id_definition_id === null) {
            throw new SteamException('Choose the Steam user ID field in Settings first.');
        }

        $lock = Cache::lock("steam-sync:{$user->id}", 300);

        if (! $lock->get()) {
            return false;
        }

        try {
            try {
                $this->store($user, $this->keyFor($user, $credentialKey), (string) $user->steam_id, $onlyNew);
            } catch (SteamException $e) {
                // The key is gone for good: forget it so the owner is asked for a new one, rather than retrying forever.
                if ($e->keyRejected) {
                    $this->forgetKey($user);
                }

                throw $e;
            }

            if (! $onlyNew) {
                $this->addNameTokens($user);
            }

            $user->forceFill(['steam_synced_at' => now()])->save();
        } finally {
            $lock->release();
        }

        return true;
    }

    /** @throws SteamException */
    private function store(User $user, string $key, string $steamId, bool $onlyNew): void
    {
        $friends = $this->client->friends($key, $steamId);
        $linked = array_flip($this->linkedIds($user));
        $known = SteamFriend::where('user_id', $user->id)->get()->keyBy('steam_user_id_hash');

        // An only-new sync needs names only for people it hasn't seen.
        $wanted = array_values(array_filter(
            array_map('strval', array_keys($friends)),
            fn (string $id) => ! $onlyNew || ! $known->has(SteamUserId::hash($id)),
        ));
        $profiles = $this->client->summaries($key, $wanted);

        foreach ($friends as $id => $since) {
            $id = (string) $id;
            $hash = SteamUserId::hash($id);
            $row = $known->get($hash);
            $isLinked = isset($linked[$id]);
            $friendSince = $since === null ? null : Carbon::createFromTimestampUTC($since);

            if ($row === null) {
                SteamFriend::create([
                    'user_id' => $user->id,
                    'steam_user_id_hash' => $hash,
                    'steam_user_id' => $id,
                    'persona_name' => $profiles[$id]['name'] ?? null,
                    'avatar_url' => $profiles[$id]['avatar'] ?? null,
                    'friend_since' => $friendSince,
                    'status' => $isLinked ? SteamFriend::CREATED : SteamFriend::PENDING,
                    'synced_at' => now(),
                ]);

                continue;
            }

            if ($onlyNew) {
                continue;
            }

            // Names change. Missing data from Steam keeps what we had.
            $row->fill([
                'persona_name' => $profiles[$id]['name'] ?? $row->persona_name,
                'avatar_url' => $profiles[$id]['avatar'] ?? $row->avatar_url,
                'friend_since' => $friendSince ?? $row->friend_since,
                'synced_at' => now(),
            ]);

            // Only a pending one, or one looked up by id that turns out to be a friend, can still change status (a connection made by hand in the meantime settles it).
            if (in_array($row->status, [SteamFriend::PENDING, SteamFriend::LOOKUP], true) && $isLinked) {
                $row->status = SteamFriend::CREATED;
            }

            $row->save();
        }
    }

    /**
     * Every Steam id already on one of this owner's connections, in the chosen field.
     *
     * @return list<string>
     */
    public function linkedIds(User $user): array
    {
        return array_values(array_unique(array_merge([], ...array_values($this->idsByConnection($user)))));
    }

    /**
     * connection id => the Steam ids on it.
     *
     * @return array<string, list<string>>
     */
    private function idsByConnection(User $user): array
    {
        if ($user->steam_user_id_definition_id === null) {
            return [];
        }

        $byConnection = [];

        ConnectionAttributeValue::where('attribute_definition_id', $user->steam_user_id_definition_id)
            ->whereHas('connection', fn ($q) => $q->where('user_id', $user->id))
            ->get()
            ->each(function (ConnectionAttributeValue $row) use (&$byConnection) {
                foreach ([...($row->identifier_list_value ?? []), $row->identifier_value] as $value) {
                    $id = SteamUserId::normalize(is_string($value) ? $value : null);

                    if ($id !== null && ! in_array($id, $byConnection[$row->connection_id] ?? [], true)) {
                        $byConnection[$row->connection_id][] = $id;
                    }
                }
            });

        return $byConnection;
    }

    /**
     * Keeps each linked friend's persona name on their connection as a highlight token
     * (see HighlightWordsResolver::addToken), as Discord and Telegram names are: a rename adds the new name next to
     * the old one and nothing is ever removed. No-op without a highlight field.
     */
    public function addNameTokens(User $user): void
    {
        if ($user->highlight_identifier_definition_id === null) {
            return;
        }

        $byConnection = $this->idsByConnection($user);

        if ($byConnection === []) {
            return;
        }

        $friends = SteamFriend::where('user_id', $user->id)->get()->keyBy('steam_user_id_hash');

        foreach ($byConnection as $connectionId => $ids) {
            foreach ($ids as $id) {
                $name = $friends->get(SteamUserId::hash($id))?->persona_name;

                if ($name !== null) {
                    HighlightWordsResolver::addToken($user, $connectionId, $name);
                }
            }
        }
    }

    /**
     * What the connection form shows per connection: every Steam friend on it that the sync has seen.
     *
     * @return array<string, list<array{steam_user_id: string, known: bool, name: ?string, picture_url: ?string, synced_at: ?string}>>
     */
    private function profiles(User $user): array
    {
        $byConnection = $this->idsByConnection($user);

        if ($byConnection === []) {
            return [];
        }

        $friends = SteamFriend::where('user_id', $user->id)->get()->keyBy('steam_user_id_hash');
        $profiles = [];

        foreach ($byConnection as $connectionId => $ids) {
            foreach ($ids as $id) {
                $friend = $friends->get(SteamUserId::hash($id));

                $profiles[$connectionId][] = [
                    'steam_user_id' => $id,
                    'known' => $friend !== null,
                    'name' => $friend?->persona_name,
                    'picture_url' => $friend?->avatar_url,
                    'synced_at' => $friend?->synced_at?->toIso8601String(),
                ];
            }
        }

        return $profiles;
    }

    /**
     * One connection's Steam friends, as profiles() shapes them.
     *
     * @return list<array{steam_user_id: string, known: bool, name: ?string, picture_url: ?string, synced_at: ?string}>
     */
    public function profilesFor(User $user, string $connectionId): array
    {
        return $this->profiles($user)[$connectionId] ?? [];
    }

    /**
     * The SteamID64 behind a custom profile name (the part after steamcommunity.com/id/), asked of Steam with the
     * owner's own key. A key Steam rejects is forgotten, as in a sync.
     *
     * @throws SteamException when the key cannot be used (not connected, vault locked) or no profile has that name
     */
    public function resolveVanity(User $user, string $vanity, ?string $credentialKey = null): string
    {
        $key = $this->keyFor($user, $credentialKey);

        try {
            $id = $this->client->resolveVanity($key, $vanity);
        } catch (SteamException $e) {
            if ($e->keyRejected) {
                $this->forgetKey($user);
            }

            throw $e;
        }

        return $id ?? throw new SteamException('No Steam profile has that name.');
    }

    /**
     * Asks Steam about the Steam ids on one connection (the owner's own key: works for anyone with a public profile,
     * friend or not), saves what Steam says so the connection form can show it, and adds the names as highlight tokens.
     * A lookup never makes someone a pending friend, and says nothing about the friends list, so "friends since" is
     * left alone. A key Steam rejects is forgotten, as in a full sync.
     *
     * @return list<array{steam_user_id: string, known: bool, name: ?string, picture_url: ?string, synced_at: ?string}>
     *
     * @throws SteamException
     */
    public function lookup(User $user, string $connectionId, ?string $credentialKey = null): array
    {
        // A connection has a handful of ids at most; the cap keeps one click from becoming a burst of calls.
        $ids = array_slice($this->idsByConnection($user)[$connectionId] ?? [], 0, 10);

        if ($ids === []) {
            throw new SteamException('This connection has no Steam user ID.');
        }

        $key = $this->keyFor($user, $credentialKey);

        try {
            $found = $this->client->summaries($key, $ids);
        } catch (SteamException $e) {
            if ($e->keyRejected) {
                $this->forgetKey($user);
            }

            throw $e;
        }

        // Steam leaves out ids that have no profile: say so, instead of showing the same placeholder again.
        if ($found === []) {
            throw new SteamException('Steam has no profile with '.(count($ids) === 1 ? 'that ID.' : 'those IDs.'));
        }

        $known = SteamFriend::where('user_id', $user->id)->get()->keyBy('steam_user_id_hash');

        foreach ($ids as $id) {
            if (! isset($found[$id])) {
                continue;
            }

            $hash = SteamUserId::hash($id);
            $row = $known->get($hash);

            if ($row === null) {
                SteamFriend::create([
                    'user_id' => $user->id,
                    'steam_user_id_hash' => $hash,
                    'steam_user_id' => $id,
                    'persona_name' => $found[$id]['name'],
                    'avatar_url' => $found[$id]['avatar'],
                    'status' => SteamFriend::LOOKUP,
                    'synced_at' => now(),
                ]);
            } else {
                $row->update([
                    'persona_name' => $found[$id]['name'] ?? $row->persona_name,
                    'avatar_url' => $found[$id]['avatar'] ?? $row->avatar_url,
                    'synced_at' => now(),
                ]);
            }
        }

        $this->addNameTokens($user);

        return $this->profilesFor($user, $connectionId);
    }

    /**
     * What the Connections and Settings pages show. Never the API key.
     *
     * @return array{connected: bool, configured: bool, account_name: ?string, steam_id: ?string, awaiting_key: bool, synced_at: ?string, pending_friends: int, field: array{id: string, type: string}|null, profiles: array<string, list<array{steam_user_id: string, known: bool, name: ?string, picture_url: ?string, synced_at: ?string}>>}
     */
    public function summary(User $user): array
    {
        $field = $user->steam_user_id_definition_id === null
            ? null
            : $user->connectionAttributeDefinitions()->where('id', $user->steam_user_id_definition_id)->first(['id', 'type']);

        return [
            'connected' => $this->isConnected($user),
            'configured' => $this->isConfigured($user),
            'account_name' => $user->steam_account_name,
            'steam_id' => $user->steam_id,
            // Signed in through Steam, API key still to enter.
            'awaiting_key' => $this->awaitsKey($user),
            'synced_at' => $user->steam_synced_at instanceof Carbon ? $user->steam_synced_at->toIso8601String() : null,
            'pending_friends' => $this->isConfigured($user)
                ? SteamFriend::where('user_id', $user->id)->where('status', SteamFriend::PENDING)->count()
                : 0,
            'field' => $field === null ? null : ['id' => $field->id, 'type' => $field->type],
            'profiles' => $this->profiles($user),
        ];
    }

    private function forgetKey(User $user): void
    {
        $user->forceFill([
            'steam_api_key_ciphertext' => null,
            'steam_id' => null,
            'steam_account_name' => null,
            'steam_synced_at' => null,
        ])->save();
    }
}
