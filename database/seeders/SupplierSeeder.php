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
        Supplier::firstOrCreate(['code' => 'csxstore'], ['name' => 'CSxStore', 'driver' => 'csxstore', 'base_url' => 'https://api.cssx.store', 'enabled' => false]);
        Supplier::firstOrCreate(['code' => 'aitoolify'], ['name' => 'AIToolify Studio', 'driver' => 'aitoolify', 'base_url' => 'https://bot.aitoolifystudio.io', 'enabled' => false]);
    }
}
