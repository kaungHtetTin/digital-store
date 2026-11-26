<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('anonymized_at')->nullable();
            $table->boolean('privacy_hold')->default(false);
            $table->text('privacy_hold_reason')->nullable();
            $table->uuid('profile_anonymization_key')->nullable()->unique();
        });
        DB::table('users')->where('status', 'closed')->update(['closed_at' => DB::raw('updated_at')]);
        Schema::create('account_closure_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('reference')->unique();
            $table->uuid('client_key');
            $table->string('status')->default('pending')->index();
            $table->text('reason');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('review_reason')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'client_key']);
        });
        DB::statement("CREATE UNIQUE INDEX one_pending_account_closure ON account_closure_requests(user_id) WHERE status='pending'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('account_closure_requests');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['profile_anonymization_key']);
            $table->dropColumn(['closed_at', 'anonymized_at', 'privacy_hold', 'privacy_hold_reason', 'profile_anonymization_key']);
        });
    }
};
