<?php

namespace App\Http\Controllers\Api\PublicApi;

use App\Http\Controllers\Controller;
use App\Http\Resources\BrandResource;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\DeviceSeriesResource;
use App\Models\Brand;
use App\Models\Category;
use App\Models\DeviceSeries;
use Illuminate\Http\Request;

class CatalogFilterController extends Controller
{
    public function index(Request $request)
    {
        $categories = Category::where('is_active', true)->orderBy('order')->orderBy('name')->get();

        $brandsQuery = Brand::where('is_active', true)->orderBy('order')->orderBy('name');
        if ($request->filled('category') && $request->category !== 'all') {
            $catSlug = $request->category;
            $brandsQuery->whereHas('deviceSeries', function ($q) use ($catSlug) {
                $q->where('is_active', true)
                    ->whereHas('category', fn ($cq) => $cq->where('slug', $catSlug)->where('is_active', true));
            });
        }

        $seriesQuery = DeviceSeries::where('is_active', true)->orderBy('order')->orderBy('name');
        if ($request->filled('category') && $request->category !== 'all') {
            $catSlug = $request->category;
            $seriesQuery->whereHas('category', fn ($q) => $q->where('slug', $catSlug)->where('is_active', true));
        }
        if ($request->filled('brand') && $request->brand !== 'all') {
            $brandSlug = $request->brand;
            $seriesQuery->whereHas('brand', fn ($q) => $q->where('slug', $brandSlug)->where('is_active', true));
        }

        return response()->json([
            'categories' => CategoryResource::collection($categories),
            'brands' => BrandResource::collection($brandsQuery->get()),
            'series' => DeviceSeriesResource::collection($seriesQuery->get()),
        ]);
    }
}
