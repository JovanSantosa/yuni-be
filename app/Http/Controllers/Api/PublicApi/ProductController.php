<?php

namespace App\Http\Controllers\Api\PublicApi;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $query = Product::publiclyVisible()
            ->with(['category', 'brand', 'deviceSeries', 'images', 'availableUnits.images']);

        // Filter by category slug
        if ($request->filled('category') && $request->category !== 'all') {
            $query->whereHas('category', fn ($q) => $q->where('slug', $request->category));
        }

        // Filter by brand slug
        if ($request->filled('brand') && $request->brand !== 'all') {
            $query->whereHas('brand', fn ($q) => $q->where('slug', $request->brand));
        }

        // Filter by device series slug
        if ($request->filled('series') && $request->series !== 'all') {
            $query->whereHas('deviceSeries', fn ($q) => $q->where('slug', $request->series));
        }

        // Search
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        // Filters
        if ($request->filled('branch') && $request->branch !== 'all') {
            $query->whereIn('branch', [$request->branch, 'both']);
        }
        if ($request->filled('condition') && $request->condition !== 'all') {
            $cond = $request->condition;
            $query->where(function ($q) use ($cond) {
                $q->where(function ($nq) use ($cond) {
                    $nq->where('is_serialized', false)->where('condition', $cond);
                })->orWhere(function ($sq) use ($cond) {
                    $sq->where('is_serialized', true)->where(function ($u) use ($cond) {
                        $u->whereHas('availableUnits', fn ($uq) => $uq->where('condition', $cond))
                            ->orWhere(fn ($fb) => $fb->whereDoesntHave('availableUnits')->where('condition', $cond));
                    });
                });
            });
        }
        if ($request->filled('is_featured')) {
            $query->where('is_featured', filter_var($request->is_featured, FILTER_VALIDATE_BOOLEAN));
        }
        $effectivePriceSql = "(CASE WHEN products.is_serialized = 1 THEN COALESCE((SELECT MIN(CASE WHEN pu.selling_price IS NOT NULL AND pu.selling_price > 0 THEN pu.selling_price ELSE products.price END) FROM product_units pu WHERE pu.product_id = products.id AND pu.status = 'available' AND pu.deleted_at IS NULL AND (pu.selling_price > 0 OR products.price > 0)), products.price) ELSE products.price END)";

        if ($request->filled('price_min') && is_numeric($request->price_min)) {
            $query->whereRaw("{$effectivePriceSql} >= ?", [(float) $request->price_min]);
        }
        if ($request->filled('price_max') && is_numeric($request->price_max)) {
            $query->whereRaw("{$effectivePriceSql} <= ?", [(float) $request->price_max]);
        }

        // Sort
        $sortBy = in_array($request->sort_by, ['price', 'name', 'created_at', 'is_featured']) ? $request->sort_by : 'created_at';
        $sortOrder = in_array($request->sort_order, ['asc', 'desc']) ? $request->sort_order : 'desc';
        if ($sortBy === 'is_featured') {
            $query->orderBy('is_featured', 'desc')->orderBy('created_at', 'desc');
        } elseif ($sortBy === 'price') {
            $query->orderByRaw("{$effectivePriceSql} {$sortOrder}");
        } else {
            $query->orderBy($sortBy, $sortOrder);
        }

        // Pagination
        $perPage = min((int) ($request->per_page ?? 15), 50);

        return ProductResource::collection($query->paginate($perPage));
    }

    public function show(string $slug)
    {
        $product = Product::publiclyVisible()
            ->with(['category', 'brand', 'deviceSeries', 'images', 'availableUnits.images'])
            ->where('slug', $slug)
            ->firstOrFail();

        return new ProductResource($product);
    }
}
