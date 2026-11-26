<?php

namespace Database\Factories;

use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupplierProduct>
 */
class SupplierProductFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'supplier_id' => Supplier::factory(), 'external_id' => fake()->unique()->uuid(), 'name' => fake()->words(3, true), 'type' => 'account', 'native_amount' => '50000', 'native_currency' => 'VND', 'stock' => 20, 'requirements' => [], 'synced_at' => now(),
        ];
    }
}
