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
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->json('plan_snapshot')->nullable();
            $table->unsignedInteger('consent_version')->default(1);
            $table->timestamp('admin_paused_at')->nullable();
            $table->text('pause_reason')->nullable();
            $table->text('last_error')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn(['plan_snapshot', 'consent_version', 'admin_paused_at', 'pause_reason', 'last_error']);
        });
    }
};
