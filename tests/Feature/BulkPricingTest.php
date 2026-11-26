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

    public static function roundingCases(): array
    {
        return [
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

    public function test_price_above_supported_ceiling_cannot_be_hidden_by_decimal_truncation(): void
    {
        $product = Product::firstOrFail();
        $product->update(['native_amount' => '10000000.000000001', 'native_currency' => 'VND']);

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
