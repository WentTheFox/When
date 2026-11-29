<?php

namespace App\Services\Vrcx;

use App\Jobs\SyncVrcxData;
use App\Models\Connection;
use App\Models\ConnectionAttributeDefinition;
use App\Models\ConnectionAttributeValue;
use App\Models\ConnectionVrchatProfile;
use App\Models\ConnectionVrchatStay;
use App\Models\ShareLink;
use App\Models\ShareLinkCache;
use App\Models\User;
use App\Models\VrchatFriend;
use App\Services\Calendar\HighlightWordsResolver;
use App\Support\VrchatStayMerger;
use App\Support\VrchatUserId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Pulls name/picture and time-together data from the owner's VRCX server for
 * every VRChat user id on their connections (the identifier / identifier_list
 * field selected in Settings) and stores it, §0.2 tier.
 *
 * Triggered by request traffic (see maybeQueue) or the owner's "Sync now", not
 * a cron sweep. Stays are upserted, never deleted by a sync, so totals keep
 * growing past VRCX's 90-day window; only a link that is no longer on any
 * connection has its cached data dropped.
 */
class VrcxSyncService
{
    /** @var list<string> Things the last sync() could not do but carried on without (see fetchProfiles). */
    private array $warnings = [];

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** An automatic sync is queued when the last one is older than this. */
    public const STALE_AFTER_MINUTES = 15;

    /** After an attempt (success or not), no automatic retry for this long. */
    private const AUTO_COOLDOWN_MINUTES = 10;

    public function isConfigured(User $user): bool
    {
        return $user->vrchat_user_id_definition_id !== null && ($this->isSealed($user) || VrcxClient::forUser($user) !== null);
    }

    /** The owner chose to seal the server URL and key in the browser (§0.1): no background sync, the vault must be unlocked. */
    public function isSealed(User $user): bool
    {
        return $user->vrcx_credentials_ciphertext !== null;
    }

    /** @throws VrcxException */
    private function clientFor(User $user, int $timeout, ?string $credentialKey): ?VrcxClient
    {
        if ($this->isSealed($user) && ($credentialKey === null || $credentialKey === '')) {
            throw new VrcxException('Unlock your vault to use your VRCX connection.');
        }

        $client = VrcxClient::forUser($user, $timeout, $credentialKey);

        if ($client === null && $this->isSealed($user)) {
            throw new VrcxException('Your vault could not unlock the VRCX connection. Save the server and key again in Settings.');
        }

        return $client;
    }

    /** Queues a background sync if this owner's data is stale and nobody tried recently. */
    public function maybeQueue(User $user): void
    {
        // Sealed credentials cannot be opened without the owner present: no background sync for them.
        if (! $this->isConfigured($user) || $this->isSealed($user)) {
            return;
        }

        $stale = $user->vrcx_synced_at === null || $user->vrcx_synced_at->lt(now()->subMinutes(self::STALE_AFTER_MINUTES));

        if ($stale && Cache::add("vrcx-auto-sync:{$user->id}", 1, now()->addMinutes(self::AUTO_COOLDOWN_MINUTES))) {
            SyncVrcxData::dispatch($user->id);
        }
    }

    /**
     * @return bool False when another sync of this owner was already running (nothing was done).
     *
     * @throws VrcxException
     */
    public function sync(User $user, ?string $credentialKey = null): bool
    {
        $client = $this->clientFor($user, 15, $credentialKey);
        $definitionId = $user->vrchat_user_id_definition_id;

        if ($client === null || $definitionId === null) {
            throw new VrcxException('Set the VRCX server, an API key and the VRChat user ID field in Settings first.');
        }

        $this->warnings = [];
        $lock = Cache::lock("vrcx-sync:{$user->id}", 300);

        if (! $lock->get()) {
            return false;
        }

        try {
            $this->run($user, $client, $definitionId);
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * Names, pictures, Discord IDs and notes. When VRCX itself fails on this (a 5xx), that is
     * reported as a warning and the rest of the sync (time together, friends) carries on; the
     * previous profile data stays. A bad key, missing scope or unreachable server still stops the sync.
     *
     * @param  list<string>  $ids
     * @return array<string, array{displayName: string, profilePictureUrl: string, avatarThumbnailUrl: string, discordId: ?string, note: ?string}>
     */
    private function fetchProfiles(VrcxClient $client, array $ids): array
    {
        try {
            $profiles = $client->users($ids);
        } catch (VrcxException $e) {
            if (! $e->isServerError()) {
                throw $e;
            }

            $this->warnings[] = 'Names, pictures, Discord IDs and notes could not be fetched, so the previous ones were kept: '.$e->getMessage()
                .' Time together and friends were still synced.';

            return [];
        }

        return $profiles;
    }

    private function run(User $user, VrcxClient $client, string $definitionId): void
    {
        $links = $this->links($user, $definitionId);
        $ids = array_values(array_unique(array_merge([], ...array_values($links))));

        $profiles = $ids === [] ? [] : $this->fetchProfiles($client, $ids);
        $stays = $ids === [] ? [] : $client->timeTogether($ids);

        foreach ($links as $connectionId => $connectionIds) {
            foreach ($connectionIds as $vrchatId) {
                $this->store($user, $connectionId, $vrchatId, $profiles[$vrchatId] ?? null, $stays[$vrchatId] ?? []);
            }
        }

        $this->prune($user, $links);

        if ($user->vrcx_auto_create_friends) {
            try {
                $this->syncFriends($user, $client, $links);
            } catch (VrcxException $e) {
                // VRCX itself failing on the friend list shouldn't undo the rest; a bad key or missing scope still stops the sync.
                if (! $e->isServerError()) {
                    throw $e;
                }

                $this->warnings[] = 'The friend list could not be fetched: '.$e->getMessage().' Everything else was synced.';
            }
        }

        $user->forceFill(['vrcx_synced_at' => now()])->save();
    }

    /**
     * Records the friend list so friends without a connection can get one (the
     * browser links each to a matching connection or creates it: it alone can
     * read the names). Every friend is remembered, so deleting a connection never
     * turns its friend "new" again.
     *
     * @param  array<string, list<string>>  $links
     */
    private function syncFriends(User $user, VrcxClient $client, array $links): void
    {
        $friends = $client->friends();
        $linked = array_flip(array_merge([], ...array_values($links)));

        $holders = [];
        foreach ($links as $connectionId => $connectionIds) {
            foreach ($connectionIds as $linkedId) {
                $holders[$linkedId][] = $connectionId;
            }
        }

        $known = VrchatFriend::where('user_id', $user->id)->get()->keyBy('vrchat_user_id_hash');

        foreach ($friends as $id => $friend) {
            $hash = VrchatUserId::hash($id);
            $row = $known->get($hash);
            $name = $friend['displayName'] !== '' ? $friend['displayName'] : null;
            $picture = $friend['pictureUrl'] !== '' ? $friend['pictureUrl'] : null;

            // The friend list has their current name even when VRCX hasn't cached the user itself.
            if ($name !== null) {
                foreach ($holders[$id] ?? [] as $holderId) {
                    $this->addNameToken($user, $holderId, $name);
                }
            }

            if ($row === null) {
                VrchatFriend::create([
                    'user_id' => $user->id,
                    'vrchat_user_id_hash' => $hash,
                    'vrchat_user_id' => $id,
                    'display_name' => $name,
                    'profile_picture_url' => $picture,
                    'status' => isset($linked[$id]) ? VrchatFriend::CREATED : VrchatFriend::PENDING,
                ]);
            } elseif ($row->status === VrchatFriend::PENDING) {
                // A connection made by hand in the meantime settles it; otherwise keep the name fresh.
                $row->update(isset($linked[$id])
                    ? ['status' => VrchatFriend::CREATED]
                    : ['display_name' => $name ?? $row->display_name, 'profile_picture_url' => $picture ?? $row->profile_picture_url]);
            }
        }
    }

    /**
     * connection id => the VRChat user ids on it.
     *
     * @return array<string, list<string>>
     */
    private function links(User $user, string $definitionId): array
    {
        $links = [];

        $rows = ConnectionAttributeValue::where('attribute_definition_id', $definitionId)
            ->whereHas('connection', fn ($q) => $q->where('user_id', $user->id))
            ->get();

        foreach ($rows as $row) {
            $ids = $this->idsOf($row);

            if ($ids !== []) {
                $links[$row->connection_id] = $ids;
            }
        }

        return $links;
    }

    /**
     * The valid VRChat user ids in one value of the VRChat field.
     *
     * @return list<string>
     */
    private function idsOf(ConnectionAttributeValue $row): array
    {
        $candidates = $row->identifier_list_value ?? [];
        $candidates[] = $row->identifier_value;

        return array_values(array_unique(array_filter(array_map(
            fn ($value) => is_string($value) ? VrchatUserId::normalize($value) : null,
            $candidates,
        ))));
    }

    /**
     * The owner's "Sync now" on one connection: refreshes only the VRChat ids that connection
     * holds, in the request. Each id's profile is fetched with the single-user call, because that
     * is the only one that makes VRCX Headless fall back to VRChat's API for a user it has not
     * cached yet (the bulk POST only ever reads VRCX's cache). VRCX failing (5xx) on a profile or
     * on time together is a warning and the other ids carry on, as in the owner-wide sync; a bad
     * key, missing scope or unreachable server still stops it. Unlike syncConnection() it always
     * fetches, and the owner-wide synced-at stamp is left alone.
     *
     * @throws VrcxException
     */
    public function refreshConnection(User $user, Connection $connection, ?string $credentialKey = null): void
    {
        $client = $this->clientFor($user, 15, $credentialKey);
        $definitionId = $user->vrchat_user_id_definition_id;

        if ($client === null || $definitionId === null) {
            throw new VrcxException('Set the VRCX server, an API key and the VRChat user ID field in Settings first.');
        }

        $this->warnings = [];
        $row = ConnectionAttributeValue::where('connection_id', $connection->id)->where('attribute_definition_id', $definitionId)->first();
        $ids = $row === null ? [] : $this->idsOf($row);

        $unknown = 0;

        foreach ($ids as $vrchatId) {
            $profile = $this->fetchProfile($client, $vrchatId);
            $unknown += $profile === null ? 1 : 0;

            $this->store($user, $connection->id, $vrchatId, $profile, $this->fetchStays($client, $vrchatId));
        }

        if ($unknown > 0) {
            $this->warn(sprintf(
                'VRCX does not know %s of this connection\'s VRChat IDs: not in its cache, and VRChat did not return %s (or VRCX is not logged in, or is being rate limited). VRCX tries again after a few minutes.',
                $unknown === 1 ? 'one' : $unknown,
                $unknown === 1 ? 'it' : 'them',
            ));
        }

        $this->prune($user, $ids === [] ? [] : [$connection->id => $ids], onlyConnection: $connection->id);
    }

    /**
     * One user's profile through the single-user call, null when VRCX does not know them. A VRCX 5xx is a warning, and the previous profile stays.
     *
     * @return array{displayName: string, profilePictureUrl: string, avatarThumbnailUrl: string, discordId: ?string, note: ?string}|null
     */
    private function fetchProfile(VrcxClient $client, string $vrchatId): ?array
    {
        try {
            return $client->user($vrchatId);
        } catch (VrcxException $e) {
            if (! $e->isServerError()) {
                throw $e;
            }

            $this->warn('Names, pictures, Discord IDs and notes could not be fetched, so the previous ones were kept: '.$e->getMessage());

            return null;
        }
    }

    /**
     * One user's shared-instance intervals. A VRCX 5xx is a warning and nothing new is stored for them
     * (stays already stored are never deleted by a sync).
     *
     * @return list<array{start: string, end: string, duration_ms: int, other_player_count: int}>
     */
    private function fetchStays(VrcxClient $client, string $vrchatId): array
    {
        try {
            return $client->timeTogether([$vrchatId])[$vrchatId] ?? [];
        } catch (VrcxException $e) {
            if (! $e->isServerError()) {
                throw $e;
            }

            $this->warn('Time together could not be fetched, so what was stored is unchanged: '.$e->getMessage());

            return [];
        }
    }

    /** Records something the sync carried on without; the same text is only kept once. */
    private function warn(string $message): void
    {
        if (! in_array($message, $this->warnings, true)) {
            $this->warnings[] = $message;
        }
    }

    /**
     * Called when a connection is saved: fetches name, picture and time together for
     * the VRChat ids it now holds, as part of the save, so a freshly entered id shows
     * its profile straight away. Only does anything when the ids differ from what is
     * cached, and never fails the save: a VRCX that is down or slow is logged and the
     * next sync fills it in. Waits at most a few seconds.
     */
    public function syncConnection(User $user, Connection $connection): bool
    {
        $definitionId = $user->vrchat_user_id_definition_id;

        // Best effort on a connection save, which does not carry the credential key: sealed ones are left to the card's own Sync button.
        $client = $this->isSealed($user) ? null : VrcxClient::forUser($user, 8);

        if ($client === null || $definitionId === null) {
            return false;
        }

        $row = ConnectionAttributeValue::where('connection_id', $connection->id)->where('attribute_definition_id', $definitionId)->first();
        $ids = $row === null ? [] : $this->idsOf($row);

        $wanted = array_map(VrchatUserId::hash(...), $ids);
        $cached = ConnectionVrchatProfile::where('connection_id', $connection->id)->pluck('vrchat_user_id_hash')->all();

        if (array_diff($wanted, $cached) === [] && array_diff($cached, $wanted) === []) {
            return false;
        }

        try {
            $profiles = $ids === [] ? [] : $client->users($ids);
            $stays = $ids === [] ? [] : $client->timeTogether($ids);

            foreach ($ids as $vrchatId) {
                $this->store($user, $connection->id, $vrchatId, $profiles[$vrchatId] ?? null, $stays[$vrchatId] ?? []);
            }
        } catch (VrcxException $e) {
            Log::warning('VRCX fetch on save failed: '.$e->getMessage());

            return false;
        } finally {
            // Ids that are no longer on the connection lose their cached data, whatever happened above.
            $this->prune($user, $ids === [] ? [] : [$connection->id => $ids], onlyConnection: $connection->id);
        }

        return true;
    }

    /**
     * Puts a Discord user id into the connection's Discord field (the custom field chosen in
     * Settings). Idempotent, and it only ever adds:
     *   - an identifier list gets the id appended unless it is already there;
     *   - a single identifier is filled when empty, and left alone when it holds anything
     *     (an id someone typed in is never replaced).
     * Nothing happens without a Discord field chosen. Returns whether anything was written.
     */
    private function fillDiscordField(User $user, string $connectionId, ?string $discordId): bool
    {
        $definitionId = $user->discord_user_id_definition_id;

        if ($definitionId === null || $discordId === null || trim($discordId) === '') {
            return false;
        }

        $discordId = trim($discordId);
        $definition = ConnectionAttributeDefinition::where('user_id', $user->id)->whereNull('deleted_at')->find($definitionId);

        if ($definition === null) {
            return false;
        }

        $row = ConnectionAttributeValue::firstOrNew(['connection_id' => $connectionId, 'attribute_definition_id' => $definitionId]);

        if ($definition->type === 'identifier_list') {
            $ids = HighlightWordsResolver::normalize($row->identifier_list_value);

            if (in_array($discordId, $ids, true)) {
                return false;
            }

            $row->identifier_list_value = [...$ids, $discordId];
        } elseif ($definition->type === 'identifier') {
            if (trim((string) $row->identifier_value) !== '') {
                return false;
            }

            $row->identifier_value = $discordId;
        } else {
            return false;
        }

        $row->save();

        return true;
    }

    /**
     * Fills the Discord field from the Discord ids already stored on this owner's profiles,
     * without asking VRCX (used right after the field is chosen, so it doesn't wait for a sync).
     *
     * @return int How many connections were written to.
     */
    public function backfillDiscordField(User $user): int
    {
        if ($user->discord_user_id_definition_id === null) {
            return 0;
        }

        $filled = 0;

        ConnectionVrchatProfile::whereIn('connection_id', $user->connections()->select('id'))->whereNotNull('discord_id')->get()
            ->each(function (ConnectionVrchatProfile $profile) use ($user, &$filled) {
                $filled += $this->fillDiscordField($user, $profile->connection_id, $profile->discord_id) ? 1 : 0;
            });

        return $filled;
    }

    /** Keeps the VRChat display name on the connection as a highlight token (see HighlightWordsResolver::addToken). */
    private function addNameToken(User $user, string $connectionId, string $name): void
    {
        HighlightWordsResolver::addToken($user, $connectionId, $name);
    }

    /**
     * @param  array{displayName: string, profilePictureUrl: string, avatarThumbnailUrl: string, discordId: ?string, note: ?string}|null  $profile  Null when VRCX has not cached this user: the previous values stay.
     * @param  list<array{start: string, end: string, duration_ms: int, other_player_count: int}>  $intervals
     */
    private function store(User $user, string $connectionId, string $vrchatId, ?array $profile, array $intervals): void
    {
        $hash = VrchatUserId::hash($vrchatId);

        $existing = ConnectionVrchatStay::where('connection_id', $connectionId)
            ->where('vrchat_user_id_hash', $hash)
            ->get()
            ->keyBy('dedupe_hash');

        // Stored blocks join the fresh intervals: VRCX only looks back a limited window, and a
        // block that's already merged must stay one block (and keep its key) on every later sync.
        $merged = VrchatStayMerger::merge([
            ...$existing->map(fn (ConnectionVrchatStay $row) => $row->payload)->values()->all(),
            ...$intervals,
        ]);

        $kept = [];
        $changed = false;

        foreach ($merged as $interval) {
            $dedupe = VrchatUserId::hash($vrchatId.'|'.$interval['start']);
            $payload = ['vrchat_user_id' => $vrchatId] + $interval;
            $row = $existing->get($dedupe);
            $kept[$dedupe] = true;

            if ($row === null) {
                ConnectionVrchatStay::create([
                    'connection_id' => $connectionId,
                    'vrchat_user_id_hash' => $hash,
                    'dedupe_hash' => $dedupe,
                    'payload' => $payload,
                ]);
                $changed = true;
            } elseif ($row->payload !== $payload) {
                // An interval that was still open at the last sync has a longer end now, or a neighbour joined it.
                $row->update(['payload' => $payload]);
                $changed = true;
            }
        }

        // Rows a merged block now covers (their own start is no longer a block's start).
        $absorbed = $existing->reject(fn (ConnectionVrchatStay $row, string $key) => isset($kept[$key]));

        if ($absorbed->isNotEmpty()) {
            ConnectionVrchatStay::whereIn('id', $absorbed->pluck('id'))->delete();
            $changed = true;
        }

        if ($changed) {
            // The free page shows these stays, so cached results for this connection's links are stale.
            ShareLinkCache::whereIn('share_link_id', ShareLink::where('connection_id', $connectionId)->select('id'))->delete();
        }

        $record = ConnectionVrchatProfile::firstOrNew(['connection_id' => $connectionId, 'vrchat_user_id_hash' => $hash]);
        $record->vrchat_user_id = $vrchatId;

        if ($profile !== null) {
            $record->display_name = $profile['displayName'] !== '' ? $profile['displayName'] : $record->display_name;
            $record->profile_picture_url = $profile['profilePictureUrl'] !== '' ? $profile['profilePictureUrl'] : null;
            $record->avatar_thumbnail_url = $profile['avatarThumbnailUrl'] !== '' ? $profile['avatarThumbnailUrl'] : null;
            // Replaced by another id, never cleared: VRCX keeps the last one VRChat showed.
            $record->discord_id = $profile['discordId'] ?? $record->discord_id;

            // A note is only kept while it waits to be carried over. One already imported (same text) isn't stored again;
            // a changed one is, so it is offered once more. A missing note (no notes:read scope, or none) changes nothing.
            if ($profile['note'] !== null && self::noteHash($profile['note']) !== $record->note_imported_hash) {
                $record->vrchat_note = $profile['note'];
            }
            $record->profile_fetched_at = now();
        }

        $record->stats = $this->stats($connectionId, $hash);
        $record->save();

        if ($record->display_name !== null) {
            $this->addNameToken($user, $connectionId, $record->display_name);
        }

        // From the stored id, not just this response: VRCX may report nothing this time, and the field may have been chosen after the id was learned.
        $this->fillDiscordField($user, $connectionId, $record->discord_id);
    }

    /**
     * @return array{stays: int, total_ms: int, one_on_one_ms: int, first_at: ?string, last_at: ?string}
     */
    private function stats(string $connectionId, string $hash): array
    {
        $stats = ['stays' => 0, 'total_ms' => 0, 'one_on_one_ms' => 0, 'first_at' => null, 'last_at' => null];

        ConnectionVrchatStay::where('connection_id', $connectionId)
            ->where('vrchat_user_id_hash', $hash)
            ->get()
            ->each(function (ConnectionVrchatStay $stay) use (&$stats) {
                $p = $stay->payload;
                $duration = (int) ($p['duration_ms'] ?? 0);
                $start = (string) ($p['start'] ?? '');
                $end = (string) ($p['end'] ?? '');

                $stats['stays']++;
                $stats['total_ms'] += $duration;
                $stats['one_on_one_ms'] += ((int) ($p['other_player_count'] ?? 1)) === 0 ? $duration : 0;
                $stats['first_at'] = $stats['first_at'] === null || $start < $stats['first_at'] ? $start : $stats['first_at'];
                $stats['last_at'] = $stats['last_at'] === null || $end > $stats['last_at'] ? $end : $stats['last_at'];
            });

        return $stats;
    }

    /**
     * Drops cached data for links that are gone: an id removed from a
     * connection, the field unselected or changed, a connection emptied.
     *
     * @param  array<string, list<string>>  $links
     * @param  string|null  $onlyConnection  Limit the sweep to one connection (the rest of $links is then not considered).
     */
    private function prune(User $user, array $links, ?string $onlyConnection = null): void
    {
        $keep = [];
        foreach ($links as $connectionId => $ids) {
            foreach ($ids as $id) {
                $keep[$connectionId.'|'.VrchatUserId::hash($id)] = true;
            }
        }

        $connectionIds = $onlyConnection !== null ? collect([$onlyConnection]) : $user->connections()->pluck('id');

        ConnectionVrchatProfile::whereIn('connection_id', $connectionIds)->get(['id', 'connection_id', 'vrchat_user_id_hash'])
            ->reject(fn ($p) => isset($keep[$p->connection_id.'|'.$p->vrchat_user_id_hash]))
            ->each(function ($p) {
                ConnectionVrchatStay::where('connection_id', $p->connection_id)->where('vrchat_user_id_hash', $p->vrchat_user_id_hash)->delete();
                $p->delete();
            });
    }

    /** Keyed hash of a VRChat note's text (never the text itself). */
    public static function noteHash(string $note): string
    {
        return VrchatUserId::hash('note:'.$note);
    }

    /**
     * The browser carried these notes over to the connections' encrypted notes: remember
     * which text that was and drop the plaintext. Each entry only counts if the note it
     * names is still exactly the one that was merged, so a note that changed in the
     * meantime stays pending.
     *
     * @param  list<array{connection_id: string, vrchat_user_id: string, note: string}>  $imported
     * @return int How many were settled.
     */
    public function markNotesImported(User $user, array $imported): int
    {
        $settled = 0;

        foreach ($imported as $item) {
            $profile = ConnectionVrchatProfile::whereIn('connection_id', $user->connections()->select('id'))
                ->where('connection_id', $item['connection_id'])
                ->where('vrchat_user_id_hash', VrchatUserId::hash(strtolower(trim($item['vrchat_user_id']))))
                ->first();

            if ($profile === null || $profile->vrchat_note === null || $profile->vrchat_note !== trim($item['note'])) {
                continue;
            }

            $profile->update(['note_imported_hash' => self::noteHash($profile->vrchat_note), 'vrchat_note' => null]);
            $settled++;
        }

        return $settled;
    }

    /**
     * One connection's linked accounts as the page shows them.
     *
     * @return list<array<string, mixed>>
     */
    public function profilesFor(string $connectionId): array
    {
        return array_values(ConnectionVrchatProfile::where('connection_id', $connectionId)->get()
            ->map(fn (ConnectionVrchatProfile $row) => $this->presentProfile($row))
            ->all());
    }

    /** @return array<string, mixed> */
    private function presentProfile(ConnectionVrchatProfile $row): array
    {
        $stats = $row->stats ?? [];

        return [
            'vrchat_user_id' => $row->vrchat_user_id,
            'display_name' => $row->display_name,
            'picture_url' => $row->profile_picture_url ?: $row->avatar_thumbnail_url,
            'discord_id' => $row->discord_id,
            // Present only while the note waits to be carried over to the connection's (encrypted) notes.
            'note' => $row->vrchat_note,
            'stays' => (int) ($stats['stays'] ?? 0),
            'total_ms' => (int) ($stats['total_ms'] ?? 0),
            'one_on_one_ms' => (int) ($stats['one_on_one_ms'] ?? 0),
            'first_at' => $stats['first_at'] ?? null,
            'last_at' => $stats['last_at'] ?? null,
        ];
    }

    /**
     * What the Connections page shows: per connection, each linked account's
     * profile and stats.
     *
     * @return array{configured: bool, sealed: bool, synced_at: ?string, auto_create_friends: bool, pending_friends: int, field: array{id: string, type: string}|null, friends_source_id: ?string, highlight_field_id: ?string, discord_field_id: ?string, profiles: array<string, list<array<string, mixed>>>}
     */
    public function summary(User $user): array
    {
        $profiles = [];

        $rows = ConnectionVrchatProfile::whereIn('connection_id', $user->connections()->select('id'))->get();

        foreach ($rows as $row) {
            $profiles[$row->connection_id][] = $this->presentProfile($row);
        }

        $field = $user->vrchat_user_id_definition_id === null
            ? null
            : $user->connectionAttributeDefinitions()->where('id', $user->vrchat_user_id_definition_id)->first(['id', 'type']);

        return [
            'configured' => $this->isConfigured($user),
            'sealed' => $this->isSealed($user),
            'auto_create_friends' => $user->vrcx_auto_create_friends,
            // Friends waiting for the browser to create their connection (it alone can encrypt a name).
            'pending_friends' => $user->vrcx_auto_create_friends
                ? VrchatFriend::where('user_id', $user->id)->where('status', VrchatFriend::PENDING)->count()
                : 0,
            'friends_source_id' => $user->vrcx_friends_source_id,
            // The custom field the owner picked for Discord user IDs (the connection list marks connections that have one).
            'discord_field_id' => $user->discord_user_id_definition_id,
            // The identifier list holding each connection's highlight tokens: the browser also matches friends against it.
            'highlight_field_id' => $user->highlight_identifier_definition_id,
            'field' => $field === null ? null : ['id' => $field->id, 'type' => $field->type],
            'synced_at' => $user->vrcx_synced_at instanceof Carbon ? $user->vrcx_synced_at->toIso8601String() : null,
            'profiles' => $profiles,
        ];
    }
}
