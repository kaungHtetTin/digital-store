<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\Settings;
use App\Services\SubscriptionBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogPricingSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Product::firstOrFail()->update(['price' => 12000]);
    }

    private function summary(): array
    {
        $product = Product::firstOrFail();

        return $this->getJson('/api/v1/admin/data?section=products&search='.urlencode($product->name))->assertOk()->json('products.0.pricing_summary');
    }

    public static function catalogRoles(): array
    {
        return [['super_admin'], ['admin'], ['catalog']];
    }

    #[DataProvider('catalogRoles')]
    public function test_authorized_catalog_staff_see_conversion_cost_markup_and_gross_margin(string $role): void
    {
        Settings::put('minimum_margin_percent', 25);
        $this->actingAs(User::factory()->create(['role' => $role]));

        $summary = $this->summary();

        $this->assertSame(['fx_rate' => '0.18', 'estimated_cost_mmk' => 9000, 'retail_mmk' => 12000, 'profit_mmk' => 3000, 'margin_percent' => '25.00', 'markup_percent' => '33.33', 'minimum_margin_percent' => 25, 'status' => 'meets_minimum'], $summary);
    }

    public function test_display_rounding_cannot_misclassify_margin_below_the_exact_threshold(): void
    {
        Settings::put('fx_VND', '1');
        Settings::put('minimum_margin_percent', 25);
        Product::firstOrFail()->update(['native_amount' => '7500000', 'price' => 9999999]);
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());

        $summary = $this->summary();

        $this->assertSame('25.00', $summary['margin_percent']);
        $this->assertSame('below_minimum', $summary['status']);
        $this->assertSame(2499999, $summary['profit_mmk']);
    }

    public function test_zero_supplier_cost_has_no_division_by_zero_and_does_not_invent_markup(): void
    {
        Settings::put('minimum_margin_percent', 0);
        Product::firstOrFail()->update(['native_amount' => '0']);
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());

        $summary = $this->summary();

        $this->assertSame(0, $summary['estimated_cost_mmk']);
        $this->assertSame(12000, $summary['profit_mmk']);
        $this->assertSame('100.00', $summary['margin_percent']);
        $this->assertNull($summary['markup_percent']);
        $this->assertSame('meets_minimum', $summary['status']);
    }

    public static function unknownCosts(): array
    {
        return [['fx', null], ['fx', 'invalid'], ['native', 'invalid'], ['currency', 'OTHER'], ['variant', 'slot_chatgpt_business']];
    }

    #[DataProvider('unknownCosts')]
    public function test_unavailable_estimates_are_not_displayed_as_zero_profit_or_passing_policy(string $field, mixed $value): void
    {
        Settings::put('minimum_margin_percent', 0);
        if ($field === 'fx') {
            Settings::put('fx_VND', $value);
        } else {
            Product::firstOrFail()->update([match ($field) {
                'native' => 'native_amount', 'currency' => 'native_currency', default => 'provider_id'
            } => $value]);
        }
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());

        $summary = $this->summary();

        $this->assertNull($summary['estimated_cost_mmk']);
        $this->assertNull($summary['profit_mmk']);
        $this->assertNull($summary['margin_percent']);
        $this->assertSame('unavailable', $summary['status']);
    }

    public function test_unpriced_and_disabled_policy_states_are_distinct(): void
    {
        $product = Product::firstOrFail();
        $product->update(['price' => 0]);
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());
        $unpriced = $this->summary();
        $this->assertSame('unpriced', $unpriced['status']);
        $this->assertSame(9000, $unpriced['estimated_cost_mmk']);
        $this->assertNull($unpriced['profit_mmk']);
        $product->update(['price' => 8999]);
        $unconfigured = $this->summary();
        $this->assertSame('not_configured', $unconfigured['status']);
        $this->assertSame(-1, $unconfigured['profit_mmk']);
    }

    public function test_staff_cost_projection_is_not_added_to_customer_bootstrap_or_subscription_products(): void
    {
        $this->actingAs(User::where('role', 'super_admin')->firstOrFail());
        $this->summary();
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $this->actingAs($customer)->getJson('/api/v1/bootstrap')->assertOk()->assertJsonMissingPath('products.0.pricing_summary')->assertJsonMissingPath('products.0.native_amount');
        Queue::fake();
        $product = Product::firstOrFail();
        app(SubscriptionBilling::class)->begin($customer, $product, ['quantity' => 1], 12000, (string) Str::uuid());
        $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('subscriptions.0.product.id', $product->id)->assertJsonMissingPath('subscriptions.0.product.pricing_summary')->assertJsonMissingPath('subscriptions.0.product.native_amount');
        $this->getJson('/api/v1/admin/data?section=products')->assertForbidden();
        foreach (['finance', 'support'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/admin/data?section=products')->assertForbidden();
        }
    }
}
