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
        Schema::create('purchase_attempt_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->uuid('run_id');
            $table->string('phase');
            $table->unsignedInteger('sent_attempt')->nullable();
            $table->string('request_digest', 64);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('receipt_code', 250)->nullable();
            $table->string('reason_code')->nullable();
            $table->text('response_ciphertext')->nullable();
            $table->foreignId('related_event_id')->nullable()->constrained('purchase_attempt_events')->restrictOnDelete();
            $table->timestamp('retry_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['run_id', 'phase']);
            $table->index(['order_id', 'id']);
        });
        DB::unprepared("CREATE TRIGGER purchase_attempt_events_no_update BEFORE UPDATE ON purchase_attempt_events BEGIN SELECT RAISE(ABORT, 'Purchase attempt events are immutable'); END");
        DB::unprepared("CREATE TRIGGER purchase_attempt_events_no_delete BEFORE DELETE ON purchase_attempt_events BEGIN SELECT RAISE(ABORT, 'Purchase attempt events are immutable'); END");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('purchase_attempt_events');
    }
};
