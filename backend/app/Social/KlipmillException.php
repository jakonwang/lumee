<?php

namespace App\Social;

use RuntimeException;

class KlipmillException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly string $kind = '')
    {
        parent::__construct($message);
    }

    /** Worth trying again later (Klipmill down or busy), rather than a final answer */
    public function transient(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }
}
