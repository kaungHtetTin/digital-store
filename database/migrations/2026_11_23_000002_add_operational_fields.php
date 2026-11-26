<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_notifications', fn (Blueprint $t) => $t->timestamp('emailed_at')->nullable());
        Schema::table('products', function (Blueprint $t) {
            $t->json('duration_prices')->nullable();
            $t->string('duration_kind')->default('calendar_month');
            $t->integer('duration_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shop_notifications', fn (Blueprint $t) => $t->dropColumn('emailed_at'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['duration_prices', 'duration_kind', 'duration_days']));
    }
};
