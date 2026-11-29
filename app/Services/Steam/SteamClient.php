<?php

namespace App\Services\Steam;

use App\Support\SteamUserId;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Talks to the Steam Web API with the owner's own key. Steam takes the key as a query parameter, so every failure is
 * caught here and re-thrown as a SteamException with a fixed message: the key never ends up in an exception, a log
 * line or a response. The host is a constant, never owner input.
 */
class SteamClient
{
    private const BASE = 'https://api.steampowered.com';

    /** GetPlayerSummaries takes at most this many ids per call. */
    public const SUMMARY_BATCH = 100;

    /**
     * The owner's friends: SteamID64 => when the friendship began (null when Steam doesn't say).
     *
     * @return array<string, ?int>
     *
     * @throws SteamException
     */
    public function friends(string $key, string $steamId): array
    {
        $r = $this->get('/ISteamUser/GetFriendList/v1/', $key, ['steamid' => $steamId, 'relationship' => 'friend']);
        $friends = [];

        foreach ((array) ($r['friendslist']['friends'] ?? []) as $f) {
            $id = is_array($f) ? SteamUserId::normalize(isset($f['steamid']) ? (string) $f['steamid'] : null) : null;

            if ($id !== null) {
                $since = (int) ($f['friend_since'] ?? 0);
                $friends[$id] = $since > 0 ? $since : null;
            }
        }

        return $friends;
    }

    /**
     * Names and avatars, for any number of ids (batched).
     *
     * @param  list<string>  $ids
     * @return array<string, array{name: ?string, avatar: ?string}>
     *
     * @throws SteamException
     */
    public function summaries(string $key, array $ids): array
    {
        $out = [];

        foreach (array_chunk($ids, self::SUMMARY_BATCH) as $chunk) {
            $r = $this->get('/ISteamUser/GetPlayerSummaries/v2/', $key, ['steamids' => implode(',', $chunk)]);

            foreach ((array) ($r['response']['players'] ?? []) as $p) {
                $id = is_array($p) ? SteamUserId::normalize(isset($p['steamid']) ? (string) $p['steamid'] : null) : null;

                if ($id !== null) {
                    $name = trim((string) ($p['personaname'] ?? ''));
                    $out[$id] = [
                        'name' => $name === '' ? null : $name,
                        'avatar' => self::safeAvatar(isset($p['avatarfull']) ? (string) $p['avatarfull'] : null),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * The SteamID64 behind a vanity name, or null when no such profile exists.
     *
     * @throws SteamException
     */
    public function resolveVanity(string $key, string $vanity): ?string
    {
        $r = $this->get('/ISteamUser/ResolveVanityURL/v1/', $key, ['vanityurl' => $vanity]);

        return ((int) ($r['response']['success'] ?? 0)) === 1
            ? SteamUserId::normalize(isset($r['response']['steamid']) ? (string) $r['response']['steamid'] : null)
            : null;
    }

    /** Only an https image from Steam's own CDNs is ever kept: the browser loads it, so nothing else may be put there. */
    public static function safeAvatar(?string $url): ?string
    {
        return $url !== null && preg_match('~^https://[a-z0-9.-]+\.(?:steamstatic\.com|akamaihd\.net)/[^\s"<>]+$~i', $url) === 1 ? $url : null;
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     *
     * @throws SteamException
     */
    private function get(string $path, string $key, array $query): array
    {
        try {
            $response = Http::timeout(15)->acceptJson()->get(self::BASE.$path, ['key' => $key] + $query);
        } catch (ConnectionException) {
            throw new SteamException('Steam could not be reached. Try again in a moment.');
        } catch (RequestException) {
            throw new SteamException('Steam answered with an error. Try again in a moment.');
        }

        $status = $response->status();

        if ($status === 403) {
            throw new SteamException('Steam rejected the API key. Check it at steamcommunity.com/dev/apikey.', $status, keyRejected: true);
        }

        // GetFriendList answers 401 for a profile whose friends list is not public.
        if ($status === 401) {
            throw new SteamException('That profile\'s friends list is private. Set "Friends List" to Public in your Steam privacy settings, then try again.', $status, friendsPrivate: true);
        }

        if ($status === 429) {
            throw new SteamException('Steam asked us to slow down. Try again in a few minutes.', $status);
        }

        if (! $response->successful()) {
            throw new SteamException('Steam answered with an error. Try again in a moment.', $status);
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }
}
