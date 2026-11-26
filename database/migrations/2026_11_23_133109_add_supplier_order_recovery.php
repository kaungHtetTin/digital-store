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
        Schema::table('orders', function (Blueprint $table): void {
            $table->bigInteger('supplier_refunded_mmk')->default(0);
        });
        Schema::create('order_supplier_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('client_key')->unique();
            $table->string('kind')->index();
            $table->string('request_hash', 64);
            $table->string('evidence_reference', 250);
            $table->string('external_reference', 250)->nullable();
            $table->text('reason');
            $table->string('native_amount')->nullable();
            $table->string('currency', 3)->nullable();
            $table->bigInteger('amount_mmk')->default(0);
            $table->text('details');
            $table->timestamp('created_at');
        });
        DB::statement("CREATE UNIQUE INDEX supplier_credit_reference ON order_supplier_events(external_reference) WHERE kind='reimbursement'");
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::statement("CREATE TRIGGER immutable_supplier_event_{$operation} BEFORE {$operation} ON order_supplier_events BEGIN SELECT RAISE(ABORT, 'Supplier recovery evidence is immutable'); END");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::statement("DROP TRIGGER IF EXISTS immutable_supplier_event_{$operation}");
        }
        Schema::dropIfExists('order_supplier_events');
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('supplier_refunded_mmk'));
    }
};
