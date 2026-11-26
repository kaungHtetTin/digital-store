<?php

namespace App\Exceptions;

use RuntimeException;

class ProviderRequestNotSent extends RuntimeException
{
    public function __construct(string $reason, public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($reason);
    }
}
