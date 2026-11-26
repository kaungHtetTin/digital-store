<?php

namespace App\Exceptions;

use RuntimeException;

class CatalogSyncFailed extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $httpStatus = 502)
    {
        parent::__construct($message);
    }
}
