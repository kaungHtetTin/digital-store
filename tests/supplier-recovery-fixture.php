<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\OrderCosts;
use App\Services\Provider;
use App\Services\SubscriptionBilling;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = strtolower(str_replace('\\', '/', realpath(config('database.connections.sqlite.database')) ?: ''));
$artifacts = strtolower(str_replace('\\', '/', realpath(base_path('artifacts')) ?: '')).'/';
if (! app()->environment('testing') || ! str_starts_with($database, $artifacts) || $database === '') {
    throw new RuntimeException('This browser fixture requires an isolated testing database under artifacts.');
}
Artisan::call('migrate', ['--force' => true]);
Artisan::call('db:seed', ['--force' => true]);
Queue::fake();
$user = User::where('email', 'alex@nexa.test')->firstOrFail();
$actor = User::where('role', 'super_admin')->firstOrFail();
$product = Product::firstOrFail();
$commerce = app(Commerce::class);
app(SubscriptionBilling::class)->begin($user, $product, ['quantity' => 1], 28000, (string) Str::uuid());
$delivery = Order::firstOrFail();
$failure = $commerce->create($user, $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
foreach ([$delivery, $failure] as $order) {
    $result = app(Provider::class)->request('purchase', [], $order->provider_key);
    unset($result['delivery']);
    $commerce->accept($order, $result);
    app(OrderCosts::class)->record($order, $actor, ['client_key' => (string) Str::uuid(), 'expected_revision' => 0, 'native_amount' => '50000', 'currency' => 'VND', 'fx_rate' => '0.18', 'reviewed_amount_mmk' => 9000, 'status' => 'confirmed', 'evidence_reference' => 'ISOLATED-TEST-VALUATION', 'reason' => 'Synthetic supplier charge and conversion basis for browser testing.']);
}
$uncharged = $commerce->create($user, $product, 1, 28000, ['quantity' => 1], (string) Str::uuid());
$uncharged->update(['status' => 'review_required', 'attempts' => 1, 'last_attempt_at' => now()->subMinutes(3)]);
echo json_encode(['delivery' => ['id' => $delivery->id, 'reference' => $delivery->reference], 'failure' => ['id' => $failure->id, 'reference' => $failure->reference], 'uncharged' => ['id' => $uncharged->id, 'reference' => $uncharged->reference]]);
