<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $currencyColumns = [
        'orders' => ['valued_currency' => true, 'estimated_native_currency' => true],
        'order_cost_valuations' => ['currency' => false],
        'order_supplier_events' => ['currency' => true],
    ];

    public function up(): void
    {
        $this->resizeCurrencyColumns(4);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        foreach ($this->currencyColumns as $table => $columns) {
            foreach ($columns as $column => $nullable) {
                if (DB::table($table)->where($column, 'USDT')->exists()) {
                    throw new RuntimeException('USDT financial records must retain four-character currency codes.');
                }
            }
        }
        $this->resizeCurrencyColumns(3);
    }

    private function resizeCurrencyColumns(int $length): void
    {
        /** SQLite does not enforce VARCHAR lengths; rebuilding these tables would remove their immutable-history triggers. */
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        foreach ($this->currencyColumns as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $length): void {
                foreach ($columns as $column => $nullable) {
                    $blueprint->string($column, $length)->nullable($nullable)->change();
                }
            });
        }
    }
};
