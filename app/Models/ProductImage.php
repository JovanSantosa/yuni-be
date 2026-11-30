<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class ProductImage extends Model
{
    protected $fillable = [
        'product_id',
        'product_unit_id',
        'image_path',
        'order',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'product_unit_id' => 'integer',
        'order' => 'integer',
    ];

    protected $appends = ['url'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class);
    }

    protected function url(): Attribute
    {
        return Attribute::make(
            get: function () {
                $path = $this->image_path;
                if (! $path) {
                    return null;
                }
                if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                    return $path;
                }

                return Storage::disk('public')->url($path);
            },
        );
    }
}
