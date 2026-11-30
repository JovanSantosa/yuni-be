<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\Category;
use App\Models\DeviceSeries;
use Illuminate\Database\Seeder;

class BrandAndSeriesSeeder extends Seeder
{
    public function run(): void
    {
        $brands = [
            ['name' => 'Apple', 'slug' => 'apple', 'order' => 1],
            ['name' => 'Samsung', 'slug' => 'samsung', 'order' => 2],
            ['name' => 'Xiaomi', 'slug' => 'xiaomi', 'order' => 3],
            ['name' => 'OPPO', 'slug' => 'oppo', 'order' => 4],
            ['name' => 'Vivo', 'slug' => 'vivo', 'order' => 5],
            ['name' => 'Anker', 'slug' => 'anker', 'order' => 6],
        ];

        $brandModels = [];
        foreach ($brands as $brand) {
            $brandModels[$brand['slug']] = Brand::updateOrCreate(
                ['slug' => $brand['slug']],
                array_merge($brand, ['is_active' => true])
            );
        }

        $phoneCat = Category::where('slug', 'handphone')->first() ?? Category::first();
        $laptopCat = Category::where('slug', 'laptop-macbook')->first() ?? $phoneCat;
        $tabletCat = Category::where('slug', 'ipad-tablet')->first() ?? $phoneCat;
        $accCat = Category::where('slug', 'aksesoris')->first() ?? $phoneCat;

        if (! $phoneCat) {
            return;
        }

        // Clean family-level Device Series so they act strictly as catalog sub-filters, not duplicates of Product names
        $series = [
            // Apple Phones
            ['brand' => 'apple', 'cat' => $phoneCat->id, 'name' => 'iPhone 16 Series', 'slug' => 'iphone-16-series', 'order' => 1],
            ['brand' => 'apple', 'cat' => $phoneCat->id, 'name' => 'iPhone 15 Series', 'slug' => 'iphone-15-series', 'order' => 2],
            ['brand' => 'apple', 'cat' => $phoneCat->id, 'name' => 'iPhone 14 Series', 'slug' => 'iphone-14-series', 'order' => 3],
            ['brand' => 'apple', 'cat' => $phoneCat->id, 'name' => 'iPhone 13 Series', 'slug' => 'iphone-13-series', 'order' => 4],
            ['brand' => 'apple', 'cat' => $phoneCat->id, 'name' => 'iPhone 11 / 12 Series', 'slug' => 'iphone-11-12-series', 'order' => 5],

            // Apple MacBook & iPad
            ['brand' => 'apple', 'cat' => $laptopCat->id, 'name' => 'MacBook Air', 'slug' => 'macbook-air', 'order' => 10],
            ['brand' => 'apple', 'cat' => $laptopCat->id, 'name' => 'MacBook Pro', 'slug' => 'macbook-pro', 'order' => 11],
            ['brand' => 'apple', 'cat' => $tabletCat->id, 'name' => 'iPad Pro', 'slug' => 'ipad-pro', 'order' => 12],
            ['brand' => 'apple', 'cat' => $tabletCat->id, 'name' => 'iPad Air / Mini', 'slug' => 'ipad-air-mini', 'order' => 13],

            // Samsung
            ['brand' => 'samsung', 'cat' => $phoneCat->id, 'name' => 'Galaxy S Series', 'slug' => 'galaxy-s-series', 'order' => 1],
            ['brand' => 'samsung', 'cat' => $phoneCat->id, 'name' => 'Galaxy Z Fold / Flip', 'slug' => 'galaxy-z-series', 'order' => 2],
            ['brand' => 'samsung', 'cat' => $phoneCat->id, 'name' => 'Galaxy A Series', 'slug' => 'galaxy-a-series', 'order' => 3],

            // Xiaomi & OPPO & Vivo
            ['brand' => 'xiaomi', 'cat' => $phoneCat->id, 'name' => 'Xiaomi Flagship Series', 'slug' => 'xiaomi-flagship-series', 'order' => 1],
            ['brand' => 'xiaomi', 'cat' => $phoneCat->id, 'name' => 'Redmi Note Series', 'slug' => 'redmi-note-series', 'order' => 2],
            ['brand' => 'oppo', 'cat' => $phoneCat->id, 'name' => 'OPPO Reno Series', 'slug' => 'oppo-reno-series', 'order' => 1],
            ['brand' => 'oppo', 'cat' => $phoneCat->id, 'name' => 'OPPO A Series', 'slug' => 'oppo-a-series', 'order' => 2],
            ['brand' => 'vivo', 'cat' => $phoneCat->id, 'name' => 'Vivo V / X Series', 'slug' => 'vivo-vx-series', 'order' => 1],

            // Accessories
            ['brand' => 'apple', 'cat' => $accCat->id, 'name' => 'Apple Accessories', 'slug' => 'apple-accessories', 'order' => 20],
            ['brand' => 'anker', 'cat' => $accCat->id, 'name' => 'Charger & Cable', 'slug' => 'anker-charger-cable', 'order' => 1],
        ];

        $validSlugs = collect($series)->pluck('slug')->all();
        // Clean up unused old granular series if they have no products attached
        DeviceSeries::whereNotIn('slug', $validSlugs)->doesntHave('products')->forceDelete();

        foreach ($series as $item) {
            DeviceSeries::updateOrCreate(
                ['slug' => $item['slug']],
                [
                    'brand_id' => $brandModels[$item['brand']]->id,
                    'category_id' => $item['cat'],
                    'name' => $item['name'],
                    'order' => $item['order'],
                    'is_active' => true,
                ]
            );
        }
    }
}
