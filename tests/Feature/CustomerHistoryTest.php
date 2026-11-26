<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\Topup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
    }

    private function order(User $user, array $extra = []): Order
    {
        return Order::create([...['reference' => 'HISTORY-'.Str::uuid(), 'user_id' => $user->id, 'product_id' => Product::firstOrFail()->id, 'product_name' => 'Canva design', 'quantity' => 1, 'total' => 100, 'provider_key' => (string) Str::uuid(), 'client_key' => (string) Str::uuid(), 'request_payload' => ['private' => 'PRIVATE-PURCHASE-INPUT'], 'delivery' => ['accounts' => [['password' => 'PRIVATE-DELIVERY']]], 'status' => 'completed', 'payment_status' => 'captured'], ...$extra]);
    }

    public function test_history_requires_authentication_and_keeps_order_pages_owned_and_stably_sorted(): void
    {
        $this->getJson('/api/v1/account/history?type=orders')->assertUnauthorized();
        $customer = User::factory()->create();
        $other = User::factory()->create();
        $ids = [];
        for ($number = 0; $number < 27; $number++) {
            $ids[] = $this->order($customer)->id;
        }
        $this->order($other, ['reference' => 'OTHER-CUSTOMER-PRIVATE']);
        $one = $this->actingAs($customer)->getJson('/api/v1/account/history?type=orders')->assertOk()->assertJsonPath('total', 27)->assertJsonCount(25, 'data')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringContainsString('type=orders', $one->json('next_page_url'));
        $two = $this->getJson($one->json('next_page_url'))->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(array_reverse($ids), [...array_column($one->json('data'), 'id'), ...array_column($two->json('data'), 'id')]);
        $one->assertDontSee('OTHER-CUSTOMER-PRIVATE')->assertDontSee('PRIVATE-DELIVERY')->assertDontSee('PRIVATE-PURCHASE-INPUT')->assertJsonMissingPath('data.0.provider_key')->assertJsonMissingPath('data.0.native_cost');
    }

    public function test_product_or_reference_search_and_status_cannot_escape_customer_scope(): void
    {
        $customer = User::factory()->create();
        $other = User::factory()->create();
        $mine = $this->order($customer, ['product_name' => 'Canva design plan']);
        $this->order($customer, ['product_name' => 'Other service', 'status' => 'failed']);
        $this->order($other, ['product_name' => 'Canva design plan']);
        $this->actingAs($customer)->getJson('/api/v1/account/history?type=orders&search=Canva&status=completed')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $mine->id);
        $this->getJson('/api/v1/account/history?type=orders&search='.$mine->reference)->assertJsonPath('data.0.id', $mine->id);
        $this->getJson('/api/v1/account/history?type=orders&status=failed')->assertJsonPath('total', 1);
    }

    public function test_date_range_uses_myanmar_day_boundaries(): void
    {
        $customer = User::factory()->create();
        foreach (['BEFORE' => '2026-12-31 17:29:59', 'START' => '2026-12-31 17:30:00', 'END' => '2027-01-01 17:29:59', 'AFTER' => '2027-01-01 17:30:00'] as $reference => $date) {
            $this->order($customer, ['reference' => $reference, 'created_at' => $date]);
        }
        $response = $this->actingAs($customer)->getJson('/api/v1/account/history?type=orders&from=2027-01-01&to=2027-01-01')->assertOk()->assertJsonPath('total', 2);
        $this->assertSame(['END', 'START'], array_column($response->json('data'), 'reference'));
    }

    public function test_journal_type_filter_returns_owned_posted_balances_without_internal_keys(): void
    {
        $customer = User::factory()->create();
        $other = User::factory()->create();
        foreach ([[$customer, 'reservation'], [$customer, 'purchase'], [$other, 'reservation']] as [$user, $type]) {
            DB::table('journals')->insert(['event_key' => 'PRIVATE-KEY-'.Str::uuid(), 'user_id' => $user->id, 'actor_id' => $user->id, 'type' => $type, 'reference' => 'JOURNAL-'.Str::uuid(), 'description' => 'History fixture', 'amount' => 100, 'balance_after' => 1000, 'reserved_after' => 200, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->actingAs($customer)->getJson('/api/v1/account/history?type=journals&status=reservation')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.balance_after', 1000)->assertJsonPath('data.0.reserved_after', 200)->assertJsonMissingPath('data.0.event_key')->assertJsonMissingPath('data.0.actor_id')->assertDontSee('PRIVATE-KEY-');
    }

    public function test_topup_history_keeps_proof_and_qr_paths_private_and_filters_status(): void
    {
        $customer = User::factory()->create();
        foreach ([[$customer, 'approved'], [$customer, 'pending'], [User::factory()->create(), 'approved']] as [$user, $status]) {
            Topup::create(['reference' => 'TOPUP-'.Str::uuid(), 'user_id' => $user->id, 'payment_method_id' => 1, 'amount' => 10000, 'method_snapshot' => ['name' => 'History payment', 'qr_path' => 'PRIVATE-QR-PATH'], 'transfer_reference' => 'TRANSFER', 'payer' => 'Test customer', 'transferred_at' => now(), 'proof_path' => 'PRIVATE-PROOF-PATH', 'proof_hash' => 'PRIVATE-PROOF-HASH', 'client_key' => (string) Str::uuid(), 'status' => $status]);
        }
        $this->actingAs($customer)->getJson('/api/v1/account/history?type=topups&status=approved')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.method_snapshot.name', 'History payment')->assertJsonMissingPath('data.0.proof_path')->assertJsonMissingPath('data.0.proof_hash')->assertJsonMissingPath('data.0.method_snapshot.qr_path')->assertDontSee('PRIVATE-QR-PATH');
    }

    public static function invalidFilters(): array
    {
        return [
            'unknown history' => [['type' => 'users']],
            'zero page' => [['type' => 'orders', 'page' => 0]],
            'fractional page' => [['type' => 'orders', 'page' => 1.5]],
            'unbounded page' => [['type' => 'orders', 'page' => 1000001]],
            'malformed date' => [['type' => 'orders', 'from' => 'tomorrow']],
            'invalid calendar day' => [['type' => 'orders', 'from' => '2026-02-30']],
            'reversed range' => [['type' => 'orders', 'from' => '2026-03-02', 'to' => '2026-03-01']],
            'non text search' => [['type' => 'orders', 'search' => ['bad']]],
            'unknown status' => [['type' => 'orders', 'status' => 'approved']],
            'unknown journal type' => [['type' => 'journals', 'status' => 'provider_funding']],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_history_filters_are_rejected_without_returning_records(array $filters): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/v1/account/history?'.http_build_query($filters))->assertUnprocessable()->assertJsonMissingPath('data');
    }
}
