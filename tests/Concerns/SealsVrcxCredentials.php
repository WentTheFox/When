<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Services\Crypto\SealedCredential;

/** What the browser sends when the owner saves the VRCX server address and key: sealed, with the key that opens it. */
trait SealsVrcxCredentials
{
    /** The 32-byte key of this credential as the browser would send it with a request (base64). */
    private const VRCX_CK = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function sealedPayload(string $url = 'https://vrcx.example.test', string $key = 'vrcx_key_secret', array $extra = []): array
    {
        return [
            'vrcx_credentials_ciphertext' => SealedCredential::sealJson(['base_url' => $url, 'api_key' => $key], self::VRCX_CK),
            'credential_key' => self::VRCX_CK,
        ] + $extra;
    }

    /** @return array{base_url: string, api_key: string} */
    private function openVrcx(User $user): array
    {
        /** @var array{base_url: string, api_key: string} */
        return SealedCredential::openJson((string) $user->refresh()->vrcx_credentials_ciphertext, self::VRCX_CK);
    }
}
