<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\User;
use App\Services\Provider;
use App\Services\Settings;
use App\Services\SupplierWalletMonitor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierWalletMonitorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['shop.demo' => true, 'shop.supplier_wallet_checks' => false]);
        $this->seed();
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'SENSITIVE-SYNTHETIC-WALLET-KEY');
        Http::preventStrayRequests();
    }

    private function actor(string $role = 'super_admin'): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function response(mixed $balance = '125.000000000001', string $currency = 'VND'): void
    {
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/balance*' => Http::response(['success' => true, 'walletCurrency' => $currency, 'balance' => $balance, 'private_upstream_note' => 'MUST-NOT-BE-RETAINED'])]);
    }

    private function snapshot(): array
    {
        return app(SupplierWalletMonitor::class)->snapshot();
    }

    public static function financialRoles(): array
    {
        return [['super_admin'], ['admin'], ['finance']];
    }

    #[DataProvider('financialRoles')]
    public function test_authorized_refresh_records_only_normalized_evidence_and_never_moves_money(string $role): void
    {
        Settings::put('supplier_min_balance_VND', '125');
        $journals = DB::table('journals')->count();
        $this->response();
        $this->actingAs($this->actor($role))->getJson('/api/v1/admin/provider-balance')->assertOk()->assertExactJson(['success' => true, 'walletCurrency' => 'VND', 'balance' => '125.000000000001', 'demo' => false]);

        $check = $this->snapshot();
        $this->assertSame('ok', $check['status']);
        $this->assertSame('125.000000000001', $check['balance']);
        $this->assertSame('125', $check['minimum_balance']);
        $this->assertSame($journals, DB::table('journals')->count());
        $evidence = Settings::get('supplier_wallet_observation');
        $this->assertArrayNotHasKey('private_upstream_note', $evidence);
        $audit = DB::table('audit_logs')->where('action', 'supplier.wallet_read')->sole();
        $this->assertSame(auth()->id(), $audit->actor_id);
        $this->assertSame(['sequence' => 1, 'status' => 'succeeded', 'superseded' => false], json_decode($audit->details, true));
        $this->assertStringNotContainsString('SENSITIVE-SYNTHETIC-WALLET-KEY', json_encode($evidence));
        $this->assertStringNotContainsString('fingerprint', json_encode($check));
        Http::assertSentCount(1);
    }

    public function test_canboso_balance_accepts_currency_and_rejects_unsupported_units(): void
    {
        $supplier = Supplier::where('code', 'canboso')->firstOrFail();
        $path = '/api/v1/admin/suppliers/'.$supplier->id.'/balance';
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/balance*' => Http::sequence()
            ->push(['success' => true, 'currency' => 'USD', 'balance' => 5.30])
            ->push(['success' => true, 'currency' => 'OTHER', 'balance' => 10])]);

        $this->actingAs($this->actor())->getJson($path)->assertOk()
            ->assertExactJson(['success' => true, 'walletCurrency' => 'USD', 'balance' => 5.30, 'demo' => false]);
        $this->assertSame('USD', $this->snapshot()['wallet_currency']);
        $this->assertSame('5.3', $this->snapshot()['balance']);

        $this->getJson($path)->assertStatus(502);
        $this->assertSame('5.3', $this->snapshot()['balance']);
        Http::assertSentCount(2);
    }

    public static function balances(): array
    {
        return [['0', '0', 'warning'], ['100', '100', 'warning'], ['99.999999999999', '100', 'warning'], ['100.000000000001', '100', 'ok']];
    }

    #[DataProvider('balances')]
    public function test_low_balance_comparison_is_exact_and_includes_the_threshold(string $balance, string $threshold, string $status): void
    {
        Settings::put('supplier_min_balance_USD', $threshold);
        $this->response($balance, 'USD');
        app(SupplierWalletMonitor::class)->refresh();
        $this->assertSame($status, $this->snapshot()['status']);
        $this->assertSame('USD', $this->snapshot()['wallet_currency']);
    }

    public function test_snapshot_never_probes_and_missing_threshold_or_stale_time_warns(): void
    {
        $this->assertSame('warning', $this->snapshot()['status']);
        $this->assertNull($this->snapshot()['balance']);
        Http::assertNothingSent();
        $this->response('1000');
        app(SupplierWalletMonitor::class)->refresh();
        $this->assertSame('warning', $this->snapshot()['status']);
        Settings::put('supplier_min_balance_VND', '100');
        $this->travel(15)->minutes();
        $this->assertSame('ok', $this->snapshot()['status']);
        $this->travel(1)->seconds();
        $this->assertSame('warning', $this->snapshot()['status']);
        $this->assertSame('1000', $this->snapshot()['balance']);
        Http::assertSentCount(1);
    }

    public function test_failed_latest_read_keeps_the_previous_good_balance_without_refreshing_its_time(): void
    {
        Settings::put('supplier_min_balance_VND', '100');
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/balance*' => Http::sequence()->push(['success' => true, 'walletCurrency' => 'VND', 'balance' => '1000'])->push(['success' => false, 'secret' => 'DO-NOT-RETAIN'], 503)]);
        app(SupplierWalletMonitor::class)->refresh();
        $observed = $this->snapshot()['observed_at'];
        $this->travel(2)->minutes();
        $this->actingAs($this->actor())->getJson('/api/v1/admin/provider-balance')->assertStatus(502);
        $check = $this->snapshot();
        $this->assertSame('warning', $check['status']);
        $this->assertSame('1000', $check['balance']);
        $this->assertSame($observed, $check['observed_at']);
        $this->assertSame('The latest supplier wallet check failed. Refresh its balance.', $check['detail']);
        $this->assertStringNotContainsString('DO-NOT-RETAIN', json_encode(Settings::get('supplier_wallet_attempt')));
    }

    public function test_credential_or_demo_mode_changes_hide_the_old_wallet_amount(): void
    {
        $this->response('1000');
        app(SupplierWalletMonitor::class)->refresh();
        Settings::put('provider_key', 'CHANGED-SYNTHETIC-KEY');
        $this->assertNull($this->snapshot()['balance']);
        Settings::put('provider_key', 'SENSITIVE-SYNTHETIC-WALLET-KEY');
        config(['shop.demo' => true]);
        $this->assertNull($this->snapshot()['balance']);
    }

    public function test_older_late_response_cannot_replace_a_newer_successful_observation(): void
    {
        $provider = new class extends Provider
        {
            public int $calls = 0;

            public function request(string $endpoint, array $data = [], ?string $idempotency = null, ?string $expectedFingerprint = null, ?\Closure $beforeSend = null, bool $replay = false): array
            {
                $this->calls++;
                if ($this->calls === 1) {
                    app(SupplierWalletMonitor::class)->refresh();
                    $amount = '100';
                } else {
                    $amount = '1000';
                }

                return ['_http' => 200, '_valid_json' => true, 'success' => true, 'walletCurrency' => 'VND', 'balance' => $amount];
            }
        };
        app()->instance(Provider::class, $provider);
        Settings::put('supplier_min_balance_VND', '500');

        app(SupplierWalletMonitor::class)->refresh();

        $this->assertSame('1000', $this->snapshot()['balance']);
        $this->assertSame('ok', $this->snapshot()['status']);
        $this->assertSame(2, Settings::get('supplier_wallet_observation')['sequence']);
        Http::assertNothingSent();
    }

    public static function invalidObservations(): array
    {
        return [['at', null], ['at', ''], ['at', 'invalid'], ['balance', '-1'], ['balance', 'invalid'], ['currency', 'OTHER'], ['sequence', -1]];
    }

    #[DataProvider('invalidObservations')]
    public function test_corrupt_persisted_metadata_never_claims_a_healthy_wallet(string $field, mixed $value): void
    {
        Settings::put('supplier_min_balance_VND', '100');
        $this->response('1000');
        app(SupplierWalletMonitor::class)->refresh();
        $observation = Settings::get('supplier_wallet_observation');
        $observation[$field] = $value;
        Settings::put('supplier_wallet_observation', $observation);
        $this->assertSame('warning', $this->snapshot()['status']);
    }

    public function test_settings_validate_canonical_native_decimals_and_are_super_admin_only(): void
    {
        $this->actingAs($this->actor('finance'))->patchJson('/api/v1/admin/settings', ['supplier_min_balance_USD' => '0.1'])->assertForbidden();
        $this->actingAs($this->actor())->patchJson('/api/v1/admin/settings', ['supplier_min_balance_USD' => '-1'])->assertUnprocessable();
        $this->patchJson('/api/v1/admin/settings', ['supplier_min_balance_USD' => '0.0000000000001'])->assertUnprocessable();
        $this->patchJson('/api/v1/admin/settings', ['supplier_min_balance_USD' => '1000000000001'])->assertUnprocessable();
        $this->patchJson('/api/v1/admin/settings', ['supplier_min_balance_USD' => '125.000000000001', 'supplier_min_balance_VND' => '0'])->assertOk();
        $this->getJson('/api/v1/admin/data?section=settings')->assertOk()->assertJsonPath('settings.supplier_min_balance_USD', '125.000000000001');
        $this->patchJson('/api/v1/admin/settings', ['supplier_min_balance_USD' => null])->assertOk();
        $this->assertNull(Settings::get('supplier_min_balance_USD'));
        $this->assertSame('0', Settings::get('supplier_min_balance_VND'));
    }

    public function test_unbounded_numeric_exponent_is_refused_before_decimal_expansion(): void
    {
        $this->response('1e-999999999');
        $this->actingAs($this->actor())->getJson('/api/v1/admin/provider-balance')->assertStatus(502);
        $this->assertNull(Settings::get('supplier_wallet_observation'));
        $this->assertSame('failed', Settings::get('supplier_wallet_attempt')['status']);
    }

    public function test_customer_cannot_probe_or_read_operational_observations(): void
    {
        $this->getJson('/api/v1/admin/provider-balance')->assertUnauthorized();
        $this->actingAs(User::where('email', 'alex@nexa.test')->firstOrFail())->getJson('/api/v1/admin/provider-balance')->assertForbidden();
        $this->getJson('/api/v1/admin/data?section=overview')->assertForbidden();
        $this->getJson('/api/v1/bootstrap')->assertJsonMissingPath('operations');
        $this->assertNull(Settings::get('supplier_wallet_attempt'));
        Http::assertNothingSent();
    }

    public function test_periodic_command_is_disabled_by_default_and_enabled_checks_report_low_funds(): void
    {
        $this->artisan('shop:supplier-wallet-check')->assertSuccessful();
        $this->assertNull(Settings::get('supplier_wallet_attempt'));
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains($event->command ?? '', 'shop:supplier-wallet-check'));
        $this->assertNotNull($event);
        $this->assertFalse($event->filtersPass(app()));
        Http::assertNothingSent();
        config(['shop.supplier_wallet_checks' => true]);
        $this->assertTrue($event->filtersPass(app()));
        Settings::put('supplier_min_balance_VND', '100');
        Http::fake(['https://canboso.com/api/v2/telegram-buyer/balance*' => Http::sequence()->push(['success' => true, 'walletCurrency' => 'VND', 'balance' => '100'])->push(['success' => true, 'walletCurrency' => 'VND', 'balance' => '1000'])]);
        $this->artisan('shop:supplier-wallet-check')->assertFailed();
        $this->artisan('shop:supplier-wallet-check')->assertSuccessful();
        Http::assertSentCount(2);
    }
}
