<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Permissions;
use App\Services\Provider;
use App\Services\SubscriptionBilling;
use App\Services\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminReportingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Queue::fake();
    }

    private function administrator(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    private function csv(string $content): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $file = fopen('php://temp', 'w+');
        fwrite($file, substr($content, 3));
        rewind($file);
        $rows = [];
        while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($file);

        return $rows;
    }

    public function test_subscription_filters_find_customer_and_product_with_private_inputs_hidden(): void
    {
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $subscription = app(SubscriptionBilling::class)->begin($customer, Product::first(), [], 28000, (string) Str::uuid());
        $subscription->update(['billing_status' => 'awaiting_funds']);
        $this->actingAs($this->administrator())->getJson('/api/v1/admin/subscriptions?search=alex&status=awaiting_funds&per_page=1')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $subscription->id)->assertJsonMissingPath('data.0.inputs');
        $this->getJson('/api/v1/admin/subscriptions?status=ended')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/admin/subscriptions?from=2026-11-24&to=2026-11-23')->assertUnprocessable();
    }

    public function test_funding_filters_and_retry_identity_preserve_original_currency_and_evidence(): void
    {
        $payload = ['reference' => 'BANK-TEST', 'currency' => 'VND', 'native_amount' => '100000', 'mmk_amount' => 20000, 'notes' => 'Bank receipt verified'];
        $this->actingAs($this->administrator())->postJson('/api/v1/admin/funding', $payload)->assertSuccessful();
        $this->postJson('/api/v1/admin/funding', $payload)->assertSuccessful();
        $this->postJson('/api/v1/admin/funding', [...$payload, 'currency' => 'USD'])->assertConflict();
        $this->postJson('/api/v1/admin/funding', [...$payload, 'notes' => 'Changed receipt'])->assertConflict();
        $this->getJson('/api/v1/admin/funding?search=receipt&status=VND')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/v1/admin/funding?status=USD')->assertOk()->assertJsonPath('total', 0);
        $this->assertDatabaseCount('provider_fundings', 1);
        $this->actingAs(User::factory()->create(['role' => 'support']))->getJson('/api/v1/admin/funding')->assertForbidden();
    }

    public function test_reports_require_authentication_and_financial_permission(): void
    {
        $this->getJson('/api/v1/admin/reports')->assertUnauthorized();
        $this->getJson('/api/v1/admin/reports/export')->assertUnauthorized();
        $this->getJson('/api/v1/admin/export')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/reports')->assertForbidden();
    }

    public static function roles(): array
    {
        return [['support', false], ['catalog', false], ['customer', false], ['finance', true], ['admin', true], ['super_admin', true]];
    }

    #[DataProvider('roles')]
    public function test_financial_role_matrix_is_enforced(string $role, bool $allowed): void
    {
        $user = User::factory()->create(['role' => $role]);

        $response = $this->actingAs($user)->getJson('/api/v1/admin/reports');

        $this->assertSame($allowed, in_array('finance.read', Permissions::abilities($user), true));
        if ($allowed) {
            $response->assertOk()->assertJsonPath('currency', 'MMK');
        } else {
            $response->assertForbidden();
        }
        foreach (['/api/v1/admin/reports/export', '/api/v1/admin/export'] as $path) {
            $this->getJson($path)->assertStatus($allowed ? 200 : 403);
        }
    }

    public function test_support_customer_lookup_never_exposes_wallet_balances_or_manage_abilities(): void
    {
        $support = User::factory()->create(['role' => 'support']);

        $this->actingAs($support)->getJson('/api/v1/admin/data?section=users')->assertOk()->assertJsonMissingPath('users.0.balance')->assertJsonMissingPath('users.0.reserved');
        $this->getJson('/api/v1/bootstrap')->assertJsonMissing(['abilities' => ['users.manage']]);
        $this->getJson('/api/v1/admin/data?section=ledger')->assertForbidden();
    }

    public function test_records_filter_across_pages_without_losing_search_or_business_date_boundaries(): void
    {
        User::factory()->count(27)->create(['name' => 'Filtered Customer', 'created_at' => CarbonImmutable::parse('2026-11-22 18:00:00', 'UTC')]);
        User::factory()->create(['name' => 'Filtered Customer excluded', 'created_at' => CarbonImmutable::parse('2026-11-22 17:29:59', 'UTC')]);

        $response = $this->actingAs($this->administrator())->getJson('/api/v1/admin/data?section=users&search=Filtered&from=2026-11-23&to=2026-11-23&page=2');

        $response->assertOk()->assertJsonPath('page.total', 27)->assertJsonPath('page.current_page', 2)->assertJsonCount(2, 'users');
        $this->getJson('/api/v1/admin/data?section=users&search=%27%20OR%201%3D1--')->assertOk()->assertJsonPath('page.total', 0);
    }

    public function test_reports_include_posted_sales_returns_without_counting_topups_as_revenue(): void
    {
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $commerce = app(Commerce::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-23 01:00:00', 'UTC'));
        $order = $commerce->create($customer, Product::first(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $commerce->accept($order, app(Provider::class)->request('purchase', [], $order->provider_key));
        $this->actingAs($this->administrator())->postJson('/api/v1/admin/orders/'.$order->id, ['action' => 'refund', 'amount' => 10000, 'reason' => 'Verified refund', 'client_key' => (string) Str::uuid()])->assertOk();

        $response = $this->getJson('/api/v1/admin/reports?from=2026-11-23&to=2026-11-23');

        $response->assertOk()->assertJsonPath('totals.gross_sales', 28000)->assertJsonPath('totals.sales_returns', 10000)->assertJsonPath('totals.net_sales', 18000)->assertJsonPath('totals.cost', 9000)->assertJsonPath('totals.gross_profit', 9000)->assertJsonPath('daily.0.date', '2026-11-23');
    }

    public function test_export_matches_applied_ledger_filters_and_neutralizes_spreadsheet_formulas(): void
    {
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $description = "+Formula\nမြန်မာ ငွေစာရင်းမှတ်တမ်း";
        DB::transaction(fn () => app(Wallet::class)->post($customer, 'report-adjust', 'adjustment', 1000, '=DANGEROUS', $description, 1000, 0, 'adjustment', 'wallet:'.$customer->id.':available'));

        $response = $this->actingAs($this->administrator())->get('/api/v1/admin/export?status=adjustment&search=DANGEROUS');

        $response->assertOk()->assertDownload('nexa-ledger.csv');
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=DANGEROUS", $csv);
        $this->assertStringContainsString("'+Formula", $csv);
        $this->assertStringNotContainsString('OPENING', $csv);
        $this->assertSame("'".$description, $this->csv($csv)[8][4]);
    }

    public function test_reconciliation_detects_a_corrupted_wallet_cache(): void
    {
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        DB::table('users')->where('id', $customer->id)->update(['balance' => 149000]);

        $response = $this->actingAs($this->administrator())->getJson('/api/v1/admin/reconciliation');

        $response->assertOk()->assertJsonPath('wallet_mismatches.count', 1)->assertJsonPath('wallet_mismatches.items.0.id', $customer->id)->assertJsonPath('wallet_mismatches.items.0.ledger_balance', 150000)->assertJsonPath('unbalanced_journals.count', 0);
    }

    public function test_invalid_report_dates_and_unbounded_page_sizes_are_rejected(): void
    {
        $this->actingAs($this->administrator());

        $this->getJson('/api/v1/admin/reports?from=2026-11-24&to=2026-11-23')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson('/api/v1/admin/data?section=users&per_page=1000')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson('/api/v1/admin/reports?to=2026-11-23')->assertOk();

    }

    public function test_export_metadata_identifies_empty_reports_resolved_filters_and_generation_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-23 19:00:00', 'UTC'));
        $cutoff = (int) DB::table('journals')->max('id');
        $this->actingAs($this->administrator());
        $snapshot = $this->getJson('/api/v1/admin/reports?from=2000-01-01&to=2000-01-02')->assertOk()->assertJsonPath('journal_id_cutoff', $cutoff);
        $response = $this->get('/api/v1/admin/reports/export?from=2000-01-01&to=2000-01-02&search=%3Dnot-a-formula&page=5&per_page=1')->assertOk()->assertDownload('nexa-daily-financials.csv')->assertHeader('Cache-Control', 'no-store, private');
        $rows = $this->csv($response->streamedContent());
        $this->assertCount(8, $rows);
        $this->assertSame(['Nexa export', 'Daily financials', 'format_version', '1'], $rows[0]);
        $this->assertSame(['Generated at (UTC)', $snapshot->json('generated_at')], $rows[1]);
        $this->assertSame(['Business timezone', 'Asia/Rangoon'], $rows[2]);
        $this->assertSame(['Currency', 'MMK'], $rows[3]);
        $this->assertEquals(['from' => '2000-01-01', 'to' => '2000-01-02', 'search' => '=not-a-formula'], json_decode($rows[4][1], true));
        $this->assertSame(['Journal ID cutoff', (string) $cutoff], $rows[5]);
        $this->assertSame('Business date (Asia/Rangoon)', $rows[7][0]);
        $audit = json_decode(DB::table('audit_logs')->where('action', 'report.export')->latest('id')->value('details'), true);
        $this->assertSame($cutoff, $audit['journal_id_cutoff']);
        $this->assertSame($snapshot->json('generated_at'), $audit['generated_at']);
        $default = $this->csv($this->get('/api/v1/admin/reports/export')->streamedContent());
        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-11-24'], json_decode($default[4][1], true));
    }

    public function test_streamed_ledger_excludes_new_journals_between_chunks_without_duplicates_or_omissions(): void
    {
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $wallet = app(Wallet::class);
        $expected = [];
        for ($number = 1; $number <= 205; $number++) {
            $reference = 'STREAM-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
            DB::transaction(fn () => $wallet->post($customer, 'stream:'.$number, 'adjustment', 1, $reference, 'Export fixture', 1, 0, 'adjustment', 'wallet:'.$customer->id.':available'));
            $expected[] = $reference;
        }
        $cutoff = (int) DB::table('journals')->max('id');
        $active = true;
        $inserted = false;
        DB::listen(function (QueryExecuted $query) use (&$active, &$inserted, $wallet, $customer): void {
            if ($active && ! $inserted && str_contains($query->sql, 'from "journals"') && str_contains($query->sql, 'limit 200')) {
                $inserted = true;
                DB::transaction(fn () => $wallet->post($customer, 'stream:late', 'adjustment', 1, 'STREAM-LATE', 'Arrived during streaming', 1, 0, 'adjustment', 'wallet:'.$customer->id.':available'));
            }
        });
        try {
            $response = $this->actingAs($this->administrator())->get('/api/v1/admin/export?status=adjustment&search=STREAM&page=2&per_page=1')->assertOk();
            $rows = $this->csv($response->streamedContent());
        } finally {
            $active = false;
        }
        $this->assertTrue($inserted, 'A real journal must arrive after the first chunk was read.');
        $this->assertSame(['Journal ID cutoff', (string) $cutoff], $rows[5]);
        $this->assertSame(['search' => 'STREAM', 'status' => 'adjustment'], json_decode($rows[4][1], true));
        $this->assertSame(array_reverse($expected), array_column(array_slice($rows, 8), 1));
        $this->assertDatabaseHas('journals', ['reference' => 'STREAM-LATE']);
    }
}
