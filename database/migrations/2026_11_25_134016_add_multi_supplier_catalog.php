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
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('driver')->default('pending');
            $table->string('base_url')->nullable();
            $table->text('credentials')->nullable();
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });
        $supplier = DB::table('suppliers')->insertGetId(['code' => 'canboso', 'name' => 'Canboso', 'driver' => 'canboso', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('supplier_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('external_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('type');
            $table->string('native_amount');
            $table->string('native_currency');
            $table->integer('stock')->nullable();
            $table->json('requirements')->nullable();
            $table->text('catalog_snapshot')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->unique(['supplier_id', 'external_id']);
        });
        Schema::table('products', function (Blueprint $table): void {
            $table->dropUnique(['provider_id']);
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('primary_supplier_product_id')->nullable()->constrained('supplier_products')->restrictOnDelete();
        });
        Schema::create('product_supplier_products', function (Blueprint $table): void {
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_product_id')->constrained()->restrictOnDelete();
            $table->primary(['product_id', 'supplier_product_id']);
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['provider_code']);
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['supplier_id', 'provider_code']);
        });
        Schema::table('provider_fundings', function (Blueprint $table): void {
            $table->dropUnique(['reference']);
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['supplier_id', 'reference']);
        });
        DB::table('products')->orderBy('id')->each(function (object $product) use ($supplier): void {
            $offer = DB::table('supplier_products')->insertGetId([
                'supplier_id' => $supplier, 'external_id' => $product->provider_id, 'name' => $product->name, 'description' => $product->description,
                'type' => $product->type, 'native_amount' => $product->native_amount, 'native_currency' => $product->native_currency,
                'stock' => $product->stock, 'requirements' => $product->requirements, 'catalog_snapshot' => $product->catalog_snapshot,
                'synced_at' => $product->synced_at, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('products')->where('id', $product->id)->update(['supplier_id' => $supplier, 'primary_supplier_product_id' => $offer]);
            DB::table('product_supplier_products')->insert(['product_id' => $product->id, 'supplier_product_id' => $offer]);
        });
        DB::table('orders')->update(['supplier_id' => $supplier]);
        DB::table('provider_fundings')->update(['supplier_id' => $supplier]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('provider_fundings', function (Blueprint $table): void {
            $table->dropUnique(['supplier_id', 'reference']);
            $table->dropConstrainedForeignId('supplier_id');
            $table->unique('reference');
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['supplier_id', 'provider_code']);
            $table->dropConstrainedForeignId('supplier_id');
            $table->unique('provider_code');
        });
        Schema::dropIfExists('product_supplier_products');
        Schema::table('products', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('primary_supplier_product_id');
            $table->dropConstrainedForeignId('supplier_id');
            $table->unique('provider_id');
        });
        Schema::dropIfExists('supplier_products');
        Schema::dropIfExists('suppliers');
    }
};
