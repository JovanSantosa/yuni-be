<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminLocaleApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_five_admin_translation_files_have_identical_keys(): void
    {
        $locales = ['id', 'en', 'zh-TW', 'vi', 'th'];
        $base = require lang_path('id/admin.php');
        $baseKeys = array_keys($base);
        sort($baseKeys);

        foreach ($locales as $locale) {
            $path = lang_path("{$locale}/admin.php");
            $this->assertFileExists($path, "Missing admin translation file for {$locale}");
            $translations = require $path;
            $keys = array_keys($translations);
            sort($keys);

            $this->assertSame($baseKeys, $keys, "Translation keys mismatch in {$locale}/admin.php");

            foreach ($translations as $key => $value) {
                $this->assertNotSame('', trim((string) $value), "Empty translation for {$locale}.admin.{$key}");
            }
        }
    }

    public function test_admin_api_responses_localize_across_all_five_languages(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $category = Category::create([
            'name' => 'Test Cat',
            'slug' => 'test-cat',
        ]);
        Product::create([
            'category_id' => $category->id,
            'name' => 'Test Phone',
            'slug' => 'test-phone',
            'price' => 10000,
            'condition' => 'new',
            'branch' => 'room330',
        ]);

        $expectedByLocale = [
            'id' => 'Tidak bisa hapus kategori yang masih memiliki produk.',
            'en' => 'Cannot delete a category that still has products.',
            'zh-TW' => '無法刪除仍有商品使用的分類。',
            'vi' => 'Không thể xóa danh mục vẫn còn sản phẩm.',
            'th' => 'ไม่สามารถลบหมวดหมู่ที่ยังมีสินค้าใช้งานอยู่ได้',
        ];

        foreach ($expectedByLocale as $locale => $expectedMessage) {
            $response = $this->withHeaders(['Accept-Language' => $locale])
                ->deleteJson("/api/admin/categories/{$category->id}");

            $response->assertStatus(422)
                ->assertJsonPath('message', $expectedMessage);
        }
    }
}
