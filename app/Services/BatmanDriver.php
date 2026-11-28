<?php

namespace App\Services;

use App\Exceptions\ProviderRequestNotSent;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

class BatmanDriver implements SupplierDriver
{
    private ?string $lookupKey = null;

    public function configured(#[\SensitiveParameter] array $credentials): bool
    {
        return is_string($credentials['api_key'] ?? null) && trim($credentials['api_key']) !== '';
    }

    public function supportsIdempotency(): bool
    {
        return true;
    }

    public function send(PendingRequest $http, string $baseUrl, #[\SensitiveParameter] array $credentials, string $endpoint, array $data, ?string $idempotency): Response
    {
        $http = $http->withHeaders(['X-Reseller-Key' => $credentials['api_key']]);
        $url = rtrim($baseUrl, '/').'/api/reseller';
        $this->lookupKey = null;
        if ($endpoint === 'products') {
            return $http->get($url.'/products', ['lang' => 'en']);
        }
        if ($endpoint === 'balance') {
            return $http->get($url.'/me');
        }
        if ($endpoint === 'purchase_lookup') {
            $this->lookupKey = $data['idempotency_key'];

            return $http->get($url.'/orders/lookup', ['idempotency_key' => $this->lookupKey, 'limit' => 1]);
        }
        if ($endpoint === 'orders' && $this->identifier($data['orderCode'] ?? null)) {
            return $http->get($url.'/orders/'.$data['orderCode']);
        }
        if ($endpoint === 'purchase' && $this->identifier($data['product_id'] ?? null) && is_string($idempotency) && $idempotency !== '') {
            $body = ['product_id' => $data['product_id'], 'quantity' => $data['quantity'], 'idempotency_key' => $idempotency];
            if (isset($data['activation_identifier'])) {
                $body['activation_identifier'] = $data['activation_identifier'];
            }

            return $http->post($url.'/orders', $body);
        }

        throw new ProviderRequestNotSent('Unsupported Batman API request.');
    }

    /** @return array{body: array, valid: bool, metadata: array} */
    public function normalize(string $text, string $endpoint): array
    {
        $source = json_decode($text, true);
        $typed = json_decode($text);
        $valid = is_object($typed) && is_array($source);
        $metadata = ['_confirmed_no_charge' => false];
        if ($endpoint === 'products') {
            $metadata += ['_catalog_products_list' => false, '_catalog_oversized' => false];
        }
        if ($endpoint === 'orders') {
            $metadata['_orders_list'] = false;
        }
        if (! $valid || ($source['success'] ?? null) !== true) {
            return ['body' => ['success' => false], 'valid' => $valid, 'metadata' => $metadata];
        }
        try {
            $body = match ($endpoint) {
                'products' => $this->catalog($source, $typed),
                'balance' => ['success' => true, 'walletCurrency' => 'USD', 'balance' => app(OrderCosts::class)->decimal($source['wallet_balance'] ?? null, 'balance')],
                'purchase', 'orders' => $this->order($source['order'] ?? null),
                'purchase_lookup' => $this->lookup($source, $typed),
                default => throw new \UnexpectedValueException,
            };
            if ($endpoint === 'products') {
                $metadata['_catalog_products_list'] = true;
            }
            if ($endpoint === 'orders') {
                $body = ['success' => true, 'orders' => [[...$body['order'], 'delivery' => $body['delivery']]]];
                $metadata['_orders_list'] = true;
            }
            if ($endpoint === 'purchase_lookup') {
                $metadata['_confirmed_no_charge'] = $body['_confirmed_no_charge'] ?? false;
                unset($body['_confirmed_no_charge']);
            }

            return ['body' => $body, 'valid' => true, 'metadata' => $metadata];
        } catch (\Throwable) {
            return ['body' => ['success' => false], 'valid' => false, 'metadata' => $metadata];
        }
    }

    private function identifier(mixed $value): bool
    {
        return (is_int($value) && $value > 0) || (is_string($value) && (bool) preg_match('/^[1-9][0-9]{0,18}$/D', $value) && (strlen($value) < 19 || strcmp($value, '9223372036854775807') <= 0));
    }

    private function catalog(array $source, object $typed): array
    {
        if (! is_array($typed->products ?? null) || ! array_is_list($source['products']) || count($source['products']) > 10000) {
            throw new \UnexpectedValueException;
        }
        foreach (['pagination', 'next', 'nextPage', 'nextCursor'] as $key) {
            if (isset($source[$key])) {
                throw new \UnexpectedValueException;
            }
        }
        foreach (['partial', 'hasMore'] as $key) {
            if (isset($source[$key]) && $source[$key] !== false) {
                throw new \UnexpectedValueException;
            }
        }
        foreach (['total', 'totalCount'] as $key) {
            if (isset($source[$key]) && $source[$key] !== count($source['products'])) {
                throw new \UnexpectedValueException;
            }
        }
        $products = [];
        $ids = [];
        foreach ($source['products'] as $item) {
            if (! is_array($item) || ! $this->identifier($item['id'] ?? null) || isset($ids[(string) $item['id']]) || ! is_bool($item['api_test'] ?? null)) {
                throw new \UnexpectedValueException;
            }
            $ids[(string) $item['id']] = true;
            if ($item['api_test']) {
                continue;
            }
            if (! in_array($item['delivery_type'] ?? null, ['stock', 'activation', 'supplier_api'], true)) {
                throw new \UnexpectedValueException;
            }
            $activation = $item['delivery_type'] === 'activation';
            $products[] = ['productId' => (string) $item['id'], 'name' => $item['name'] ?? null, 'description' => $item['description'] ?? '',
                'productType' => 'digital_item', 'price' => ['amount' => app(OrderCosts::class)->decimal($item['price_usd'] ?? null, 'native_amount'), 'currency' => 'USD'],
                'availability' => ['available' => $item['stock'] ?? null], 'promotions' => [],
                'purchaseRequirements' => $activation ? ['activationIdentifier' => true, 'quantityFixed' => 1] : ['digitalDelivery' => true]];
        }

        return ['success' => true, 'walletCurrency' => 'USD', 'products' => $products];
    }

    private function order(mixed $order): array
    {
        if (! is_array($order) || ! $this->identifier($order['id'] ?? null) || ! $this->identifier($order['product_id'] ?? null)
            || ! is_int($order['quantity'] ?? null) || $order['quantity'] < 1 || $order['quantity'] > 10000
            || ! in_array($order['status'] ?? null, ['COMPLETED', 'PAID_PENDING_DELIVERY', 'AWAITING_ACTIVATION_INFO', 'AWAITING_ACTIVATION', 'CANCELLED'], true)
            || ! in_array($order['delivery_type'] ?? null, ['stock', 'activation', 'supplier_api'], true)) {
            throw new \UnexpectedValueException;
        }
        $items = [];
        if ($order['status'] === 'COMPLETED' && $order['delivery_type'] !== 'activation') {
            if (! is_array($order['items'] ?? null) || ! array_is_list($order['items'])) {
                throw new \UnexpectedValueException;
            }
            foreach ($order['items'] as $item) {
                if (! is_array($item) || ! is_string($item['account_data'] ?? null) || trim($item['account_data']) === '' || strlen($item['account_data']) > 100000) {
                    throw new \UnexpectedValueException;
                }
                $items[] = $item['account_data'];
            }
        }
        $status = match ($order['status']) {
            'COMPLETED' => 'completed',
            'PAID_PENDING_DELIVERY', 'AWAITING_ACTIVATION_INFO', 'AWAITING_ACTIVATION' => 'paid',
            default => 'review_required',
        };

        return ['success' => true, 'order' => ['orderCode' => (string) $order['id'], 'status' => $status, 'productId' => (string) $order['product_id'], 'productType' => 'digital_item', 'quantity' => $order['quantity'], 'activationRequired' => $order['delivery_type'] === 'activation'],
            'payment' => ['currency' => 'USD', 'amount' => app(OrderCosts::class)->decimal($order['amount_usd'] ?? null, 'native_cost')],
            'delivery' => ['items' => $items, 'message' => $order['delivery_type'] === 'activation' && $status === 'completed' ? 'Supplier confirmed activation.' : null]];
    }

    private function lookup(array $source, object $typed): array
    {
        if (! is_array($typed->results ?? null) || count($source['results']) !== 1 || ($source['total'] ?? null) !== 1 || $this->lookupKey === null) {
            throw new \UnexpectedValueException;
        }
        $result = $source['results'][0];
        if (! is_array($result) || ($result['idempotency_key'] ?? null) !== $this->lookupKey) {
            throw new \UnexpectedValueException;
        }
        if (($result['request_status'] ?? null) === 'failed_no_charge' && array_key_exists('order', $result) && $result['order'] === null) {
            return ['success' => false, '_confirmed_no_charge' => true];
        }
        if (($result['request_status'] ?? null) !== 'completed'
            || (isset($result['order']['idempotency_key']) && $result['order']['idempotency_key'] !== $this->lookupKey)) {
            throw new \UnexpectedValueException;
        }

        return $this->order($result['order']);
    }
}
