<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Models\User;
use App\Services\Settings;
use App\Services\Wallet;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(InitialAdminSeeder::class);

        if (! Settings::demo()) {
            return;
        }
        $admin = User::firstOrCreate(['email' => 'admin@nexa.test'], ['name' => 'Nexa Admin', 'password' => 'NexaAdmin!2026', 'role' => 'super_admin', 'email_verified_at' => now()]);
        $customer = User::firstOrCreate(['email' => 'alex@nexa.test'], ['name' => 'Alex Morgan', 'password' => 'NexaCustomer!2026', 'email_verified_at' => now()]);
        DB::transaction(fn () => app(Wallet::class)->post($customer, 'demo-opening', 'topup', 150000, 'OPENING', 'Development opening balance', 150000, 0, 'demo_clearing', 'wallet:'.$customer->id.':available'));
        $products = [
            ['ChatGPT Plus', 'ChatGPT', 'AI & productivity', 28000, '#111827', 'Your everyday AI, supercharged. Write, code, brainstorm and solve more with advanced AI tools.', 'account', true],
            ['Gemini Advanced', 'Gemini', 'AI & productivity', 24000, '#4285f4', 'Think bigger with Google’s advanced AI. Get help with complex projects, research and everyday creativity.', 'account', true],
            ['Canva Pro', 'Canva', 'Design & creativity', 8500, '#08b7bf', 'Bring your ideas to life with premium templates, brand tools and a world of creative possibilities.', 'slot', true],
            ['Claude Pro', 'Claude', 'AI & productivity', 32000, '#c47854', 'A thoughtful partner for your most ambitious work. Analyze documents, explore ideas and write with clarity.', 'account', false],
            ['Notion Plus', 'Notion', 'Work & learning', 12000, '#25252a', 'One beautiful workspace for your notes, projects and knowledge. Stay organized and do your best work.', 'slot', false],
            ['Grammarly Premium', 'Grammarly', 'Work & learning', 9500, '#168a68', 'Find the right words, every time. Communicate with confidence through clear, polished writing.', 'account', false],
            ['CapCut Pro', 'CapCut', 'Design & creativity', 14000, '#23232b', 'Make every video a story worth sharing with professional editing tools and creative effects.', 'account', false],
            ['ChatGPT Account Upgrade', 'ChatGPT', 'AI & productivity', 35000, '#111827', 'Upgrade an eligible existing account. Supplier processing is required after your purchase.', 'upgrade_account', false],
        ];
        foreach ($products as $i => $p) {
            Product::firstOrCreate(['provider_id' => 'demo-product-'.($i + 1)], ['slug' => Str::slug($p[0]), 'name' => $p[0], 'brand' => $p[1], 'category' => $p[2], 'price' => $p[3], 'color' => $p[4], 'description' => $p[5], 'type' => $p[6], 'featured' => $p[7], 'published' => true, 'stock' => 50, 'native_amount' => '50000', 'native_currency' => 'VND', 'requirements' => $p[6] === 'slot' ? ['customerEmail' => true] : [], 'subscribable' => $i < 3, 'renewal_method' => $i < 3 ? 'replacement' : null, 'synced_at' => now()]);
        }
        DB::table('payment_methods')->updateOrInsert(['name' => 'KBZPay'], ['type' => 'mobile_wallet', 'provider_name' => 'KBZPay', 'holder' => 'Nexa Demo — do not transfer real money', 'account' => '09 000 000 000', 'instructions' => 'Sandbox payment method. Upload a sample screenshot to test manual review.', 'minimum' => 1000, 'maximum' => 10000000, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payment_methods')->updateOrInsert(['name' => 'WavePay'], ['type' => 'mobile_wallet', 'provider_name' => 'WavePay', 'holder' => 'Nexa Demo — do not transfer real money', 'account' => '09 000 000 001', 'instructions' => 'Sandbox payment method. No real payment destination is configured.', 'minimum' => 1000, 'maximum' => 10000000, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (Product::distinct()->pluck('category') as $category) {
            DB::table('categories')->insertOrIgnore(['name' => $category, 'slug' => Str::slug($category), 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['fx_VND' => '0.18', 'fx_USD' => '4500', 'store_name' => 'Nexa', 'last_sync' => now()->toIso8601String()] as $k => $v) {
            Settings::put($k, $v);
        }
        $this->call(SupplierProductSeeder::class);
    }
}
