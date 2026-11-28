<?php

namespace App\Services;

use App\Exceptions\CatalogSyncFailed;
use App\Exceptions\ProviderRequestNotSent;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CatalogSync
{
    public function refreshForCheckout(Product $product): void
    {
        if (Settings::demo() || ($product->synced_at && $product->synced_at->gte(now()->subMinutes(15)))) {
            return;
        }
        $provider = app(Provider::class)->forProduct($product);
        $cooldown = $provider->settingKey('catalog:checkout-refresh-cooldown');
        $message = 'Product availability could not be refreshed. Please try again shortly.';
        if (Cache::has($cooldown)) {
            throw ValidationException::withMessages(['product' => $message]);
        }
        try {
            $provider->sync();
        } catch (CatalogSyncFailed $exception) {
            if ($exception->reason !== 'busy') {
                Cache::put($cooldown, true, 30);
            }
            throw ValidationException::withMessages(['product' => $message]);
        }
        $product->refresh();
    }

    public function run(Provider $provider, bool $confirmEmpty = false): int
    {
        $lock = Cache::lock($provider->settingKey('provider:catalog-sync'), 120);
        if (! $lock->get()) {
            throw new CatalogSyncFailed('busy', 'Catalog synchronization is already running.', 409);
        }
        $run = (string) Str::uuid();
        $at = now()->toIso8601String();
        $demo = Settings::demo();
        $http = null;
        try {
            $provider->driver();
            Settings::put($provider->settingKey('catalog_sync'), ['run' => $run, 'state' => 'running', 'at' => $at, 'mode' => $demo ? 'sandbox' : 'live']);
            $fingerprint = $provider->fingerprint();
            $items = [];
            if (! $demo) {
                $response = $provider->request('products', expectedFingerprint: $fingerprint);
                $http = $response['_http'] ?? null;
                if ($http !== 200) {
                    throw new CatalogSyncFailed('http_status', 'Supplier catalog request failed. The previous catalog was retained.');
                }
                $items = $this->normalize($response, $confirmEmpty);
            }
            $count = DB::transaction(function () use ($provider, $fingerprint, $items, $demo, $run, $at, $http): int {
                if ($provider->fingerprint() !== $fingerprint || Settings::demo() !== $demo) {
                    throw new CatalogSyncFailed('credentials_changed', 'Supplier credentials or mode changed during synchronization. Retry with the current configuration.', 409);
                }
                if ((Settings::get($provider->settingKey('catalog_sync'))['run'] ?? null) !== $run) {
                    throw new CatalogSyncFailed('superseded', 'A newer catalog synchronization superseded this attempt.', 409);
                }
                if ($demo) {
                    $query = app(SupplierCatalog::class)->products($provider->supplier());
                    $query->update(['synced_at' => now()]);
                    $count = $query->count();
                } else {
                    DB::table('categories')->insertOrIgnore(['name' => 'Digital services', 'slug' => 'digital-services', 'created_at' => now(), 'updated_at' => now()]);
                    $count = app(SupplierCatalog::class)->synchronize($provider->supplier(), $items);
                }
                Settings::put($provider->settingKey('last_sync'), now()->toIso8601String());
                Settings::put($provider->settingKey('catalog_sync'), ['run' => $run, 'state' => 'completed', 'at' => $at, 'finished_at' => now()->toIso8601String(), 'mode' => $demo ? 'sandbox' : 'live', 'count' => $count, 'http_status' => $http]);
                Settings::audit('catalog.sync', 'provider', ['count' => $count, 'mode' => $demo ? 'sandbox' : 'live']);

                return $count;
            });

            return $count;
        } catch (Throwable $exception) {
            $safe = $exception instanceof CatalogSyncFailed ? $exception : ($exception instanceof ProviderRequestNotSent ? new CatalogSyncFailed('not_sent', 'Supplier catalog request was not sent. Check credentials and request limits.', 503) : new CatalogSyncFailed('sync_failed', 'Catalog synchronization failed. The previous catalog was retained.'));
            DB::transaction(function () use ($provider, $run, $at, $demo, $http, $safe): void {
                if ((Settings::get($provider->settingKey('catalog_sync'))['run'] ?? null) === $run) {
                    Settings::put($provider->settingKey('catalog_sync'), ['run' => $run, 'state' => 'failed', 'at' => $at, 'finished_at' => now()->toIso8601String(), 'mode' => $demo ? 'sandbox' : 'live', 'reason' => $safe->reason, 'message' => $safe->getMessage(), 'http_status' => $http]);
                }
            });
            throw $safe;
        } finally {
            $lock->release();
        }
    }

    public function status(?Provider $provider = null): array
    {
        $provider ??= app(Provider::class);
        $attempt = Settings::get($provider->settingKey('catalog_sync'), []);
        $attempt = is_array($attempt) ? $attempt : [];

        return [...array_intersect_key($attempt, array_flip(['state', 'at', 'finished_at', 'mode', 'count', 'reason', 'message', 'http_status'])), 'last_success_at' => Settings::get($provider->settingKey('last_sync')), 'empty_confirmation_required' => ($attempt['state'] ?? null) === 'failed' && ($attempt['reason'] ?? null) === 'empty_catalog'];
    }

    public function observation(array $check, ?Provider $provider = null): array
    {
        $status = $this->status($provider);
        if (($status['state'] ?? null) === 'failed') {
            $check['status'] = 'warning';
            $check['detail'] = 'The latest catalog synchronization failed. The previous catalog was retained.';
        } elseif (($status['state'] ?? null) === 'running') {
            try {
                if (! is_string($status['at'] ?? null) || trim($status['at']) === '') {
                    throw new \InvalidArgumentException;
                }
                $date = CarbonImmutable::parse($status['at']);
                if ($date->isFuture() || $date->lt(now()->subMinutes(3))) {
                    $check['status'] = 'warning';
                    $check['detail'] = 'Catalog synchronization has not finished within 3 minutes.';
                }
            } catch (Throwable) {
                $check['status'] = 'warning';
                $check['detail'] = 'Catalog synchronization observation is invalid.';
            }
        }

        return $check;
    }

    private function normalize(array $response, bool $confirmEmpty): array
    {
        if (($response['_catalog_oversized'] ?? false) === true) {
            throw new CatalogSyncFailed('catalog_too_large', 'Supplier catalog exceeds the supported parsing size. The previous catalog was retained.');
        }
        if (($response['_valid_json'] ?? null) !== true || ($response['_catalog_products_list'] ?? null) !== true || ($response['success'] ?? null) !== true || ! is_array($response['products'] ?? null) || ! array_is_list($response['products']) || count($response['products']) > 10000) {
            throw new CatalogSyncFailed('invalid_envelope', 'Supplier catalog format is invalid. The previous catalog was retained.');
        }
        $source = $response['products'];
        if (array_key_exists('walletCurrency', $response) && ! in_array($response['walletCurrency'], ['VND', 'USD', 'USDT'], true)) {
            throw new CatalogSyncFailed('invalid_envelope', 'Supplier wallet currency is unsupported. The previous catalog was retained.');
        }
        foreach (['pagination', 'nextCursor', 'nextPage', 'next'] as $key) {
            if (isset($response[$key])) {
                throw new CatalogSyncFailed('partial_catalog', 'A paginated or partial supplier catalog cannot replace the current catalog.');
            }
        }
        foreach (['partial', 'hasMore'] as $key) {
            if (array_key_exists($key, $response) && $response[$key] !== false) {
                throw new CatalogSyncFailed('partial_catalog', 'A paginated or partial supplier catalog cannot replace the current catalog.');
            }
        }
        foreach (['total', 'totalCount'] as $key) {
            if (array_key_exists($key, $response) && (! is_int($response[$key]) || $response[$key] !== count($source))) {
                throw new CatalogSyncFailed('partial_catalog', 'The supplier catalog count is incomplete. The previous catalog was retained.');
            }
        }
        if (! $source && ! $confirmEmpty) {
            throw new CatalogSyncFailed('empty_catalog', 'Supplier returned an empty catalog. Verify this with the supplier before confirming all products unavailable.', 409);
        }
        if ($source && $confirmEmpty) {
            throw new CatalogSyncFailed('catalog_changed', 'The supplier catalog is no longer empty. Close confirmation and synchronize again.', 409);
        }
        $items = [];
        $ids = [];
        foreach ($source as $item) {
            if (! is_array($item) || ! $this->text($item['productId'] ?? null, 255) || trim($item['productId']) !== $item['productId'] || ! $this->text($item['name'] ?? null, 255) || ! in_array($item['productType'] ?? null, ['account', 'slot', 'upgrade_account', 'digital_item'], true) || ! is_array($item['price'] ?? null) || ! in_array($item['price']['currency'] ?? null, ['VND', 'USD', 'USDT'], true) || ! is_array($item['availability'] ?? null) || ! array_key_exists('available', $item['availability']) || ! is_array($item['promotions'] ?? null) || ! array_is_list($item['promotions']) || isset($ids[$item['productId']])) {
                throw new CatalogSyncFailed('invalid_product', 'Supplier catalog has an invalid or duplicate product. The previous catalog was retained.');
            }
            if (array_key_exists('walletCurrency', $response) && $response['walletCurrency'] !== $item['price']['currency']) {
                throw new CatalogSyncFailed('invalid_product', 'Supplier catalog currency does not match its wallet. The previous catalog was retained.');
            }
            $stock = $item['availability']['available'];
            if ($stock !== null && (! $this->whole($stock, 0, 2147483647))) {
                throw new CatalogSyncFailed('invalid_product', 'Supplier availability is invalid. The previous catalog was retained.');
            }
            try {
                $amount = app(OrderCosts::class)->decimal($item['price']['amount'] ?? null, 'native_amount');
            } catch (Throwable) {
                throw new CatalogSyncFailed('invalid_product', 'Supplier price is invalid. The previous catalog was retained.');
            }
            if (isset($item['description']) && (! is_string($item['description']) || mb_strlen($item['description']) > 20000)) {
                throw new CatalogSyncFailed('invalid_product', 'Supplier description is invalid. The previous catalog was retained.');
            }
            foreach ($item['promotions'] as $promotion) {
                if (! is_array($promotion) || array_is_list($promotion)) {
                    throw new CatalogSyncFailed('invalid_product', 'Supplier promotion format is invalid. The previous catalog was retained.');
                }
            }
            $requirements = $this->requirements($item);
            $ids[$item['productId']] = true;
            $items[] = ['productId' => $item['productId'], 'name' => trim($item['name']), 'description' => $item['description'] ?? trim($item['name']), 'productType' => $item['productType'], 'price' => ['amount' => $amount, 'currency' => $item['price']['currency']], 'availability' => ['available' => $stock === null ? null : (int) $stock], 'purchaseRequirements' => $requirements, 'promotions' => array_map(fn (array $promotion): array => array_intersect_key($promotion, array_flip(['type', 'minQty', 'percent', 'bonusQty'])), $item['promotions'])];
        }

        return $items;
    }

    private function requirements(array $item): array
    {
        $requirements = array_key_exists('purchaseRequirements', $item) ? $item['purchaseRequirements'] : [];
        $bad = ! is_array($requirements) || ($requirements && array_is_list($requirements));
        if (! $bad) {
            $bad = (bool) array_diff(array_keys($requirements), ['customerEmail', 'customerAccounts', 'slotMonths', 'quantityFixed', 'allowedMonths', 'activationIdentifier', 'digitalDelivery', 'minQuantity', 'maxQuantity', 'purchaseTerms', 'activationUrl']);
            foreach (['customerEmail', 'customerAccounts', 'slotMonths', 'activationIdentifier', 'digitalDelivery'] as $key) {
                $bad = $bad || (array_key_exists($key, $requirements) && ! is_bool($requirements[$key]));
            }
            foreach (['minQuantity', 'maxQuantity'] as $key) {
                if (array_key_exists($key, $requirements)) {
                    if (! $this->whole($requirements[$key], 1, 10000) || $item['productType'] !== 'digital_item') {
                        $bad = true;
                    } else {
                        $requirements[$key] = (int) $requirements[$key];
                    }
                }
            }
            $bad = $bad || ($requirements['minQuantity'] ?? 1) > ($requirements['maxQuantity'] ?? 100);
            if (array_key_exists('purchaseTerms', $requirements)) {
                $bad = $bad || $item['productType'] !== 'digital_item' || ! is_string($requirements['purchaseTerms']) || mb_strlen($requirements['purchaseTerms']) > 20000;
            }
            if (array_key_exists('activationUrl', $requirements)) {
                $url = $requirements['activationUrl'];
                $bad = $bad || $item['productType'] !== 'digital_item' || ! is_string($url) || strlen($url) > 2048
                    || ($url !== '' && (! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null));
            }
            if (array_key_exists('quantityFixed', $requirements)) {
                if (! $this->whole($requirements['quantityFixed'], 1, 100)) {
                    $bad = true;
                } else {
                    $requirements['quantityFixed'] = (int) $requirements['quantityFixed'];
                }
            }
            if (array_key_exists('allowedMonths', $requirements)) {
                $months = $requirements['allowedMonths'];
                $bad = $bad || ! is_array($months) || ! array_is_list($months) || ! $months;
                if (is_array($months)) {
                    $bad = $bad || count(array_unique($months, SORT_REGULAR)) !== count($months);
                    $normalizedMonths = [];
                    foreach ($months as $month) {
                        if (! $this->whole($month, 1, 120)) {
                            $bad = true;
                        } else {
                            $normalizedMonths[] = (int) $month;
                        }
                    }
                    $requirements['allowedMonths'] = $normalizedMonths;
                }
            }
            $special = $item['productId'] === 'slot_chatgpt_business';
            $bad = $bad || ((($requirements['activationIdentifier'] ?? false) || ($requirements['digitalDelivery'] ?? false)) && $item['productType'] !== 'digital_item');
            $bad = $bad || (($requirements['activationIdentifier'] ?? false) && ($requirements['quantityFixed'] ?? null) !== 1);
            $bad = $bad || (($requirements['customerAccounts'] ?? false) && $item['productType'] !== 'upgrade_account') || (($requirements['slotMonths'] ?? false) && ! $special) || (isset($requirements['allowedMonths']) && ! $special);
            $bad = $bad || ($special && ($item['productType'] !== 'slot' || ($requirements['slotMonths'] ?? false) !== true || empty($requirements['allowedMonths']) || ($requirements['quantityFixed'] ?? 1) !== 1));
        }
        if ($bad) {
            throw new CatalogSyncFailed('invalid_requirements', 'Supplier purchase requirements are unsupported or invalid. The previous catalog was retained.');
        }

        return $requirements;
    }

    private function text(mixed $value, int $length): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $length && ! preg_match('/[\x00-\x1f]/u', $value);
    }

    private function whole(mixed $value, int $min, int $max): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= $min && $value <= $max && floor($value) === (float) $value;
    }
}
