<?php

namespace App\Services;

use App\Exceptions\ProviderRequestNotSent;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

abstract class ResellerApiDriver implements SupplierDriver
{
    protected string $prefix;

    protected string $currency;

    protected string $catalogKey;

    protected string $productIdField;

    protected string $purchaseIdField;

    protected string $priceField;

    protected string $deliveryField;

    protected string $amountField;

    protected string $balanceField;

    protected string $balanceEndpoint;

    protected string $referenceField;

    protected string $emailField;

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
        $http = $http->withHeaders(['X-API-Key' => $credentials['api_key']]);
        $url = rtrim($baseUrl, '/').$this->prefix;
        if ($endpoint === 'products') {
            return $http->get($url.'/products');
        }
        if ($endpoint === 'balance') {
            return $http->get($url.'/'.$this->balanceEndpoint);
        }
        if ($endpoint === 'orders' && $this->reference($data['orderCode'] ?? null)) {
            return $http->get($url.'/order/'.rawurlencode($data['orderCode']));
        }
        if ($endpoint === 'purchase' && $this->identifier($data['product_id'] ?? null) && is_int($data['quantity'] ?? null)
            && $data['quantity'] >= 1 && $data['quantity'] <= 1000 && $this->reference($idempotency)) {
            $body = [$this->purchaseIdField => $this->purchaseIdField === 'product_id' ? (int) $data['product_id'] : (string) $data['product_id'], 'quantity' => $data['quantity'], 'idempotency_key' => $idempotency];
            if (! empty($data['customer_email'])) {
                if ($data['quantity'] !== 1 || ! filter_var($data['customer_email'], FILTER_VALIDATE_EMAIL)) {
                    throw new ProviderRequestNotSent('Email activation requires one valid customer email and quantity one.');
                }
                $body[$this->emailField] = $data['customer_email'];
            }

            return $http->withHeaders(['Idempotency-Key' => $idempotency])->post($url.'/order', $body);
        }

        throw new ProviderRequestNotSent('Unsupported reseller API request.');
    }

    /** @return array{body: array, valid: bool, metadata: array} */
    public function normalize(string $text, string $endpoint): array
    {
        $source = json_decode($text, true);
        $typed = json_decode($text);
        $metadata = ['_confirmed_no_charge' => false];
        if ($endpoint === 'products') {
            $metadata += ['_catalog_products_list' => false, '_catalog_oversized' => false];
        }
        if ($endpoint === 'orders') {
            $metadata['_orders_list'] = false;
        }
        if (! is_object($typed) || ! is_array($source)) {
            return ['body' => [], 'valid' => false, 'metadata' => $metadata];
        }
        if (($source['success'] ?? null) === false) {
            if (array_intersect_key($source, array_flip(['order', 'order_id', 'order_ref', 'internal_order_id', 'products', 'delivered', 'payment', 'total_cost', 'amount_charged', 'pending_approval', 'approval_id']))) {
                return ['body' => [], 'valid' => false, 'metadata' => $metadata];
            }

            $metadata['_confirmed_no_charge'] = $endpoint === 'purchase' && is_string($source['error'] ?? null)
                && ($this->catalogKey === 'services' || in_array($source['error_code'] ?? null, ['AUTH_HEADER_REQUIRED', 'INVALID_API_KEY', 'INSUFFICIENT_BALANCE', 'INVALID_PRODUCT_ID', 'INVALID_QUANTITY', 'CUSTOMER_EMAIL_REQUIRED', 'INVALID_CUSTOMER_EMAIL', 'KEY_BLOCKED', 'ACCOUNT_BLOCKED', 'PRODUCT_NOT_FOUND', 'OUT_OF_STOCK'], true));

            return ['body' => ['success' => false], 'valid' => true, 'metadata' => $metadata];
        }
        try {
            if (! ($endpoint === 'products' && $this->catalogKey === 'services') && ($source['success'] ?? null) !== true) {
                throw new \UnexpectedValueException;
            }
            $body = match ($endpoint) {
                'products' => $this->catalog($source, $typed),
                'balance' => $this->balance($source),
                'purchase', 'orders' => $this->order($source['order'] ?? $source),
                default => throw new \UnexpectedValueException,
            };
            if ($endpoint === 'products') {
                $metadata['_catalog_products_list'] = true;
            }
            if ($endpoint === 'orders') {
                $body = ['success' => true, 'orders' => [[...$body['order'], 'delivery' => $body['delivery']]]];
                $metadata['_orders_list'] = true;
            }

            return ['body' => $body, 'valid' => true, 'metadata' => $metadata];
        } catch (\Throwable) {
            return ['body' => [], 'valid' => false, 'metadata' => $metadata];
        }
    }

    private function identifier(mixed $value): bool
    {
        return (is_int($value) && $value > 0) || (is_string($value) && preg_match('/^[1-9][0-9]{0,18}$/D', $value) === 1
            && (strlen($value) < 19 || strcmp($value, '9223372036854775807') <= 0));
    }

    private function reference(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,120}$/D', $value) === 1;
    }

    private function balance(array $source): array
    {
        if (isset($source['currency']) && $source['currency'] !== $this->currency) {
            throw new \UnexpectedValueException;
        }

        return ['success' => true, 'walletCurrency' => $this->currency, 'balance' => app(OrderCosts::class)->decimal($source[$this->balanceField] ?? null, 'balance')];
    }

    protected function supportsProductType(mixed $type): bool
    {
        return in_array($type, ['account', 'activation', 'manual_activation'], true);
    }

    private function catalog(array $source, object $typed): array
    {
        $items = $source[$this->catalogKey] ?? null;
        if (! is_array($typed->{$this->catalogKey} ?? null) || ! is_array($items) || ! array_is_list($items) || count($items) > 10000) {
            throw new \UnexpectedValueException;
        }
        foreach (['pagination', 'next', 'nextPage', 'nextCursor'] as $key) {
            if (isset($source[$key])) {
                throw new \UnexpectedValueException;
            }
        }
        foreach (['partial', 'hasMore'] as $key) {
            if (array_key_exists($key, $source) && $source[$key] !== false) {
                throw new \UnexpectedValueException;
            }
        }
        foreach (['total', 'totalCount', 'count'] as $key) {
            if (array_key_exists($key, $source) && $source[$key] !== count($items)) {
                throw new \UnexpectedValueException;
            }
        }
        $products = [];
        $ids = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! $this->identifier($item[$this->productIdField] ?? null) || isset($ids[(string) $item[$this->productIdField]])) {
                throw new \UnexpectedValueException;
            }
            $id = (string) $item[$this->productIdField];
            $ids[$id] = true;
            if (! $this->supportsProductType($item['type'] ?? null)) {
                throw new \UnexpectedValueException;
            }
            foreach (['requires_email', 'requires_account', 'requires_activation_email', 'manual_activation', 'is_unlimited', 'queue_supported'] as $field) {
                if (array_key_exists($field, $item) && ! is_bool($item[$field])) {
                    throw new \UnexpectedValueException;
                }
            }
            $email = ($item['requires_email'] ?? false) || ($item['requires_activation_email'] ?? false)
                || ($item['manual_activation'] ?? false) || in_array($item['type'] ?? null, ['activation', 'manual_activation'], true);
            $stock = $item['stock'] ?? null;
            $unlimited = ($item['is_unlimited'] ?? false) || ($email && ($item['queue_supported'] ?? false));
            if ((! $unlimited && (! is_int($stock) || $stock < 0 || $stock > 2147483647))
                || (isset($item['max_quantity']) && (! is_int($item['max_quantity']) || $item['max_quantity'] < 1 || $item['max_quantity'] > 1000))) {
                throw new \UnexpectedValueException;
            }
            $requirements = $email ? ['customerEmail' => true, 'quantityFixed' => 1] : ['digitalDelivery' => true];
            $products[] = ['productId' => $id, 'name' => $item['name'] ?? null, 'description' => $item['description'] ?? '', 'productType' => 'digital_item',
                'price' => ['amount' => app(OrderCosts::class)->decimal($item[$this->priceField] ?? ($this->currency === 'USDT' ? ($item['price_usdt'] ?? null) : null), 'native_amount'), 'currency' => $this->currency],
                'availability' => ['available' => ($item['requires_account'] ?? false) ? 0 : ($unlimited ? null : $stock)], 'promotions' => [],
                'purchaseRequirements' => [...$requirements, 'minQuantity' => 1, 'maxQuantity' => $email ? 1 : ($item['max_quantity'] ?? 1000)]];
        }

        return ['success' => true, 'walletCurrency' => $this->currency, 'products' => $products];
    }

    private function order(array $source): array
    {
        $reference = $source[$this->referenceField] ?? null;
        $id = $source[$this->purchaseIdField] ?? null;
        $quantity = $source['quantity'] ?? null;
        $items = $source[$this->deliveryField] ?? [];
        $status = $source['status'] ?? ($this->deliveryField === 'products' && isset($source['products']) ? 'completed' : null);
        if (! $this->reference($reference) || ! $this->identifier($id) || ! is_int($quantity) || $quantity < 1 || $quantity > 1000
            || ! in_array($status, ['completed', 'pending_activation', 'pending_invite', 'pending', 'processing', 'failed', 'refunded', 'rejected'], true)
            || ! is_array($items) || ! array_is_list($items)) {
            throw new \UnexpectedValueException;
        }
        foreach ($items as $item) {
            if (! is_string($item) || trim($item) === '' || strlen($item) > 100000) {
                throw new \UnexpectedValueException;
            }
        }
        $amount = app(OrderCosts::class)->decimal($source[$this->amountField] ?? $source['amount'] ?? null, 'native_cost');
        $status = match ($status) {
            'completed' => 'completed',
            'pending_activation', 'pending_invite', 'pending', 'processing' => 'paid',
            default => 'review_required',
        };

        return ['success' => true, 'order' => ['orderCode' => $reference, 'status' => $status, 'productId' => (string) $id, 'quantity' => $quantity, 'productType' => 'digital_item', 'activationRequired' => false],
            'payment' => ['amount' => $amount, 'currency' => $this->currency],
            'delivery' => ['items' => $items, 'message' => $status === 'completed' && $items === [] ? 'Supplier confirmed activation.' : null]];
    }
}
