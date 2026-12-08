<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['csxstore' => ['CSxStore', 'https://api.cssx.store'], 'aitoolify' => ['AIToolify Studio', 'https://bot.aitoolifystudio.io']] as $code => [$name, $url]) {
            DB::table('suppliers')->insertOrIgnore(['code' => $code, 'name' => $name, 'driver' => $code, 'base_url' => $url, 'enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * Preserve supplier identities and their order history on rollback.
     */
    public function down(): void {}
};
