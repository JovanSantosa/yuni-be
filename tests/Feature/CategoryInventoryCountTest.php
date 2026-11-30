<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\DeviceSeries;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CategoryInventoryCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_categories_brands_and_series_count_all_inventory_products(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $handphone = Category::create([
            'name' => 'Handphone',
            'slug' => 'handphone',
            'order' => 1,
            'is_active' => true,
        ]);
        $aksesoris = Category::create([
            'name' => 'Aksesoris',
            'slug' => 'aksesoris',
            'order' => 2,
            'is_active' => true,
        ]);

        $apple = Brand::create([
            'name' => 'Apple',
            'slug' => 'apple',
            'order' => 1,
            'is_active' => true,
        ]);
        $anker = Brand::create([
            'name' => 'Anker',
            'slug' => 'anker',
            'order' => 2,
            'is_active' => true,
        ]);

        $xrSeries = DeviceSeries::create([
            'brand_id' => $apple->id,
            'category_id' => $handphone->id,
            'name' => 'iPhone X Series',
            'order' => 1,
            'is_active' => true,
        ]);

        // 1 catalog product in Handphone with 3 available units and 1 sold unit
        $iphoneXr = Product::create([
            'category_id' => $handphone->id,
            'brand_id' => $apple->id,
            'device_series_id' => $xrSeries->id,
            'name' => 'Iphone XR',
            'price' => 3500,
            'condition' => 'used',
            'is_serialized' => true,
            'stock' => 3,
            'stock_room330' => 3,
            'stock_room281' => 0,
            'branch' => 'room330',
            'is_active' => true,
        ]);

        foreach (['RED', 'Black', 'White'] as $color) {
            ProductUnit::create([
                'product_id' => $iphoneXr->id,
                'color' => $color,
                'storage' => '128GB',
                'condition' => 'used',
                'cost_price' => 2500,
                'selling_price' => 3500,
                'branch' => 'room330',
                'status' => 'available',
            ]);
        }

        // Sold unit should not be counted in available products
        ProductUnit::create([
            'product_id' => $iphoneXr->id,
            'color' => 'Blue',
            'storage' => '128GB',
            'condition' => 'used',
            'cost_price' => 2500,
            'selling_price' => 3500,
            'branch' => 'room330',
            'status' => 'sold',
        ]);

        // Non-serialized accessory product with combined stock 7 across branches
        Product::create([
            'category_id' => $aksesoris->id,
            'brand_id' => $anker->id,
            'name' => 'Anker Cable',
            'price' => 250,
            'condition' => 'new',
            'is_serialized' => false,
            'stock' => 7,
            'stock_room330' => 4,
            'stock_room281' => 3,
            'branch' => 'both',
            'is_active' => true,
        ]);

        // Soft-deleted product with units must be excluded
        $deletedPhone = Product::create([
            'category_id' => $handphone->id,
            'brand_id' => $apple->id,
            'device_series_id' => $xrSeries->id,
            'name' => 'Old Phone',
            'price' => 1000,
            'condition' => 'used',
            'is_serialized' => true,
            'stock' => 1,
            'stock_room330' => 1,
            'branch' => 'room330',
            'is_active' => false,
        ]);
        ProductUnit::create([
            'product_id' => $deletedPhone->id,
            'color' => 'Silver',
            'condition' => 'used',
            'cost_price' => 700,
            'selling_price' => 1000,
            'branch' => 'room330',
            'status' => 'available',
        ]);
        $deletedPhone->delete();

        $catRes = $this->getJson('/api/admin/categories')->assertStatus(200);
        $catRes->assertJsonPath('data.0.products_count', 1)
            ->assertJsonPath('data.0.total_products_count', 3)
            ->assertJsonPath('data.1.products_count', 1)
            ->assertJsonPath('data.1.total_products_count', 7);

        $brandRes = $this->getJson('/api/admin/brands')->assertStatus(200);
        $brandRes->assertJsonPath('data.0.products_count', 1)
            ->assertJsonPath('data.0.total_products_count', 3)
            ->assertJsonPath('data.1.products_count', 1)
            ->assertJsonPath('data.1.total_products_count', 7);

        $seriesRes = $this->getJson('/api/admin/device-series')->assertStatus(200);
        $seriesRes->assertJsonPath('data.0.products_count', 1)
            ->assertJsonPath('data.0.total_products_count', 3);
    }
}
