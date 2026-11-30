<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCategoryRequest;
use App\Http\Requests\UpdateCategoryRequest;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use App\Services\InventorySyncService;
use Illuminate\Support\Facades\Cache;

class CategoryController extends Controller
{
    public function index(InventorySyncService $inventorySync)
    {
        $counts = $inventorySync->availableInventoryCountsByColumn('category_id');
        $categories = Category::withCount('products')
            ->orderBy('order')
            ->get()
            ->each(fn (Category $category) => $category->setAttribute(
                'total_products_count',
                $counts[$category->id] ?? 0
            ));

        return CategoryResource::collection($categories);
    }

    public function store(StoreCategoryRequest $request)
    {
        $category = Category::create($request->validated());
        Cache::forget('public.categories');

        return new CategoryResource($category);
    }

    public function update(UpdateCategoryRequest $request, Category $category)
    {
        $category->update($request->validated());
        Cache::forget('public.categories');

        return new CategoryResource($category);
    }

    public function destroy(Category $category)
    {
        if ($category->products()->exists()) {
            return response()->json([
                'message' => 'Tidak bisa hapus kategori yang masih memiliki produk.',
            ], 422);
        }

        $category->delete();
        Cache::forget('public.categories');

        return response()->json(['message' => 'Kategori berhasil dihapus.']);
    }
}
