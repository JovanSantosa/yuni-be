<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeviceSeriesResource;
use App\Models\DeviceSeries;
use App\Services\InventorySyncService;
use Illuminate\Http\Request;

class DeviceSeriesController extends Controller
{
    public function index(Request $request, InventorySyncService $inventorySync)
    {
        $counts = $inventorySync->availableInventoryCountsByColumn('device_series_id');
        $query = DeviceSeries::with(['brand', 'category'])->withCount('products');

        if ($request->filled('brand_id')) {
            $query->where('brand_id', $request->brand_id);
        }
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        $series = $query->orderBy('order')
            ->orderBy('name')
            ->get()
            ->each(fn (DeviceSeries $item) => $item->setAttribute(
                'total_products_count',
                $counts[$item->id] ?? 0
            ));

        return DeviceSeriesResource::collection($series);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'brand_id' => ['required', 'exists:brands,id'],
            'category_id' => ['required', 'exists:categories,id'],
            'name' => ['required', 'string', 'max:150'],
            'order' => ['integer', 'min:0'],
            'is_active' => ['boolean'],
        ]);

        $series = DeviceSeries::create($data)->load(['brand', 'category']);

        return new DeviceSeriesResource($series);
    }

    public function update(Request $request, DeviceSeries $deviceSeries)
    {
        $data = $request->validate([
            'brand_id' => ['sometimes', 'exists:brands,id'],
            'category_id' => ['sometimes', 'exists:categories,id'],
            'name' => ['sometimes', 'string', 'max:150'],
            'order' => ['integer', 'min:0'],
            'is_active' => ['boolean'],
        ]);

        $deviceSeries->update($data);

        return new DeviceSeriesResource($deviceSeries->load(['brand', 'category']));
    }

    public function destroy(DeviceSeries $deviceSeries)
    {
        if ($deviceSeries->products()->exists()) {
            return response()->json([
                'message' => 'Tidak bisa hapus seri yang masih digunakan produk.',
            ], 422);
        }

        $deviceSeries->delete();

        return response()->json(['message' => 'Seri device berhasil dihapus.']);
    }
}
