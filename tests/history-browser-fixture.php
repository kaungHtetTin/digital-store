<?php

use App\Models\Product;
use App\Models\Topup;
use App\Models\User;
use App\Services\Commerce;
use App\Services\FinancialReports;
use App\Services\Provider;
use App\Services\Settings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = realpath(DB::connection()->getDatabaseName());
$expected = realpath(getenv('HISTORY_DATABASE') ?: '');
$root = realpath(base_path('artifacts'));
$normalize = fn (string $path): string => strtolower(str_replace('\\', '/', $path));
if (! app()->environment('testing') || ! Settings::demo() || ! $database || ! $expected || ! $root || $normalize($database) !== $normalize($expected) || ! str_starts_with($normalize($database), $normalize($root).'/') || ! preg_match('/^history-ui-[0-9]+\.sqlite$/D', basename($database))) {
    throw new RuntimeException('History fixtures require their generated isolated testing database under artifacts.');
}
Http::preventStrayRequests();
Artisan::call('migrate', ['--force' => true]);
Artisan::call('db:seed', ['--force' => true]);
Queue::fake();
$customer = User::where('email', 'alex@nexa.test')->firstOrFail();
$product = Product::firstOrFail();
$orders = [];
for ($number = 1; $number <= 60; $number++) {
    $order = app(Commerce::class)->create($customer, $product, 1, 1000, ['quantity' => 1], (string) Str::uuid());
    $order->update(['product_name' => 'Synthetic history plan '.str_pad((string) $number, 2, '0', STR_PAD_LEFT)]);
    $response = app(Provider::class)->request('purchase', [], $order->provider_key);
    $secret = 'HISTORY-SECRET-'.$number;
    $response['delivery']['accounts'][0]['password'] = $secret;
    app(Commerce::class)->accept($order, $response);
    $orders[] = ['id' => $order->id, 'name' => $order->product_name, 'reference' => $order->reference, 'secret' => $secret];
}
for ($number = 1; $number <= 30; $number++) {
    Topup::create(['reference' => 'HISTORY-TOPUP-'.$number, 'user_id' => $customer->id, 'payment_method_id' => 1, 'amount' => 1000, 'method_snapshot' => ['name' => 'Synthetic history payment'], 'transfer_reference' => 'SYNTHETIC-'.$number, 'payer' => $customer->name, 'transferred_at' => now(), 'proof_path' => 'synthetic-history-proof.webp', 'proof_hash' => hash('sha256', 'synthetic history proof'), 'client_key' => (string) Str::uuid(), 'status' => $number % 2 ? 'pending' : 'rejected']);
}
$checks = app(FinancialReports::class)->reconciliation();
foreach (['wallet_mismatches', 'unbalanced_journals', 'approved_topups_without_credit', 'supplier_cost_mismatches', 'orders_without_valued_cost'] as $key) {
    if ($checks[$key]['count'] !== 0) {
        throw new RuntimeException('The isolated history fixture did not reconcile: '.$key);
    }
}
if ($customer->fresh()->balance !== 90000 || $customer->fresh()->reserved !== 0) {
    throw new RuntimeException('Unexpected isolated history wallet balances.');
}
$admin = User::where('email', 'admin@nexa.test')->firstOrFail();
for ($number = 1; $number <= 27; $number++) {
    DB::table('shop_notifications')->insert([
        'user_id' => $admin->id, 'event_key' => 'synthetic-admin-notice-'.$number,
        'title' => 'Synthetic platform update '.$number, 'body' => 'Review platform orders.',
        'link' => '/admin/orders', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

echo json_encode(['orders' => $orders, 'wallet_rows' => 121, 'balance' => 90000], JSON_THROW_ON_ERROR);
