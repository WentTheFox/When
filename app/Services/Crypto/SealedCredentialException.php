<?php

namespace App\Services\Crypto;

/** Fixed, key-free messages only: this exception can end up in a response or a log line. */
class SealedCredentialException extends \RuntimeException {}
