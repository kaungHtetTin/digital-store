<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductLocalizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
    }

    private function payload(Product $product): array
    {
        return $product->only(['name', 'description', 'category', 'brand', 'price', 'published', 'featured', 'subscribable', 'renewal_method', 'duration']);
    }

    public function test_catalog_editor_can_save_preserve_and_clear_myanmar_content_without_changing_default_fields(): void
    {
        $product = Product::firstOrFail();
        $original = $this->payload($product);
        $translation = ['my' => ['name' => 'မြန်မာအမည်', 'description' => 'မြန်မာဖော်ပြချက်', 'duration' => 'တစ်လ']];
        $this->actingAs(User::factory()->create(['role' => 'catalog']))->patchJson('/api/v1/admin/products/'.$product->id, [...$original, 'translations' => $translation])->assertOk()->assertJsonPath('translations.my.name', 'မြန်မာအမည်');
        $this->assertSame($original, $this->payload($product->fresh()));
        $this->patchJson('/api/v1/admin/products/'.$product->id, $original)->assertOk();
        $this->assertSame($translation, $product->fresh()->translations);
        $this->patchJson('/api/v1/admin/products/'.$product->id, [...$original, 'translations' => null])->assertOk();
        $this->assertNull($product->fresh()->translations);
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.update', 'target' => (string) $product->id]);
    }

    public function test_storefront_uses_saved_locale_with_field_by_field_fallback_and_preserves_price_and_technical_fields(): void
    {
        $product = Product::firstOrFail();
        $product->update(['translations' => ['my' => ['name' => 'မြန်မာအမည်', 'description' => '', 'duration' => 'တစ်လ']]]);
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $this->getJson('/api/v1/bootstrap')->assertJsonPath('products.0.name', $product->name);
        $customer->update(['locale' => 'my']);
        $response = $this->actingAs($customer)->getJson('/api/v1/bootstrap')->assertOk();
        $row = collect($response->json('products'))->firstWhere('id', $product->id);
        $this->assertSame('မြန်မာအမည်', $row['name']);
        $this->assertSame($product->description, $row['description']);
        $this->assertSame('တစ်လ', $row['duration']);
        $this->assertSame('တစ်လ', $row['retail_summary']['duration']);
        $this->assertSame($product->price, $row['price']);
        $this->assertSame($product->requirements, $row['requirements']);
        $this->assertSame($product->duration_kind, $row['duration_kind']);
        $response->assertJsonMissingPath('products.0.translations')->assertJsonMissingPath('products.0.native_amount')->assertJsonMissingPath('products.0.provider_id');
        $customer->update(['locale' => 'en']);
        $this->actingAs($customer->fresh())->getJson('/api/v1/bootstrap')->assertJsonPath('products.0.name', $product->name);
    }

    public function test_storefront_shows_the_myanmar_description_in_both_languages(): void
    {
        $product = Product::firstOrFail();
        $product->update(['description' => 'Default description', 'translations' => ['my' => ['description' => 'မြန်မာဖော်ပြချက်']]]);

        foreach (['en', 'my'] as $locale) {
            $response = $this->getJson('/api/v1/bootstrap?locale='.$locale)->assertOk();
            $row = collect($response->json('products'))->firstWhere('id', $product->id);
            $this->assertSame('မြန်မာဖော်ပြချက်', $row['description']);
        }
    }

    public static function invalidTranslations(): array
    {
        return [
            'unsupported language' => [['fr' => ['name' => 'Name']]],
            'unexpected field' => [['my' => ['provider_key' => 'not allowed']]],
            'non text' => [['my' => ['description' => ['bad']]]],
            'name too long' => [['my' => ['name' => str_repeat('a', 151)]]],
            'duration too long' => [['my' => ['duration' => str_repeat('a', 51)]]],
        ];
    }

    #[DataProvider('invalidTranslations')]
    public function test_invalid_localization_is_rejected_without_partial_product_changes(array $translations): void
    {
        $product = Product::firstOrFail();
        $name = $product->name;
        $this->actingAs(User::factory()->create(['role' => 'catalog']))->patchJson('/api/v1/admin/products/'.$product->id, [...$this->payload($product), 'name' => 'Must roll back', 'translations' => $translations])->assertUnprocessable();
        $this->assertSame($name, $product->fresh()->name);
        $this->assertNull($product->fresh()->translations);
    }

    public function test_customer_support_and_finance_cannot_edit_translations(): void
    {
        $product = Product::firstOrFail();
        $payload = [...$this->payload($product), 'translations' => ['my' => ['name' => 'Unauthorized']]];
        $this->patchJson('/api/v1/admin/products/'.$product->id, $payload)->assertUnauthorized();
        foreach (['customer', 'support', 'finance'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->patchJson('/api/v1/admin/products/'.$product->id, $payload)->assertForbidden();
        }
        $this->assertNull($product->fresh()->translations);
    }

    public function test_checkout_freezes_the_localized_display_name_without_freezing_future_catalog_edits(): void
    {
        $product = Product::firstOrFail();
        $product->update(['translations' => ['my' => ['name' => 'ဝယ်ယူချိန်အမည်', 'duration' => 'တစ်လ']]]);
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $customer->update(['locale' => 'my']);
        $quote = $this->actingAs($customer)->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertOk()->assertJsonPath('product_name', 'ဝယ်ယူချိန်အမည်')->assertJsonPath('duration', 'တစ်လ')->json();
        $product->update(['translations' => ['my' => ['name' => 'အသစ်ပြင်ဆင်ထားသောအမည်']]]);
        $this->postJson('/api/v1/orders', ['product_id' => $product->id, 'quantity' => 1, 'quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertCreated();
        $this->assertSame('ဝယ်ယူချိန်အမည်', Order::firstOrFail()->product_name);
        $this->getJson('/api/v1/bootstrap')->assertJsonPath('products.0.name', 'အသစ်ပြင်ဆင်ထားသောအမည်');
    }

    public function test_subscription_product_content_uses_locale_without_changing_billing_authorization(): void
    {
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $customer->update(['locale' => 'my']);
        $product = Product::firstOrFail();
        $product->update(['translations' => ['my' => ['name' => 'လစဉ်ဝန်ဆောင်မှု']]]);
        DB::table('subscriptions')->insert(['reference' => 'SUB-LOCALIZED', 'user_id' => $customer->id, 'product_id' => $product->id, 'authorized_amount' => 28000, 'inputs' => Crypt::encryptString('[]'), 'consented_at' => now(), 'anchor_day' => 23, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($customer)->getJson('/api/v1/account')->assertOk()->assertJsonPath('subscriptions.0.product.name', 'လစဉ်ဝန်ဆောင်မှု')->assertJsonPath('subscriptions.0.authorized_amount', 28000)->assertJsonMissingPath('subscriptions.0.product.native_amount');
    }
}
