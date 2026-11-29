<?php

namespace App\Support;

/**
 * Steam ids as stored in an identifier / identifier_list custom field: SteamID64, 17 digits starting 7656119
 * (individual accounts, public universe). hash() is the keyed stand-in used wherever the (encrypted) id has to be
 * looked up or kept unique. parseProfile() reads what an owner types for "my profile".
 */
final class SteamUserId
{
    public const PATTERN = '/^7656119\d{10}$/';

    /** The canonical (trimmed) id, or null when the text isn't a SteamID64. */
    public static function normalize(?string $value): ?string
    {
        $id = trim((string) $value);

        return preg_match(self::PATTERN, $id) === 1 ? $id : null;
    }

    public static function hash(string $id): string
    {
        return hash_hmac('sha256', 'steam:'.$id, (string) config('app.key'));
    }

    /**
     * What an owner typed for their profile: a SteamID64, a steamcommunity.com/profiles/{id} or /id/{vanity} URL, or
     * a bare vanity name.
     *
     * @return array{id: ?string, vanity: ?string} Exactly one is set, or both null when it's none of those.
     */
    public static function parseProfile(string $input): array
    {
        $input = trim($input);

        if (($id = self::normalize($input)) !== null) {
            return ['id' => $id, 'vanity' => null];
        }

        if (preg_match('~^(?:https?://)?(?:www\.)?steamcommunity\.com/(profiles|id)/([^/?#\s]+)~i', $input, $m) === 1) {
            return $m[1] === 'profiles'
                ? ['id' => self::normalize($m[2]), 'vanity' => null]
                : ['id' => null, 'vanity' => self::vanity($m[2])];
        }

        return ['id' => null, 'vanity' => self::vanity($input)];
    }

    private static function vanity(string $value): ?string
    {
        return preg_match('/^[A-Za-z0-9_-]{2,32}$/', $value) === 1 ? $value : null;
    }
}
