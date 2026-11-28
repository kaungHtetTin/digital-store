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
        Schema::create('withdrawals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('reference')->unique();
            $table->uuid('client_key');
            $table->string('request_hash', 64);
            $table->unsignedBigInteger('amount');
            $table->text('destination');
            $table->string('status')->default('pending');
            $table->text('reason')->nullable();
            $table->text('transfer_reference')->nullable();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'client_key']);
            $table->index(['user_id', 'status']);
            $table->index(['status', 'created_at']);
        });
        Schema::create('withdrawal_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('withdrawal_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('client_key')->unique();
            $table->string('request_hash', 64);
            $table->string('status');
            $table->text('reason')->nullable();
            $table->timestamp('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('withdrawal_events');
        Schema::dropIfExists('withdrawals');
    }
};
