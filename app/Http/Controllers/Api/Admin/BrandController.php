<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\BrandResource;
use App\Models\Brand;
use App\Services\InventorySyncService;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    public function index(InventorySyncService $inventorySync)
    {
        $counts = $inventorySync->availableInventoryCountsByColumn('brand_id');
        $brands = Brand::withCount('products')
            ->orderBy('order')
            ->orderBy('name')
            ->get()
            ->each(fn (Brand $brand) => $brand->setAttribute(
                'total_products_count',
                $counts[$brand->id] ?? 0
            ));

        return BrandResource::collection($brands);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'order' => ['integer', 'min:0'],
            'is_active' => ['boolean'],
        ]);

        $brand = Brand::create($data);

        return new BrandResource($brand);
    }

    public function update(Request $request, Brand $brand)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'order' => ['integer', 'min:0'],
            'is_active' => ['boolean'],
        ]);

        $brand->update($data);

        return new BrandResource($brand);
    }

    public function destroy(Brand $brand)
    {
        if ($brand->products()->exists()) {
            return response()->json([
                'message' => 'Tidak bisa hapus brand yang masih digunakan produk.',
            ], 422);
        }

        $brand->delete();

        return response()->json(['message' => 'Brand berhasil dihapus.']);
    }
}
