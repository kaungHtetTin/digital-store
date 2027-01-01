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
        if ($valid && ($body['success'] ?? null) === true) {
            if ($endpoint === 'balance' && ! array_key_exists('walletCurrency', $body) && isset($body['currency'])) {
                $body['walletCurrency'] = $body['currency'];
            }
            if ($endpoint === 'purchase' && ($body['order']['productType'] ?? 'account') === 'account') {
                $body = $this->normalizeAccountDelivery($body);
            }
            if ($endpoint === 'orders' && is_array($body['orders'] ?? null)) {
                foreach ($body['orders'] as &$order) {
                    if (is_array($order) && ($order['productType'] ?? 'account') === 'account') {
                        $order = $this->normalizeAccountDelivery($order);
                    }
                }
                unset($order);
            }
        }

        return ['body' => $valid ? $body : [], 'valid' => $valid, 'metadata' => $metadata];
    }

    private function normalizeAccountDelivery(array $body): array
    {
        if (! is_array($body['delivery']['accounts'] ?? null)) {
            return $body;
        }
        foreach ($body['delivery']['accounts'] as &$account) {
            if (! is_array($account) || ! is_string($account['user'] ?? null)
                || (isset($account['password']) && (! is_string($account['password']) || trim($account['password']) !== ''))) {
                continue;
            }
            $parts = explode('|', $account['user']);
            if (! in_array(count($parts), [2, 3], true) || ! filter_var(trim($parts[0]), FILTER_VALIDATE_EMAIL)
                || trim($parts[1]) === '' || preg_match('/[\r\n\x00]/', $account['user'])
                || (isset($parts[2]) && ! preg_match('/^[A-Z2-7]{16,128}$/iD', trim($parts[2])))) {
                continue;
            }
            $notes = $account['otherInfo'] ?? null;
            if ($notes !== null && ! is_string($notes)) {
                continue;
            }
            $account['user'] = trim($parts[0]);
            $account['password'] = $parts[1];
            if (isset($parts[2])) {
                $account['otherInfo'] = ($notes !== null && $notes !== '' ? $notes."\n" : '').'2FA: '.trim($parts[2]);
            }
        }
        unset($account);

        return $body;
    }
}
