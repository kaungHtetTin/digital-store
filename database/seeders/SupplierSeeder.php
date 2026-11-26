<?php

namespace Database\Seeders;

use App\Models\Supplier;
use Illuminate\Database\Seeder;

class SupplierSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Supplier::firstOrCreate(['code' => 'canboso'], ['name' => 'Canboso', 'driver' => 'canboso', 'enabled' => true]);
    }
}
