<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductUnit;
use App\Models\StockTransfer;
use App\Models\UnitRepair;
use App\Services\AccountingService;
use App\Services\ImeiLookupService;
use App\Services\InventorySyncService;
use App\Services\ProductImageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductUnitController extends Controller
{
    public function index(Request $request)
    {
        $query = ProductUnit::with(['product.category', 'product.brand', 'product.deviceSeries', 'repairs', 'images'])
            ->whereHas('product');

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->product_id);
        }
        if ($request->filled('branch') && $request->branch !== 'all') {
            $query->where('branch', $request->branch);
        }
        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }
        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('imei_1', 'like', "%{$s}%")
                    ->orWhere('imei_2', 'like', "%{$s}%")
                    ->orWhere('serial_number', 'like', "%{$s}%")
                    ->orWhereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$s}%"));
            });
        }

        $perPage = max(1, min((int) ($request->per_page ?? 20), 100));

        return response()->json(
            $query->orderByDesc('created_at')->paginate($perPage)
        );
    }

    public function store(
        Request $request,
        InventorySyncService $inventorySync,
        ImeiLookupService $imeiLookup,
        AccountingService $accounting
    ) {
        $data = $request->validate([
            'product_id' => ['required', 'exists:products,id'],
            'imei_1' => ['nullable', 'string', 'max:30'],
            'imei_2' => ['nullable', 'string', 'max:30'],
            'serial_number' => ['nullable', 'string', 'max:60'],
            'storage' => ['nullable', 'string', 'max:30'],
            'ram' => ['nullable', 'string', 'max:30'],
            'color' => ['nullable', 'string', 'max:50'],
            'region_code' => ['nullable', 'string', 'max:20'],
            'condition' => ['required', 'in:new,used'],
            'battery_health' => ['nullable', 'integer', 'min:0', 'max:100'],
            'cosmetic_grade' => ['nullable', 'string', 'max:40'],
            'completeness' => ['nullable', 'string', 'max:60'],
            'icloud_status' => ['nullable', 'string', 'max:40'],
            'condition_notes' => ['nullable', 'string'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            'branch' => ['required', 'in:room330,room281'],
            'warranty_days' => ['integer', 'min:0'],
            'record_as_opening_capital' => ['boolean'],
        ]);

        $unit = DB::transaction(function () use ($data, $inventorySync, $imeiLookup, $accounting) {
            $product = Product::with(['brand', 'deviceSeries'])->findOrFail($data['product_id']);
            $ids = $imeiLookup->resolveIdentifiers(
                $data['imei_1'] ?? null,
                $data['imei_2'] ?? null,
                $data['serial_number'] ?? null,
            );
            $imei1 = $ids['imei_1'];

            $unit = ProductUnit::create([
                'product_id' => $product->id,
                'imei_1' => $imei1,
                'imei_2' => $ids['imei_2'],
                'serial_number' => $ids['serial_number'],
                'tac' => $imei1 && strlen($imei1) >= 8 ? substr($imei1, 0, 8) : null,
                'storage' => $data['storage'] ?? null,
                'ram' => $data['ram'] ?? null,
                'color' => $data['color'] ?? null,
                'region_code' => $data['region_code'] ?? null,
                'condition' => $data['condition'],
                'battery_health' => $data['battery_health'] ?? null,
                'cosmetic_grade' => $data['cosmetic_grade'] ?? null,
                'completeness' => $data['completeness'] ?? null,
                'icloud_status' => $data['icloud_status'] ?? 'Clean',
                'condition_notes' => $data['condition_notes'] ?? null,
                'cost_price' => (float) $data['cost_price'],
                'repair_cost' => 0,
                'selling_price' => $data['selling_price'] ?? null,
                'branch' => $data['branch'],
                'status' => 'available',
                'warranty_days' => (int) ($data['warranty_days'] ?? 30),
            ]);

            if ($imei1 && $product->brand) {
                $imeiLookup->rememberTac($imei1, $product->brand->name, $product->deviceSeries?->name ?? $product->name);
            }

            $inventorySync->syncProductStock($product);

            if (! empty($data['record_as_opening_capital']) && (float) $data['cost_price'] > 0) {
                $cost = (float) $data['cost_price'];
                $accounting->postJournal(
                    now()->toDateString(),
                    "Stok Awal Unit {$product->name} (" . ($imei1 ?? $ids['serial_number']) . ')',
                    [
                        ['code' => '1201', 'debit' => $cost, 'memo' => 'Persediaan stok awal'],
                        ['code' => '3001', 'credit' => $cost, 'memo' => 'Modal awal stok unit'],
                    ],
                    ProductUnit::class,
                    $unit->id
                );
            }

            return $unit->load(['product', 'repairs', 'images']);
        });

        return response()->json(['data' => $unit], 201);
    }

    public function update(Request $request, ProductUnit $unit, InventorySyncService $inventorySync, ImeiLookupService $imeiLookup)
    {
        $oldProduct = $unit->product;
        $data = $request->validate([
            'product_id' => ['sometimes', 'exists:products,id'],
            'branch' => ['sometimes', 'in:room330,room281'],
            'imei_1' => ['nullable', 'string', 'max:30'],
            'imei_2' => ['nullable', 'string', 'max:30'],
            'serial_number' => ['nullable', 'string', 'max:60'],
            'storage' => ['nullable', 'string', 'max:30'],
            'ram' => ['nullable', 'string', 'max:30'],
            'color' => ['nullable', 'string', 'max:50'],
            'region_code' => ['nullable', 'string', 'max:20'],
            'condition' => ['sometimes', 'in:new,used'],
            'battery_health' => ['nullable', 'integer', 'min:0', 'max:100'],
            'cosmetic_grade' => ['nullable', 'string', 'max:40'],
            'completeness' => ['nullable', 'string', 'max:60'],
            'icloud_status' => ['nullable', 'string', 'max:40'],
            'condition_notes' => ['nullable', 'string'],
            'cost_price' => ['sometimes', 'numeric', 'min:0'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', 'in:available,reserved,sold,in_service,returned'],
            'warranty_days' => ['integer', 'min:0'],
        ]);

        if (array_key_exists('imei_1', $data) || array_key_exists('imei_2', $data) || array_key_exists('serial_number', $data)) {
            // Legacy units may have neither IMEI nor SN: only enforce "at least one" when the unit had an identifier.
            $hadIdentifier = ! empty($unit->imei_1) || ! empty($unit->serial_number);
            $ids = $imeiLookup->resolveIdentifiers(
                array_key_exists('imei_1', $data) ? $data['imei_1'] : $unit->imei_1,
                array_key_exists('imei_2', $data) ? $data['imei_2'] : $unit->imei_2,
                array_key_exists('serial_number', $data) ? $data['serial_number'] : $unit->serial_number,
                'update',
                '',
                $unit,
                $hadIdentifier,
            );
            $data['imei_1'] = $ids['imei_1'];
            $data['imei_2'] = $ids['imei_2'];
            $data['serial_number'] = $ids['serial_number'];
            $data['tac'] = $ids['imei_1'] && strlen($ids['imei_1']) >= 8 ? substr($ids['imei_1'], 0, 8) : null;
        }

        $unit->update($data);
        $unit->refresh();
        if ($oldProduct && $oldProduct->id !== $unit->product_id) {
            ProductImage::where('product_unit_id', $unit->id)->update(['product_id' => $unit->product_id]);
            $inventorySync->syncProductStock($oldProduct);
        }
        $inventorySync->syncProductStock($unit->product);

        return response()->json(['data' => $unit->load(['product', 'repairs', 'images'])]);
    }

    public function destroy(ProductUnit $unit, InventorySyncService $inventorySync, ProductImageService $imageService)
    {
        if (in_array($unit->status, ['sold', 'reserved'], true)) {
            return response()->json(['message' => __('admin.unit_not_deletable')], 422);
        }

        $product = $unit->product;
        $unit->images->each(fn ($img) => $imageService->deleteImage($img));
        $unit->delete();
        $inventorySync->syncProductStock($product);

        return response()->json(['message' => __('admin.unit_deleted')]);
    }

    public function storeImages(Request $request, ProductUnit $unit, ProductImageService $imageService)
    {
        $request->validate([
            'images' => ['required', 'array', 'max:5'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $newImages = $imageService->storeUploadedImages($request->file('images'), $unit->product_id, $unit->id);

        return response()->json([
            'message' => __('admin.unit_photo_uploaded'),
            'data' => $newImages,
        ], 201);
    }

    public function destroyImage(ProductUnit $unit, ProductImage $image, ProductImageService $imageService)
    {
        if ($image->product_unit_id !== $unit->id) {
            return response()->json(['message' => __('admin.unit_photo_not_found')], 404);
        }

        $imageService->deleteImage($image);

        return response()->json(['message' => __('admin.unit_photo_deleted')]);
    }

    public function addRepair(Request $request, ProductUnit $unit, AccountingService $accounting)
    {
        $data = $request->validate([
            'repair_date' => ['required', 'date'],
            'cost' => ['required', 'numeric', 'min:1'],
            'account_id' => ['nullable', 'exists:accounts,id'],
            'description' => ['required', 'string', 'max:255'],
        ]);

        $repair = DB::transaction(function () use ($data, $unit, $accounting) {
            $cost = round((float) $data['cost'], 2);
            $accountId = $data['account_id'] ?? $accounting->cashAccountForBranch($unit->branch)->id;

            $repair = UnitRepair::create([
                'product_unit_id' => $unit->id,
                'repair_date' => $data['repair_date'],
                'cost' => $cost,
                'account_id' => $accountId,
                'description' => $data['description'],
            ]);

            $unit->increment('repair_cost', $cost);

            // Capitalize repair cost into inventory asset value (HPP)
            $accounting->postJournal(
                $data['repair_date'],
                'Biaya Servis/Part Unit ' . ($unit->imei_1 ?: $unit->serial_number) . ": {$data['description']}",
                [
                    ['code' => '1201', 'debit' => $cost, 'memo' => 'Penambahan HPP servis unit'],
                    ['account_id' => $accountId, 'credit' => $cost, 'memo' => 'Pembayaran servis unit'],
                ],
                UnitRepair::class,
                $repair->id
            );

            return $repair;
        });

        return response()->json([
            'message' => __('admin.unit_repair_added'),
            'data' => $repair,
            'unit' => $unit->fresh()->load('repairs'),
        ], 201);
    }

    public function transferBranch(Request $request, InventorySyncService $inventorySync)
    {
        $data = $request->validate([
            'product_id' => ['required', 'exists:products,id'],
            'product_unit_id' => ['nullable', 'exists:product_units,id'],
            'qty' => ['integer', 'min:1'],
            'from_branch' => ['required', 'in:room330,room281'],
            'to_branch' => ['required', 'in:room330,room281', 'different:from_branch'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $transfer = DB::transaction(function () use ($data, $inventorySync) {
            $product = Product::lockForUpdate()->findOrFail($data['product_id']);
            $qty = 1;

            if (! empty($data['product_unit_id'])) {
                $unit = ProductUnit::lockForUpdate()->findOrFail($data['product_unit_id']);
                if ($unit->status !== 'available' || $unit->branch !== $data['from_branch']) {
                    throw ValidationException::withMessages([
                        'product_unit_id' => [__('admin.transfer_unit_unavailable')],
                    ]);
                }
                $unit->update(['branch' => $data['to_branch']]);
            } else {
                if ($product->is_serialized) {
                    throw ValidationException::withMessages([
                        'product_unit_id' => [__('admin.transfer_unit_required')],
                    ]);
                }
                $qty = max(1, (int) ($data['qty'] ?? 1));
                $avail = $data['from_branch'] === 'room281' ? $product->stock_room281 : $product->stock_room330;
                if ($avail < $qty) {
                    throw ValidationException::withMessages([
                        'qty' => [__('admin.transfer_stock_insufficient', [
                            'branch' => $data['from_branch'],
                            'available' => $avail,
                        ])],
                    ]);
                }

                if ($data['from_branch'] === 'room281') {
                    $product->stock_room281 -= $qty;
                    $product->stock_room330 += $qty;
                } else {
                    $product->stock_room330 -= $qty;
                    $product->stock_room281 += $qty;
                }
                $product->save();
            }

            $inventorySync->syncProductStock($product);

            return StockTransfer::create([
                'product_id' => $product->id,
                'product_unit_id' => $data['product_unit_id'] ?? null,
                'qty' => $qty,
                'from_branch' => $data['from_branch'],
                'to_branch' => $data['to_branch'],
                'transferred_at' => now(),
                'notes' => $data['notes'] ?? null,
            ]);
        });

        return response()->json(['data' => $transfer->load(['product', 'productUnit'])], 201);
    }

    public function transfers()
    {
        return response()->json([
            'data' => StockTransfer::with([
                'product' => fn ($q) => $q->withTrashed(),
                'productUnit' => fn ($q) => $q->withTrashed(),
            ])
                ->orderByDesc('transferred_at')
                ->limit(100)
                ->get(),
        ]);
    }
}
