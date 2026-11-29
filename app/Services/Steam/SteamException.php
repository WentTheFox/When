<?php

namespace App\Services\Steam;

/**
 * A Steam Web API call failed. The message is safe to show the owner: it never contains the API key (Steam takes it in
 * the query string, so an HTTP library's own error text would). `keyRejected` means Steam refused the key (revoked or
 * mistyped); `friendsPrivate` means the friends list is not public.
 */
class SteamException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly bool $keyRejected = false,
        public readonly bool $friendsPrivate = false,
    ) {
        parent::__construct($message);
    }
}
