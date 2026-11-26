<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use App\Services\SubscriptionBilling;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

ob_start();
try {
    require __DIR__.'/history-browser-fixture.php';
} finally {
    ob_end_clean();
}

foreach (['support', 'catalog', 'finance', 'admin'] as $role) {
    User::factory()->create(['name' => 'Role browser '.$role, 'email' => $role.'@example.invalid', 'password' => 'RoleBrowser!2026', 'role' => $role, 'status' => 'active', 'locale' => 'en']);
}
User::factory()->create(['name' => 'Suspended role browser', 'email' => 'suspended@example.invalid', 'password' => 'RoleBrowser!2026', 'role' => 'support', 'status' => 'suspended', 'locale' => 'en']);
$product = Product::where('subscribable', true)->where('type', 'account')->firstOrFail();
$price = app(Commerce::class)->monthlyPrice($product, []);
$subscription = app(SubscriptionBilling::class)->begin($customer, $product, [], $price, (string) Str::uuid());
$order = Order::findOrFail(DB::table('subscription_cycles')->where('subscription_id', $subscription->id)->value('order_id'));
app(Commerce::class)->accept($order, app(Provider::class)->request('purchase', [], $order->provider_key));
$pending = app(Commerce::class)->create($customer, $product, 1, $price, ['quantity' => 1], (string) Str::uuid());
$response = app(Provider::class)->request('purchase', [], $pending->provider_key);
unset($response['delivery']);
app(Commerce::class)->accept($pending, $response);
echo json_encode(['subscription_id' => $subscription->id, 'pending_id' => $pending->id, 'pending_reference' => $pending->reference], JSON_THROW_ON_ERROR);
