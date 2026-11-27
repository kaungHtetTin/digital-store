<?php

namespace App\Services;

use App\Exceptions\ProviderRequestNotSent;
use Brick\Math\BigDecimal;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

class BearAiDriver implements SupplierDriver
{
    private ?string $externalOrderId = null;

    private string $activationUrl = '';

    private ?string $purchaseTerms = null;

    private ?string $maxUnitPrice = null;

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
        $url = rtrim($baseUrl, '/').'/api/v1';
        $this->externalOrderId = null;
        $this->activationUrl = $data['activation_url'] ?? '';
        $this->purchaseTerms = $data['purchase_terms'] ?? null;
        $this->maxUnitPrice = isset($data['max_unit_price']) ? app(OrderCosts::class)->decimal($data['max_unit_price'], 'max_unit_price') : null;
        if ($endpoint === 'products' || $endpoint === 'balance') {
            return $http->get($url.'/'.$endpoint);
        }
        if (in_array($endpoint, ['orders', 'purchase_lookup'], true)) {
            $reference = $data['external_order_id'] ?? $data['orderCode'] ?? null;
            if (! $this->validReference($reference)) {
                throw new ProviderRequestNotSent('The original BearAI order reference is invalid.');
            }
            $this->externalOrderId = $reference;

            return $http->get($url.'/orders/'.$reference);
        }
        if ($endpoint === 'purchase' && $this->validReference($idempotency)) {
            $this->externalOrderId = $idempotency;
            $body = ['product_code' => $data['product_id'], 'quantity' => $data['quantity'], 'external_order_id' => $idempotency,
                'max_unit_price' => app(OrderCosts::class)->decimal($data['max_unit_price'] ?? null, 'max_unit_price')];
            if (($data['accept_purchase_terms'] ?? false) === true) {
                $body['accept_purchase_terms'] = true;
            }

            return $http->post($url.'/buy', $body);
        }

        throw new ProviderRequestNotSent('Unsupported BearAI API request.');
    }

    public function assertPurchaseAllowed(array $response, array $data): void
    {
        if (($response['_http'] ?? null) !== 200 || ($response['_valid_json'] ?? false) !== true || ($response['_catalog_products_list'] ?? false) !== true || ($response['success'] ?? false) !== true) {
            throw new ProviderRequestNotSent('BearAI catalog could not be verified before purchase.');
        }
        $product = collect($response['products'])->firstWhere('productId', $data['product_id']);
        $quantity = $data['quantity'] ?? 0;
        if (! $product || $product['availability']['available'] < $quantity || $quantity < $product['purchaseRequirements']['minQuantity'] || $quantity > $product['purchaseRequirements']['maxQuantity']) {
            throw new ProviderRequestNotSent('BearAI product availability or quantity limits changed. Refresh the catalog.');
        }
        if (BigDecimal::of($product['price']['amount'])->isGreaterThan(app(OrderCosts::class)->decimal($data['max_unit_price'] ?? null, 'max_unit_price'))) {
            throw new ProviderRequestNotSent('BearAI price increased. Refresh the catalog and review the current price.');
        }
        if ($product['purchaseRequirements']['purchaseTerms'] !== ($data['purchase_terms'] ?? '') || $product['purchaseRequirements']['activationUrl'] !== ($data['activation_url'] ?? '')) {
            throw new ProviderRequestNotSent('BearAI activation instructions or purchase terms changed. Review the product again.');
        }
        if ($product['purchaseRequirements']['purchaseTerms'] !== '' && ($data['accept_purchase_terms'] ?? false) !== true) {
            throw new ProviderRequestNotSent('Accept the current BearAI purchase terms before ordering.');
        }
    }

    /** @return array{body: array, valid: bool, metadata: array} */
    public function normalize(string $text, string $endpoint): array
    {
        $source = json_decode($text, true);
        $typed = json_decode($text);
        $valid = is_object($typed) && is_array($source);
        $metadata = ['_confirmed_no_charge' => false, '_bearai_terminal_failed' => false];
        if ($endpoint === 'products') {
            $metadata += ['_catalog_products_list' => false, '_catalog_oversized' => false];
        }
        if ($endpoint === 'orders') {
            $metadata['_orders_list'] = false;
        }
        if (! $valid) {
            return ['body' => [], 'valid' => false, 'metadata' => $metadata];
        }
        if (($source['status'] ?? null) === 'failed' && $this->externalOrderId !== null && ($source['external_order_id'] ?? null) === $this->externalOrderId) {
            $metadata['_bearai_terminal_failed'] = true;
        }
        if (($source['success'] ?? null) !== true) {
            $code = $source['error']['code'] ?? null;
            $metadata['_confirmed_no_charge'] = $endpoint === 'purchase' && ($source['success'] ?? null) === false
                && (! array_key_exists('external_order_id', $source) || $source['external_order_id'] === $this->externalOrderId)
                && ! array_intersect_key($source, array_flip(['order_id', 'cards', 'total_price', 'balance_after', 'payment']))
                && in_array($code, ['invalid_key', 'ip_denied', 'forbidden_scope', 'service_disabled', 'product_not_allowed', 'out_of_stock', 'insufficient_balance', 'quantity_exceeds_limit', 'daily_cap_exceeded', 'price_changed', 'terms_not_accepted', 'bad_request'], true);

            return ['body' => ['success' => false], 'valid' => true, 'metadata' => $metadata];
        }
        try {
            $body = match ($endpoint) {
                'products' => $this->catalog($source, $typed),
                'balance' => ($source['currency'] ?? null) === 'USDT'
                    ? ['success' => true, 'walletCurrency' => 'USDT', 'balance' => app(OrderCosts::class)->decimal($source['balance'] ?? null, 'balance')]
                    : throw new \UnexpectedValueException,
                'purchase', 'purchase_lookup', 'orders' => $this->order($source),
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
            return ['body' => ['success' => false], 'valid' => false, 'metadata' => $metadata];
        }
    }

    private function validReference(mixed $reference): bool
    {
        return is_string($reference) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $reference) === 1;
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
            if (array_key_exists($key, $source) && $source[$key] !== false) {
                throw new \UnexpectedValueException;
            }
        }
        foreach (['total', 'totalCount'] as $key) {
            if (array_key_exists($key, $source) && $source[$key] !== count($source['products'])) {
                throw new \UnexpectedValueException;
            }
        }
        $products = [];
        $ids = [];
        foreach ($source['products'] as $item) {
            if (! is_array($item) || ! is_string($item['product_code'] ?? null) || trim($item['product_code']) === '' || strlen($item['product_code']) > 255 || preg_match('/[\x00-\x1f\x7f]/', $item['product_code'])
                || isset($ids[$item['product_code']]) || ! is_string($item['name'] ?? null) || trim($item['name']) === '' || mb_strlen($item['name']) > 255
                || ! is_bool($item['enabled'] ?? null) || ! is_int($item['stock_count'] ?? null) || $item['stock_count'] < 0 || $item['stock_count'] > 2147483647
                || ! in_array($item['stock'] ?? null, ['in_stock', 'low', 'out'], true) || ! is_string($item['unit_price'] ?? null)
                || ! is_int($item['min_qty'] ?? null) || ! is_int($item['max_qty'] ?? null) || $item['min_qty'] < 1 || $item['max_qty'] < $item['min_qty'] || $item['max_qty'] > 10000
                || ! is_string($item['purchase_terms'] ?? null) || mb_strlen($item['purchase_terms']) > 20000 || ! is_string($item['activation_url'] ?? null)) {
                throw new \UnexpectedValueException;
            }
            $activation = $item['activation_url'];
            if ($activation !== '' && (strlen($activation) > 2048 || ! filter_var($activation, FILTER_VALIDATE_URL) || parse_url($activation, PHP_URL_SCHEME) !== 'https' || parse_url($activation, PHP_URL_USER) !== null || parse_url($activation, PHP_URL_PASS) !== null)) {
                throw new \UnexpectedValueException;
            }
            $ids[$item['product_code']] = true;
            $products[] = ['productId' => $item['product_code'], 'name' => $item['name'], 'description' => $item['name'], 'productType' => 'digital_item',
                'price' => ['amount' => app(OrderCosts::class)->decimal($item['unit_price'], 'native_amount'), 'currency' => 'USDT'],
                'availability' => ['available' => $item['enabled'] && $item['stock'] !== 'out' ? $item['stock_count'] : 0], 'promotions' => [],
                'purchaseRequirements' => ['digitalDelivery' => true, 'minQuantity' => $item['min_qty'], 'maxQuantity' => $item['max_qty'], 'purchaseTerms' => $item['purchase_terms'], 'activationUrl' => $activation]];
        }

        return ['success' => true, 'walletCurrency' => 'USDT', 'products' => $products];
    }

    private function order(array $source): array
    {
        if (($source['status'] ?? null) !== 'success' || $this->externalOrderId === null || ($source['external_order_id'] ?? null) !== $this->externalOrderId
            || ! is_string($source['order_id'] ?? null) || trim($source['order_id']) === '' || strlen($source['order_id']) > 250
            || ! is_string($source['product_code'] ?? null) || ! is_int($source['quantity'] ?? null) || $source['quantity'] < 1 || $source['quantity'] > 10000
            || ! is_string($source['unit_price'] ?? null) || ! is_string($source['total_price'] ?? null)
            || ! is_array($source['cards'] ?? null) || ! array_is_list($source['cards']) || count($source['cards']) !== $source['quantity']) {
            throw new \UnexpectedValueException;
        }
        foreach ($source['cards'] as $card) {
            if (! is_string($card) || trim($card) === '' || strlen($card) > 100000) {
                throw new \UnexpectedValueException;
            }
        }
        $total = app(OrderCosts::class)->decimal($source['total_price'], 'native_cost');
        $unit = app(OrderCosts::class)->decimal($source['unit_price'], 'unit_price');
        if (! BigDecimal::of($unit)->multipliedBy($source['quantity'])->isEqualTo($total)
            || ($this->maxUnitPrice !== null && BigDecimal::of($unit)->isGreaterThan($this->maxUnitPrice))
            || (array_key_exists('purchase_terms', $source) && $this->purchaseTerms !== null && $source['purchase_terms'] !== $this->purchaseTerms)) {
            throw new \UnexpectedValueException;
        }

        return ['success' => true, 'order' => ['orderCode' => $this->externalOrderId, 'providerOrderId' => $source['order_id'], 'status' => 'completed', 'productId' => $source['product_code'], 'quantity' => $source['quantity'], 'productType' => 'digital_item', 'activationRequired' => false],
            'payment' => ['amount' => $total, 'currency' => 'USDT'], 'delivery' => ['items' => $source['cards'], 'activation_url' => $this->activationUrl]];
    }
}
