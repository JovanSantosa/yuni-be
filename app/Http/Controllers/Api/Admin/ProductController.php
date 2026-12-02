<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductUnit;
use App\Services\AccountingService;
use App\Services\ImeiLookupService;
use App\Services\InventorySyncService;
use App\Services\ProductImageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $query = Product::with(['category', 'brand', 'deviceSeries', 'images', 'availableUnits.images']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->filled('is_serialized')) {
            $query->where('is_serialized', filter_var($request->is_serialized, FILTER_VALIDATE_BOOLEAN));
        }

        $perPage = max(1, min((int) ($request->per_page ?? 15), 100));

        return ProductResource::collection(
            $query->orderByDesc('created_at')->paginate($perPage)
        );
    }

    public function store(StoreProductRequest $request, InventorySyncService $inventorySync, ProductImageService $imageService)
    {
        $product = DB::transaction(function () use ($request, $inventorySync, $imageService) {
            $data = $request->validated();
            unset($data['images']);

            $data['condition'] = $data['condition'] ?? 'used';
            $data['stock'] = $data['stock'] ?? 0;
            $data['branch'] = $data['branch'] ?? 'room330';

            $product = Product::create($data);

            if (! $product->is_serialized && ! isset($data['stock_room330']) && ! isset($data['stock_room281'])) {
                if ($product->branch === 'room281') {
                    $product->stock_room281 = $product->stock;
                    $product->stock_room330 = 0;
                } else {
                    $product->stock_room330 = $product->stock;
                    $product->stock_room281 = 0;
                }
                $product->save();
            }

            $inventorySync->syncProductStock($product);

            if ($request->hasFile('images')) {
                $imageService->storeUploadedImages($request->file('images'), $product->id);
            }

            return $product;
        });

        $product->load(['category', 'brand', 'deviceSeries', 'images', 'availableUnits.images']);

        return new ProductResource($product);
    }

    /**
     * Atomic 1-step creation of a catalog product (plus optional images and initial IMEI unit).
     */
    public function storeWithUnit(
        Request $request,
        InventorySyncService $inventorySync,
        ImeiLookupService $imeiLookup,
        AccountingService $accounting,
        ProductImageService $imageService
    ) {
        $data = $request->validate([
            'category_id' => ['required', 'exists:categories,id'],
            'brand_id' => ['nullable', 'exists:brands,id'],
            'device_series_id' => ['nullable', 'exists:device_series,id'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['required', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'condition' => ['nullable', 'in:new,used'],
            'is_serialized' => ['boolean'],
            'stock_room330' => ['nullable', 'integer', 'min:0'],
            'stock_room281' => ['nullable', 'integer', 'min:0'],
            'is_featured' => ['boolean'],
            'is_active' => ['boolean'],
            'images' => ['nullable', 'array', 'max:5'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],

            'unit' => ['nullable', 'array'],
            'unit.imei_1' => ['nullable', 'string', 'max:30'],
            'unit.imei_2' => ['nullable', 'string', 'max:30'],
            'unit.serial_number' => ['nullable', 'string', 'max:60'],
            'unit.storage' => ['nullable', 'string', 'max:30'],
            'unit.color' => ['nullable', 'string', 'max:50'],
            'unit.region_code' => ['nullable', 'string', 'max:20'],
            'unit.condition' => ['nullable', 'in:new,used'],
            'unit.battery_health' => ['nullable', 'integer', 'min:0', 'max:100'],
            'unit.cosmetic_grade' => ['nullable', 'string', 'max:40'],
            'unit.completeness' => ['nullable', 'string', 'max:60'],
            'unit.icloud_status' => ['nullable', 'string', 'max:40'],
            'unit.condition_notes' => ['nullable', 'string'],
            'unit.cost_price' => ['nullable', 'numeric', 'min:0'],
            'unit.selling_price' => ['nullable', 'numeric', 'min:0'],
            'unit.branch' => ['nullable', 'in:room330,room281'],
            'unit.warranty_days' => ['nullable', 'integer', 'min:0'],
            'record_as_opening_capital' => ['boolean'],
        ]);

        $product = DB::transaction(function () use ($request, $data, $inventorySync, $imeiLookup, $accounting, $imageService) {
            $isSerialized = filter_var($data['is_serialized'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $unitData = $data['unit'] ?? null;

            $product = Product::create([
                'category_id' => $data['category_id'],
                'brand_id' => $data['brand_id'] ?? null,
                'device_series_id' => $data['device_series_id'] ?? null,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'price' => (float) $data['price'],
                'cost_price' => $isSerialized ? 0 : (float) ($data['cost_price'] ?? 0),
                'condition' => $isSerialized ? ($unitData['condition'] ?? 'used') : ($data['condition'] ?? 'new'),
                'is_serialized' => $isSerialized,
                'stock' => 0,
                'stock_room330' => $isSerialized ? 0 : (int) ($data['stock_room330'] ?? 0),
                'stock_room281' => $isSerialized ? 0 : (int) ($data['stock_room281'] ?? 0),
                'branch' => $unitData['branch'] ?? 'room330',
                'is_featured' => filter_var($data['is_featured'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'is_active' => filter_var($data['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
            ]);

            if ($isSerialized && $unitData) {
                $imei1 = ! empty($unitData['imei_1']) ? $imeiLookup->normalize($unitData['imei_1']) : null;
                if ($imei1 && $imeiLookup->findActiveDuplicate($imei1)) {
                    throw ValidationException::withMessages([
                        'unit.imei_1' => ["IMEI {$imei1} sudah terdaftar sebagai unit aktif di gudang."],
                    ]);
                }

                $unitCost = (float) ($unitData['cost_price'] ?? 0);
                $unitSelling = isset($unitData['selling_price']) && $unitData['selling_price'] !== ''
                    ? (float) $unitData['selling_price']
                    : (float) $data['price'];

                $unit = ProductUnit::create([
                    'product_id' => $product->id,
                    'imei_1' => $imei1,
                    'imei_2' => ! empty($unitData['imei_2']) ? $imeiLookup->normalize($unitData['imei_2']) : null,
                    'serial_number' => $unitData['serial_number'] ?? null,
                    'tac' => $imei1 && strlen($imei1) >= 8 ? substr($imei1, 0, 8) : null,
                    'storage' => $unitData['storage'] ?? null,
                    'color' => $unitData['color'] ?? null,
                    'region_code' => $unitData['region_code'] ?? null,
                    'condition' => $unitData['condition'] ?? 'used',
                    'battery_health' => $unitData['battery_health'] ?? null,
                    'cosmetic_grade' => $unitData['cosmetic_grade'] ?? null,
                    'completeness' => $unitData['completeness'] ?? null,
                    'icloud_status' => $unitData['icloud_status'] ?? 'Clean',
                    'condition_notes' => $unitData['condition_notes'] ?? null,
                    'cost_price' => $unitCost,
                    'repair_cost' => 0,
                    'selling_price' => $unitSelling,
                    'branch' => $unitData['branch'] ?? 'room330',
                    'status' => 'available',
                    'warranty_days' => (int) ($unitData['warranty_days'] ?? 30),
                ]);

                if ($imei1 && $product->brand) {
                    $imeiLookup->rememberTac($imei1, $product->brand->name, $product->deviceSeries?->name ?? $product->name);
                }

                if (! empty($data['record_as_opening_capital']) && $unitCost > 0) {
                    $accounting->postJournal(
                        now()->toDateString(),
                        "Stok Awal Unit {$product->name} ({$imei1})",
                        [
                            ['code' => '1201', 'debit' => $unitCost, 'memo' => 'Persediaan stok awal'],
                            ['code' => '3001', 'credit' => $unitCost, 'memo' => 'Modal awal stok unit'],
                        ],
                        ProductUnit::class,
                        $unit->id
                    );
                }
            } elseif (! $isSerialized && ! empty($data['record_as_opening_capital'])) {
                $totalVal = ((int) $product->stock_room330 + (int) $product->stock_room281) * (float) $product->cost_price;
                if ($totalVal > 0) {
                    $accounting->postJournal(
                        now()->toDateString(),
                        "Stok Awal Aksesoris {$product->name}",
                        [
                            ['code' => '1201', 'debit' => $totalVal, 'memo' => 'Persediaan stok awal'],
                            ['code' => '3001', 'credit' => $totalVal, 'memo' => 'Modal awal stok aksesoris'],
                        ],
                        Product::class,
                        $product->id
                    );
                }
            }

            if ($request->hasFile('images')) {
                $imageService->storeUploadedImages(
                    $request->file('images'),
                    $product->id,
                    isset($unit) ? $unit->id : null
                );
            }

            $inventorySync->syncProductStock($product);

            return $product->load(['category', 'brand', 'deviceSeries', 'images', 'availableUnits.images']);
        });

        return new ProductResource($product);
    }

    public function update(UpdateProductRequest $request, Product $product, InventorySyncService $inventorySync)
    {
        $product->update($request->validated());
        $inventorySync->syncProductStock($product);
        $product->load(['category', 'brand', 'deviceSeries', 'images', 'availableUnits.images']);

        return new ProductResource($product);
    }

    public function destroy(Product $product, ProductImageService $imageService)
    {
        if ($product->units()->whereIn('status', ['sold', 'reserved'])->exists() || $product->saleItems()->exists()) {
            return response()->json([
                'message' => 'Produk tidak dapat dihapus karena memiliki riwayat penjualan. Nonaktifkan saja produk ini agar tidak tampil di website.',
            ], 422);
        }

        DB::transaction(function () use ($product, $imageService) {
            $product->allImages->each(fn ($img) => $imageService->deleteImage($img));

            // Cascade soft-delete all unsold units belonging to this catalog product so no orphan IMEIs remain.
            $product->units()->get()->each(fn (ProductUnit $unit) => $unit->delete());

            $product->update([
                'stock' => 0,
                'stock_room330' => 0,
                'stock_room281' => 0,
            ]);
            $product->delete();
        });

        return response()->json(['message' => 'Produk beserta seluruh unit yang belum terjual berhasil dihapus.']);
    }

    // ── Catalog Image Management (Non-IMEI Accessories / Fallback Cover) ──

    public function storeImages(Request $request, Product $product, ProductImageService $imageService)
    {
        $request->validate([
            'images' => ['required', 'array', 'max:5'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $newImages = $imageService->storeUploadedImages($request->file('images'), $product->id, null);

        return response()->json([
            'message' => 'Gambar berhasil diupload.',
            'data' => $newImages,
        ]);
    }

    public function destroyImage(Product $product, ProductImage $image, ProductImageService $imageService)
    {
        if ($image->product_id !== $product->id || $image->product_unit_id !== null) {
            return response()->json(['message' => 'Gambar tidak ditemukan.'], 404);
        }

        $imageService->deleteImage($image);

        return response()->json(['message' => 'Gambar berhasil dihapus.']);
    }
}
