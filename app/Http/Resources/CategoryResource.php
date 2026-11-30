<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'icon' => $this->icon,
            'order' => $this->order,
            'is_active' => $this->is_active,
            'products_count' => $this->whenCounted('products'),
            'total_products_count' => $this->when(
                array_key_exists('total_products_count', $this->resource->getAttributes()),
                fn () => (int) $this->total_products_count
            ),
        ];
    }
}
