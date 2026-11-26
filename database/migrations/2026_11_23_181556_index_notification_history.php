<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('shop_notifications', function (Blueprint $table): void {
            $table->index(['user_id', 'id']);
            $table->index(['user_id', 'read_at', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shop_notifications', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'id']);
            $table->dropIndex(['user_id', 'read_at', 'id']);
        });
    }
};
