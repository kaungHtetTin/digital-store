<?php

namespace Tests\Feature;

use App\Jobs\PurchaseOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\Topup;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogAdministrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
    }

    private function administrator(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    public function test_row_publication_changes_only_visibility_and_returns_a_small_confirmed_patch(): void
    {
        $product = Product::where('provider_id', '!=', 'slot_chatgpt_business')->firstOrFail();
        $before = collect($product->getAttributes())->except(['published', 'updated_at'])->all();
        $this->actingAs(User::factory()->create(['role' => 'catalog']));
        foreach ([false, true, true, false] as $published) {
            $this->patchJson('/api/v1/admin/products/'.$product->id.'/publication', ['published' => $published, 'price' => 1, 'name' => 'Stale client data'])->assertOk()->assertExactJson(['id' => $product->id, 'published' => $published, 'updated_at' => $product->fresh()->updated_at->toIso8601String()]);
            $this->assertSame($before, collect($product->fresh()->getAttributes())->except(['published', 'updated_at'])->all());
        }
        $this->assertSame(4, DB::table('audit_logs')->where('action', 'product.update')->where('target', (string) $product->id)->count());
    }

    public function test_publication_requires_catalog_permission_and_a_boolean_value(): void
    {
        $product = Product::firstOrFail();
        $path = '/api/v1/admin/products/'.$product->id.'/publication';
        $this->patchJson($path, ['published' => false])->assertUnauthorized();
        foreach (['customer', 'finance', 'support'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->patchJson($path, ['published' => false])->assertForbidden();
        }
        $this->actingAs($this->administrator())->patchJson($path, ['published' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('published');
        $this->patchJson($path, [])->assertUnprocessable()->assertJsonValidationErrors('published');
        $this->assertTrue($product->fresh()->published);
    }

    public function test_unpriced_products_can_be_unpublished_but_cannot_be_published_from_the_row_toggle(): void
    {
        $product = Product::where('provider_id', '!=', 'slot_chatgpt_business')->firstOrFail();
        $product->update(['price' => 0]);
        $path = '/api/v1/admin/products/'.$product->id.'/publication';
        $this->actingAs($this->administrator())->patchJson($path, ['published' => false])->assertOk()->assertJsonPath('published', false);
        $this->patchJson($path, ['published' => true])->assertUnprocessable();
        $this->assertFalse($product->fresh()->published);
        $product->update(['provider_id' => 'slot_chatgpt_business', 'requirements' => ['allowedMonths' => [1, 3]], 'duration_prices' => ['12' => 90000]]);
        $this->patchJson($path, ['published' => true])->assertUnprocessable();
        $product->update(['duration_prices' => ['3' => 90000]]);
        $this->patchJson($path, ['published' => true])->assertOk()->assertJsonPath('published', true);
    }

    private function productPayload(Product $product): array
    {
        return $product->only(['name', 'description', 'category', 'brand', 'price', 'published', 'featured', 'subscribable', 'renewal_method', 'duration']);
    }

    public function test_catalog_staff_can_change_public_slug_and_display_order_with_audit_and_keep_provider_identity(): void
    {
        $product = Product::firstOrFail();
        $provider = $product->provider_id;
        $this->actingAs(User::factory()->create(['role' => 'catalog']))->patchJson('/api/v1/admin/products/'.$product->id, [...$this->productPayload($product), 'slug' => 'custom-product-2026', 'sort_order' => '37'])
            ->assertOk()->assertJsonPath('slug', 'custom-product-2026')->assertJsonPath('sort_order', 37);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'slug' => 'custom-product-2026', 'sort_order' => 37, 'provider_id' => $provider]);
        $audit = DB::table('audit_logs')->where('action', 'product.update')->where('target', (string) $product->id)->first();
        $this->assertNotNull($audit);
        $details = json_decode($audit->details, true);
        $this->assertSame('custom-product-2026', $details['slug']);
        $this->assertSame(37, $details['sort_order']);
        $this->patchJson('/api/v1/admin/products/'.$product->id, [...$this->productPayload($product), 'slug' => 'custom-product-2026'])->assertOk();
        $this->patchJson('/api/v1/admin/products/'.$product->id, $this->productPayload($product))->assertOk();
        $this->assertSame('custom-product-2026', $product->fresh()->slug);
        $this->assertSame(37, $product->fresh()->sort_order);
    }

    public function test_invalid_duplicate_slugs_and_display_orders_do_not_change_product_or_create_audit(): void
    {
        $product = Product::firstOrFail();
        $original = $product->getRawOriginal();
        $other = Product::where('id', '!=', $product->id)->firstOrFail();
        $this->actingAs($this->administrator());
        foreach (['', null, '../escape', 'upper-CASE', 'two--hyphens', '-leading', 'trailing-', 'with space', 'unicode-မြန်မာ', str_repeat('a', 151), ['nested'], $other->slug] as $slug) {
            $this->patchJson('/api/v1/admin/products/'.$product->id, [...$this->productPayload($product), 'name' => 'Must not save', 'slug' => $slug])->assertUnprocessable()->assertJsonValidationErrors('slug');
            $this->assertSame($original, $product->fresh()->getRawOriginal());
        }
        foreach ([-1, 10001, 1.5, null, 'invalid', ['nested']] as $order) {
            $this->patchJson('/api/v1/admin/products/'.$product->id, [...$this->productPayload($product), 'name' => 'Must not save', 'sort_order' => $order])->assertUnprocessable()->assertJsonValidationErrors('sort_order');
            $this->assertSame($original, $product->fresh()->getRawOriginal());
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.update']);
    }

    public function test_merchandising_changes_require_catalog_permission(): void
    {
        $product = Product::firstOrFail();
        $payload = [...$this->productPayload($product), 'slug' => 'forbidden-url', 'sort_order' => 100];
        $this->patchJson('/api/v1/admin/products/'.$product->id, $payload)->assertUnauthorized();
        foreach (['customer', 'finance', 'support'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->patchJson('/api/v1/admin/products/'.$product->id, $payload)->assertForbidden();
        }
        $this->assertDatabaseMissing('products', ['slug' => 'forbidden-url']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.update']);
    }

    public function test_storefront_uses_display_order_with_stable_id_ties(): void
    {
        $products = Product::orderBy('id')->get();
        Product::query()->update(['sort_order' => 10]);
        $products[0]->update(['sort_order' => 1]);
        $products[1]->refresh()->update(['sort_order' => 0]);
        $products[2]->update(['sort_order' => 1]);
        $response = $this->getJson('/api/v1/bootstrap')->assertOk();
        $this->assertSame([$products[1]->id, $products[0]->id, $products[2]->id], array_slice(array_column($response->json('products'), 'id'), 0, 3));
        $this->assertSame(0, $response->json('products.0.sort_order'));
    }

    public function test_slug_and_display_order_edits_do_not_replace_a_quoted_product_or_rename_purchase_history(): void
    {
        Queue::fake();
        $product = Product::firstOrFail();
        $name = $product->name;
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $quote = $this->actingAs($customer)->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertOk()->json();
        $this->actingAs($this->administrator())->patchJson('/api/v1/admin/products/'.$product->id, [...$this->productPayload($product), 'name' => 'New display name', 'slug' => 'new-public-url', 'sort_order' => 10000])->assertOk();
        $id = $this->actingAs($customer)->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertCreated()->json('id');
        $order = Order::findOrFail($id);
        $this->assertSame($product->id, $order->product_id);
        $this->assertSame($name, $order->product_name);
        $this->assertSame('new-public-url', $product->fresh()->slug);
        Queue::assertPushed(PurchaseOrder::class, 1);
    }

    public function test_category_rename_preserves_product_mapping_and_archiving_blocks_checkout(): void
    {
        $product = Product::first();
        $category = DB::table('categories')->where('name', $product->category)->first();
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();

        $this->actingAs($this->administrator())->postJson('/api/v1/admin/categories/'.$category->id, ['name' => 'AI essentials', 'active' => true, 'sort_order' => 2])->assertOk();
        $this->assertSame('AI essentials', $product->fresh()->category);
        $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertOk();

        $this->assertDatabaseHas('categories', ['id' => $category->id, 'active' => false]);
        $this->actingAs($customer)->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertUnprocessable()->assertJsonValidationErrors('product');
        $this->getJson('/api/v1/bootstrap')->assertJsonMissing(['slug' => $product->slug]);
    }

    public function test_uploaded_product_artwork_is_served_without_exposing_storage_paths(): void
    {
        Storage::fake('local');
        $product = Product::first();

        $response = $this->actingAs($this->administrator())->postJson('/api/v1/admin/products/'.$product->id.'/image', ['image' => UploadedFile::fake()->image('product.png')]);

        $response->assertOk()->assertJsonPath('url', $product->fresh()->image_url);
        Storage::disk('local')->assertExists($product->fresh()->image_path);
        $this->get('/api/v1/products/'.$product->id.'/image')->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->getJson('/api/v1/bootstrap')->assertJsonMissingPath('products.0.image_path');
    }

    public function test_payment_qr_snapshot_survives_method_changes_and_other_customers_cannot_read_it(): void
    {
        Storage::fake('local');
        $method = DB::table('payment_methods')->first();
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $this->actingAs($this->administrator())->postJson('/api/v1/admin/payment-methods/'.$method->id.'/qr', ['image' => UploadedFile::fake()->image('qr-old.png')])->assertOk();
        $old = DB::table('payment_methods')->where('id', $method->id)->value('qr_path');

        $topup = $this->actingAs($customer)->postJson('/api/v1/topups', ['payment_method_id' => $method->id, 'amount' => 1000, 'transfer_reference' => 'QR123', 'payer' => 'Alex', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')])->assertCreated();

        $id = $topup->json('id');
        $topup->assertJsonMissingPath('method_snapshot.qr_path')->assertJsonPath('method_snapshot.qr_url', '/api/v1/topups/'.$id.'/qr');
        $this->actingAs($this->administrator())->postJson('/api/v1/admin/payment-methods/'.$method->id.'/qr', ['image' => UploadedFile::fake()->image('qr-new.png')])->assertOk();
        $this->assertSame($old, Topup::findOrFail($id)->method_snapshot['qr_path']);
        $this->actingAs($customer)->get('/api/v1/topups/'.$id.'/qr')->assertOk();
        $this->actingAs(User::factory()->create())->get('/api/v1/topups/'.$id.'/qr')->assertForbidden();
    }

    public function test_removing_payment_qr_preserves_existing_topup_snapshot_and_blocks_new_qr_reads(): void
    {
        Storage::fake('local');
        $method = DB::table('payment_methods')->first();
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $uploaded = $this->actingAs($this->administrator())->postJson('/api/v1/admin/payment-methods/'.$method->id.'/qr', ['image' => UploadedFile::fake()->image('qr.png')])->assertOk();
        $oldPath = DB::table('payment_methods')->where('id', $method->id)->value('qr_path');
        $id = $this->actingAs($customer)->postJson('/api/v1/topups', ['payment_method_id' => $method->id, 'amount' => 1000, 'transfer_reference' => 'QR-REMOVE', 'payer' => 'Alex', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')])->assertCreated()->json('id');
        $this->actingAs($this->administrator())->deleteJson('/api/v1/admin/payment-methods/'.$method->id.'/qr')->assertOk()->assertJsonPath('url', null);
        $this->get($uploaded->json('url'))->assertNotFound();
        $this->actingAs($customer)->get('/api/v1/topups/'.$id.'/qr')->assertOk();
        Storage::disk('local')->assertExists($oldPath);
        $this->assertSame($oldPath, Topup::findOrFail($id)->method_snapshot['qr_path']);
        $this->getJson('/api/v1/bootstrap')->assertJsonPath('payment_methods.0.qr_url', null);
    }

    public function test_artwork_replacement_changes_url_and_removal_restores_brand_icon(): void
    {
        Storage::fake('local');
        $product = Product::first();
        $url = '/api/v1/admin/products/'.$product->id.'/image';
        $first = $this->actingAs($this->administrator())->postJson($url, ['image' => UploadedFile::fake()->image('first.png')])->assertOk()->json('url');
        $second = $this->postJson($url, ['image' => UploadedFile::fake()->image('second.png')])->assertOk()->json('url');
        $this->assertNotSame($first, $second);
        $this->deleteJson($url)->assertOk()->assertJsonPath('url', null);
        $this->get('/api/v1/products/'.$product->id.'/image')->assertNotFound();
        $this->assertNull($product->fresh()->image_url);
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.image_removed', 'target' => (string) $product->id]);
    }

    public function test_asset_removal_requires_the_correct_staff_permission(): void
    {
        $product = Product::first();
        $method = DB::table('payment_methods')->first();
        $this->deleteJson('/api/v1/admin/products/'.$product->id.'/image')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'finance']))->deleteJson('/api/v1/admin/products/'.$product->id.'/image')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'catalog']))->deleteJson('/api/v1/admin/payment-methods/'.$method->id.'/qr')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'customer']))->deleteJson('/api/v1/admin/products/'.$product->id.'/image')->assertForbidden();
    }

    public function test_storefront_summary_uses_only_purchasable_duration_prices(): void
    {
        $product = Product::first();
        $product->update(['provider_id' => 'slot_chatgpt_business', 'price' => 9000, 'requirements' => ['allowedMonths' => [1, 3]], 'duration_prices' => ['1' => 34000, '3' => 90000, '12' => 100]]);
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonPath('products.0.retail_summary.price', 34000)->assertJsonPath('products.0.retail_summary.duration', '1 month')->assertJsonMissingPath('products.0.provider_id');
        $product->update(['duration_prices' => ['3' => 90000]]);
        $this->getJson('/api/v1/bootstrap')->assertJsonPath('products.0.retail_summary.price', 90000)->assertJsonPath('products.0.retail_summary.duration', '3 months');
        $product->update(['duration_prices' => []]);
        $this->assertNull($product->fresh()->retail_summary['price']);
        $this->assertNotContains($product->id, $this->getJson('/api/v1/bootstrap')->assertOk()->json('products.*.id'));
        $this->actingAs($this->administrator())->getJson('/api/v1/admin/data?section=products')->assertOk()->assertJsonFragment(['id' => $product->id, 'published' => true]);
        $product->update(['requirements' => ['allowedMonths' => [3]], 'duration_prices' => ['1' => 34000, '3' => 90000]]);
        $this->assertContains($product->id, $this->getJson('/api/v1/bootstrap')->assertOk()->json('products.*.id'));
    }

    public function test_public_catalog_omits_unpriced_and_unsupported_products_but_keeps_valid_sold_out_listings(): void
    {
        $product = Product::first();
        $originalType = $product->type;
        $product->update(['price' => 0]);
        $this->assertNotContains($product->id, $this->getJson('/api/v1/bootstrap')->assertOk()->json('products.*.id'));
        $product->update(['price' => 25000, 'type' => 'unsupported']);
        $this->assertNotContains($product->id, $this->getJson('/api/v1/bootstrap')->assertOk()->json('products.*.id'));
        $product->update(['type' => $originalType, 'stock' => 0]);
        $products = $this->getJson('/api/v1/bootstrap')->assertOk()->json('products');
        $this->assertIsList($products);
        $this->assertContains($product->id, array_column($products, 'id'));
    }

    public function test_admin_and_customer_payment_methods_share_configured_order_without_storage_paths(): void
    {
        $methods = DB::table('payment_methods')->orderBy('id')->get();
        DB::table('payment_methods')->where('id', $methods[0]->id)->update(['sort_order' => 99]);
        DB::table('payment_methods')->where('id', $methods[1]->id)->update(['sort_order' => 1]);
        $this->actingAs($this->administrator())->getJson('/api/v1/admin/data?section=payments')->assertOk()->assertJsonPath('payment_methods.0.id', $methods[1]->id)->assertJsonMissingPath('payment_methods.0.qr_path');
        $this->getJson('/api/v1/bootstrap')->assertJsonPath('payment_methods.0.id', $methods[1]->id);
    }

    public function test_large_retail_prices_can_be_edited_filtered_and_quoted(): void
    {
        $product = Product::firstOrFail();
        $this->actingAs($this->administrator())->patchJson('/api/v1/admin/products/'.$product->id, [
            ...$this->productPayload($product), 'price' => 13_277_200,
        ])->assertOk();

        $this->getJson('/api/v1/admin/data?section=products&min_price=13277200&max_price=13277200')
            ->assertOk()->assertJsonCount(1, 'products')->assertJsonPath('products.0.id', $product->id);
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $this->actingAs($customer)->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 2])
            ->assertOk()->assertJsonPath('total', 26_554_400);
    }

    public function test_checkout_rejects_a_quantity_that_would_lose_precision_in_the_browser(): void
    {
        $product = Product::firstOrFail();
        $product->update(['price' => 5_000_000_000_000_000]);
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();

        $this->actingAs($customer)->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 2])
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('quotes', 0);
    }

    public function test_duration_price_keys_are_canonical_and_numeric_amounts_are_stored_as_integers(): void
    {
        $product = Product::first();
        $product->update(['provider_id' => 'slot_chatgpt_business', 'requirements' => ['allowedMonths' => [1, 3]]]);
        $payload = [...$product->toArray(), 'duration_prices' => ['1' => '34000', '3' => '13277200']];
        $this->actingAs($this->administrator())->patchJson('/api/v1/admin/products/'.$product->id, $payload)->assertOk()->assertJsonPath('retail_summary.price', 34000);
        $this->assertSame(34000, $product->fresh()->duration_prices['1']);
        $this->assertSame(13_277_200, $product->fresh()->duration_prices['3']);
        $this->patchJson('/api/v1/admin/products/'.$product->id, [...$payload, 'duration_prices' => ['1' => 34000, '1.5' => 50000]])->assertUnprocessable();
        $this->assertArrayNotHasKey('1.5', $product->fresh()->duration_prices);
    }

    public function test_duplicate_proofs_and_transfer_references_are_flagged_for_review(): void
    {
        Storage::fake('local');
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $method = DB::table('payment_methods')->first();
        $proof = UploadedFile::fake()->image('same-proof.png');
        $this->actingAs($customer);
        foreach (['SAME-REF', 'same-ref'] as $reference) {
            $this->postJson('/api/v1/topups', ['payment_method_id' => $method->id, 'amount' => 1000, 'transfer_reference' => $reference, 'payer' => 'Alex', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => $proof])->assertCreated();
        }

        $response = $this->actingAs($this->administrator())->getJson('/api/v1/admin/data?section=topups');

        $response->assertOk()->assertJsonPath('topups.0.matching_proof_count', 1)->assertJsonPath('topups.0.matching_reference_count', 1);
        $this->assertSame(150000, $customer->fresh()->balance);
    }

    public function test_finance_cannot_change_categories_and_customers_cannot_upload_qr_images(): void
    {
        $finance = User::factory()->create(['role' => 'finance']);
        $method = DB::table('payment_methods')->first();

        $this->actingAs($finance)->postJson('/api/v1/admin/categories', ['name' => 'Unauthorized', 'active' => true, 'sort_order' => 0])->assertForbidden();
        $this->actingAs(User::factory()->create())->postJson('/api/v1/admin/payment-methods/'.$method->id.'/qr', [])->assertForbidden();
        $this->assertDatabaseMissing('categories', ['name' => 'Unauthorized']);

    }

    public function test_topup_retries_keep_one_request_and_changed_payment_details_conflict(): void
    {
        Storage::fake('local');
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $method = DB::table('payment_methods')->first();
        $proof = UploadedFile::fake()->image('payment.png');
        $payload = ['payment_method_id' => $method->id, 'amount' => 1000, 'transfer_reference' => 'RETRY-REF', 'payer' => 'Alex', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => $proof];

        $one = $this->actingAs($customer)->postJson('/api/v1/topups', $payload)->assertCreated();
        $two = $this->postJson('/api/v1/topups', $payload)->assertOk();

        $this->assertSame($one->json('id'), $two->json('id'));
        $this->assertDatabaseCount('topups', 1);
        $this->postJson('/api/v1/topups', [...$payload, 'payer' => 'Another payer'])->assertConflict();
        $this->assertDatabaseCount('topups', 1);
    }

    public function test_unpublishing_a_product_preserves_reserved_fulfillment_and_frozen_order_history(): void
    {
        Queue::fake();
        $product = Product::where('type', 'account')->firstOrFail();
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $originalName = $product->name;
        $quote = $this->actingAs($customer)->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertOk()->json();
        $id = $this->postJson('/api/v1/orders', ['quote_id' => $quote['id'], 'client_key' => (string) Str::uuid()])->assertCreated()->json('id');
        $order = Order::findOrFail($id);
        $request = $order->request_payload;
        $fields = $product->only(['name', 'description', 'category', 'brand', 'price', 'published', 'featured', 'subscribable', 'renewal_method', 'duration']);

        $this->actingAs($this->administrator())->patchJson('/api/v1/admin/products/'.$product->id, [...$fields, 'published' => false, 'name' => 'Archived listing', 'price' => 30000])->assertOk();
        $this->actingAs($customer)->postJson('/api/v1/checkout/quotes', ['product_id' => $product->id, 'quantity' => 1])->assertUnprocessable();
        $this->getJson('/api/v1/orders/'.$id)->assertOk()->assertJsonPath('product_name', $originalName)->assertJsonPath('total', 28000)->assertJsonPath('payment_status', 'reserved');
        (new PurchaseOrder($id))->handle(app(Provider::class), app(Commerce::class));

        $this->assertSame($request, $order->fresh()->request_payload);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(122000, $customer->fresh()->balance);
        $this->assertSame(0, $customer->fresh()->reserved);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'capture:'.$id)->count());
        $this->getJson('/api/v1/account/history?type=orders&status=completed')->assertOk()->assertJsonPath('data.0.product_name', $originalName)->assertJsonPath('data.0.total', 28000);
        $this->postJson('/api/v1/orders/'.$id.'/delivery')->assertOk()->assertJsonPath('delivery.accounts.0.user', 'demo@example.com');
    }

    public function test_archived_payment_method_preserves_pending_review_proof_and_original_credit_snapshot(): void
    {
        Storage::fake('local');
        Queue::fake();
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $method = DB::table('payment_methods')->first();
        $payload = ['payment_method_id' => $method->id, 'amount' => 1000, 'transfer_reference' => 'BEFORE-ARCHIVE', 'payer' => 'Synthetic payer', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')];
        $id = $this->actingAs($customer)->postJson('/api/v1/topups', $payload)->assertCreated()->json('id');
        $topup = Topup::findOrFail($id);
        $snapshot = $topup->only(['amount', 'method_snapshot', 'payment_method_id', 'payer', 'transferred_at', 'proof_path', 'proof_hash', 'transfer_reference']);

        $this->actingAs($this->administrator())->postJson('/api/v1/admin/payment-methods/'.$method->id, ['name' => 'New destination', 'holder' => 'Changed holder', 'account' => '0999000000', 'instructions' => 'Changed instructions', 'minimum' => 1000, 'maximum' => 1000000, 'active' => true])->assertOk();
        $this->deleteJson('/api/v1/admin/payment-methods/'.$method->id)->assertOk();
        $this->actingAs($customer)->postJson('/api/v1/topups', [...$payload, 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->get('/api/v1/topups/'.$id.'/proof')->assertOk();
        $this->actingAs($this->administrator())->postJson('/api/v1/admin/topups/'.$id.'/review', ['status' => 'approved', 'reason' => 'Verified transfer to original destination'])->assertOk();

        $this->assertSame($snapshot, $topup->fresh()->only(array_keys($snapshot)));
        $this->assertSame(151000, $customer->fresh()->balance);
        $this->assertDatabaseCount('topups', 1);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'topup:'.$id)->count());
        Storage::disk('local')->assertExists($topup->proof_path);
        $this->actingAs($customer)->getJson('/api/v1/account/history?type=topups&status=approved')->assertOk()->assertJsonPath('data.0.method_snapshot.name', $method->name)->assertJsonPath('data.0.amount', 1000);
    }
}
