<?php

namespace App\Services\Crypto;

/**
 * Credentials the browser sealed with a per-credential key from the owner's vault key ring (Discord/Telegram/Steam
 * tokens, optionally VRCX). The server stores the blob and can only open it while a request carries that credential's
 * key; the vault key itself never reaches the server. Wire format is {@see AesGcm}'s (same as resources/js/crypto/aesgcm.ts).
 *
 * The key is only ever a local variable of the caller: never log it, cache it, queue it or store it.
 */
final class SealedCredential
{
    /** @throws SealedCredentialException when the key is malformed or the blob does not open with it */
    public static function open(string $blob, string $keyBase64): string
    {
        try {
            return AesGcm::decrypt(self::rawKey($keyBase64), $blob);
        } catch (DecryptionFailedException) {
            throw new SealedCredentialException('That credential could not be unlocked with the supplied key.');
        }
    }

    /** @throws SealedCredentialException when the key is malformed */
    public static function seal(string $plaintext, string $keyBase64): string
    {
        return AesGcm::encrypt(self::rawKey($keyBase64), $plaintext);
    }

    /** @return array<string, mixed> */
    public static function openJson(string $blob, string $keyBase64): array
    {
        $decoded = json_decode(self::open($blob, $keyBase64), true);

        if (! is_array($decoded)) {
            throw new SealedCredentialException('That credential could not be unlocked with the supplied key.');
        }

        return $decoded;
    }

    /** @param array<string, mixed> $value */
    public static function sealJson(array $value, string $keyBase64): string
    {
        return self::seal(json_encode($value, JSON_THROW_ON_ERROR), $keyBase64);
    }

    private static function rawKey(string $keyBase64): string
    {
        $raw = base64_decode($keyBase64, true);

        if ($raw === false || strlen($raw) !== 32) {
            throw new SealedCredentialException('The credential key is malformed.');
        }

        return $raw;
    }
}
