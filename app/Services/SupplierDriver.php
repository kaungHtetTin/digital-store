<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

interface SupplierDriver
{
    public function configured(#[\SensitiveParameter] array $credentials): bool;

    public function supportsIdempotency(): bool;

    public function send(PendingRequest $http, string $baseUrl, #[\SensitiveParameter] array $credentials, string $endpoint, array $data, ?string $idempotency): Response;

    /** @return array{body: array, valid: bool, metadata: array} */
    public function normalize(string $text, string $endpoint): array;
}
