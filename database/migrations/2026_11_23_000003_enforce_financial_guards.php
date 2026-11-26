<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("CREATE TRIGGER wallet_nonnegative_update BEFORE UPDATE OF balance,reserved ON users WHEN NEW.balance < 0 OR NEW.reserved < 0 OR NEW.reserved > NEW.balance BEGIN SELECT RAISE(ABORT, 'Invalid wallet balance'); END");
        DB::statement("CREATE TRIGGER wallet_nonnegative_insert BEFORE INSERT ON users WHEN NEW.balance < 0 OR NEW.reserved < 0 OR NEW.reserved > NEW.balance BEGIN SELECT RAISE(ABORT, 'Invalid wallet balance'); END");
        foreach (['journals', 'journal_entries'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                DB::statement("CREATE TRIGGER immutable_{$table}_{$operation} BEFORE {$operation} ON {$table} BEGIN SELECT RAISE(ABORT, 'Posted journals are immutable'); END");
            }
        }
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS wallet_nonnegative_update');
        DB::statement('DROP TRIGGER IF EXISTS wallet_nonnegative_insert');
        foreach (['journals', 'journal_entries'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                DB::statement("DROP TRIGGER IF EXISTS immutable_{$table}_{$operation}");
            }
        }
    }
};
