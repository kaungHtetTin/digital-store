<?php

use App\Models\Product;
use App\Models\User;
use App\Services\Commerce;
use App\Services\Provider;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
$customer = User::where('email', 'alex@nexa.test')->firstOrFail();
$admin = User::where('role', 'super_admin')->firstOrFail();
$commerce = app(Commerce::class);
$order = $commerce->create($customer, Product::firstOrFail(), 1, 28000, ['quantity' => 1], (string) Str::uuid());
$commerce->accept($order, app(Provider::class)->request('purchase', [], $order->provider_key));
$conversation = DB::table('conversations')->insertGetId(['user_id' => $customer->id, 'subject' => 'Order browser context', 'context_type' => 'order', 'context_id' => $order->id, 'created_at' => now(), 'updated_at' => now()]);
for ($number = 1; $number <= 65; $number++) {
    DB::table('messages')->insert(['conversation_id' => $conversation, 'sender_id' => $number % 2 ? $customer->id : $admin->id, 'body' => 'History message '.str_pad((string) $number, 2, '0', STR_PAD_LEFT), 'client_key' => (string) Str::uuid(), 'private' => false, 'created_at' => now(), 'updated_at' => now()]);
}
DB::table('messages')->insert(['conversation_id' => $conversation, 'sender_id' => $admin->id, 'body' => 'PRIVATE-STAFF-BROWSER-FIXTURE', 'client_key' => (string) Str::uuid(), 'private' => true, 'created_at' => now(), 'updated_at' => now()]);
$other = DB::table('conversations')->insertGetId(['user_id' => $customer->id, 'subject' => 'Second browser conversation', 'created_at' => now(), 'updated_at' => now()]);
$handler = User::create(['name' => 'Case handler', 'email' => 'case-handler@example.invalid', 'role' => 'support', 'status' => 'active', 'email_verified_at' => now(), 'password' => Hash::make('NexaSupport!2026')]);
for ($number = 1; $number <= 105; $number++) {
    DB::table('conversations')->insert(['user_id' => $customer->id, 'subject' => 'Older queue '.str_pad((string) $number, 3, '0', STR_PAD_LEFT), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
}
echo json_encode(['conversation' => $conversation, 'other' => $other, 'order' => $order->id, 'order_reference' => $order->reference, 'handler' => $handler->id]);
