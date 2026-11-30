<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductUnit;

class InventorySyncService
{
    /**
     * Recalculate product stock totals and branch availability from physical units or branch counts.
     */
    public function syncProductStock(Product $product): Product
    {
        if ($product->is_serialized) {
            $room330 = ProductUnit::where('product_id', $product->id)
                ->where('status', 'available')
                ->where('branch', 'room330')
                ->count();

            $room281 = ProductUnit::where('product_id', $product->id)
                ->where('status', 'available')
                ->where('branch', 'room281')
                ->count();

            $product->stock_room330 = $room330;
            $product->stock_room281 = $room281;
            $product->stock = $room330 + $room281;
        } else {
            $room330 = max(0, (int) $product->stock_room330);
            $room281 = max(0, (int) $product->stock_room281);
            $product->stock_room330 = $room330;
            $product->stock_room281 = $room281;
            $product->stock = $room330 + $room281;
        }

        if ($product->stock_room330 > 0 && $product->stock_room281 > 0) {
            $product->branch = 'both';
        } elseif ($product->stock_room330 > 0) {
            $product->branch = 'room330';
        } elseif ($product->stock_room281 > 0) {
            $product->branch = 'room281';
        }

        $product->save();

        return $product;
    }

    /**
     * Compute real-time total inventory asset valuation in TWD across serialized units and non-serialized stock.
     */
    public function totalInventoryValuation(): float
    {
        $serializedValue = (float) ProductUnit::whereIn('status', ['available', 'reserved', 'in_service'])
            ->selectRaw('COALESCE(SUM(cost_price + repair_cost), 0) as total')
            ->value('total');

        $nonSerializedValue = (float) Product::where('is_serialized', false)
            ->selectRaw('COALESCE(SUM(stock * cost_price), 0) as total')
            ->value('total');

        return round($serializedValue + $nonSerializedValue, 2);
    }

    /**
     * Sum all available physical units (serialized) plus branch quantities (non-serialized)
     * grouped by a product foreign key (category_id, brand_id, or device_series_id).
     *
     * @return array<int, int>
     */
    public function availableInventoryCountsByColumn(string $foreignKey): array
    {
        if (! in_array($foreignKey, ['category_id', 'brand_id', 'device_series_id'], true)) {
            throw new \InvalidArgumentException("Unsupported inventory grouping column: {$foreignKey}");
        }

        $serializedCounts = ProductUnit::query()
            ->join('products', 'products.id', '=', 'product_units.product_id')
            ->whereNull('products.deleted_at')
            ->where('products.is_serialized', true)
            ->where('product_units.status', 'available')
            ->whereNotNull("products.{$foreignKey}")
            ->groupBy("products.{$foreignKey}")
            ->selectRaw("products.{$foreignKey} as group_id, COUNT(product_units.id) as total")
            ->pluck('total', 'group_id');

        $nonSerializedCounts = Product::query()
            ->where('is_serialized', false)
            ->whereNotNull($foreignKey)
            ->groupBy($foreignKey)
            ->selectRaw("{$foreignKey} as group_id, COALESCE(SUM(COALESCE(stock_room330, 0) + COALESCE(stock_room281, 0)), 0) as total")
            ->pluck('total', 'group_id');

        $totals = [];
        foreach ($serializedCounts as $groupId => $count) {
            $totals[(int) $groupId] = ($totals[(int) $groupId] ?? 0) + (int) $count;
        }
        foreach ($nonSerializedCounts as $groupId => $count) {
            $totals[(int) $groupId] = ($totals[(int) $groupId] ?? 0) + (int) $count;
        }

        return $totals;
    }
}
