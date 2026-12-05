<?php

namespace Database\Seeders;

use App\Models\ProductUnit;
use Illuminate\Database\Seeder;

class ProductUnitSeeder extends Seeder
{
    public function run(): void
    {
        // «متر مربع» و«متر طولي» للمنتجات المسعّرة بالمتر (pricing_type)، و«رول»
        // و«بكج» و«كرتون» وحدات شراءٍ شائعة بمعاملها على المنتج.
        $units = ['قطعة', 'علبة', 'كرتون', 'بكج', 'رول', 'رزمة', 'لتر', 'كيلوغرام', 'غرام', 'متر', 'متر طولي', 'متر مربع'];

        foreach ($units as $unit) {
            ProductUnit::firstOrCreate(['name' => $unit]);
        }
    }
}
