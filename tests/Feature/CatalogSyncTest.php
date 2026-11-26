<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\CatalogSync;
use App\Services\OperationsMonitor;
use App\Services\Provider;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00 UTC'));
        config(['shop.demo' => true]);
        $this->seed();
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'PRIVATE-CATALOG-BUYER-KEY');
        Http::preventStrayRequests();
    }

    private function row(string $id = 'supplier-new'): array
    {
        return ['productId' => $id, 'name' => 'Supplier ChatGPT', 'description' => 'Supplier description', 'productType' => 'account', 'price' => ['amount' => 50000, 'currency' => 'VND', 'text' => 'Supplier price'], 'availability' => ['available' => 60, 'sold' => 40], 'promotions' => []];
    }

    private function body(array $rows): array
    {
        return ['success' => true, 'walletCurrency' => 'VND', 'products' => $rows];
    }

    private function sync(array $data = []): TestResponse
    {
        return $this->actingAs(User::where('role', 'super_admin')->firstOrFail())->postJson('/api/v1/admin/sync', $data);
    }

    private function rawProducts(): array
    {
        return DB::table('products')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    public function test_complete_sync_preserves_local_merchandising_imports_drafts_and_hides_encrypted_diagnostics(): void
    {
        $existing = Product::firstOrFail();
        $existing->update(['name' => 'Local title', 'description' => 'Local description', 'brand' => 'Local brand', 'price' => 45678, 'featured' => true, 'duration' => 'Local duration', 'duration_prices' => ['1' => 45678], 'image_path' => 'private-artwork.webp', 'translations' => ['my' => ['name' => 'Local translated title']]]);
        $existing->update(['slug' => 'local-product-url', 'sort_order' => 37]);
        $preserved = $existing->only(['name', 'description', 'brand', 'category', 'price', 'featured', 'published', 'subscribable', 'renewal_method', 'duration', 'duration_prices', 'image_path', 'translations', 'slug', 'sort_order']);
        $row = $this->row($existing->provider_id);
        $row['privateEcho'] = 'PRIVATE-UPSTREAM-ECHO';
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response($this->body([$row, $this->row()]))]);

        $this->sync()->assertOk()->assertJsonPath('count', 2);

        $existing->refresh();
        $this->assertSame($preserved, $existing->only(array_keys($preserved)));
        $this->assertSame(60, $existing->stock);
        $this->assertSame('50000', $existing->native_amount);
        $this->assertSame('Supplier description', $existing->catalog_snapshot['product']['description']);
        $this->assertStringNotContainsString('Supplier description', $existing->getRawOriginal('catalog_snapshot'));
        $this->assertStringNotContainsString('PRIVATE-UPSTREAM-ECHO', json_encode($existing->catalog_snapshot));
        $this->assertArrayNotHasKey('catalog_snapshot', $existing->toArray());
        $new = Product::where('provider_id', 'supplier-new')->firstOrFail();
        $this->assertFalse($new->published);
        $this->assertFalse($new->subscribable);
        $this->assertSame(0, $new->price);
        $this->assertSame(0, Product::whereNotIn('id', [$existing->id, $new->id])->where('stock', '!=', 0)->count());
        $this->getJson('/api/v1/bootstrap')->assertJsonMissingPath('products.0.catalog_snapshot');
        $this->assertSame('completed', app(CatalogSync::class)->status()['state']);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    #[DataProvider('failedStatuses')]
    public function test_non_200_transport_status_cannot_be_overridden_by_success_shaped_body(int $status): void
    {
        $before = $this->rawProducts();
        $last = Settings::get('last_sync');
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response([...$this->body([$this->row()]), '_http' => 200, 'key' => 'PRIVATE-ERROR-ECHO'], $status)]);

        $response = $this->sync()->assertStatus(502)->assertJsonPath('code', 'http_status');

        $this->assertSame($before, $this->rawProducts());
        $this->assertSame($last, Settings::get('last_sync'));
        $this->assertSame('failed', Settings::get('catalog_sync')['state']);
        $this->assertSame($response->json('message'), app(CatalogSync::class)->status()['message']);
        $this->assertStringNotContainsString('PRIVATE-ERROR-ECHO', $response->getContent());
        $this->assertStringNotContainsString('PRIVATE-CATALOG-BUYER-KEY', json_encode(app(CatalogSync::class)->status()));
    }

    public static function failedStatuses(): array
    {
        return [[400], [401], [429], [500], [503]];
    }

    #[DataProvider('invalidRows')]
    public function test_one_invalid_or_duplicate_row_prevents_every_write_and_unavailable_sweep(string $field, mixed $value, string $reason = 'invalid_product'): void
    {
        $before = $this->rawProducts();
        $invalid = $this->row('bad-product');
        data_set($invalid, $field, $value);
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response($this->body([$this->row(), $invalid]))]);

        $this->sync()->assertStatus(502)->assertJsonPath('code', $reason);

        $this->assertSame($before, $this->rawProducts());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public static function invalidRows(): array
    {
        return [
            ['productId', 'supplier-new'], ['productId', 42], ['productId', ' '], ['name', []],
            ['productType', 'unknown'], ['price.amount', -1], ['price.amount', true],
            ['price.amount', 'NaN'], ['price.currency', 'MMK'], ['availability', []],
            ['availability.available', -1], ['availability.available', 1.5],
            ['availability.available', '60'], ['promotions', 'bad'],
            ['purchaseRequirements', null, 'invalid_requirements'],
            ['purchaseRequirements.quantityFixed', null, 'invalid_requirements'],
            ['purchaseRequirements.customerEmail', 'true', 'invalid_requirements'],
            ['purchaseRequirements.unknownRequiredInput', true, 'invalid_requirements'],
            ['purchaseRequirements.allowedMonths', [1, 1], 'invalid_requirements'],
            ['purchaseRequirements.customerAccounts', true, 'invalid_requirements'],
            ['purchaseRequirements.slotMonths', true, 'invalid_requirements'],
        ];
    }

    #[DataProvider('invalidEnvelopes')]
    public function test_invalid_and_partial_catalog_envelopes_retain_the_previous_catalog(array|string $body, string $reason): void
    {
        $before = $this->rawProducts();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response($body)]);

        $this->sync()->assertStatus(502)->assertJsonPath('code', $reason);

        $this->assertSame($before, $this->rawProducts());
    }

    public static function invalidEnvelopes(): array
    {
        return [
            [['success' => 'true', 'products' => []], 'invalid_envelope'],
            [['success' => false, 'products' => []], 'invalid_envelope'],
            [['success' => true], 'invalid_envelope'],
            [['success' => true, 'products' => ['key' => []]], 'invalid_envelope'],
            [['success' => true, 'products' => [], 'hasMore' => true], 'partial_catalog'],
            [['success' => true, 'products' => [], 'total' => 1], 'partial_catalog'],
            [['success' => true, 'products' => [], 'pagination' => ['page' => 1]], 'partial_catalog'],
            [['success' => true, 'products' => [], 'nextCursor' => 'next'], 'partial_catalog'],
            ['{"success":true,"products":', 'invalid_envelope'],
        ];
    }

    public function test_empty_catalog_requires_explicit_confirmation_then_only_changes_availability(): void
    {
        $before = $this->rawProducts();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response($this->body([]))]);

        $this->sync()->assertStatus(409)->assertJsonPath('code', 'empty_catalog');

        $this->assertSame($before, $this->rawProducts());
        $this->assertTrue(app(CatalogSync::class)->status()['empty_confirmation_required']);
        $this->sync(['confirm_empty' => true])->assertOk()->assertJsonPath('count', 0);
        $this->assertSame(count($before), Product::count());
        $this->assertSame(0, Product::where('stock', '!=', 0)->count());
        $this->assertSame(array_column($before, 'price'), array_column($this->rawProducts(), 'price'));
        $this->assertFalse(app(CatalogSync::class)->status()['empty_confirmation_required']);
    }

    public function test_empty_confirmation_cannot_apply_a_different_nonempty_response(): void
    {
        $before = $this->rawProducts();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response($this->body([$this->row()]))]);

        $this->sync(['confirm_empty' => true])->assertStatus(409)->assertJsonPath('code', 'catalog_changed');

        $this->assertSame($before, $this->rawProducts());
    }

    public function test_nullable_stock_usd_upgrades_and_documented_business_slot_requirements_are_supported(): void
    {
        $slot = [...$this->row('slot_chatgpt_business'), 'productType' => 'slot', 'availability' => ['available' => null], 'purchaseRequirements' => ['customerEmail' => true, 'slotMonths' => true, 'quantityFixed' => 1.0, 'allowedMonths' => [1.0, 3.0, 6.0, 12.0]]];
        $upgrade = [...$this->row('upgrade-product'), 'productType' => 'upgrade_account', 'purchaseRequirements' => ['customerAccounts' => true], 'availability' => ['available' => null]];
        $slot['price'] = $upgrade['price'] = ['amount' => '12.3400', 'currency' => 'USD'];
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response(json_encode(['success' => true, 'walletCurrency' => 'USD', 'products' => [$slot, $upgrade]], JSON_PRESERVE_ZERO_FRACTION))]);

        $this->sync()->assertOk()->assertJsonPath('count', 2);

        $saved = Product::where('provider_id', 'slot_chatgpt_business')->firstOrFail();
        $this->assertNull($saved->stock);
        $this->assertSame([1, 3, 6, 12], $saved->requirements['allowedMonths']);
        $this->assertSame(1, $saved->requirements['quantityFixed']);
        $this->assertSame('12.3400', $saved->native_amount);
        $this->assertFalse($saved->published);
        $this->assertSame('upgrade_account', Product::where('provider_id', 'upgrade-product')->value('type'));
    }

    public function test_concurrent_sync_is_rejected_without_replacing_running_observation(): void
    {
        Settings::put('catalog_sync', ['run' => 'other', 'state' => 'running', 'at' => now()->toIso8601String()]);
        $lock = Cache::lock('provider:catalog-sync', 120);
        $this->assertTrue($lock->get());

        try {
            $this->sync()->assertStatus(409)->assertJsonPath('code', 'busy');
        } finally {
            $lock->release();
        }

        $this->assertSame('other', Settings::get('catalog_sync')['run']);
        Http::assertNothingSent();
    }

    public function test_credential_rotation_during_request_cannot_commit_old_account_catalog(): void
    {
        $before = $this->rawProducts();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => function () {
            Settings::put('provider_key', 'ROTATED-CATALOG-KEY');

            return Http::response($this->body([$this->row()]));
        }]);

        $this->sync()->assertStatus(409)->assertJsonPath('code', 'credentials_changed');

        $this->assertSame($before, $this->rawProducts());
    }

    public function test_local_edits_made_during_supplier_request_survive_the_sync_commit(): void
    {
        $product = Product::firstOrFail();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => function () use ($product) {
            $product->update(['price' => 99123, 'name' => 'Edited during supplier request']);

            return Http::response($this->body([$this->row($product->provider_id)]));
        }]);

        $this->sync()->assertOk();

        $this->assertSame(99123, $product->fresh()->price);
        $this->assertSame('Edited during supplier request', $product->fresh()->name);
    }

    public function test_transport_or_transaction_failure_leaves_products_and_last_success_untouched(): void
    {
        $before = $this->rawProducts();
        $last = Settings::get('last_sync');
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => fn () => throw new ConnectionException('PRIVATE-TRANSPORT-DETAIL')]);

        $this->sync()->assertStatus(502)->assertJsonPath('code', 'sync_failed');

        $this->assertSame($before, $this->rawProducts());
        $this->assertSame($last, Settings::get('last_sync'));
        DB::statement("CREATE TRIGGER fixture_catalog_failure BEFORE UPDATE ON products BEGIN SELECT RAISE(ABORT, 'synthetic catalog write failure'); END");
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response($this->body([$this->row()]))]);
        $this->sync()->assertStatus(502)->assertJsonPath('code', 'sync_failed');
        $this->assertSame($before, $this->rawProducts());
        $this->assertSame($last, Settings::get('last_sync'));
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_catalog_failure_warns_even_when_last_success_is_recent_and_recovery_clears_it(): void
    {
        Settings::put('catalog_sync', ['state' => 'failed', 'reason' => 'http_status']);
        $checks = fn (): array => array_column(app(OperationsMonitor::class)->snapshot()['checks'], null, 'id');

        $this->assertSame('warning', $checks()['catalog']['status']);
        config(['shop.demo' => true]);
        $this->artisan('shop:sync')->assertSuccessful();
        $this->assertSame('ok', $checks()['catalog']['status']);
        $this->assertSame('sandbox', app(CatalogSync::class)->status()['mode']);
        Http::assertNothingSent();
    }

    public function test_cli_sync_fails_safely_and_requires_the_explicit_empty_option(): void
    {
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response($this->body([]))]);

        $this->artisan('shop:sync')->assertFailed();
        $this->assertTrue(app(CatalogSync::class)->status()['empty_confirmation_required']);
        $this->artisan('shop:sync --confirm-empty')->assertSuccessful();

        $this->assertSame('completed', app(CatalogSync::class)->status()['state']);
    }

    public function test_sync_and_metadata_are_restricted_to_catalog_roles_and_confirmation_is_validated(): void
    {
        $this->postJson('/api/v1/admin/sync')->assertUnauthorized();
        $customer = User::where('role', 'customer')->firstOrFail();
        foreach (['customer', 'support', 'finance'] as $role) {
            $customer->update(['role' => $role]);
            $this->actingAs($customer)->postJson('/api/v1/admin/sync', ['confirm_empty' => true])->assertForbidden();
            $this->getJson('/api/v1/admin/data?section=products')->assertForbidden();
        }
        $customer->update(['role' => 'catalog']);
        $this->actingAs($customer)->postJson('/api/v1/admin/sync', ['confirm_empty' => 'yes'])->assertUnprocessable()->assertJsonValidationErrors('confirm_empty');
        $this->getJson('/api/v1/admin/data?section=products')->assertOk()->assertJsonStructure(['catalog_sync' => ['last_success_at', 'empty_confirmation_required']]);
        Http::assertNothingSent();
    }

    public function test_missing_credentials_fail_before_network_and_retain_the_catalog(): void
    {
        $before = $this->rawProducts();
        Settings::put('provider_key', '');

        $this->sync()->assertStatus(503)->assertJsonPath('code', 'not_sent');

        $this->assertSame($before, $this->rawProducts());
        Http::assertNothingSent();
    }

    public function test_json_objects_cannot_masquerade_as_empty_or_number_keyed_product_lists(): void
    {
        $before = $this->rawProducts();
        foreach ([[], [$this->row()]] as $items) {
            Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response(json_encode(['success' => true, 'products' => (object) $items, '_catalog_products_list' => true]))]);

            $this->sync(['confirm_empty' => true])->assertStatus(502)->assertJsonPath('code', 'invalid_envelope');

            $this->assertSame($before, $this->rawProducts());
        }
    }

    public function test_oversized_catalog_is_rejected_before_json_parsing_without_changing_products(): void
    {
        $before = $this->rawProducts();
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/products*' => Http::response(str_repeat(' ', Provider::CATALOG_MAX_BYTES + 1))]);

        $this->sync()->assertStatus(502)->assertJsonPath('code', 'catalog_too_large');

        $this->assertSame($before, $this->rawProducts());
    }

    public function test_sync_observations_warn_for_unfinished_invalid_and_future_runs(): void
    {
        foreach ([now()->subMinutes(4)->toIso8601String(), now()->addMinute()->toIso8601String(), null, 'invalid'] as $at) {
            Settings::put('catalog_sync', ['state' => 'running', 'at' => $at]);

            $check = array_column(app(OperationsMonitor::class)->snapshot()['checks'], null, 'id')['catalog'];

            $this->assertSame('warning', $check['status']);
        }
    }
}
