<?php

namespace App\Http\Resources;

use App\Models\Setting;
use App\Services\WhatsAppLinkService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $exchangeRate = (float) Setting::get('idr_exchange_rate', 500);
        $isAdminRoute = $request->is('api/admin/*');

        $conditionSummary = $this->condition;
        $displayPrice = (float) $this->price;
        $hasPriceRange = false;

        if ($this->is_serialized && $this->relationLoaded('availableUnits') && $this->availableUnits->isNotEmpty()) {
            $conditions = $this->availableUnits->pluck('condition')->unique()->values();
            if ($conditions->count() > 1) {
                $conditionSummary = 'both';
            } else {
                $conditionSummary = $conditions->first();
            }

            $unitPrices = $this->availableUnits
                ->map(fn ($u) => $u->selling_price !== null ? (float) $u->selling_price : (float) $this->price)
                ->filter(fn ($p) => $p > 0);

            if ($unitPrices->isNotEmpty()) {
                $minPrice = $unitPrices->min();
                $maxPrice = $unitPrices->max();
                $hasPriceRange = $maxPrice > $minPrice;
                if ($displayPrice <= 0 || ! $isAdminRoute) {
                    $displayPrice = $minPrice;
                }
            }
        }

        $resolvedPriceStr = number_format($isAdminRoute ? (float) $this->price : $displayPrice, 2, '.', '');

        $catalogImages = $this->relationLoaded('images') ? $this->images : collect();
        $resolvedImages = $catalogImages;
        if (! $isAdminRoute && $catalogImages->isEmpty() && $this->relationLoaded('availableUnits')) {
            $resolvedImages = $this->availableUnits
                ->flatMap(fn ($unit) => $unit->relationLoaded('images') ? $unit->images : collect())
                ->values();
        }

        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'price' => $resolvedPriceStr,
            'price_idr' => round(($isAdminRoute ? (float) $this->price : $displayPrice) * $exchangeRate),
            'has_price_range' => $hasPriceRange,
            'condition' => $this->condition,
            'condition_summary' => $conditionSummary,
            'is_serialized' => (bool) $this->is_serialized,
            'branch' => $this->branch,
            'stock' => $this->stock,
            'stock_room330' => $this->stock_room330 ?? 0,
            'stock_room281' => $this->stock_room281 ?? 0,
            'stock_status' => $this->stock_status,
            'is_featured' => $this->is_featured,
            'is_active' => $this->is_active,
            'category' => new CategoryResource($this->whenLoaded('category')),
            'brand' => new BrandResource($this->whenLoaded('brand')),
            'device_series' => new DeviceSeriesResource($this->whenLoaded('deviceSeries')),
            'images' => ($this->relationLoaded('images') || $this->relationLoaded('availableUnits'))
                ? ProductImageResource::collection($resolvedImages)
                : $this->whenLoaded('images'),
            'wa_link' => app(WhatsAppLinkService::class)->generate($this->resource),
            'meta_title' => $this->meta_title_resolved,
            'meta_description' => $this->meta_description_resolved,
        ];

        if ($isAdminRoute) {
            $data['cost_price'] = $this->cost_price;
            $data['brand_id'] = $this->brand_id;
            $data['device_series_id'] = $this->device_series_id;
            $data['category_id'] = $this->category_id;
            $data['wa_message_template'] = $this->wa_message_template;
        }

        if ($this->relationLoaded('availableUnits')) {
            $data['available_units'] = $this->availableUnits->map(function ($unit) use ($exchangeRate) {
                $unitPrice = $unit->selling_price !== null ? (float) $unit->selling_price : (float) $this->price;

                return [
                    'id' => $unit->id,
                    'storage' => $unit->storage,
                    'ram' => $unit->ram,
                    'color' => $unit->color,
                    'region_code' => $unit->region_code,
                    'condition' => $unit->condition,
                    'battery_health' => $unit->battery_health,
                    'cosmetic_grade' => $unit->cosmetic_grade,
                    'completeness' => $unit->completeness,
                    'condition_notes' => $unit->condition_notes,
                    'branch' => $unit->branch,
                    'price' => number_format($unitPrice, 2, '.', ''),
                    'price_idr' => round($unitPrice * $exchangeRate),
                    'warranty_days' => $unit->warranty_days,
                    'images' => ProductImageResource::collection(
                        $unit->relationLoaded('images') ? $unit->images : collect()
                    ),
                ];
            })->values();
        }

        return $data;
    }
}
