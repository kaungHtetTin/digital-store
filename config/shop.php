<?php

use App\Services\BatmanDriver;
use App\Services\BearAiDriver;
use App\Services\CanbosoDriver;

return ['supplier_hosts' => ['canboso' => ['canboso.com'], 'batman' => ['batman.sarl'], 'bearai' => ['api.bearaiapp.com']], 'supplier_drivers' => ['canboso' => CanbosoDriver::class, 'batman' => BatmanDriver::class, 'bearai' => BearAiDriver::class], 'initial_admin' => ['name' => env('INITIAL_ADMIN_NAME', 'Store Administrator'), 'email' => env('INITIAL_ADMIN_EMAIL', ''), 'password' => env('INITIAL_ADMIN_PASSWORD', '')], 'supplier_wallet_checks' => (bool) env('SHOP_SUPPLIER_WALLET_CHECKS', false), 'storage_min_free_mb' => env('SHOP_MIN_FREE_STORAGE_MB', 512), 'demo' => (bool) env('SHOP_DEMO', false), 'provider_url' => 'https://canboso.com', 'provider_key' => env('CANBOSO_BUYER_KEY'), 'terms_version' => '1'];
