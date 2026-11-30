<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicProductVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_products_in_inactive_category_are_hidden_from_public_api(): void
    {
        $activeCategory = Category::create([
            'name' => 'Handphone',
            'slug' => 'handphone',
            'is_active' => true,
            'order' => 1,
        ]);

        $inactiveCategory = Category::create([
            'name' => 'Aksesoris',
            'slug' => 'aksesoris',
            'is_active' => false,
            'order' => 2,
        ]);

        $visibleProduct = Product::create([
            'category_id' => $activeCategory->id,
            'name' => 'iPhone 15',
            'slug' => 'iphone-15',
            'price' => 20000,
            'condition' => 'new',
            'stock' => 5,
            'branch' => 'both',
            'is_active' => true,
        ]);

        $hiddenByCategory = Product::create([
            'category_id' => $inactiveCategory->id,
            'name' => 'Charger',
            'slug' => 'charger',
            'price' => 200,
            'condition' => 'new',
            'stock' => 1,
            'branch' => 'both',
            'is_active' => true,
        ]);

        $hiddenByProductStatus = Product::create([
            'category_id' => $activeCategory->id,
            'name' => 'Draft Phone',
            'slug' => 'draft-phone',
            'price' => 10000,
            'condition' => 'used',
            'stock' => 1,
            'branch' => 'room330',
            'is_active' => false,
        ]);

        // Public catalog list should only return active products inside active categories
        $listResponse = $this->getJson('/api/products');
        $listResponse->assertStatus(200);
        $listResponse->assertJsonCount(1, 'data');
        $listResponse->assertJsonPath('data.0.slug', $visibleProduct->slug);

        // Search should also exclude products from inactive categories
        $searchResponse = $this->getJson('/api/products?search=Charger');
        $searchResponse->assertStatus(200);
        $searchResponse->assertJsonCount(0, 'data');

        // Detail endpoint should return 200 for active product in active category
        $this->getJson("/api/products/{$visibleProduct->slug}")
            ->assertStatus(200)
            ->assertJsonPath('data.slug', $visibleProduct->slug);

        // Detail endpoint should return 404 when category is inactive or product is inactive
        $this->getJson("/api/products/{$hiddenByCategory->slug}")->assertStatus(404);
        $this->getJson("/api/products/{$hiddenByProductStatus->slug}")->assertStatus(404);
    }
}
