<?php

namespace App\Services\Steam;

use App\Support\SteamUserId;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * "Sign in through Steam" (OpenID 2.0, stateless): proves which SteamID64 the visitor controls, with no password and no
 * API key involved. The assertion Steam hands back is only believed after Steam itself confirms it
 * (check_authentication), which also makes Steam forget its nonce, so a replayed assertion fails. The endpoint is a
 * constant, never owner input.
 */
class SteamOpenId
{
    private const ENDPOINT = 'https://steamcommunity.com/openid/login';

    private const NS = 'http://specs.openid.net/auth/2.0';

    private const IDENTIFIER_SELECT = 'http://specs.openid.net/auth/2.0/identifier_select';

    /** Where to send the browser. `$returnTo` must be the exact URL verify() is later given. */
    public function loginUrl(string $returnTo, string $realm): string
    {
        return self::ENDPOINT.'?'.http_build_query([
            'openid.ns' => self::NS,
            'openid.mode' => 'checkid_setup',
            'openid.return_to' => $returnTo,
            'openid.realm' => $realm,
            'openid.identity' => self::IDENTIFIER_SELECT,
            'openid.claimed_id' => self::IDENTIFIER_SELECT,
        ]);
    }

    /**
     * The SteamID64 Steam vouches for, from the raw query string of the return request.
     *
     * @throws SteamException when the assertion is missing, for another site, not from Steam, or not confirmed by Steam
     */
    public function verify(string $rawQuery, string $expectedReturnTo): string
    {
        $params = self::parse($rawQuery);

        if (($params['openid.mode'] ?? null) === 'cancel') {
            throw new SteamException('The Steam sign-in was cancelled.');
        }

        if (($params['openid.ns'] ?? null) !== self::NS
            || ($params['openid.mode'] ?? null) !== 'id_res'
            || ($params['openid.op_endpoint'] ?? null) !== self::ENDPOINT
            // Steam signs return_to; ours must be exactly what we asked for, or the assertion was made for another page.
            || ($params['openid.return_to'] ?? null) !== $expectedReturnTo) {
            throw new SteamException('That Steam sign-in did not check out. Try again.');
        }

        $claimed = $params['openid.claimed_id'] ?? '';

        if (($params['openid.identity'] ?? null) !== $claimed
            || preg_match('~^https://steamcommunity\.com/openid/id/(\d+)$~', $claimed, $m) !== 1
            || ($id = SteamUserId::normalize($m[1])) === null) {
            throw new SteamException('That Steam sign-in did not check out. Try again.');
        }

        $confirm = ['openid.mode' => 'check_authentication'] + array_filter($params, fn (string $key) => str_starts_with($key, 'openid.'), ARRAY_FILTER_USE_KEY);

        try {
            $response = Http::timeout(10)->asForm()->post(self::ENDPOINT, $confirm);
        } catch (ConnectionException) {
            throw new SteamException('Steam could not be reached. Try again in a moment.');
        }

        if (! $response->successful() || preg_match('/^is_valid:true\s*$/m', $response->body()) !== 1) {
            throw new SteamException('Steam did not confirm that sign-in. Try again.');
        }

        return $id;
    }

    /**
     * The query string as sent. PHP's own parsing turns the dots in `openid.mode` into underscores, and Steam signs the
     * names as they are, so it is split by hand.
     *
     * @return array<string, string>
     */
    public static function parse(string $rawQuery): array
    {
        $params = [];

        foreach (explode('&', $rawQuery) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $params[urldecode($name)] = urldecode($value);
        }

        return $params;
    }
}
