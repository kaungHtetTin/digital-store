<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('slug')->unique();
            $table->boolean('active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
        foreach (DB::table('products')->distinct()->pluck('category') as $name) {
            DB::table('categories')->insert(['name' => $name, 'slug' => Str::slug($name).'-'.substr(hash('sha256', $name), 0, 6), 'created_at' => now(), 'updated_at' => now()]);
        }
        Schema::table('products', fn (Blueprint $table) => $table->string('image_path')->nullable());
        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->boolean('reference_required')->default(true);
            $table->integer('sort_order')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('image_path'));
        Schema::table('payment_methods', fn (Blueprint $table) => $table->dropColumn(['reference_required', 'sort_order']));
        Schema::dropIfExists('categories');
    }
};
