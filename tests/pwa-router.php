<?php

if (getenv('APP_ENV') !== 'testing' || getenv('SHOP_DEMO') !== 'true') {
    http_response_code(403);
    exit('This router requires the isolated testing sandbox.');
}

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/sw.js') {
    $worker = realpath(getenv('PWA_WORKER_FILE') ?: '');
    $artifacts = realpath(__DIR__.'/../artifacts');
    if (! $worker || ! $artifacts || dirname($worker) !== $artifacts || ! preg_match('/\Ahistory-ui-[0-9]+-sw\.js\z/D', basename($worker))) {
        http_response_code(403);
        exit('PWA tests require their generated worker under artifacts.');
    }
    header('Content-Type: application/javascript');
    header('Cache-Control: no-cache');
    readfile($worker);

    return;
}

return require __DIR__.'/../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
