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
            $table->string('cost_status')->default('unvalued');
            $table->unsignedInteger('cost_revision')->default(0);
            $table->string('valued_native_amount')->nullable();
            $table->string('valued_currency', 3)->nullable();
            $table->string('valuation_rate')->nullable();
            $table->string('estimated_native_amount')->nullable();
            $table->string('estimated_native_currency', 3)->nullable();
            $table->bigInteger('estimated_cost_mmk')->nullable();
            $table->text('supplier_response')->nullable();
        });
        DB::table('orders')->whereNotNull('cost_mmk')->update(['cost_status' => 'estimated', 'valued_native_amount' => DB::raw('native_cost'), 'valued_currency' => DB::raw('native_currency'), 'valuation_rate' => DB::raw('fx_rate')]);
        Schema::create('order_cost_valuations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('client_key')->unique();
            $table->unsignedInteger('expected_revision');
            $table->unsignedInteger('revision');
            $table->string('native_amount');
            $table->string('currency', 3);
            $table->string('fx_rate');
            $table->bigInteger('amount_mmk');
            $table->bigInteger('previous_amount_mmk')->nullable();
            $table->text('previous_snapshot');
            $table->string('status');
            $table->string('evidence_reference', 250);
            $table->text('reason');
            $table->timestamp('created_at');
            $table->unique(['order_id', 'revision']);
        });
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::statement("CREATE TRIGGER immutable_cost_valuation_{$operation} BEFORE {$operation} ON order_cost_valuations BEGIN SELECT RAISE(ABORT, 'Cost valuation history is immutable'); END");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::statement("DROP TRIGGER IF EXISTS immutable_cost_valuation_{$operation}");
        }
        Schema::dropIfExists('order_cost_valuations');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['cost_status', 'cost_revision', 'valued_native_amount', 'valued_currency', 'valuation_rate', 'estimated_native_amount', 'estimated_native_currency', 'estimated_cost_mmk', 'supplier_response']);
        });
    }
};
