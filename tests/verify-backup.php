<?php

use App\Services\Backups;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$verified = app(Backups::class)->verifyLatest();
$target = base_path('artifacts/restore-check-'.date('YmdHis'));
mkdir($target, 0700, true);
$zip = new ZipArchive;
if ($zip->open(Storage::disk('backups')->path($verified['name']), ZipArchive::CHECKCONS) !== true || ! $zip->extractTo($target)) {
    throw new RuntimeException('Verified backup could not be extracted.');
}
$zip->close();
$pdo = new PDO('sqlite:'.$target.'/database.sqlite');
$integrity = $pdo->query('PRAGMA integrity_check')->fetchColumn();
if ($integrity !== 'ok') {
    throw new RuntimeException('Restore integrity failed.');
}
if ($pdo->query('PRAGMA foreign_key_check')->fetchAll()) {
    throw new RuntimeException('Foreign key check failed.');
}
$rows = $pdo->query('SELECT request_payload,delivery,supplier_response FROM orders')->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $row) {
    Crypt::decryptString($row['request_payload']);
    if ($row['supplier_response']) {
        Crypt::decryptString($row['supplier_response']);
    }
    if ($row['delivery']) {
        Crypt::decryptString($row['delivery']);
    }
}
$factors = $pdo->query('SELECT two_factor_secret,two_factor_recovery_codes FROM users')->fetchAll(PDO::FETCH_ASSOC);
foreach ($factors as $factor) {
    foreach ($factor as $encrypted) {
        if ($encrypted) {
            Crypt::decryptString($encrypted);
        }
    }
}
$redactions = $pdo->query('SELECT redacted_body FROM messages WHERE redacted_body IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
foreach ($redactions as $redaction) {
    Crypt::decryptString($redaction);
}
$quotes = $pdo->query('SELECT inputs,procurement_snapshot FROM quotes')->fetchAll(PDO::FETCH_ASSOC);
foreach ($quotes as $quote) {
    Crypt::decryptString($quote['inputs']);
    if ($quote['procurement_snapshot']) {
        Crypt::decryptString($quote['procurement_snapshot']);
    }
}
$attemptResponses = $pdo->query('SELECT response_ciphertext FROM purchase_attempt_events WHERE response_ciphertext IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
foreach ($attemptResponses as $response) {
    Crypt::decryptString($response);
}
$catalogSnapshots = $pdo->query('SELECT catalog_snapshot FROM products WHERE catalog_snapshot IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
foreach ($catalogSnapshots as $catalogSnapshot) {
    Crypt::decryptString($catalogSnapshot);
}
echo 'Restored SQLite integrity, foreign keys, private archive extraction, '.count($rows).' encrypted orders, '.count($quotes).' encrypted quotes, '.count($attemptResponses).' encrypted attempt responses and '.count($catalogSnapshots).' encrypted catalog snapshots verified. No supplier calls made.'.PHP_EOL;
