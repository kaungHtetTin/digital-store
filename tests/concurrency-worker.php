<?php

use App\Exceptions\ProviderRequestNotSent;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ShopController;
use App\Http\Middleware\VerifySessionIdentity;
use App\Jobs\CheckRenewals;
use App\Jobs\PurchaseOrder;
use App\Jobs\SendShopEmail;
use App\Models\Order;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\Topup;
use App\Models\User;
use App\Rules\AccountPassword;
use App\Services\Commerce;
use App\Services\FinancialReports;
use App\Services\Provider;
use App\Services\PurchaseAttempts;
use App\Services\Renewals;
use App\Services\SessionIdentity;
use App\Services\Settings;
use App\Services\SubscriptionBilling;
use App\Services\SupplierExposure;
use App\Services\TwoFactorAuth;
use App\Services\Wallet;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $exception): never {
    fwrite(STDERR, 'Concurrency worker failed: '.$exception->getMessage().PHP_EOL);
    exit(1);
});

function concurrencyAssert(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$actual = realpath(DB::connection()->getDatabaseName());
$expected = realpath(getenv('CONCURRENCY_DATABASE') ?: '');
$root = realpath(base_path('artifacts'));
$normalize = function (string $path): string {
    $path = str_replace('\\', '/', $path);

    return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
};
concurrencyAssert(app()->environment('testing') && Settings::demo() && config('database.default') === 'sqlite' && config('queue.default') === 'database', 'Use the isolated testing sandbox and durable database queue.');
concurrencyAssert($actual !== false && $expected !== false && $root !== false && $normalize($actual) === $normalize($expected) && str_starts_with($normalize($actual), $normalize($root).'/') && preg_match('/\Aconcurrency-[0-9]+(?:-[a-f0-9-]+)?\.sqlite\z/D', basename($actual)) === 1, 'The concurrency harness refuses databases outside its generated artifacts path.');
Http::preventStrayRequests();
if ($clock = getenv('CONCURRENCY_NOW')) {
    $date = CarbonImmutable::parse($clock);
    Carbon::setTestNow($date);
    CarbonImmutable::setTestNow($date);
}

function concurrencyGate(): void
{
    concurrencyAssert(getenv('CONCURRENCY_GATE') === '1', 'Competing operations require the parent-process barrier.');
    echo "READY\n";
    fflush(STDOUT);
    concurrencyAssert(trim(fgets(STDIN) ?: '') === 'GO', 'The parent did not release the concurrency barrier.');
}

function concurrencyDone(mixed $result): never
{
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}

function concurrencyAwaitSetting(string $key): void
{
    $deadline = microtime(true) + 10;
    while (! Settings::get($key, false)) {
        concurrencyAssert(microtime(true) < $deadline, 'Timed out waiting for the explicit dispatch/cancellation handshake.');
        usleep(20000);
    }
}

function concurrencyUser(string $label, string $role = 'customer'): User
{
    return User::firstOrCreate(['email' => 'concurrency-'.$label.'@nexa.test'], ['name' => 'Concurrency '.$label, 'role' => $role, 'status' => 'active', 'email_verified_at' => now(), 'password' => 'SyntheticFixture!2026']);
}

function concurrencyTopup(User $customer): Topup
{
    $method = DB::table('payment_methods')->first();

    return Topup::create(['reference' => 'RACE-'.Str::uuid(), 'user_id' => $customer->id, 'payment_method_id' => $method->id, 'amount' => 50000, 'method_snapshot' => ['name' => $method->name], 'transfer_reference' => 'SYNTHETIC-'.Str::uuid(), 'payer' => $customer->name, 'transferred_at' => now(), 'proof_path' => 'synthetic-concurrency-proof.webp', 'proof_hash' => hash('sha256', 'synthetic proof'), 'client_key' => (string) Str::uuid()]);
}

function concurrencyRequest(User $user, array $data): Request
{
    Auth::setUser($user);
    $request = Request::create('/concurrency-fixture', 'POST', $data);
    $request->setUserResolver(fn (): User => $user);

    return $request;
}

function concurrencyFixture(string $label): array
{
    $fixture = Settings::get('concurrency:'.$label);
    concurrencyAssert(is_array($fixture), 'Missing isolated concurrency fixture.');

    return $fixture;
}

function concurrencyQueued(string $class, ?Closure $predicate = null): array
{
    $found = [];
    foreach (DB::table('jobs')->orderBy('id')->get() as $row) {
        $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
        if (($payload['displayName'] ?? null) !== $class) {
            continue;
        }
        $command = unserialize($payload['data']['command'], ['allowed_classes' => [$class, Carbon::class, CarbonImmutable::class]]);
        concurrencyAssert($command instanceof $class, 'Unexpected durable job command.');
        if ($predicate === null || $predicate($command)) {
            $found[] = $row;
        }
    }

    return $found;
}

function concurrencyFire(string $queue, string $expectedClass): void
{
    $job = Queue::connection('database')->pop($queue);
    concurrencyAssert($job !== null && ($job->payload()['displayName'] ?? null) === $expectedClass, 'Expected durable job was not first in its isolated queue.');
    $job->fire();
    concurrencyAssert($job->isDeleted() && ! $job->isReleased(), 'The isolated queued job did not complete and acknowledge.');
}

function concurrencyCrashPoint(string $phase): void
{
    if (getenv('CONCURRENCY_CRASH_POINT') !== $phase) {
        return;
    }
    echo 'KILLPOINT '.$phase.PHP_EOL;
    fflush(STDOUT);
    fgets(STDIN);
    throw new RuntimeException('The parent must terminate the worker at its selected crash boundary.');
}

function concurrencyCrashProvider(): Provider
{
    return new class extends Provider
    {
        public function request(string $endpoint, array $data = [], ?string $idempotency = null, ?string $expectedFingerprint = null, ?Closure $beforeSend = null, bool $replay = false): array
        {
            concurrencyAssert($endpoint === 'purchase' && $idempotency !== null && $expectedFingerprint === $this->fingerprint(), 'Crash fixture received an unexpected endpoint or credential identity.');
            $beforeSend?->__invoke();
            $label = getenv('CONCURRENCY_CASE');
            $fixture = concurrencyFixture('crash-'.$label);
            concurrencyAssert($fixture['key'] === $idempotency && $fixture['body'] === $data, 'Crash recovery changed the original supplier key or payload.');
            $remote = Settings::get('concurrency:crash-remote-'.$label);
            $result = $remote['response'] ?? parent::request($endpoint, $data, $idempotency, $expectedFingerprint, replay: $replay);
            Settings::put('concurrency:crash-remote-'.$label, ['requests' => ($remote['requests'] ?? 0) + 1, 'accepted_orders' => 1, 'response' => $result]);
            concurrencyCrashPoint('supplier_accepted');

            return $result;
        }
    };
}

function concurrencyCapacityTransport(): void
{
    config(['shop.demo' => false]);
    Http::fake(['https://canboso.com/api/v2/telegram-buyer/purchase' => function (ClientRequest $request): PromiseInterface {
        return Http::response(['success' => true, 'order' => ['orderCode' => 'CAP-'.substr($request->header('Idempotency-Key')[0], 0, 24), 'status' => 'completed'], 'payment' => ['amount' => 50000, 'currency' => 'VND'], 'delivery' => ['accounts' => [['user' => 'synthetic-capacity@example.invalid', 'password' => 'Synthetic fixture only']]]]);
    }]);
}

function concurrencyMeasured(Closure $operation): array
{
    $started = hrtime(true);
    $result = $operation();

    return ['milliseconds' => (hrtime(true) - $started) / 1000000, 'result' => $result];
}

$operation = $argv[1] ?? '';
switch ($operation) {
    case 'prepare':
        Artisan::call('migrate', ['--force' => true]);
        Artisan::call('db:seed', ['--force' => true]);
        $user = User::where('email', 'alex@nexa.test')->firstOrFail();
        DB::transaction(fn () => app(Wallet::class)->post($user, 'test-reduce', 'adjustment', 140000, 'TEST', 'Prepare concurrency test', -140000, 0, 'wallet:'.$user->id.':available', 'test_clearing'));
        concurrencyDone(['prepared' => true, 'journal_mode' => DB::selectOne('PRAGMA journal_mode')->journal_mode]);

    case 'prepare-exposure':
        $users = [];
        foreach ([0, 1] as $slot) {
            $customer = concurrencyUser('exposure-'.$slot);
            DB::transaction(fn () => app(Wallet::class)->post($customer, 'exposure-opening:'.$slot, 'adjustment', 100000, 'EXPOSURE-FIXTURE', 'Synthetic exposure race funds', 100000, 0, 'test_clearing', 'wallet:'.$customer->id.':available'));
            $users[] = $customer->id;
        }
        Settings::put('concurrency:exposure', ['users' => $users]);
        Settings::put('supplier_open_limit_mmk', 9000 + (int) Order::where('payment_status', 'reserved')->sum('estimated_cost_mmk'));
        concurrencyDone(['prepared' => true]);

    case 'exposure-purchase':
        $fixture = concurrencyFixture('exposure');
        $customer = User::findOrFail($fixture['users'][(int) getenv('CONCURRENCY_STAFF_SLOT')]);
        $product = Product::firstOrFail();
        concurrencyGate();
        try {
            app(Commerce::class)->create($customer, $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
            concurrencyDone('accepted');
        } catch (ValidationException $exception) {
            concurrencyAssert(isset($exception->errors()['product']), 'Exposure race failed for an unrelated reason.');
            concurrencyDone('limited');
        }

    case 'check-exposure':
        $fixture = concurrencyFixture('exposure');
        $order = Order::whereIn('user_id', $fixture['users'])->sole();
        concurrencyAssert($order->estimated_cost_mmk === 9000 && $order->payment_status === 'reserved', 'Exposure race exceeded its global estimate limit.');
        foreach ($fixture['users'] as $userId) {
            $customer = User::findOrFail($userId);
            concurrencyAssert($customer->balance === 100000 && $customer->reserved === ($order->user_id === $userId ? 28000 : 0), 'Exposure race changed the losing wallet or duplicated the winner.');
        }
        $jobs = concurrencyQueued(PurchaseOrder::class, fn (PurchaseOrder $job): bool => $job->orderId === $order->id);
        concurrencyAssert(count($jobs) === 1 && DB::table('journals')->where('event_key', 'reserve:'.$order->id)->count() === 1, 'Exposure race duplicated dispatch or reservation.');
        app(Commerce::class)->fail($order, 'Synthetic known-unsent exposure fixture cleanup.');
        DB::table('jobs')->where('id', $jobs[0]->id)->delete();
        Settings::put('supplier_open_limit_mmk', null);
        concurrencyDone(['accepted_orders' => 1, 'limited_orders' => 1, 'peak_estimate_mmk' => 9000, 'reservations' => 1, 'unsent_cleanup' => true]);

    case 'purchase':
        $user = User::where('email', 'alex@nexa.test')->firstOrFail();
        $product = Product::firstOrFail();
        concurrencyGate();
        try {
            app(Commerce::class)->create($user, $product, 1, 8000, ['quantity' => 1], (string) Str::uuid());
            concurrencyDone('accepted');
        } catch (ValidationException) {
            concurrencyDone('insufficient');
        }

    case 'check':
        $user = User::where('email', 'alex@nexa.test')->firstOrFail();
        concurrencyAssert(Order::count() === 1 && $user->balance === 10000 && $user->reserved === 8000, 'Competing purchases violated wallet/order invariants.');
        concurrencyDone(['orders' => 1, 'reserved' => 8000, 'available' => 2000]);

    case 'prepare-recovery':
        $user = User::where('email', 'alex@nexa.test')->firstOrFail();
        $factors = app(TwoFactorAuth::class);
        $setup = $factors->setup($user, 'NexaCustomer!2026', null, 'concurrency');
        $otp = (new Google2FA)->oathTotp($setup['secret'], intdiv(now()->timestamp, 30));
        $enabled = $factors->setup($user, 'NexaCustomer!2026', $otp, 'concurrency');
        concurrencyDone(['code' => $enabled['recovery_codes'][0]]);

    case 'recovery':
        $user = User::where('email', 'alex@nexa.test')->firstOrFail();
        concurrencyGate();
        try {
            app(TwoFactorAuth::class)->login($user, 'NexaCustomer!2026', null, getenv('CONCURRENCY_RECOVERY_CODE'));
            concurrencyDone('accepted');
        } catch (ValidationException) {
            concurrencyDone('rejected');
        }

    case 'check-recovery':
        $user = User::where('email', 'alex@nexa.test')->firstOrFail();
        concurrencyAssert(count($user->two_factor_recovery_codes) === 7 && DB::table('audit_logs')->where('action', 'security.mfa.recovery_used')->count() === 1, 'Recovery code was not consumed exactly once.');
        concurrencyDone(['accepted_uses' => 1, 'remaining_codes' => 7]);

    case 'prepare-review':
        $label = getenv('CONCURRENCY_CASE');
        concurrencyAssert(in_array($label, ['approval', 'decision'], true), 'Unknown review scenario.');
        $customer = concurrencyUser($label);
        $topup = concurrencyTopup($customer);
        $staff = [User::where('role', 'super_admin')->firstOrFail()->id, concurrencyUser('finance', 'finance')->id];
        Settings::put('concurrency:'.$label, ['user' => $customer->id, 'topup' => $topup->id, 'staff' => $staff]);
        concurrencyDone(['prepared' => $label]);

    case 'review':
        $fixture = concurrencyFixture(getenv('CONCURRENCY_CASE'));
        $slot = (int) getenv('CONCURRENCY_STAFF_SLOT');
        $status = getenv('CONCURRENCY_REVIEW_STATUS');
        concurrencyAssert(in_array($slot, [0, 1], true) && in_array($status, ['approved', 'rejected'], true), 'Invalid competing review.');
        $staff = User::findOrFail($fixture['staff'][$slot]);
        $topup = Topup::findOrFail($fixture['topup']);
        concurrencyAssert($topup->status === 'pending', 'Both review models must be loaded pending before the barrier.');
        $request = concurrencyRequest($staff, ['status' => $status, 'reason' => $status === 'rejected' ? 'Synthetic verified rejection' : null]);
        concurrencyGate();
        try {
            $result = app(AdminController::class)->review($request, $topup, app(Wallet::class));
            concurrencyDone($result->status);
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }
            concurrencyDone('conflict');
        }

    case 'check-review':
        $fixture = concurrencyFixture(getenv('CONCURRENCY_CASE'));
        $topup = Topup::findOrFail($fixture['topup']);
        $customer = User::findOrFail($fixture['user']);
        $approved = $topup->status === 'approved';
        concurrencyAssert(in_array($topup->status, ['approved', 'rejected'], true) && in_array($topup->reviewer_id, $fixture['staff'], true), 'Review did not retain one authorized final decision.');
        concurrencyAssert($customer->balance === ($approved ? 50000 : 0) && $customer->reserved === 0, 'Review credited an incorrect customer balance.');
        $journal = DB::table('journals')->where('event_key', 'topup:'.$topup->id)->first();
        concurrencyAssert(DB::table('journals')->where('event_key', 'topup:'.$topup->id)->count() === ($approved ? 1 : 0), 'Review posted a duplicate or rejected credit.');
        if ($journal) {
            $entries = DB::table('journal_entries')->where('journal_id', $journal->id);
            concurrencyAssert($journal->amount === 50000 && $journal->actor_id === $topup->reviewer_id && $entries->count() === 2 && (int) (clone $entries)->sum('debit') === 50000 && (int) (clone $entries)->sum('credit') === 50000, 'The credited journal is not balanced or has the wrong reviewer.');
        }
        $audits = DB::table('audit_logs')->where('target', $topup->reference)->whereIn('action', ['topup.approved', 'topup.rejected']);
        concurrencyAssert($audits->count() === 1 && $audits->value('actor_id') === $topup->reviewer_id, 'A losing review rewrote the reviewer or duplicated audit.');
        concurrencyAssert(DB::table('shop_notifications')->where('event_key', 'topup:'.$topup->id)->count() === 1, 'Review notification was not unique.');
        concurrencyAssert(count(concurrencyQueued(SendShopEmail::class, fn ($job): bool => $job->eventKey === 'topup:'.$topup->id)) === 1, 'Review email intent was not unique.');
        $previous = Settings::get('concurrency:review-recheck-count', 0);
        $current = count(concurrencyQueued(CheckRenewals::class));
        concurrencyAssert($current - $previous === ($approved ? 1 : 0), 'Review queued duplicate or rejected renewal rechecks.');
        Settings::put('concurrency:review-recheck-count', $current);
        concurrencyDone(['decision' => $topup->status, 'credit_count' => $approved ? 1 : 0, 'notification_count' => 1, 'audit_count' => 1]);

    case 'prepare-renewal':
        $customer = concurrencyUser('renewal');
        DB::transaction(fn () => app(Wallet::class)->post($customer, 'fixture-renewal-opening', 'adjustment', 30000, 'FIXTURE-OPENING', 'Isolated subscription opening funds', 30000, 0, 'fixture_clearing', 'wallet:'.$customer->id.':available'));
        $product = Product::firstOrFail();
        config(['queue.connections.database.queue' => 'fixture-initial']);
        $request = concurrencyRequest($customer, ['product_id' => $product->id, 'consent' => true, 'authorized_amount' => 28000, 'client_key' => (string) Str::uuid()]);
        $subscription = app(ShopController::class)->subscribe($request, app(Commerce::class));
        Auth::forgetGuards();
        concurrencyFire('fixture-initial', PurchaseOrder::class);
        $subscription->refresh();
        concurrencyAssert($subscription->entitlement_status === 'active' && User::findOrFail($customer->id)->balance === 2000, 'Initial subscription was not actually fulfilled before preparing renewal.');
        $topup = concurrencyTopup($customer);
        $clock = $subscription->next_due_at->copy()->addMinute()->toIso8601String();
        Settings::put('concurrency:renewal', ['user' => $customer->id, 'subscription' => $subscription->id, 'topup' => $topup->id, 'staff' => User::where('role', 'super_admin')->firstOrFail()->id, 'clock' => $clock, 'expected_cycles' => 2, 'funded_balance' => 52000, 'captured_balance' => 24000]);
        concurrencyDone(['clock' => $clock]);

    case 'prepare-next-renewal':
        $fixture = concurrencyFixture('renewal');
        $subscription = Subscription::findOrFail($fixture['subscription']);
        concurrencyAssert($subscription->billing_status === 'ready' && $subscription->entitlement_status === 'active', 'The preceding paid cycle must finish before advancing another month.');
        $topup = concurrencyTopup(User::findOrFail($fixture['user']));
        $request = concurrencyRequest(User::findOrFail($fixture['staff']), ['status' => 'approved']);
        config(['queue.connections.database.queue' => 'fixture-following-recheck']);
        app(AdminController::class)->review($request, $topup, app(Wallet::class));
        $clock = $subscription->next_due_at->copy()->addMinute()->toIso8601String();
        Settings::put('concurrency:renewal', [...$fixture, 'topup' => $topup->id, 'clock' => $clock, 'expected_cycles' => 3, 'funded_balance' => 74000, 'captured_balance' => 46000]);
        concurrencyDone(['clock' => $clock]);

    case 'scheduler':
        concurrencyFixture('renewal');
        concurrencyGate();
        Artisan::call('shop:renew');
        concurrencyDone('scanned');

    case 'approve-and-recheck':
        $fixture = concurrencyFixture('renewal');
        $topup = Topup::findOrFail($fixture['topup']);
        $request = concurrencyRequest(User::findOrFail($fixture['staff']), ['status' => 'approved']);
        config(['queue.connections.database.queue' => 'fixture-recheck']);
        concurrencyGate();
        app(AdminController::class)->review($request, $topup, app(Wallet::class));
        Auth::forgetGuards();
        concurrencyFire('fixture-recheck', CheckRenewals::class);
        concurrencyDone('approved-and-rechecked');

    case 'check-renewal':
        $fixture = concurrencyFixture('renewal');
        $subscription = Subscription::findOrFail($fixture['subscription']);
        $customer = User::findOrFail($fixture['user']);
        $orders = Order::where('user_id', $customer->id);
        $order = (clone $orders)->latest('id')->firstOrFail();
        concurrencyAssert($orders->count() === $fixture['expected_cycles'] && DB::table('subscription_cycles')->where('subscription_id', $subscription->id)->count() === $fixture['expected_cycles'], 'Competing rechecks created duplicate renewal orders or cycles.');
        concurrencyAssert($customer->balance === $fixture['funded_balance'] && $customer->reserved === 28000 && $order->payment_status === 'reserved' && $subscription->billing_status === 'renewal_pending' && $subscription->entitlement_status === 'expired', 'Renewal did not reserve exactly once or activated before supplier confirmation.');
        concurrencyAssert(DB::table('journals')->where('event_key', 'reserve:'.$order->id)->count() === 1 && DB::table('journals')->where('event_key', 'topup:'.$fixture['topup'])->count() === 1, 'Renewal reservation or approved credit was not unique.');
        concurrencyAssert(count(concurrencyQueued(PurchaseOrder::class, fn ($job): bool => $job->orderId === $order->id)) === 1, 'The renewal did not persist exactly one purchase job.');
        concurrencyAssert(DB::table('shop_notifications')->where('event_key', 'subscription-submitted:'.$order->id)->count() === 1, 'The renewal submission notification was not unique.');
        concurrencyDone(['orders' => $orders->count(), 'cycles' => $fixture['expected_cycles'], 'renewal_jobs' => 1, 'reserved' => 28000, 'available' => $fixture['funded_balance'] - 28000, 'entitlement' => 'expired']);

    case 'prepare-delivery':
        $fixture = concurrencyFixture('renewal');
        $order = Order::where('user_id', $fixture['user'])->latest('id')->firstOrFail();
        $jobs = concurrencyQueued(PurchaseOrder::class, fn ($job): bool => $job->orderId === $order->id);
        concurrencyAssert(count($jobs) === 1, 'Exactly one original renewal job is required before duplicate-delivery injection.');
        DB::table('jobs')->where('id', $jobs[0]->id)->update(['queue' => 'fixture-delivery']);
        PurchaseOrder::dispatch($order->id)->onQueue('fixture-delivery');
        concurrencyAssert(count(concurrencyQueued(PurchaseOrder::class, fn ($job): bool => $job->orderId === $order->id)) === 2, 'Could not inject the duplicate durable delivery.');
        concurrencyDone(['injected_duplicate' => true]);

    case 'deliver':
        $job = Queue::connection('database')->pop('fixture-delivery');
        concurrencyAssert($job !== null && ($job->payload()['displayName'] ?? null) === PurchaseOrder::class, 'Both delivery workers must reserve separate durable jobs before the barrier.');
        concurrencyGate();
        $job->fire();
        concurrencyAssert($job->isDeleted() || $job->isReleased(), 'Duplicate delivery was neither acknowledged nor released.');
        concurrencyDone($job->isReleased() ? 'released' : 'processed');

    case 'finish-delivery':
        $job = Queue::connection('database')->pop('fixture-delivery');
        if ($job) {
            concurrencyAssert(($job->payload()['displayName'] ?? null) === PurchaseOrder::class, 'Unexpected job in the isolated delivery queue.');
            $job->fire();
            concurrencyAssert($job->isDeleted() && ! $job->isReleased(), 'A completed purchase was not safely acknowledged on retry.');
        }
        concurrencyDone(['retry_present' => $job !== null]);

    case 'check-delivery':
        $fixture = concurrencyFixture('renewal');
        $order = Order::where('user_id', $fixture['user'])->latest('id')->firstOrFail();
        $customer = User::findOrFail($fixture['user']);
        $subscription = Subscription::findOrFail($fixture['subscription']);
        concurrencyAssert($order->status === 'completed' && $order->payment_status === 'captured' && $order->attempts === 1 && $customer->balance === $fixture['captured_balance'] && $customer->reserved === 0, 'Duplicate deliveries changed capture, dispatch count or wallet balances.');
        concurrencyAssert(DB::table('journals')->where('event_key', 'capture:'.$order->id)->count() === 1 && DB::table('purchase_attempt_events')->where('order_id', $order->id)->where('phase', 'sending')->count() === 1 && DB::table('purchase_attempt_events')->where('order_id', $order->id)->where('phase', 'accepted')->count() === 1, 'Purchase dispatch/capture/acceptance was not unique.');
        concurrencyAssert($subscription->entitlement_status === 'active' && $subscription->billing_status === 'ready', 'Renewal did not activate after successful fulfillment.');
        concurrencyAssert(DB::table('shop_notifications')->where('event_key', 'order:'.$order->id.':completed')->count() === 1 && count(concurrencyQueued(SendShopEmail::class, fn ($job): bool => $job->eventKey === 'order:'.$order->id.':completed')) === 1, 'Purchase completion notification or email intent was duplicated.');
        concurrencyAssert(DB::table('subscription_cycles')->where('subscription_id', $subscription->id)->count() === $fixture['expected_cycles'], 'Duplicate delivery extended the number of subscription cycles.');
        if ($expectedEnd = getenv('CONCURRENCY_EXPECTED_END')) {
            concurrencyAssert($subscription->period_end->toIso8601String() === $expectedEnd, 'Duplicate retry extended the already-paid subscription period.');
            concurrencyAssert(count(concurrencyQueued(PurchaseOrder::class, fn ($job): bool => $job->orderId === $order->id)) === 0, 'A duplicate delivery remained queued after the retry check.');
        }
        concurrencyDone(['attempts' => 1, 'captures' => 1, 'balance' => $fixture['captured_balance'], 'reserved' => 0, 'period_end' => $subscription->period_end->toIso8601String()]);

    case 'prepare-cancel':
        $label = getenv('CONCURRENCY_CASE');
        concurrencyAssert(in_array($label, ['scheduler', 'dispatch', 'pause', 'committed'], true), 'Unknown cancellation fixture.');
        $customer = concurrencyUser('cancel-'.$label);
        DB::transaction(fn () => app(Wallet::class)->post($customer, 'fixture-cancel-opening:'.$label, 'adjustment', 100000, 'FIXTURE-CANCEL', 'Isolated cancellation funds', 100000, 0, 'fixture_clearing', 'wallet:'.$customer->id.':available'));
        config(['queue.connections.database.queue' => 'cancel-initial-'.$label]);
        $subscription = app(SubscriptionBilling::class)->begin($customer, Product::firstOrFail(), ['quantity' => 1], 28000, (string) Str::uuid());
        concurrencyFire('cancel-initial-'.$label, PurchaseOrder::class);
        $subscription->refresh();
        $end = $subscription->period_end->toIso8601String();
        $clock = CarbonImmutable::instance($subscription->next_due_at)->addMinute();
        Carbon::setTestNow($clock);
        CarbonImmutable::setTestNow($clock);
        if ($label !== 'scheduler') {
            app(Renewals::class)->run();
            $order = Order::where('user_id', $customer->id)->latest('id')->firstOrFail();
            foreach (concurrencyQueued(PurchaseOrder::class, fn ($job): bool => $job->orderId === $order->id) as $job) {
                DB::table('jobs')->where('id', $job->id)->update(['queue' => 'cancel-dispatch-'.$label]);
            }
        }
        Settings::put('concurrency:cancel-'.$label, ['subscription' => $subscription->id, 'user' => $customer->id, 'period_end' => $end]);
        concurrencyDone(['clock' => $clock->toIso8601String()]);

    case 'cancel-toggle':
        $label = getenv('CONCURRENCY_CASE');
        $fixture = concurrencyFixture('cancel-'.$label);
        $subscription = Subscription::findOrFail($fixture['subscription']);
        $request = concurrencyRequest(User::findOrFail($fixture['user']), ['auto_renew' => false]);
        concurrencyGate();
        if ($label === 'committed') {
            concurrencyAwaitSetting('concurrency:dispatch-committed');
        }
        if ($label === 'pause') {
            app(SubscriptionBilling::class)->pause($subscription, 'Isolated concurrent pause');
        } else {
            app(ShopController::class)->subscription($request, $subscription);
        }
        if ($label === 'committed') {
            Settings::put('concurrency:dispatch-canceled', true);
        }
        concurrencyDone('stopped');

    case 'cancel-scheduler':
        concurrencyGate();
        app(Renewals::class)->run();
        concurrencyDone('scanned');

    case 'cancel-dispatch':
        $job = Queue::connection('database')->pop('cancel-dispatch-'.getenv('CONCURRENCY_CASE'));
        concurrencyAssert($job !== null, 'Cancellation race needs a reserved durable purchase job.');
        concurrencyGate();
        if (getenv('CONCURRENCY_CASE') === 'committed') {
            app()->instance(Provider::class, new class extends Provider
            {
                public function request(string $endpoint, array $data = [], ?string $idempotency = null, ?string $expectedFingerprint = null, ?Closure $beforeSend = null, bool $replay = false): array
                {
                    return parent::request($endpoint, $data, $idempotency, $expectedFingerprint, function () use ($beforeSend): void {
                        $beforeSend?->__invoke();
                        Settings::put('concurrency:dispatch-committed', true);
                        concurrencyAwaitSetting('concurrency:dispatch-canceled');
                    }, $replay);
                }
            });
        }
        $job->fire();
        concurrencyAssert($job->isDeleted() && ! $job->isReleased(), 'Cancellation race did not acknowledge its durable purchase job.');
        concurrencyDone('processed');

    case 'check-cancel':
        $label = getenv('CONCURRENCY_CASE');
        $fixture = concurrencyFixture('cancel-'.$label);
        $orders = Order::where('user_id', $fixture['user'])->orderBy('id')->get();
        concurrencyAssert($orders->count() >= 1 && $orders->count() <= 2, 'Cancellation created duplicate orders.');
        foreach (concurrencyQueued(PurchaseOrder::class, fn ($job): bool => $orders->contains('id', $job->orderId)) as $job) {
            DB::table('jobs')->where('id', $job->id)->update(['queue' => 'cancel-drain-'.$label]);
            concurrencyFire('cancel-drain-'.$label, PurchaseOrder::class);
        }
        $customer = User::findOrFail($fixture['user']);
        $subscription = Subscription::findOrFail($fixture['subscription']);
        concurrencyAssert(! $subscription->auto_renew && $customer->reserved === 0, 'Canceled renewal retained a reservation or future consent.');
        $order = $orders->last()->fresh();
        $captured = $orders->count() === 2 && $order->payment_status === 'captured';
        if ($label === 'committed') {
            concurrencyAssert($captured, 'Cancellation after the persisted dispatch marker must preserve and capture the original accepted purchase.');
        }
        if ($orders->count() === 2) {
            concurrencyAssert($captured || $order->payment_status === 'released', 'Renewal has no terminal cancellation/dispatch outcome.');
            concurrencyAssert($order->attempts === ($captured ? 1 : 0), 'An unsent cancellation dispatched or a sent purchase dispatched twice.');
            concurrencyAssert(DB::table('journals')->where('event_key', 'capture:'.$order->id)->count() === ($captured ? 1 : 0), 'Cancellation capture mismatch.');
            concurrencyAssert(DB::table('journals')->where('event_key', 'release:'.$order->id)->count() === ($captured ? 0 : 1), 'Cancellation release mismatch.');
            concurrencyAssert(DB::table('purchase_attempt_events')->where('order_id', $order->id)->where('phase', 'sending')->count() === ($captured ? 1 : 0), 'Dispatch marker does not match cancellation outcome.');
        }
        concurrencyAssert($customer->balance === ($captured ? 44000 : 72000), 'Cancellation lost or duplicated customer funds.');
        if (! $captured) {
            concurrencyAssert($subscription->period_end->toIso8601String() === $fixture['period_end'], 'Unsent cancellation changed paid access.');
        }
        if ($label === 'pause') {
            concurrencyAssert($subscription->admin_paused_at !== null, 'Dispatch overwrote the administrator pause.');
        }
        concurrencyDone(['orders' => $orders->count(), 'outcome' => $captured ? 'captured_after_dispatch' : 'stopped_before_dispatch', 'balance' => $customer->balance, 'reserved' => 0]);

    case 'prepare-logout':
        $user = concurrencyUser('logout');
        $user->forceFill(['remember_token' => Str::random(60)])->save();
        Auth::setUser($user);
        $session = app('session.store');
        $session->start();
        Auth::login($user);
        SessionIdentity::bind($session, $user);
        $session->save();
        $otherHash = hash('sha256', 'synthetic-other-logout-authorization');
        DB::table('session_authorizations')->insert(['nonce_hash' => $otherHash, 'user_id' => $user->id, 'expires_at' => now()->addHour()->timestamp, 'created_at' => now()]);
        Settings::put('concurrency:logout', ['user' => $user->id, 'session_id' => $session->getId(), 'nonce_hash' => hash('sha256', $session->get(SessionIdentity::NONCE)), 'other_hash' => $otherHash, 'fingerprint' => SessionIdentity::fingerprint($user)]);
        concurrencyDone(['prepared' => true]);

    case 'logout-current':
    case 'logout-late-rotation':
        $fixture = concurrencyFixture('logout');
        $user = User::findOrFail($fixture['user']);
        Auth::setUser($user);
        $session = app('session.store');
        $session->setId($fixture['session_id']);
        $session->start();
        $request = Request::create($operation === 'logout-current' ? '/api/v1/auth/logout' : '/api/v1/account', $operation === 'logout-current' ? 'POST' : 'GET');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn (): User => $user);
        app(VerifySessionIdentity::class)->handle($request, fn (): Response => response('admitted'));
        concurrencyGate();
        if ($operation === 'logout-current') {
            app(AuthController::class)->logout($request);
            Settings::put('concurrency:logout-committed', true);
            concurrencyDone('signed_out');
        }
        concurrencyAwaitSetting('concurrency:logout-committed');
        $session->regenerate();
        $lateId = $session->getId();
        $session->save();
        concurrencyAssert(DB::table('sessions')->where('id', $lateId)->where('user_id', $user->id)->exists(), 'The late rotated session payload must actually reach durable storage.');
        try {
            app(VerifySessionIdentity::class)->handle($request, function (): never {
                throw new RuntimeException('A signed-out payload reached private account handling after rotation.');
            });
            throw new RuntimeException('The signed-out payload was authorized after rotation.');
        } catch (AuthenticationException) {
            concurrencyAssert(! DB::table('sessions')->where('id', $lateId)->exists(), 'The late rotated payload was not invalidated.');
            concurrencyDone('late_rotation_refused');
        }

    case 'check-logout':
        $fixture = concurrencyFixture('logout');
        $user = User::findOrFail($fixture['user']);
        concurrencyAssert(SessionIdentity::fingerprint($user) === $fixture['fingerprint'], 'Ordinary sign-out changed another device credential binding.');
        concurrencyAssert(! DB::table('session_authorizations')->where('nonce_hash', $fixture['nonce_hash'])->exists(), 'Sign-out authorization was recreated.');
        concurrencyAssert(DB::table('session_authorizations')->where('nonce_hash', $fixture['other_hash'])->exists(), 'Another sign-in authorization was revoked.');
        concurrencyDone(['late_rotation_refused' => true, 'other_authorization_preserved' => true, 'credential_state_unchanged' => true]);

    case 'prepare-credentials':
        $label = getenv('CONCURRENCY_CASE');
        concurrencyAssert(in_array($label, ['reset', 'password', 'mixed', 'late'], true), 'Unknown credential scenario.');
        $user = concurrencyUser('credential-'.$label);
        $token = Password::createToken($user);
        Settings::put('concurrency:credential-'.$label, ['user' => $user->id, 'token' => $token]);
        concurrencyDone(['prepared' => true]);

    case 'credential-reset':
    case 'credential-password':
    case 'credential-reset-after-verification':
    case 'credential-late-login':
        $label = getenv('CONCURRENCY_CASE');
        $fixture = concurrencyFixture('credential-'.$label);
        $user = User::findOrFail($fixture['user']);
        $slot = (int) getenv('CONCURRENCY_STAFF_SLOT');
        $replacement = 'ConcurrentReplacement'.$slot.'!2026';
        $request = concurrencyRequest($user, ['current_password' => 'SyntheticFixture!2026', 'email' => $user->email, 'token' => $fixture['token'], 'password' => $replacement, 'password_confirmation' => $replacement]);
        $session = app('session.store');
        $session->start();
        $request->setLaravelSession($session);
        SessionIdentity::bind($session, $user);
        if ($operation === 'credential-late-login') {
            $verified = app(TwoFactorAuth::class)->login($user, 'SyntheticFixture!2026', null, null);
            Auth::login($verified);
            SessionIdentity::bind($session, $verified);
            $sessionId = $session->getId();
            concurrencyGate();
            concurrencyAwaitSetting('concurrency:credential-late-reset-committed');
            $session->save();
            concurrencyAssert(DB::table('sessions')->where('id', $sessionId)->where('user_id', $user->id)->exists(), 'The old verified session must actually be written after reset commit.');
            $probe = Request::create('/api/v1/account', 'GET');
            $probe->setLaravelSession($session);
            $probe->setUserResolver(fn (): User => $verified);
            try {
                app(VerifySessionIdentity::class)->handle($probe, function (): never {
                    throw new RuntimeException('A stale late-written session reached private account handling.');
                });
                throw new RuntimeException('The stale late-written session was accepted.');
            } catch (AuthenticationException) {
                concurrencyAssert(! DB::table('sessions')->where('id', $sessionId)->exists() && ! Auth::check(), 'The stale late-written session was not invalidated.');
                concurrencyDone('late_session_refused');
            }
        }
        concurrencyGate();
        try {
            if ($operation === 'credential-password') {
                app(AuthController::class)->password($request);
            } else {
                app(AuthController::class)->reset($request);
            }
            if ($operation === 'credential-reset-after-verification') {
                Settings::put('concurrency:credential-late-reset-committed', true);
            }
            concurrencyDone('accepted');
        } catch (ValidationException) {
            concurrencyDone('rejected');
        } catch (HttpExceptionInterface $exception) {
            concurrencyAssert($exception->getStatusCode() === 422, 'Unexpected credential-controller response.');
            concurrencyDone('rejected');
        }

    case 'check-credentials':
        $label = getenv('CONCURRENCY_CASE');
        $fixture = concurrencyFixture('credential-'.$label);
        $user = User::findOrFail($fixture['user']);
        $winners = array_values(array_filter([0, 1], fn (int $slot): bool => AccountPassword::matches('ConcurrentReplacement'.$slot.'!2026', $user->password)));
        concurrencyAssert(count($winners) === 1 && ! AccountPassword::matches('SyntheticFixture!2026', $user->password), 'Exactly one replacement must remain authoritative.');
        concurrencyAssert(! Password::tokenExists($user, $fixture['token']), 'The reset token survived a committed credential change.');
        $notices = DB::table('shop_notifications')->where('user_id', $user->id)->get();
        concurrencyAssert($notices->count() === 1 && str_starts_with($notices->first()->event_key, 'security-'), 'A credential race emitted duplicate or missing security notices.');
        $event = $notices->first()->event_key;
        concurrencyAssert(count(concurrencyQueued(SendShopEmail::class, fn (SendShopEmail $job): bool => $job->eventKey === $event)) === 1, 'A credential race must have exactly one durable security email intent.');
        concurrencyDone(['winning_slot' => $winners[0], 'security_notices' => 1, 'email_intents' => 1, 'reset_token_revoked' => true, 'late_session_refused' => $label === 'late']);

    case 'prepare-checkout':
        $label = getenv('CONCURRENCY_CASE');
        concurrencyAssert(in_array($label, ['same_request', 'changed_quote', 'different_keys'], true), 'Unknown checkout retry race.');
        $customer = concurrencyUser('checkout-'.$label);
        DB::transaction(fn () => app(Wallet::class)->post($customer, 'checkout-opening:'.$label, 'adjustment', 100000, 'CHECKOUT-FIXTURE', 'Synthetic checkout retry funds', 100000, 0, 'test_clearing', 'wallet:'.$customer->id.':available'));
        $product = Product::where('type', 'account')->firstOrFail();
        $product->update(['synced_at' => now()]);
        $quote = app(Commerce::class)->quote($customer, $product, ['quantity' => 1]);
        $other = $label === 'changed_quote' ? app(Commerce::class)->quote($customer, $product, ['quantity' => 2]) : $quote;
        $key = (string) Str::uuid();
        Settings::put('concurrency:checkout-'.$label, ['user' => $customer->id, 'quotes' => [$quote['id'], $other['id']], 'keys' => [$key, $label === 'different_keys' ? (string) Str::uuid() : $key]]);
        concurrencyDone(['prepared' => true]);

    case 'checkout-retry':
        $fixture = concurrencyFixture('checkout-'.getenv('CONCURRENCY_CASE'));
        $slot = (int) getenv('CONCURRENCY_STAFF_SLOT');
        $request = concurrencyRequest(User::findOrFail($fixture['user']), ['quote_id' => $fixture['quotes'][$slot], 'client_key' => $fixture['keys'][$slot]]);
        concurrencyGate();
        try {
            $order = app(ShopController::class)->purchase($request, app(Commerce::class));
            concurrencyDone(['status' => 'accepted', 'order' => $order->id]);
        } catch (HttpExceptionInterface $exception) {
            concurrencyAssert($exception->getStatusCode() === 409, 'Unexpected checkout retry response.');
            concurrencyDone(['status' => 'conflict']);
        }

    case 'check-checkout':
        $fixture = concurrencyFixture('checkout-'.getenv('CONCURRENCY_CASE'));
        $customer = User::findOrFail($fixture['user']);
        $order = Order::where('user_id', $customer->id)->sole();
        concurrencyAssert(in_array($order->quote_id, $fixture['quotes'], true) && in_array($order->client_key, $fixture['keys'], true), 'Checkout retry changed the winning quote/client identity.');
        $quantity = $order->quote_id === $fixture['quotes'][0] ? 1 : 2;
        concurrencyAssert($order->quantity === $quantity && $order->request_payload['body']['quantity'] === $quantity && $order->total === $quantity * 28000, 'Checkout retry mixed different frozen quote payloads.');
        concurrencyAssert($customer->balance === 100000 && $customer->reserved === $order->total, 'Checkout retry reserved money more than once.');
        $jobs = concurrencyQueued(PurchaseOrder::class, fn (PurchaseOrder $job): bool => $job->orderId === $order->id);
        concurrencyAssert(count($jobs) === 1 && DB::table('journals')->where('event_key', 'reserve:'.$order->id)->count() === 1, 'Checkout retry duplicated its reservation or durable purchase job.');
        DB::table('jobs')->where('id', $jobs[0]->id)->update(['queue' => 'checkout-retry']);
        app()->instance(Provider::class, new class extends Provider
        {
            public function request(string $endpoint, array $data = [], ?string $idempotency = null, ?string $expectedFingerprint = null, ?Closure $beforeSend = null, bool $replay = false): array
            {
                $result = parent::request($endpoint, $data, $idempotency, $expectedFingerprint, $beforeSend, $replay);
                $quantity = $data['quantity'];
                $result['payment']['amount'] *= $quantity;
                $result['delivery']['accounts'] = array_map(fn (int $index): array => ['user' => 'synthetic-checkout-'.$index.'@example.invalid', 'password' => 'Synthetic delivery '.$index], range(1, $quantity));

                return $result;
            }
        });
        concurrencyFire('checkout-retry', PurchaseOrder::class);
        concurrencyAssert($order->fresh()->status === 'completed', 'Checkout retry fixture must fulfill every purchased account.');
        $retry = app(ShopController::class)->purchase(concurrencyRequest($customer, ['quote_id' => $order->quote_id, 'client_key' => $order->client_key]), app(Commerce::class));
        concurrencyAssert($retry->id === $order->id && $customer->fresh()->balance === 100000 - $order->total && $customer->fresh()->reserved === 0, 'Retry after fulfillment created a second purchase or capture.');
        concurrencyAssert(DB::table('journals')->where('event_key', 'capture:'.$order->id)->count() === 1 && count(concurrencyQueued(PurchaseOrder::class, fn (PurchaseOrder $job): bool => $job->orderId === $order->id)) === 0, 'Fulfilled checkout retry dispatched again.');
        concurrencyDone(['orders' => 1, 'reservations' => 1, 'captures' => 1, 'winning_quantity' => $quantity, 'winning_total' => $order->total, 'fulfilled_retry_acknowledged' => true]);

    case 'prepare-money':
        $label = getenv('CONCURRENCY_CASE');
        concurrencyAssert(in_array($label, ['refund_same', 'refund_limit', 'adjustment_same', 'debit_limit'], true), 'Unknown administrative money race.');
        $customer = concurrencyUser('money-'.$label);
        $refund = str_starts_with($label, 'refund_');
        $opening = $refund ? 100000 : 10000;
        DB::transaction(fn () => app(Wallet::class)->post($customer, 'money-opening:'.$label, 'adjustment', $opening, 'MONEY-FIXTURE', 'Synthetic administrative correction funds', $opening, 0, 'test_clearing', 'wallet:'.$customer->id.':available'));
        $staff = concurrencyUser('money-staff', 'super_admin');
        $order = null;
        if ($refund) {
            $product = Product::where('type', 'account')->firstOrFail();
            $product->update(['synced_at' => now()]);
            $order = app(Commerce::class)->create($customer, $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
            $jobs = concurrencyQueued(PurchaseOrder::class, fn (PurchaseOrder $job): bool => $job->orderId === $order->id);
            concurrencyAssert(count($jobs) === 1, 'Administrative refund fixture requires one initial purchase job.');
            DB::table('jobs')->where('id', $jobs[0]->id)->update(['queue' => 'money-initial-'.$label]);
            concurrencyFire('money-initial-'.$label, PurchaseOrder::class);
        }
        Settings::put('concurrency:money-'.$label, ['user' => $customer->id, 'staff' => $staff->id, 'order' => $order?->id, 'keys' => [(string) Str::uuid(), (string) Str::uuid()]]);
        concurrencyDone(['prepared' => true]);

    case 'money-action':
        $label = getenv('CONCURRENCY_CASE');
        $fixture = concurrencyFixture('money-'.$label);
        $customer = User::findOrFail($fixture['user']);
        $order = $fixture['order'] ? Order::findOrFail($fixture['order']) : null;
        $staff = User::findOrFail($fixture['staff']);
        $slot = str_ends_with($label, '_same') ? 0 : (int) getenv('CONCURRENCY_STAFF_SLOT');
        $data = ['client_key' => $fixture['keys'][$slot], 'reason' => 'Synthetic administrative money race '.$label, 'amount' => $order ? 28000 : ($label === 'debit_limit' ? 8000 : 1000), 'direction' => $label === 'debit_limit' ? 'debit' : 'credit', 'action' => 'refund'];
        $request = concurrencyRequest($staff, $data);
        concurrencyGate();
        try {
            if ($order) {
                app(AdminController::class)->orderAction($request, $order, app(Commerce::class), app(Provider::class), app(Wallet::class));
            } else {
                app(AdminController::class)->adjustment($request, $customer, app(Wallet::class));
            }
            concurrencyDone('accepted');
        } catch (ValidationException) {
            concurrencyDone('rejected');
        } catch (HttpExceptionInterface $exception) {
            concurrencyAssert($exception->getStatusCode() === 422, 'Unexpected money-controller response.');
            concurrencyDone('rejected');
        }

    case 'check-money':
        $label = getenv('CONCURRENCY_CASE');
        $fixture = concurrencyFixture('money-'.$label);
        $customer = User::findOrFail($fixture['user']);
        $order = $fixture['order'] ? Order::findOrFail($fixture['order']) : null;
        $prefix = $order ? 'refund:' : 'adjust:';
        $postings = DB::table('journals')->whereIn('event_key', array_map(fn (string $key): string => $prefix.$key, $fixture['keys']))->get();
        $balance = $order ? 100000 : ($label === 'debit_limit' ? 2000 : 11000);
        concurrencyAssert($customer->balance === $balance && $customer->reserved === 0 && $postings->count() === 1, 'Concurrent administrative corrections duplicated money or exceeded available funds.');
        $action = $order ? 'order.refund' : 'wallet.adjust';
        $target = $order ? $order->reference : (string) $customer->id;
        concurrencyAssert(DB::table('audit_logs')->where('action', $action)->where('target', $target)->count() === 1, 'Concurrent administrative corrections duplicated their audit record.');
        if ($order) {
            concurrencyAssert($order->payment_status === 'refunded' && $order->refunded === 28000, 'Concurrent refunds exceeded or failed to restore captured funds.');
            $event = $postings->first()->event_key;
            concurrencyAssert(DB::table('shop_notifications')->where('event_key', $event)->count() === 1 && count(concurrencyQueued(SendShopEmail::class, fn (SendShopEmail $job): bool => $job->eventKey === $event)) === 1, 'Concurrent refunds duplicated or omitted their notification intent.');
        }
        concurrencyDone(['postings' => 1, 'audits' => 1, 'balance' => $balance, 'reserved' => 0, 'refund_total' => $order?->refunded]);

    case 'prepare-crash':
        $label = getenv('CONCURRENCY_CASE');
        concurrencyAssert(in_array($label, ['prepared', 'supplier_accepted', 'response_received', 'accepted_uncommitted', 'accepted_committed'], true), 'Unknown worker crash boundary.');
        $customer = concurrencyUser('crash-'.$label);
        DB::transaction(fn () => app(Wallet::class)->post($customer, 'crash-opening:'.$label, 'adjustment', 100000, 'CRASH-FIXTURE', 'Synthetic worker recovery funds', 100000, 0, 'test_clearing', 'wallet:'.$customer->id.':available'));
        $product = Product::where('type', 'account')->firstOrFail();
        $product->update(['synced_at' => now()]);
        $order = app(Commerce::class)->create($customer, $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
        $jobs = concurrencyQueued(PurchaseOrder::class, fn (PurchaseOrder $job): bool => $job->orderId === $order->id);
        concurrencyAssert(count($jobs) === 1, 'Crash fixture requires exactly one durable purchase job.');
        DB::table('jobs')->where('id', $jobs[0]->id)->update(['queue' => 'crash-'.$label]);
        Settings::put('concurrency:crash-'.$label, ['user' => $customer->id, 'order' => $order->id, 'job' => $jobs[0]->id, 'key' => $order->provider_key, 'body' => $order->request_payload['body'], 'digest' => app(PurchaseAttempts::class)->digest($order)]);
        concurrencyDone(['clock' => now()->toIso8601String()]);

    case 'crash-deliver':
        app()->instance(Provider::class, concurrencyCrashProvider());
        app()->instance(PurchaseAttempts::class, new class extends PurchaseAttempts
        {
            public function record(Order $order, string $run, string $phase, ?array $response = null, ?int $retry = null, ?string $reason = null, ?int $related = null): int
            {
                $id = parent::record($order, $run, $phase, $response, $retry, $reason, $related);
                if ($phase === 'accepted') {
                    concurrencyCrashPoint('accepted_uncommitted');
                    DB::afterCommit(fn () => concurrencyCrashPoint('accepted_committed'));
                } else {
                    concurrencyCrashPoint($phase);
                }

                return $id;
            }
        });
        concurrencyFire('crash-'.getenv('CONCURRENCY_CASE'), PurchaseOrder::class);
        throw new RuntimeException('The worker finished without reaching its selected crash boundary.');
    case 'check-crash':
        $label = getenv('CONCURRENCY_CASE');
        $fixture = concurrencyFixture('crash-'.$label);
        $order = Order::findOrFail($fixture['order']);
        $customer = User::findOrFail($fixture['user']);
        $committed = $label === 'accepted_committed';
        concurrencyAssert($order->payment_status === ($committed ? 'captured' : 'reserved') && $customer->balance === ($committed ? 72000 : 100000) && $customer->reserved === ($committed ? 0 : 28000), 'Process termination did not preserve the expected atomic wallet state.');
        concurrencyAssert(DB::table('journals')->where('event_key', 'capture:'.$order->id)->count() === ($committed ? 1 : 0), 'An uncommitted capture survived worker termination or a committed capture disappeared.');
        $job = DB::table('jobs')->find($fixture['job']);
        concurrencyAssert($job !== null && $job->reserved_at !== null && $job->attempts === 1, 'The killed worker did not leave its original durable job reserved for recovery.');
        $remote = Settings::get('concurrency:crash-remote-'.$label);
        concurrencyAssert(($remote['requests'] ?? 0) === ($label === 'prepared' ? 0 : 1), 'Unexpected synthetic supplier request count at the crash boundary.');
        $receipts = DB::table('purchase_attempt_events')->where('order_id', $order->id)->where('phase', 'response_received')->count();
        concurrencyAssert($receipts === (in_array($label, ['prepared', 'supplier_accepted'], true) ? 0 : 1), 'The saved supplier receipt does not match its crash boundary.');
        concurrencyDone(['payment' => $order->payment_status, 'reserved_job' => true, 'saved_receipts' => $receipts, 'committed_captures' => $committed ? 1 : 0]);

    case 'recover-crash':
        $label = getenv('CONCURRENCY_CASE');
        $fixture = concurrencyFixture('crash-'.$label);
        app()->instance(Provider::class, concurrencyCrashProvider());
        concurrencyFire('crash-'.$label, PurchaseOrder::class);
        PurchaseOrder::dispatch($fixture['order'])->onQueue('crash-'.$label);
        concurrencyFire('crash-'.$label, PurchaseOrder::class);
        $order = Order::findOrFail($fixture['order']);
        $customer = User::findOrFail($fixture['user']);
        concurrencyAssert($order->status === 'completed' && $order->payment_status === 'captured' && $customer->balance === 72000 && $customer->reserved === 0, 'Worker recovery failed to complete exactly one wallet capture.');
        concurrencyAssert($order->provider_key === $fixture['key'] && $order->request_payload['body'] === $fixture['body'] && app(PurchaseAttempts::class)->digest($order) === $fixture['digest'], 'Worker recovery mutated the original request identity.');
        $remote = Settings::get('concurrency:crash-remote-'.$label);
        $expectedRequests = $label === 'supplier_accepted' ? 2 : 1;
        concurrencyAssert($remote['requests'] === $expectedRequests && $remote['accepted_orders'] === 1 && $order->attempts === $expectedRequests, 'Worker recovery replayed despite saved evidence or changed synthetic supplier identity.');
        concurrencyAssert($order->provider_code === $remote['response']['order']['orderCode'] && $order->delivery['accounts'] === $remote['response']['delivery']['accounts'], 'Recovered delivery differs from the accepted synthetic supplier receipt.');
        foreach (['reserve:', 'capture:', 'supplier-cost:'] as $event) {
            concurrencyAssert(DB::table('journals')->where('event_key', $event.$order->id)->count() === 1, 'Worker recovery duplicated or lost a financial posting.');
        }
        $event = 'order:'.$order->id.':completed';
        concurrencyAssert(DB::table('shop_notifications')->where('event_key', $event)->count() === 1 && count(concurrencyQueued(SendShopEmail::class, fn (SendShopEmail $job): bool => $job->eventKey === $event)) === 1, 'Worker recovery duplicated a completion notice or email intent.');
        concurrencyAssert(count(concurrencyQueued(PurchaseOrder::class, fn (PurchaseOrder $job): bool => $job->orderId === $order->id)) === 0 && Order::where('user_id', $customer->id)->count() === 1, 'Worker recovery left a duplicate order or purchase job.');
        concurrencyDone(['original_identity_preserved' => true, 'supplier_requests' => $expectedRequests, 'synthetic_supplier_orders' => 1, 'captures' => 1, 'completion_notices' => 1, 'balance' => 72000, 'reserved' => 0, 'duplicate_delivery_acknowledged' => true]);

    case 'prepare-capacity':
        $count = (int) getenv('CONCURRENCY_CLIENTS');
        concurrencyAssert($count >= 1 && $count <= 50, 'Local capacity client count must be between one and fifty.');
        config(['shop.demo' => false]);
        Settings::put('provider_key', 'synthetic-capacity-key');
        Product::where('type', 'account')->update(['synced_at' => now()]);
        if (getenv('CONCURRENCY_EXPOSURE_GUARDS') === '1') {
            Settings::put('supplier_order_limit_mmk', 9000);
            Settings::put('supplier_open_limit_mmk', $count * 9000);
            Settings::put('supplier_cost_increase_percent', 0);
        }
        $clients = [];
        for ($index = 0; $index < $count; $index++) {
            $customer = concurrencyUser('capacity-'.$index);
            DB::transaction(fn () => app(Wallet::class)->post($customer, 'capacity-opening:'.$index, 'adjustment', 100000, 'CAPACITY-FIXTURE', 'Synthetic capacity funds', 100000, 0, 'test_clearing', 'wallet:'.$customer->id.':available'));
            $conversation = app(ChatController::class)->create(concurrencyRequest($customer, ['subject' => 'Synthetic capacity support']));
            $clients[] = ['user' => $customer->id, 'conversation' => $conversation['id'], 'key' => (string) Str::uuid()];
        }
        Settings::put('concurrency:capacity', ['clients' => $clients]);
        concurrencyDone(['clients' => $count, 'exposure_policy' => app(SupplierExposure::class)->policy()]);

    case 'capacity-client':
        config(['shop.demo' => false]);
        $fixture = concurrencyFixture('capacity')['clients'][(int) getenv('CONCURRENCY_STAFF_SLOT')];
        $customer = User::findOrFail($fixture['user']);
        $product = Product::where('type', 'account')->firstOrFail();
        concurrencyGate();
        $reads = [];
        for ($index = 0; $index < 3; $index++) {
            $reads[] = concurrencyMeasured(fn () => app(ShopController::class)->account(concurrencyRequest($customer, [])))['milliseconds'];
        }
        $quote = concurrencyMeasured(fn () => app(Commerce::class)->quote($customer, $product, ['quantity' => 1]));
        $purchase = concurrencyMeasured(fn () => app(ShopController::class)->purchase(concurrencyRequest($customer, ['quote_id' => $quote['result']['id'], 'client_key' => $fixture['key']]), app(Commerce::class)));
        $chat = [];
        for ($index = 0; $index < 2; $index++) {
            $chat[] = concurrencyMeasured(fn () => app(ChatController::class)->send(concurrencyRequest($customer, ['body' => 'Synthetic capacity message '.$index, 'client_key' => (string) Str::uuid()]), $fixture['conversation']))['milliseconds'];
        }
        concurrencyDone(['read_ms' => $reads, 'quote_ms' => $quote['milliseconds'], 'accept_ms' => $purchase['milliseconds'], 'chat_ms' => $chat, 'order' => $purchase['result']->id]);

    case 'capacity-drain':
        concurrencyCapacityTransport();
        concurrencyGate();
        $seconds = (int) (getenv('CONCURRENCY_DRAIN_SECONDS') ?: 30);
        concurrencyAssert($seconds >= 30 && $seconds <= 180, 'Capacity drain deadline must be bounded between thirty and 180 seconds.');
        $deadline = microtime(true) + $seconds;
        $lags = [];
        $jobs = 0;
        while (true) {
            concurrencyAssert(microtime(true) < $deadline, 'Capacity queue exceeded its bounded drain deadline.');
            $job = Queue::connection('database')->pop('capacity');
            if (! $job) {
                if (Order::where('payment_status', 'reserved')->count() === 0) {
                    break;
                }
                usleep(100000);

                continue;
            }
            if (($job->payload()['displayName'] ?? null) === PurchaseOrder::class) {
                $row = DB::table('jobs')->find($job->getJobId());
                $lags[] = (microtime(true) - $row->created_at) * 1000;
            }
            $job->fire();
            concurrencyAssert($job->isDeleted() || $job->isReleased(), 'Capacity delivery was not acknowledged or released.');
            $jobs++;
        }
        concurrencyDone(['jobs' => $jobs, 'purchase_delivery_lag_ms' => $lags, 'synthetic_http_requests' => Http::recorded()->count()]);

    case 'capacity-budget-state':
        concurrencyDone(['all' => RateLimiter::attempts('provider:all'), 'purchases' => RateLimiter::attempts('provider:purchase'), 'window_remaining_seconds' => RateLimiter::availableIn('provider:purchase')]);

    case 'capacity-budget':
        concurrencyCapacityTransport();
        concurrencyGate();
        $accepted = 0;
        $deferred = 0;
        $reasons = ['lock_busy' => 0, 'window_exhausted' => 0];
        for ($index = 0; $index < 5; $index++) {
            try {
                $result = app(Provider::class)->request('purchase', ['product_id' => 'synthetic-probe', 'quantity' => 1], (string) Str::uuid(), app(Provider::class)->fingerprint());
                concurrencyAssert(($result['success'] ?? false) === true, 'Synthetic budget probe did not return confirmed success.');
                $accepted++;
            } catch (ProviderRequestNotSent $exception) {
                concurrencyAssert($exception->retryAfterSeconds > 0, 'Budget deferral must contain a retry delay.');
                if (str_contains($exception->getMessage(), 'budget is busy')) {
                    $reasons['lock_busy']++;
                } else {
                    concurrencyAssert(str_contains($exception->getMessage(), 'budget exhausted'), 'Unexpected synthetic supplier deferral reason.');
                    $reasons['window_exhausted']++;
                }
                $deferred++;
            }
        }
        Http::assertSentCount($accepted);
        concurrencyDone(['accepted' => $accepted, 'deferred_before_http' => $deferred, 'deferred_reasons' => $reasons]);

    case 'check-capacity':
        $clients = concurrencyFixture('capacity')['clients'];
        $users = array_column($clients, 'user');
        concurrencyAssert(Order::whereIn('user_id', $users)->count() === count($clients) && Order::whereIn('user_id', $users)->where('status', 'completed')->count() === count($clients), 'Capacity orders are duplicated or did not all fulfill.');
        foreach ($clients as $client) {
            $customer = User::findOrFail($client['user']);
            concurrencyAssert($customer->balance === 72000 && $customer->reserved === 0, 'Capacity workload changed a wallet more than once.');
            concurrencyAssert(DB::table('messages')->where('conversation_id', $client['conversation'])->where('sender_id', $customer->id)->count() === 2, 'Capacity chat writes crossed account/conversation boundaries.');
        }
        concurrencyAssert(DB::table('messages')->whereIn('sender_id', $users)->count() === count($clients) * 2, 'Capacity chat writes were lost or duplicated.');
        concurrencyAssert(DB::table('jobs')->where('queue', 'capacity')->count() === 0 && DB::table('failed_jobs')->count() === 0, 'Capacity workload left pending/failed jobs.');
        $all = RateLimiter::attempts('provider:all');
        $purchases = RateLimiter::attempts('provider:purchase');
        concurrencyAssert($all <= 50 && $purchases <= 45 && $all === $purchases, 'Shared provider budgets were exceeded or inconsistent across processes.');
        concurrencyDone(['clients' => count($clients), 'completed_orders' => count($clients), 'messages' => count($clients) * 2, 'provider_all_attempts' => $all, 'provider_purchase_attempts' => $purchases, 'pending_jobs' => 0, 'failed_jobs' => 0]);

    case 'check-final':
        foreach (User::all() as $user) {
            concurrencyAssert((int) Order::where('user_id', $user->id)->where('payment_status', 'reserved')->sum('total') === $user->reserved, 'Final reserved balances do not match their orders.');
        }
        $checks = app(FinancialReports::class)->reconciliation();
        foreach (['wallet_mismatches', 'unbalanced_journals', 'approved_topups_without_credit', 'supplier_cost_mismatches', 'orders_without_valued_cost'] as $key) {
            concurrencyAssert($checks[$key]['count'] === 0, 'Final financial reconciliation failed: '.$key);
        }
        concurrencyAssert(DB::table('failed_jobs')->count() === 0, 'The concurrency scenario left failed jobs.');
        concurrencyDone(['wallets_and_journals_reconcile' => true, 'failed_jobs' => 0]);

    default:
        throw new InvalidArgumentException('Unknown concurrency operation.');
}
