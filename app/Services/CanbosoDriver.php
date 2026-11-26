<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

class CanbosoDriver implements SupplierDriver
{
    public function supportsIdempotency(): bool
    {
        return true;
    }

    public function configured(#[\SensitiveParameter] array $credentials): bool
    {
        return is_string($credentials['api_key'] ?? null) && trim($credentials['api_key']) !== '';
    }

    public function send(PendingRequest $http, string $baseUrl, #[\SensitiveParameter] array $credentials, string $endpoint, array $data, ?string $idempotency): Response
    {
        $key = $credentials['api_key'];
        $url = rtrim($baseUrl, '/').'/api/v2/telegram-buyer/'.$endpoint;
        if ($idempotency) {
            return $http->withHeaders(['Idempotency-Key' => $idempotency])->post($url, ['key' => $key, ...array_diff_key($data, ['key' => true])]);
        }
        if ($endpoint === 'orders') {
            return $http->withHeaders(['x-buyer-key' => $key])->get($url, $data);
        }

        return $http->get($url, ['key' => $key, ...array_diff_key($data, ['key' => true])]);
    }

    public function normalize(string $text, string $endpoint): array
    {
        $metadata = [];
        if (in_array($endpoint, ['products', 'orders'], true)) {
            $typed = json_decode($text);
            $metadata = $endpoint === 'products'
                ? ['_catalog_products_list' => is_object($typed) && is_array($typed->products ?? null), '_catalog_oversized' => false]
                : ['_orders_list' => is_object($typed) && is_array($typed->orders ?? null)];
        }
        $body = json_decode($text, true);
        $valid = is_array($body) && ! array_is_list($body);

        return ['body' => $valid ? $body : [], 'valid' => $valid, 'metadata' => $metadata];
    }
}
