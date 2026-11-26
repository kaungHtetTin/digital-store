<?php

use App\Models\Topup;
use Illuminate\Support\Facades\DB;

ob_start();
try {
    require __DIR__.'/history-browser-fixture.php';
} finally {
    ob_end_clean();
}

$uploadStorage = realpath(storage_path());
$uploadArtifacts = realpath(base_path('artifacts'));
if (! $uploadStorage || ! $uploadArtifacts || dirname($uploadStorage) !== $uploadArtifacts || basename($uploadStorage) !== pathinfo($database, PATHINFO_FILENAME).'-storage') {
    throw new RuntimeException('Upload browser fixtures require their generated private storage under artifacts.');
}

Topup::where('user_id', $customer->id)->where('status', 'pending')->update(['status' => 'canceled']);
$conversation = DB::table('conversations')->insertGetId(['user_id' => $customer->id, 'subject' => 'Upload progress QA', 'created_at' => now(), 'updated_at' => now()]);
echo json_encode(['conversation_id' => $conversation], JSON_THROW_ON_ERROR);
