<?php

namespace Tests\Unit\Crypto;

use App\Services\Crypto\SealedCredential;
use App\Services\Crypto\SealedCredentialException;
use PHPUnit\Framework\TestCase;

class SealedCredentialTest extends TestCase
{
    private function key(): string
    {
        return base64_encode(random_bytes(32));
    }

    public function test_a_sealed_value_opens_only_with_its_own_key(): void
    {
        $key = $this->key();
        $blob = SealedCredential::seal('secret-token', $key);

        $this->assertStringNotContainsString('secret-token', $blob);
        $this->assertSame('secret-token', SealedCredential::open($blob, $key));

        $this->expectException(SealedCredentialException::class);
        SealedCredential::open($blob, $this->key());
    }

    public function test_json_round_trips(): void
    {
        $key = $this->key();

        $this->assertSame(['access' => 'a', 'refresh' => 'r'], SealedCredential::openJson(SealedCredential::sealJson(['access' => 'a', 'refresh' => 'r'], $key), $key));
    }

    public function test_a_malformed_key_is_refused_without_echoing_it(): void
    {
        try {
            SealedCredential::seal('x', 'not-a-key');
            $this->fail('expected an exception');
        } catch (SealedCredentialException $e) {
            $this->assertStringNotContainsString('not-a-key', $e->getMessage());
        }
    }

    public function test_a_tampered_blob_is_refused(): void
    {
        $key = $this->key();
        $blob = base64_decode(SealedCredential::seal('x', $key));
        $blob[15] = $blob[15] ^ "\x01";

        $this->expectException(SealedCredentialException::class);
        SealedCredential::open(base64_encode($blob), $key);
    }
}
