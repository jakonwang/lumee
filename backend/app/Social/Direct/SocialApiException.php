<?php

namespace App\Social\Direct;

use RuntimeException;

/**
 * A platform API refused or failed. transient: worth trying again later (down, busy, rate limited);
 * reconnect: the account's sign-in is no longer valid (expired, revoked, password changed) — sign in again.
 */
class SocialApiException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $transient = false, public readonly bool $reconnect = false)
    {
        parent::__construct($message);
    }
}
