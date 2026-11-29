<?php

namespace App\Services\Discord;

use App\Jobs\SyncDiscordFriends;
use App\Models\Connection;
use App\Models\ConnectionAttributeValue;
use App\Models\ConnectionVrchatProfile;
use App\Models\DiscordFriend;
use App\Models\User;
use App\Services\Calendar\HighlightWordsResolver;
use App\Services\Crypto\SealedCredential;
use App\Services\Crypto\SealedCredentialException;
use App\Support\DiscordProfileInput;
use App\Support\DiscordUserId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Pulls the owner's Discord friend list and remembers it (§0.2 tier) so friends
 * without a connection can be linked or turned into one. The browser does that
 * part: it alone can read and encrypt connection names.
 *
 * Two ways in: the owner's "Sync now" (full: also refreshes names, avatars and blocked flags of
 * everyone already tracked), and a background sync queued by request traffic (see maybeQueue) that
 * only adds people not tracked at all yet and never touches existing rows. Every friend is remembered,
 * so deleting a connection never turns its friend "new" again, and a sync never deletes anything.
 */
class DiscordSyncService
{
    /** An automatic sync is queued when the last one is older than this. */
    public const STALE_AFTER_MINUTES = 30;

    /** After an attempt (success or not), no automatic retry for this long. */
    private const AUTO_COOLDOWN_MINUTES = 10;

    /** Most ids one blocked-users import accepts. */
    public const IMPORT_MAX = 2000;

    /** Refresh the access token when it expires within this many seconds. */
    private const REFRESH_MARGIN_SECONDS = 120;

    /** How long a fresh grant waits for the browser to seal it (the OAuth redirect leaves no moment to do it earlier). */
    private const PENDING_SEAL_MINUTES = 5;

    /**
     * Relationships Discord sent in the last sync by type (1 friend, 2 blocked, ...); empty if none ran.
     *
     * @var array<string, int>
     */
    public array $lastTypes = [];

    public function __construct(private readonly DiscordClient $client) {}

    public function isConnected(User $user): bool
    {
        return $this->isSealed($user) || ($user->discord_refresh_token !== null && $user->discord_access_token !== null);
    }

    /** The grant is sealed in the browser (§0.1); otherwise it is still the server-encrypted one. */
    public function isSealed(User $user): bool
    {
        return $user->discord_credentials_ciphertext !== null;
    }

    /**
     * The grant's tokens for this request: opened with the credential key the browser sent, or the legacy server-encrypted ones.
     *
     * @return array{access: string, refresh: string}
     *
     * @throws DiscordException
     */
    private function tokensFor(User $user, ?string $credentialKey): array
    {
        if (! $this->isSealed($user)) {
            return ['access' => (string) $user->discord_access_token, 'refresh' => (string) $user->discord_refresh_token];
        }

        if ($credentialKey === null || $credentialKey === '') {
            throw new DiscordException('Unlock your vault to use your Discord connection.');
        }

        try {
            $tokens = SealedCredential::openJson((string) $user->discord_credentials_ciphertext, $credentialKey);
        } catch (SealedCredentialException) {
            throw new DiscordException('Your vault could not unlock the Discord connection. Reconnect Discord in Settings.');
        }

        return ['access' => (string) ($tokens['access'] ?? ''), 'refresh' => (string) ($tokens['refresh'] ?? '')];
    }

    public function isConfigured(User $user): bool
    {
        return DiscordClient::isConfigured() && $this->isConnected($user) && $user->discord_user_id_definition_id !== null;
    }

    /** Queues a background sync (new people only) if this owner's friend list is stale and nobody tried recently. */
    public function maybeQueue(User $user): void
    {
        // A sealed grant cannot be opened without the owner present: no background sync for it.
        if (! $this->isConfigured($user) || $this->isSealed($user)) {
            return;
        }

        $stale = $user->discord_synced_at === null || $user->discord_synced_at->lt(now()->subMinutes(self::STALE_AFTER_MINUTES));

        if ($stale && Cache::add("discord-auto-sync:{$user->id}", 1, now()->addMinutes(self::AUTO_COOLDOWN_MINUTES))) {
            SyncDiscordFriends::dispatch($user->id);
        }
    }

    /**
     * Adds the people from an imported relationships list that are not tracked at all yet: friends and blocked
     * users. The owner pasted the list, so its names and avatars are trusted as their own data, but every value
     * is checked the way Discord limits it (see DiscordProfileInput) and a bad one is dropped, not stored.
     * Imported rows have no synced_at: the profile is provisional until Discord confirms it (see refreshProfile).
     * Anyone already tracked is left exactly as they are.
     *
     * @param  list<mixed>  $entries  Each: id, kind ('friend' | 'blocked'), and optionally username, global_name, nickname, avatar (a hash).
     * @return array{added_friends: int, added_blocked: int, already_tracked: int, invalid: int}
     */
    public function importRelationships(User $user, array $entries): array
    {
        $seen = array_flip(DiscordFriend::where('user_id', $user->id)->pluck('discord_user_id_hash')->all());
        $linked = array_flip($this->linkedIds($user));
        $result = ['added_friends' => 0, 'added_blocked' => 0, 'already_tracked' => 0, 'invalid' => 0];

        foreach (array_slice($entries, 0, self::IMPORT_MAX) as $entry) {
            $id = is_array($entry) && is_string($entry['id'] ?? null) ? DiscordUserId::normalize($entry['id']) : null;
            $kind = is_array($entry) ? ($entry['kind'] ?? null) : null;

            if ($id === null || ! in_array($kind, ['friend', 'blocked'], true)) {
                $result['invalid']++;

                continue;
            }

            $hash = DiscordUserId::hash($id);

            if (isset($seen[$hash])) {
                $result['already_tracked']++;

                continue;
            }

            $seen[$hash] = true;

            DiscordFriend::create([
                'user_id' => $user->id,
                'discord_user_id_hash' => $hash,
                'discord_user_id' => $id,
                'username' => DiscordProfileInput::username($entry['username'] ?? null),
                'global_name' => DiscordProfileInput::name($entry['global_name'] ?? null),
                'nickname' => $kind === 'friend' ? DiscordProfileInput::name($entry['nickname'] ?? null) : null,
                'avatar_url' => DiscordClient::avatarUrl($id, DiscordProfileInput::avatarHash($entry['avatar'] ?? null)),
                'status' => isset($linked[$id]) ? DiscordFriend::CREATED : DiscordFriend::PENDING,
                'is_blocked' => $kind === 'blocked',
                'synced_at' => null,
            ]);

            $result[$kind === 'friend' ? 'added_friends' : 'added_blocked']++;
        }

        return $result;
    }

    /**
     * Asks Discord about one tracked person (the bot token, public profile only) and replaces the names and avatar
     * with what it says, marking the row synced. Used when an imported avatar fails to load. Your own nickname for
     * them is left alone.
     *
     * @throws DiscordException
     */
    public function refreshProfile(DiscordFriend $friend): void
    {
        $profile = $this->client->user($friend->discord_user_id);

        $friend->forceFill([
            'username' => $profile['username'] ?? $friend->username,
            'global_name' => $profile['globalName'],
            'avatar_url' => $profile['avatarUrl'],
            'synced_at' => now(),
        ])->save();
    }

    /**
     * Takes a fresh grant (after the OAuth callback). The redirect leaves no moment for the browser to seal it, so it
     * waits, still server-encrypted, for a few minutes in the cache until the browser sends the key (sealPending).
     * The only grant that is ever stored is a sealed one.
     */
    public function connect(User $user, string $code): void
    {
        $tokens = $this->client->exchangeCode($code);
        $me = $this->client->me($tokens['access_token']);

        Cache::put($this->pendingKey($user), Crypt::encryptString(json_encode([
            'access' => $tokens['access_token'],
            'refresh' => $tokens['refresh_token'],
            'expires_at' => $tokens['expires_at']->toIso8601String(),
            'name' => $me['name'],
        ], JSON_THROW_ON_ERROR)), now()->addMinutes(self::PENDING_SEAL_MINUTES));
    }

    public function hasPendingSeal(User $user): bool
    {
        return Cache::has($this->pendingKey($user));
    }

    /**
     * The browser sent the key: seal the waiting grant with it and store only the sealed blob. The waiting copy is
     * used up first, so it can only be sealed once.
     *
     * @throws DiscordException
     */
    public function sealPending(User $user, string $credentialKey): void
    {
        $encrypted = Cache::pull($this->pendingKey($user));
        $pending = is_string($encrypted) ? json_decode(Crypt::decryptString($encrypted), true) : null;

        if (! is_array($pending)) {
            throw new DiscordException('That Discord sign-in expired. Connect Discord again.');
        }

        try {
            $sealed = SealedCredential::sealJson(['access' => $pending['access'], 'refresh' => $pending['refresh']], $credentialKey);
        } catch (SealedCredentialException) {
            throw new DiscordException('Your vault could not seal the Discord connection. Unlock it and connect again.');
        }

        $user->forceFill([
            'discord_credentials_ciphertext' => $sealed,
            // The server-encrypted copy is gone for good: only the browser can open the grant now.
            'discord_access_token' => null,
            'discord_refresh_token' => null,
            'discord_token_expires_at' => Carbon::parse($pending['expires_at']),
            'discord_account_name' => $pending['name'],
            'discord_synced_at' => null,
        ])->save();
    }

    private function pendingKey(User $user): string
    {
        return "discord-pending-seal:{$user->id}";
    }

    /** Forgets the grant (revoking it at Discord, best effort). Friends already seen are kept. */
    public function disconnect(User $user, ?string $credentialKey = null): void
    {
        // Revoking at Discord needs the grant itself: with a sealed one that takes the vault unlocked, otherwise the
        // owner revokes the app in Discord's own settings.
        try {
            $refresh = $this->isConnected($user) ? $this->tokensFor($user, $credentialKey)['refresh'] : '';

            if ($refresh !== '') {
                $this->client->revoke($refresh);
            }
        } catch (DiscordException) {
        }

        Cache::forget($this->pendingKey($user));
        $this->forgetTokens($user);
    }

    /**
     * @param  bool  $onlyNew  Add people not tracked yet and leave every existing row (names, avatars, flags, status) as it is.
     * @return bool False when another sync of this owner was already running (nothing was done).
     *
     * @throws DiscordException
     */
    public function sync(User $user, bool $onlyNew = false, ?string $credentialKey = null): bool
    {
        if (! $this->isConnected($user)) {
            throw new DiscordException('Connect your Discord account in Settings first.');
        }

        if ($user->discord_user_id_definition_id === null) {
            throw new DiscordException('Choose the Discord user ID field in Settings first.');
        }

        $lock = Cache::lock("discord-sync:{$user->id}", 300);

        if (! $lock->get()) {
            return false;
        }

        try {
            $relationships = $this->fetch($user, $credentialKey);
            $this->lastTypes = $relationships['types'];
            $this->store($user, $relationships['friends'], $onlyNew);
            $this->storeBlocked($user, $relationships['blocked'], $onlyNew);

            if (! $onlyNew) {
                $this->addNameTokens($user);
            }

            $user->forceFill(['discord_synced_at' => now()])->save();
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * @return array{friends: array<string, array{username: ?string, globalName: ?string, nickname: ?string, avatarUrl: ?string}>, blocked: array<string, array{username: ?string, globalName: ?string, nickname: ?string, avatarUrl: ?string}>, types: array<string, int>}
     *
     * @throws DiscordException
     */
    private function fetch(User $user, ?string $credentialKey): array
    {
        $tokens = $this->tokensFor($user, $credentialKey);

        try {
            $expires = $user->discord_token_expires_at;

            if ($expires === null || $expires->lt(now()->addSeconds(self::REFRESH_MARGIN_SECONDS))) {
                $fresh = $this->client->refresh($tokens['refresh']);
                $this->storeTokens($user, $fresh, $credentialKey);
                $tokens['access'] = $fresh['access_token'];
            }

            return $this->client->relationships($tokens['access']);
        } catch (DiscordException $e) {
            // The grant is gone for good: forget it so the owner is asked to reconnect, rather than retrying forever.
            if ($e->authRevoked) {
                $this->forgetTokens($user);
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, array{username: ?string, globalName: ?string, nickname: ?string, avatarUrl: ?string}>  $friends
     */
    private function store(User $user, array $friends, bool $onlyNew = false): void
    {
        $linked = array_flip($this->linkedIds($user));
        $known = DiscordFriend::where('user_id', $user->id)->get()->keyBy('discord_user_id_hash');

        foreach ($friends as $id => $friend) {
            $hash = DiscordUserId::hash((string) $id);
            $row = $known->get($hash);
            $isLinked = isset($linked[$id]);

            if ($row === null) {
                DiscordFriend::create([
                    'user_id' => $user->id,
                    'discord_user_id_hash' => $hash,
                    'discord_user_id' => (string) $id,
                    'username' => $friend['username'],
                    'global_name' => $friend['globalName'],
                    'nickname' => $friend['nickname'],
                    'avatar_url' => $friend['avatarUrl'],
                    'status' => $isLinked ? DiscordFriend::CREATED : DiscordFriend::PENDING,
                    'is_blocked' => false,
                    'synced_at' => now(),
                ]);

                continue;
            }

            if ($onlyNew) {
                continue;
            }

            // Names change: keep them fresh on every row. Only a pending one can still change status
            // (a connection made by hand in the meantime settles it); a dismissed friend stays dismissed.
            $row->fill([
                'username' => $friend['username'] ?? $row->username,
                'global_name' => $friend['globalName'] ?? $row->global_name,
                'nickname' => $friend['nickname'],
                'avatar_url' => $friend['avatarUrl'] ?? $row->avatar_url,
                'synced_at' => now(),
            ]);

            if ($row->status === DiscordFriend::PENDING && $isLinked) {
                $row->status = DiscordFriend::CREATED;
            }

            // A friend is not blocked (blocked earlier and now a friend again).
            $row->is_blocked = false;

            // Looked up by id earlier and now a friend: they take part in the friend flow like any other.
            if ($row->status === DiscordFriend::LOOKUP) {
                $row->status = $isLinked ? DiscordFriend::CREATED : DiscordFriend::PENDING;
            }

            $row->save();
        }
    }

    /**
     * Remembers who the owner has blocked. They are offered like friends (flagged as blocked), so the owner can
     * still add them as a connection. A blocked row keeps its status (created / dismissed stay as they are).
     * Someone no longer blocked (and not a friend either) loses the flag; if still waiting, they drop to a plain
     * lookup row: nothing is deleted.
     *
     * @param  array<string, array{username: ?string, globalName: ?string, nickname: ?string, avatarUrl: ?string}>  $blocked
     */
    private function storeBlocked(User $user, array $blocked, bool $onlyNew = false): void
    {
        $linked = array_flip($this->linkedIds($user));
        $known = DiscordFriend::where('user_id', $user->id)->get()->keyBy('discord_user_id_hash');
        $seen = [];

        foreach ($blocked as $id => $person) {
            $hash = DiscordUserId::hash((string) $id);
            $seen[$hash] = true;
            $row = $known->get($hash);
            $isLinked = isset($linked[$id]);

            if ($row === null) {
                DiscordFriend::create([
                    'user_id' => $user->id,
                    'discord_user_id_hash' => $hash,
                    'discord_user_id' => (string) $id,
                    'username' => $person['username'],
                    'global_name' => $person['globalName'],
                    'nickname' => $person['nickname'],
                    'avatar_url' => $person['avatarUrl'],
                    'status' => $isLinked ? DiscordFriend::CREATED : DiscordFriend::PENDING,
                    'is_blocked' => true,
                    'synced_at' => now(),
                ]);

                continue;
            }

            if ($onlyNew) {
                continue;
            }

            $row->fill([
                'username' => $person['username'] ?? $row->username,
                'global_name' => $person['globalName'] ?? $row->global_name,
                'nickname' => $person['nickname'],
                'avatar_url' => $person['avatarUrl'] ?? $row->avatar_url,
                'is_blocked' => true,
                'synced_at' => now(),
            ]);

            if ($row->status === DiscordFriend::PENDING && $isLinked) {
                $row->status = DiscordFriend::CREATED;
            }

            // Looked up by id earlier, now blocked: they take part in the flow like anyone else.
            if ($row->status === DiscordFriend::LOOKUP) {
                $row->status = $isLinked ? DiscordFriend::CREATED : DiscordFriend::PENDING;
            }

            $row->save();
        }

        if ($onlyNew) {
            return;
        }

        foreach ($known as $hash => $row) {
            if ($row->is_blocked && ! isset($seen[$hash])) {
                $row->is_blocked = false;

                if ($row->status === DiscordFriend::PENDING) {
                    $row->status = DiscordFriend::LOOKUP;
                }

                $row->save();
            }
        }
    }

    /**
     * Every Discord user id already on one of this owner's connections: in the
     * chosen Discord field, or learned through VRCX.
     *
     * @return list<string>
     */
    public function linkedIds(User $user): array
    {
        return array_values(array_unique(array_merge([], ...array_values($this->idsByConnection($user)))));
    }

    /**
     * connection id => the Discord user ids on it (chosen field, plus what VRCX reported).
     *
     * @return array<string, list<string>>
     */
    private function idsByConnection(User $user): array
    {
        $byConnection = [];
        $add = function (string $connectionId, ?string $value) use (&$byConnection): void {
            $id = DiscordUserId::normalize($value);

            if ($id !== null && ! in_array($id, $byConnection[$connectionId] ?? [], true)) {
                $byConnection[$connectionId][] = $id;
            }
        };

        if ($user->discord_user_id_definition_id !== null) {
            ConnectionAttributeValue::where('attribute_definition_id', $user->discord_user_id_definition_id)
                ->whereHas('connection', fn ($q) => $q->where('user_id', $user->id))
                ->get()
                ->each(function (ConnectionAttributeValue $row) use ($add) {
                    foreach ([...($row->identifier_list_value ?? []), $row->identifier_value] as $value) {
                        $add($row->connection_id, is_string($value) ? $value : null);
                    }
                });
        }

        ConnectionVrchatProfile::whereIn('connection_id', $user->connections()->select('id'))
            ->whereNotNull('discord_id')
            ->get()
            ->each(fn (ConnectionVrchatProfile $profile) => $add($profile->connection_id, $profile->discord_id));

        return $byConnection;
    }

    /**
     * Keeps each linked friend's display name and username on their connection as highlight
     * tokens (see HighlightWordsResolver::addToken), as VRChat names are: a rename adds the new
     * name next to the old one and nothing is ever removed. Covers every friend on a connection,
     * whatever their pending/created/dismissed status. Your private nickname for them is not
     * copied: it is your own label, not a name they go by. No-op without a highlight field.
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

        $friends = DiscordFriend::where('user_id', $user->id)->get()->keyBy('discord_user_id_hash');

        foreach ($byConnection as $connectionId => $ids) {
            foreach ($ids as $id) {
                $friend = $friends->get(DiscordUserId::hash($id));

                foreach ([$friend?->global_name, $friend?->username] as $name) {
                    if ($name !== null) {
                        HighlightWordsResolver::addToken($user, $connectionId, $name);
                    }
                }
            }
        }
    }

    /**
     * What the connection form shows per connection: every Discord account on it. Names and avatar
     * come from the friend list or an earlier lookup; an id with neither is a placeholder.
     *
     * @return array<string, list<array{discord_user_id: string, known: bool, username: ?string, global_name: ?string, nickname: ?string, picture_url: ?string}>>
     */
    private function profiles(User $user): array
    {
        $byConnection = $this->idsByConnection($user);

        if ($byConnection === []) {
            return [];
        }

        $friends = DiscordFriend::where('user_id', $user->id)->get()->keyBy('discord_user_id_hash');
        $profiles = [];

        foreach ($byConnection as $connectionId => $ids) {
            foreach ($ids as $id) {
                $friend = $friends->get(DiscordUserId::hash($id));

                // An id nobody has looked up (and who isn't a synced friend) is still listed, as a placeholder
                // (known = false) the card can offer to look up.
                $profiles[$connectionId][] = [
                    'discord_user_id' => $id,
                    'known' => $friend !== null,
                    'username' => $friend?->username,
                    'global_name' => $friend?->global_name,
                    'nickname' => $friend?->nickname,
                    'picture_url' => $friend?->avatar_url,
                ];
            }
        }

        return $profiles;
    }

    /**
     * One connection's Discord accounts, as profiles() shapes them.
     *
     * @return list<array{discord_user_id: string, known: bool, username: ?string, global_name: ?string, nickname: ?string, picture_url: ?string}>
     */
    public function profilesFor(User $user, string $connectionId): array
    {
        return $this->profiles($user)[$connectionId] ?? [];
    }

    /** @param array{access_token: string, refresh_token: string, expires_at: Carbon, scope: string} $tokens */
    private function storeTokens(User $user, array $tokens, ?string $credentialKey): void
    {
        // Refreshed tokens are kept in the form the grant was stored in.
        $user->forceFill($this->isSealed($user)
            ? [
                'discord_credentials_ciphertext' => SealedCredential::sealJson(['access' => $tokens['access_token'], 'refresh' => $tokens['refresh_token']], (string) $credentialKey),
                'discord_token_expires_at' => $tokens['expires_at'],
            ]
            : [
                'discord_access_token' => $tokens['access_token'],
                'discord_refresh_token' => $tokens['refresh_token'],
                'discord_token_expires_at' => $tokens['expires_at'],
            ])->save();
    }

    private function forgetTokens(User $user): void
    {
        $user->forceFill([
            'discord_access_token' => null,
            'discord_refresh_token' => null,
            'discord_credentials_ciphertext' => null,
            'discord_token_expires_at' => null,
            'discord_account_name' => null,
            'discord_synced_at' => null,
        ])->save();
    }

    /**
     * Called when a connection is saved: looks up the Discord ids it now holds that nobody has looked up
     * yet (when the server can), so a freshly entered id shows its real profile straight away; otherwise
     * the id is still returned as a placeholder. Never fails the save: a Discord error is swallowed and
     * the placeholder stays, ready for the card's own lookup button.
     *
     * @return list<array{discord_user_id: string, known: bool, username: ?string, global_name: ?string, nickname: ?string, picture_url: ?string}>
     */
    public function syncConnection(User $user, Connection $connection): array
    {
        $profiles = $this->profilesFor($user, $connection->id);

        if (DiscordClient::canLookUp() && collect($profiles)->contains(fn (array $p) => ! $p['known'])) {
            try {
                return $this->lookup($user, $connection->id, onlyUnknown: true);
            } catch (DiscordException $e) {
                Log::info('Discord lookup on save failed: '.$e->getMessage());
            }
        }

        return $profiles;
    }

    /**
     * Looks up the Discord accounts on one connection by id (the app's bot token: works for anyone,
     * friend or not), saves what Discord says so the connection form can show it, and adds the names as
     * highlight tokens. A lookup never makes someone a pending friend, and an existing friend's
     * nickname is left alone.
     *
     * @return list<array{discord_user_id: string, known: bool, username: ?string, global_name: ?string, nickname: ?string, picture_url: ?string}>
     *
     * @throws DiscordException
     */
    public function lookup(User $user, string $connectionId, bool $onlyUnknown = false): array
    {
        if (! DiscordClient::canLookUp()) {
            throw new DiscordException('Looking up Discord users is not set up on this server.');
        }

        // A connection has a handful of ids at most; the cap keeps one click from becoming a burst of calls.
        $ids = array_slice($this->idsByConnection($user)[$connectionId] ?? [], 0, 10);

        if ($ids === []) {
            throw new DiscordException('This connection has no Discord user ID.');
        }

        $known = DiscordFriend::where('user_id', $user->id)->get()->keyBy('discord_user_id_hash');
        $found = 0;
        $error = null;

        foreach ($ids as $id) {
            // On save only the ids nobody has looked up are fetched; a known one keeps what it has.
            if ($onlyUnknown && $known->has(DiscordUserId::hash($id))) {
                $found++;

                continue;
            }

            try {
                $profile = $this->client->user($id);
            } catch (DiscordException $e) {
                $error ??= $e;

                continue;
            }

            $found++;
            $hash = DiscordUserId::hash($id);
            $row = $known->get($hash);

            if ($row === null) {
                DiscordFriend::create([
                    'user_id' => $user->id,
                    'discord_user_id_hash' => $hash,
                    'discord_user_id' => $id,
                    'username' => $profile['username'],
                    'global_name' => $profile['globalName'],
                    'avatar_url' => $profile['avatarUrl'],
                    'status' => DiscordFriend::LOOKUP,
                    'synced_at' => now(),
                ]);
            } else {
                $row->update([
                    'username' => $profile['username'] ?? $row->username,
                    'global_name' => $profile['globalName'] ?? $row->global_name,
                    'avatar_url' => $profile['avatarUrl'] ?? $row->avatar_url,
                    'synced_at' => now(),
                ]);
            }
        }

        // Nothing came back at all (so every lookup failed): tell the owner why, instead of silently showing the same placeholder.
        if ($found === 0) {
            throw $error;
        }

        $this->addNameTokens($user);

        return $this->profiles($user)[$connectionId] ?? [];
    }

    /**
     * What the Connections and Settings pages show.
     *
     * @return array{available: bool, connected: bool, sealed: bool, legacy: bool, seal_pending: bool, configured: bool, account_name: ?string, synced_at: ?string, pending_friends: int, lookup_available: bool, field: array{id: string, type: string}|null, profiles: array<string, list<array{discord_user_id: string, known: bool, username: ?string, global_name: ?string, nickname: ?string, picture_url: ?string}>>}
     */
    public function summary(User $user): array
    {
        $field = $user->discord_user_id_definition_id === null
            ? null
            : $user->connectionAttributeDefinitions()->where('id', $user->discord_user_id_definition_id)->first(['id', 'type']);

        return [
            'available' => DiscordClient::isConfigured(),
            // The server has a bot token, so a connection's Discord card can look a user up by id.
            'lookup_available' => DiscordClient::canLookUp(),
            'connected' => $this->isConnected($user),
            // Sealed in the browser: syncing needs the vault unlocked (no automatic background sync).
            'sealed' => $this->isSealed($user),
            // Connected before sealing existed: the browser should seal it on next unlock.
            'legacy' => $user->discord_refresh_token !== null && ! $this->isSealed($user),
            // Discord just sent the owner back: the browser must now send the key that seals the grant.
            'seal_pending' => $this->hasPendingSeal($user),
            'configured' => $this->isConfigured($user),
            'account_name' => $user->discord_account_name,
            'synced_at' => $user->discord_synced_at instanceof Carbon ? $user->discord_synced_at->toIso8601String() : null,
            'pending_friends' => $this->isConfigured($user)
                ? DiscordFriend::where('user_id', $user->id)->where('status', DiscordFriend::PENDING)->count()
                : 0,
            // The custom field holding Discord user ids, with the value shape its type takes.
            'field' => $field === null ? null : ['id' => $field->id, 'type' => $field->type],
            // Connection id to the synced friends it is linked to (the connection form shows their avatar and names).
            'profiles' => $this->profiles($user),
        ];
    }
}
