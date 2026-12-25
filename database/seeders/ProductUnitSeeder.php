<?php

namespace Database\Seeders;

use App\Models\ProductUnit;
use Illuminate\Database\Seeder;

class ProductUnitSeeder extends Seeder
{
    public function run(): void
    {
        // "Square meter" and "linear meter" for products priced by the meter (pricing_type), and
        // "roll", "pack" and "carton" are common purchase units with their factor on the product.
        $units = ['قطعة', 'علبة', 'كرتون', 'بكج', 'رول', 'رزمة', 'لتر', 'كيلوغرام', 'غرام', 'متر', 'متر طولي', 'متر مربع'];

        foreach ($units as $unit) {
            ProductUnit::firstOrCreate(['name' => $unit]);
        }
    }
}
