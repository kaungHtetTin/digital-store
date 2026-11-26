<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\StorageCapacity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StorageCapacityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['shop.demo' => true, 'shop.storage_min_free_mb' => 512]);
        $this->seed();
        Http::preventStrayRequests();
    }

    private function probe(?array $measurement): StorageCapacity
    {
        $probe = new class($measurement) extends StorageCapacity
        {
            public array $paths = [];

            public function __construct(private ?array $measurement) {}

            protected function measure(string $path): ?array
            {
                $this->paths[] = $path;

                return $this->measurement;
            }
        };
        app()->instance(StorageCapacity::class, $probe);

        return $probe;
    }

    public static function capacityCases(): array
    {
        return [[536870911, true, 'warning'], [536870912, true, 'ok'], [536870913, true, 'ok'], [0, true, 'warning'], [1073741824, false, 'warning']];
    }

    #[DataProvider('capacityCases')]
    public function test_each_local_volume_checks_the_exact_threshold_and_write_access(int $free, bool $writable, string $expected): void
    {
        $probe = $this->probe(['free_bytes' => $free, 'total_bytes' => 2147483648, 'writable' => $writable]);

        $checks = $probe->checks();

        $this->assertCount(2, $checks);
        foreach ($checks as $check) {
            $this->assertSame($expected, $check['status']);
            $this->assertSame($free, $check['free_bytes']);
            $this->assertSame(536870912, $check['minimum_free_bytes']);
            $this->assertSame(now()->toIso8601String(), $check['observed_at']);
        }
        Http::assertNothingSent();
    }

    public function test_unavailable_measurements_warn_without_reporting_zero_or_an_observation(): void
    {
        $checks = $this->probe(null)->checks();
        $this->assertSame('warning', $checks[0]['status']);
        $this->assertNull($checks[0]['free_bytes']);
        $this->assertNull($checks[0]['observed_at']);
    }

    public static function invalidThresholds(): array
    {
        return [[-1], ['invalid'], ['1.5'], [1048577], [true], [false], [null]];
    }

    #[DataProvider('invalidThresholds')]
    public function test_invalid_threshold_warns_instead_of_disabling_the_check(mixed $threshold): void
    {
        config(['shop.storage_min_free_mb' => $threshold]);
        $checks = $this->probe(['free_bytes' => 1073741824, 'total_bytes' => 2147483648, 'writable' => true])->checks();
        $this->assertSame('warning', $checks[0]['status']);
        $this->assertNull($checks[0]['minimum_free_bytes']);
        $this->assertSame('Storage warning threshold is invalid.', $checks[0]['detail']);
    }

    public function test_zero_threshold_keeps_unavailable_and_write_checks_enabled(): void
    {
        config(['shop.storage_min_free_mb' => 0]);
        $healthy = $this->probe(['free_bytes' => 0, 'total_bytes' => 2147483648, 'writable' => true])->checks();
        $this->assertSame('ok', $healthy[0]['status']);
        $unwritable = $this->probe(['free_bytes' => 1073741824, 'total_bytes' => 2147483648, 'writable' => false])->checks();
        $this->assertSame('warning', $unwritable[0]['status']);
        $missing = $this->probe(null)->checks();
        $this->assertSame('warning', $missing[0]['status']);
    }

    public function test_missing_directory_and_nonlocal_storage_fail_closed_without_creating_paths(): void
    {
        $path = storage_path('framework/testing/missing-capacity-'.Str::uuid());
        config(['filesystems.disks.local.root' => $path, 'filesystems.disks.backups.driver' => 's3']);

        $checks = (new StorageCapacity)->checks();

        foreach ($checks as $check) {
            $this->assertSame('warning', $check['status']);
            $this->assertNull($check['free_bytes']);
        }
        $this->assertDirectoryDoesNotExist($path);
        Http::assertNothingSent();
    }

    public function test_file_database_volume_is_checked_but_paths_are_never_exposed(): void
    {
        $original = DB::getDefaultConnection();
        $path = storage_path('framework/testing/SENSITIVE-CAPACITY-PATH/database.sqlite');
        config(['database.connections.capacity_fixture' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '']]);
        DB::setDefaultConnection('capacity_fixture');
        try {
            $probe = $this->probe(['free_bytes' => 1073741824, 'total_bytes' => 2147483648, 'writable' => true]);
            $checks = $probe->checks();
            $this->assertSame('storage_database', $checks[2]['id']);
            $this->assertContains(dirname($path), $probe->paths);
            $this->assertStringNotContainsString('SENSITIVE-CAPACITY-PATH', json_encode($checks));
            $this->assertFileDoesNotExist($path);
        } finally {
            DB::setDefaultConnection($original);
        }
    }

    public function test_financial_overview_exposes_capacity_warning_without_customer_access_or_network_probe(): void
    {
        $this->probe(['free_bytes' => 1, 'total_bytes' => 2147483648, 'writable' => true]);
        $staff = User::factory()->create(['role' => 'finance']);
        $response = $this->actingAs($staff)->getJson('/api/v1/admin/data?section=overview')->assertOk();
        $checks = array_column($response->json('operations.checks'), null, 'id');
        $this->assertSame('warning', $checks['storage_private']['status']);
        $this->assertSame(1, $checks['storage_backups']['free_bytes']);
        $this->actingAs(User::where('email', 'alex@nexa.test')->firstOrFail())->getJson('/api/v1/admin/data?section=overview')->assertForbidden();
        $this->getJson('/api/v1/bootstrap')->assertOk()->assertJsonMissingPath('operations');
        Http::assertNothingSent();
    }
}
