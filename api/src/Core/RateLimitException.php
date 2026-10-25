<?php

namespace App\Core;

final class RateLimitException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfter = 60)
    {
        parent::__construct($message);
    }
}
