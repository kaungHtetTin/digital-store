<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class GuestLanguageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
    }

    public function test_guest_can_request_myanmar_catalog_without_changing_canonical_category_identity(): void
    {
        $product = Product::firstOrFail();
        $product->update(['translations' => ['my' => ['name' => 'မြန်မာထုတ်ကုန်']]]);
        DB::table('categories')->where('name', $product->category)->update(['name_my' => 'မြန်မာအမျိုးအစား']);
        $response = $this->getJson('/api/v1/bootstrap?locale=my')->assertOk()->assertJsonPath('locale', 'my')->assertHeader('Cache-Control', 'no-store, private');
        $item = collect($response->json('products'))->firstWhere('id', $product->id);
        $this->assertSame('မြန်မာထုတ်ကုန်', $item['name']);
        $this->assertSame('မြန်မာအမျိုးအစား', $item['category_label']);
        $this->assertSame($product->category, $item['category']);
        $category = collect($response->json('categories'))->firstWhere('name', $product->category);
        $this->assertSame('မြန်မာအမျိုးအစား', $category['label']);
        $this->getJson('/api/v1/bootstrap')->assertJsonPath('locale', 'en')->assertJsonPath('products.0.name', $product->name);
        $this->assertGuest();
    }

    public function test_saved_account_language_takes_precedence_over_guest_query(): void
    {
        $user = User::where('email', 'alex@nexa.test')->firstOrFail();
        $this->actingAs($user)->getJson('/api/v1/bootstrap?locale=my')->assertOk()->assertJsonPath('locale', 'en');
        $user->update(['locale' => 'my']);
        $this->actingAs($user->fresh())->getJson('/api/v1/bootstrap?locale=en')->assertOk()->assertJsonPath('locale', 'my');
        $this->assertSame('my', $user->fresh()->locale);
    }

    public function test_invalid_guest_language_is_rejected_and_does_not_create_session_identity_or_jobs(): void
    {
        $this->getJson('/api/v1/bootstrap?locale=fr')->assertUnprocessable()->assertJsonValidationErrors('locale');
        $this->getJson('/api/v1/bootstrap?locale[]=my')->assertUnprocessable()->assertJsonValidationErrors('locale');
        $this->assertGuest();
        Queue::assertNothingPushed();
    }

    public function test_registration_accepts_supported_guest_language_and_rejects_unsupported_language(): void
    {
        $payload = ['name' => 'Language test', 'email' => 'new-language@example.com', 'password' => 'CustomerPassword!2026', 'password_confirmation' => 'CustomerPassword!2026', 'locale' => 'fr'];
        $this->postJson('/api/v1/auth/register', $payload)->assertUnprocessable()->assertJsonValidationErrors('locale');
        $this->assertDatabaseMissing('users', ['email' => 'new-language@example.com']);
        $this->postJson('/api/v1/auth/register', [...$payload, 'locale' => 'my'])->assertCreated()->assertJsonPath('locale', 'my');
        $this->getJson('/api/v1/bootstrap?locale=en')->assertJsonPath('locale', 'my');
        $this->assertDatabaseHas('users', ['email' => 'new-language@example.com', 'locale' => 'my']);
    }

    public function test_category_translation_can_be_saved_preserved_and_cleared_without_renaming_product_mapping(): void
    {
        $product = Product::firstOrFail();
        $category = DB::table('categories')->where('name', $product->category)->first();
        $payload = ['name' => $category->name, 'active' => true, 'sort_order' => $category->sort_order];
        $this->actingAs(User::factory()->create(['role' => 'catalog']))->postJson('/api/v1/admin/categories/'.$category->id, [...$payload, 'name_my' => 'မြန်မာအမျိုးအစား'])->assertOk();
        $this->assertSame($category->name, $product->fresh()->category);
        $this->assertSame($category->slug, DB::table('categories')->find($category->id)->slug);
        $this->postJson('/api/v1/admin/categories/'.$category->id, $payload)->assertOk();
        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name_my' => 'မြန်မာအမျိုးအစား']);
        $this->postJson('/api/v1/admin/categories/'.$category->id, [...$payload, 'name_my' => null])->assertOk();
        $this->getJson('/api/v1/bootstrap?locale=my')->assertJsonPath('products.0.category_label', $category->name);
        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name_my' => null]);
    }

    public function test_category_translation_validation_and_permission_failures_preserve_existing_category(): void
    {
        $category = DB::table('categories')->first();
        $payload = ['name' => $category->name, 'active' => true, 'sort_order' => 0, 'name_my' => str_repeat('a', 101)];
        $this->actingAs(User::factory()->create(['role' => 'support']))->postJson('/api/v1/admin/categories/'.$category->id, $payload)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'catalog']))->postJson('/api/v1/admin/categories/'.$category->id, $payload)->assertUnprocessable()->assertJsonValidationErrors('name_my');
        $this->postJson('/api/v1/admin/categories/'.$category->id, [...$payload, 'name_my' => ['invalid']])->assertUnprocessable()->assertJsonValidationErrors('name_my');
        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name_my' => null]);
    }
}
