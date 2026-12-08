<?php

namespace App\Services;

use App\Exceptions\ProviderRequestNotSent;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class Provider
{
    public const MAX_RESPONSE_BYTES = 8388608;

    public const CATALOG_MAX_BYTES = self::MAX_RESPONSE_BYTES;

    private ?Supplier $selectedSupplier = null;

    private bool $originalOrder = false;

    public function supplier(): Supplier
    {
        return $this->selectedSupplier === null
            ? Supplier::where('code', 'canboso')->firstOrFail()
            : Supplier::findOrFail($this->selectedSupplier->id);
    }

    public function forSupplier(Supplier|int|null $supplier): self
    {
        $provider = clone $this;
        $provider->originalOrder = false;
        $provider->selectedSupplier = $supplier instanceof Supplier ? $supplier : ($supplier === null ? null : Supplier::findOrFail($supplier));

        return $provider;
    }

    public function forProduct(Product $product): self
    {
        return $this->forSupplier($product->supplier_id);
    }

    public function forOrder(Order $order): self
    {
        $provider = $this->forSupplier($order->supplier_id);
        $provider->originalOrder = true;

        return $provider;
    }

    public function settingKey(string $key): string
    {
        $supplier = $this->supplier();

        return $supplier->code === 'canboso' ? $key : 'supplier:'.$supplier->id.':'.$key;
    }

    public function driver(bool $allowDisabledLookup = false): SupplierDriver
    {
        $supplier = $this->supplier();
        $class = config('shop.supplier_drivers.'.$supplier->driver);
        if ((! $supplier->enabled && ! $allowDisabledLookup) || ! is_string($class)) {
            throw new ProviderRequestNotSent('This supplier is disabled or its API integration is not available.');
        }

        return app($class);
    }

    public function key(): string
    {
        return (string) ($this->credentials()['api_key'] ?? '');
    }

    public function credentials(): array
    {
        $supplier = $this->supplier();

        return $supplier->credentials ?? ($supplier->code === 'canboso' ? ['api_key' => Settings::get('provider_key', config('shop.provider_key')) ?: ''] : []);
    }

    public function configured(): bool
    {
        $class = config('shop.supplier_drivers.'.$this->supplier()->driver);

        return is_string($class) && app($class)->configured($this->credentials());
    }

    public function fingerprint(): string
    {
        return $this->credentialsFingerprint($this->supplier(), $this->credentials());
    }

    private function credentialsFingerprint(Supplier $supplier, array $credentials): string
    {

        return $supplier->code === 'canboso'
            ? hash('sha256', (string) ($credentials['api_key'] ?? ''))
            : hash('sha256', json_encode([$supplier->id, $supplier->driver, $supplier->base_url, $credentials]));
    }

    public function request(string $endpoint, array $data = [], ?string $idempotency = null, ?string $expectedFingerprint = null, ?\Closure $beforeSend = null, bool $replay = false): array
    {
        $driver = $this->driver($this->originalOrder && $endpoint === 'orders');
        if ($endpoint === 'purchase' && $replay && ! $driver->supportsIdempotency()) {
            throw new ProviderRequestNotSent('This supplier does not support safe purchase replay. Verify the original outcome with the supplier.');
        }
        if ($endpoint === 'purchase' && $replay && $this->supplier()->driver === 'batman') {
            $endpoint = 'purchase_lookup';
            $data = ['idempotency_key' => $idempotency];
            $idempotency = null;
        }
        if ($endpoint === 'purchase' && $replay && $this->supplier()->driver === 'bearai') {
            $endpoint = 'purchase_lookup';
            $data['external_order_id'] = $idempotency;
            $idempotency = null;
        }
        $credentials = $this->credentials();
        $supplier = $this->supplier();
        if ($expectedFingerprint !== null && ! hash_equals($expectedFingerprint, $this->credentialsFingerprint($supplier, $credentials))) {
            throw new ProviderRequestNotSent('Provider credentials changed before dispatch. Reconcile the original request before retrying.');
        }
        if (Settings::demo()) {
            if ($endpoint === 'balance') {
                return ['success' => true, 'walletCurrency' => 'VND', 'balance' => 2500000, 'demo' => true];
            }
            if ($endpoint === 'purchase') {
                $beforeSend?->__invoke();

                return ['_http' => 200, '_valid_json' => true, 'success' => true, 'order' => ['orderCode' => 'DEMO-'.substr($idempotency, 0, 16), 'status' => 'completed'], 'payment' => ['amount' => 50000, 'currency' => 'VND'], 'delivery' => ['accounts' => [['user' => 'demo@example.com', 'password' => 'Demonstration only — no live account', 'otherInfo' => 'Local sandbox fulfillment. No provider charge was made.']]]];
            }

            return ['success' => true, 'orders' => []];
        }
        if (! $driver->configured($credentials)) {
            throw new ProviderRequestNotSent('Provider credentials are not configured.');
        }
        if ($endpoint === 'purchase' && $driver instanceof BearAiDriver) {
            $driver->assertPurchaseAllowed($this->request('products', expectedFingerprint: $expectedFingerprint), $data);
        }
        if ($quiet = Cache::get($this->settingKey('provider_quiet_until'))) {
            throw new ProviderRequestNotSent('Provider is cooling down after a rate limit.', is_int($quiet) ? max(1, $quiet - now()->timestamp) : 12);
        }
        $budget = Cache::lock($this->settingKey('provider:budget'), 5);
        if (! $budget->get()) {
            throw new ProviderRequestNotSent('Provider request budget is busy; try later.', 2);
        }
        try {
            if ($supplier->driver === 'csxstore') {
                $burstKey = $this->settingKey('provider:second');
                if (RateLimiter::tooManyAttempts($burstKey, 3)) {
                    throw new ProviderRequestNotSent('Provider request budget exhausted; try later.', 2);
                }
                RateLimiter::hit($burstKey, 1);
            }
            foreach (['all' => 50, $endpoint => $endpoint === 'purchase' ? 45 : 20] as $scope => $limit) {
                if (RateLimiter::tooManyAttempts($this->settingKey('provider:'.$scope), $limit)) {
                    throw new ProviderRequestNotSent('Provider request budget exhausted; try later.', max(1, RateLimiter::availableIn($this->settingKey('provider:'.$scope)) + 1));
                }
            }
            RateLimiter::hit($this->settingKey('provider:all'), 60);
            RateLimiter::hit($this->settingKey('provider:'.$endpoint), 60);
        } finally {
            $budget->release();
        }
        try {
            $buffer = new ProviderResponseBuffer(self::MAX_RESPONSE_BYTES);
            $handler = app(ProviderTransport::class)->bounded($buffer);
        } catch (\Throwable) {
            throw new ProviderRequestNotSent('Local supplier transport is unavailable.');
        }
        try {
            $response = null;
            $http = Http::acceptJson()->connectTimeout(8)->timeout(25)->withoutRedirecting()->setHandler($handler);
            $baseUrl = $supplier->base_url ?? config('shop.provider_url');
            $beforeSend?->__invoke();
            try {
                $response = $driver->send($http, $baseUrl, $credentials, $endpoint, $data, $idempotency);
            } catch (\Throwable) {
                if (! $buffer->hasExceeded()) {
                    throw new \RuntimeException('Provider connection interrupted; outcome needs reconciliation.');
                }
            }
            $status = $response?->status() ?? $buffer->status();
            if ($status === 429) {
                $retry = trim((string) ($response?->header('Retry-After') ?? $buffer->retryAfter()));
                try {
                    $seconds = ctype_digit($retry) ? (int) $retry : ($retry !== '' ? CarbonImmutable::parse($retry)->timestamp - now()->timestamp : 12);
                } catch (\Throwable) {
                    $seconds = 12;
                }
                $delay = max(12, min(21600, $seconds));
                Cache::put($this->settingKey('provider_quiet_until'), now()->timestamp + $delay, $delay);
            }

            if ($buffer->hasExceeded()) {
                return $this->limitedResponse($endpoint, $status, $buffer->retainedPrefix());
            }
            $text = $response->body();
            if (strlen($text) > self::MAX_RESPONSE_BYTES) {
                return $this->limitedResponse($endpoint, $status, substr($text, 0, 1048576));
            }

            $normalized = $driver->normalize($text, $endpoint);
            if ($endpoint === 'products' && $supplier->driver === 'batman' && in_array(strtolower((string) $response->header('X-Catalog-Stale')), ['true', '1'], true)) {
                $normalized['metadata']['_catalog_products_list'] = false;
            }
            $body = $normalized['body'];
            $valid = $normalized['valid'];
            $metadata = $normalized['metadata'];

            $raw = ! $valid && $endpoint === 'purchase' ? ['_raw_body_base64' => base64_encode(substr($text, 0, 1048576)), '_raw_body_truncated' => strlen($text) > 1048576] : [];

            return [...($valid ? $body : []), ...$raw, ...$metadata, '_http' => $response->status(), '_valid_json' => $valid, '_response_limit_exceeded' => false];
        } finally {
            $buffer->close();
        }
    }

    private function limitedResponse(string $endpoint, ?int $status, string $prefix): array
    {
        $evidence = $endpoint === 'purchase' ? ['_raw_body_base64' => base64_encode($prefix), '_raw_body_truncated' => true] : [];
        $catalog = $endpoint === 'products' ? ['_catalog_products_list' => false, '_catalog_oversized' => true] : [];

        return [...$evidence, ...$catalog, '_http' => $status ?? 0, '_valid_json' => false, '_response_limit_exceeded' => true];
    }

    public function sync(bool $confirmEmpty = false): int
    {
        return app(CatalogSync::class)->run($this, $confirmEmpty);
    }
}
