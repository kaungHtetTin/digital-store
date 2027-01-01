<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BulkPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['shop.demo' => true]);
        $this->seed();
        Settings::put('fx_VND', '1');
        $this->actingAs(User::where('email', 'admin@nexa.test')->firstOrFail());
    }

    private function preview(array $ids, array $extra = []): array
    {
        return $this->postJson('/api/v1/admin/pricing/preview', ['product_ids' => $ids, 'type' => 'fixed', 'markup' => '0', 'increment' => 100, ...$extra])->assertOk()->json();
    }

    public function test_all_products_scope_previews_and_updates_more_than_two_hundred_products_across_pages(): void
    {
        $template = Product::firstOrFail();
        for ($index = 0; $index < 205; $index++) {
            $product = $template->replicate();
            $product->fill(['provider_id' => 'bulk-'.$index, 'slug' => 'bulk-'.$index, 'native_amount' => '100', 'native_currency' => 'VND', 'price' => 999]);
            $product->save();
        }
        $total = Product::count();
        $before = Product::pluck('price', 'id')->all();
        $this->getJson('/api/v1/admin/data?section=products')->assertOk()->assertJsonCount(25, 'products')->assertJsonPath('page.total', $total);

        $preview = $this->postJson('/api/v1/admin/pricing/preview', ['scope' => 'all', 'status' => 'draft', 'page' => 2, 'per_page' => 25, 'type' => 'fixed', 'markup' => 25, 'increment' => 1])
            ->assertOk()->assertJsonCount($total, 'rows')->assertJsonPath('total', $total)->json();
        $this->assertSame($before, Product::pluck('price', 'id')->all());

        $this->postJson('/api/v1/admin/pricing/apply', ['token' => $preview['token']])->assertOk();
        foreach ($preview['rows'] as $row) {
            $this->assertSame($row['new'], Product::findOrFail($row['id'])->price);
        }
        $this->assertSame(205, Product::where('provider_id', 'like', 'bulk-%')->where('price', 125)->count());
        $this->assertSame($total, DB::table('audit_logs')->where('action', 'product.bulk_price')->count());
    }

    public function test_filtered_scope_uses_the_same_combined_filters_as_the_product_list_across_pages(): void
    {
        $template = Product::firstOrFail();
        $ids = [];
        for ($index = 0; $index < 32; $index++) {
            $product = $template->replicate();
            $product->fill(['provider_id' => 'filtered-'.$index, 'slug' => 'filtered-'.$index, 'name' => 'Filter target '.$index, 'category' => 'Bulk category', 'brand' => 'Bulk brand', 'native_currency' => 'VND', 'native_amount' => '100', 'price' => 500, 'stock' => 2, 'featured' => false, 'published' => false]);
            $product->save();
            $ids[] = $product->id;
        }
        $excluded = $template->replicate();
        $excluded->fill(['provider_id' => 'filtered-excluded', 'slug' => 'filtered-excluded', 'name' => 'Filter target excluded', 'category' => 'Bulk category', 'brand' => 'Other brand', 'price' => 500, 'featured' => false, 'published' => false]);
        $excluded->save();
        $filters = ['search' => 'Filter target', 'category' => 'Bulk category', 'brand' => 'Bulk brand', 'supplier_id' => $template->supplier_id, 'currency' => 'VND', 'featured' => '0', 'status' => 'draft', 'availability' => 'in_stock', 'min_price' => 500, 'max_price' => 500, 'from' => now()->timezone('Asia/Rangoon')->toDateString(), 'to' => now()->timezone('Asia/Rangoon')->toDateString(), 'page' => 2];
        $this->getJson('/api/v1/admin/data?section=products&'.http_build_query($filters))->assertOk()->assertJsonCount(7, 'products')->assertJsonPath('page.total', 32);

        $preview = $this->postJson('/api/v1/admin/pricing/preview', [...$filters, 'scope' => 'filtered', 'type' => 'fixed', 'markup' => 25, 'increment' => 1])
            ->assertOk()->assertJsonCount(32, 'rows')->json();
        $this->assertSame($ids, array_column($preview['rows'], 'id'));
        $this->postJson('/api/v1/admin/pricing/apply', ['token' => $preview['token']])->assertOk();
        $this->assertSame(32, Product::whereIn('id', $ids)->where('price', 125)->count());
        $this->assertSame(500, $excluded->fresh()->price);
    }

    public function test_filtered_scope_rejects_invalid_filters_and_empty_matches_without_writes(): void
    {
        $payload = ['scope' => 'filtered', 'type' => 'fixed', 'markup' => 0, 'increment' => 1];
        $this->postJson('/api/v1/admin/pricing/preview', [...$payload, 'min_price' => 100, 'max_price' => 99])->assertUnprocessable()->assertJsonValidationErrors('max_price');
        $this->postJson('/api/v1/admin/pricing/preview', [...$payload, 'status' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson('/api/v1/admin/pricing/preview', [...$payload, 'search' => 'no-product-matches-this'])->assertUnprocessable();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_price']);
    }

    public function test_all_products_preview_rejects_a_changed_product_beyond_the_first_page(): void
    {
        $template = Product::firstOrFail();
        for ($index = 0; $index < 26; $index++) {
            $product = $template->replicate();
            $product->fill(['provider_id' => 'stale-'.$index, 'slug' => 'stale-'.$index]);
            $product->save();
        }
        $preview = $this->postJson('/api/v1/admin/pricing/preview', ['scope' => 'all', 'type' => 'fixed', 'markup' => 0, 'increment' => 1])->assertOk()->json();
        $last = Product::findOrFail($preview['rows'][count($preview['rows']) - 1]['id']);
        $last->update(['price' => $last->price + 1]);
        $before = Product::pluck('price', 'id')->all();

        $this->postJson('/api/v1/admin/pricing/apply', ['token' => $preview['token']])->assertConflict();

        $this->assertSame($before, Product::pluck('price', 'id')->all());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_price']);
    }

    public static function roundingCases(): array
    {
        return [
            ['1906.95', '5570', 'percent', '25', 100, 13_277_200],
            ['10000000.000000001', '1', 'fixed', '0', 1, 10_000_001],
            ['100.000000001', '1', 'fixed', '0', 100, 200],
            ['100', '1', 'fixed', '0.000000001', 100, 200],
            ['100', '1', 'percent', '0.000000001', 100, 200],
            ['0.000000001', '1', 'fixed', '0', 100, 100],
            ['1000000000000', '0.000000000001', 'fixed', '0.000000000001', 1, 2],
            ['100', '1', 'percent', '25', 1, 125],
            ['100', '1', 'fixed', '25', 100, 200],
            ['100', '1', 'fixed', '0', 100, 100],
        ];
    }

    #[DataProvider('roundingCases')]
    public function test_preview_and_apply_preserve_supported_decimal_precision_and_round_up_once(string $native, string $rate, string $type, string $markup, int $increment, int $expected): void
    {
        $product = Product::firstOrFail();
        $product->update(['native_amount' => $native, 'native_currency' => 'VND']);
        Settings::put('fx_VND', $rate);
        $old = $product->price;

        $preview = $this->preview([$product->id], compact('type', 'markup', 'increment'));

        $this->assertSame($expected, $preview['rows'][0]['new']);
        $this->assertSame($old, $product->fresh()->price);
        $this->postJson('/api/v1/admin/pricing/apply', ['token' => $preview['token']])->assertOk();
        $this->assertSame($expected, $product->fresh()->price);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'product.bulk_price')->count());
    }

    public static function invalidPrices(): array
    {
        return [
            'zero' => ['0', '1'],
            'cannot be represented exactly by the browser' => ['1000000000000', '10000'],
        ];
    }

    #[DataProvider('invalidPrices')]
    public function test_unusable_retail_prices_are_rejected_before_apply(string $native, string $rate): void
    {
        $product = Product::firstOrFail();
        $product->update(['native_amount' => $native, 'native_currency' => 'VND']);
        Settings::put('fx_VND', $rate);

        $this->postJson('/api/v1/admin/pricing/preview', ['product_ids' => [$product->id], 'type' => 'fixed', 'markup' => '0', 'increment' => 1])->assertUnprocessable()->assertJsonValidationErrors('price');

        $this->assertSame(28000, $product->fresh()->price);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_price']);
    }

    public function test_changed_fx_rejects_reviewed_preview_without_prices_or_audits(): void
    {
        $product = Product::firstOrFail();
        $preview = $this->preview([$product->id]);
        Settings::put('fx_VND', '2');

        $this->postJson('/api/v1/admin/pricing/apply', ['token' => $preview['token']])->assertConflict();

        $this->assertSame(28000, $product->fresh()->price);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_price']);
    }

    public function test_one_stale_product_rolls_back_all_earlier_price_and_audit_writes(): void
    {
        $products = Product::orderBy('id')->take(2)->get();
        $preview = $this->preview($products->modelKeys());
        $products[1]->update(['price' => $products[1]->price + 1]);

        $this->postJson('/api/v1/admin/pricing/apply', ['token' => $preview['token']])->assertConflict();

        $this->assertSame($products[0]->price, $products[0]->fresh()->price);
        $this->assertSame($products[1]->price, $products[1]->fresh()->price);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_price']);
    }

    public function test_exact_expiry_and_another_staff_account_refuse_the_original_preview(): void
    {
        $product = Product::firstOrFail();
        $preview = $this->preview([$product->id]);
        $other = User::factory()->create(['role' => 'catalog']);
        $this->actingAs($other)->postJson('/api/v1/admin/pricing/apply', ['token' => $preview['token']])->assertUnprocessable();
        $this->actingAs(User::where('email', 'admin@nexa.test')->firstOrFail());
        $this->travel(5)->minutes();

        $this->postJson('/api/v1/admin/pricing/apply', ['token' => $preview['token']])->assertUnprocessable();

        $this->assertSame(28000, $product->fresh()->price);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_price']);
    }

    public function test_customer_cannot_preview_or_apply_and_tampered_tokens_do_not_write(): void
    {
        $product = Product::firstOrFail();
        $this->postJson('/api/v1/admin/pricing/apply', ['token' => 'tampered-token'])->assertUnprocessable();
        $legacy = Crypt::encryptString(json_encode(['user' => auth()->id(), 'expires' => now()->addMinutes(5)->timestamp, 'rows' => []]));
        $this->postJson('/api/v1/admin/pricing/apply', ['token' => $legacy])->assertUnprocessable();
        $this->actingAs(User::where('email', 'alex@nexa.test')->firstOrFail());
        $this->postJson('/api/v1/admin/pricing/preview', ['product_ids' => [$product->id], 'type' => 'fixed', 'markup' => 0, 'increment' => 100])->assertForbidden();
        $this->postJson('/api/v1/admin/pricing/apply', ['token' => 'tampered-token'])->assertForbidden();
        $this->assertSame(28000, $product->fresh()->price);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.bulk_price']);
    }
}
