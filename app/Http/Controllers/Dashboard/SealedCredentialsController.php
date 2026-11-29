<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Crypto\SealedCredential;
use App\Services\Crypto\SealedCredentialException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Moves credentials connected before sealing existed (Discord/Telegram/Steam, still server-encrypted) over to the
 * browser-sealed form (§0.1). Only an owner who still has legacy ones gets anything, and only once the browser has sealed
 * them is the server's own copy deleted: the browser takes the plaintext, seals it with a key from the vault key ring, and
 * sends the blobs back with the keys; each is checked to open to exactly what the server held before it replaces it.
 */
class SealedCredentialsController extends Controller
{
    /** The legacy credentials this owner still has in the server-encrypted form (nothing for the ones already sealed). */
    public function legacy(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $out = [];

        if ($user->discord_refresh_token !== null && $user->discord_access_token !== null && $user->discord_credentials_ciphertext === null) {
            $out['discord'] = ['access' => $user->discord_access_token, 'refresh' => $user->discord_refresh_token];
        }

        if ($user->telegram_session !== null && $user->telegram_session_ciphertext === null) {
            $out['telegram'] = ['session' => $user->telegram_session];
        }

        if ($user->steam_api_key !== null && $user->steam_api_key_ciphertext === null) {
            $out['steam'] = ['api_key' => $user->steam_api_key];
        }

        return response()->json((object) $out)->header('Cache-Control', 'no-store');
    }

    /** Stores the sealed blobs and deletes the legacy copies they were made from. */
    public function seal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'discord' => ['sometimes', 'array'],
            'telegram' => ['sometimes', 'array'],
            'steam' => ['sometimes', 'array'],
            '*.ciphertext' => ['required_with:discord,telegram,steam', 'string', 'max:4000'],
            '*.credential_key' => ['required_with:discord,telegram,steam', 'string', 'size:44'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $sealed = [];

        try {
            if (isset($data['discord']) && $user->discord_refresh_token !== null) {
                $opened = SealedCredential::openJson($data['discord']['ciphertext'], $data['discord']['credential_key']);

                if (hash_equals((string) $user->discord_access_token, (string) ($opened['access'] ?? '')) && hash_equals((string) $user->discord_refresh_token, (string) ($opened['refresh'] ?? ''))) {
                    $user->discord_credentials_ciphertext = $data['discord']['ciphertext'];
                    $user->discord_access_token = null;
                    $user->discord_refresh_token = null;
                    $sealed[] = 'discord';
                }
            }

            if (isset($data['telegram']) && $user->telegram_session !== null) {
                if (hash_equals($user->telegram_session, SealedCredential::open($data['telegram']['ciphertext'], $data['telegram']['credential_key']))) {
                    $user->telegram_session_ciphertext = $data['telegram']['ciphertext'];
                    $user->telegram_session = null;
                    $sealed[] = 'telegram';
                }
            }

            if (isset($data['steam']) && $user->steam_api_key !== null) {
                if (hash_equals($user->steam_api_key, SealedCredential::open($data['steam']['ciphertext'], $data['steam']['credential_key']))) {
                    $user->steam_api_key_ciphertext = $data['steam']['ciphertext'];
                    $user->steam_api_key = null;
                    $sealed[] = 'steam';
                }
            }
        } catch (SealedCredentialException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $user->save();

        return response()->json(['sealed' => $sealed]);
    }
}
