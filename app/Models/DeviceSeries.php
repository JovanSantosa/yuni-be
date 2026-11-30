<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class DeviceSeries extends Model
{
    use SoftDeletes;

    protected $table = 'device_series';

    protected $fillable = ['brand_id', 'category_id', 'name', 'slug', 'order', 'is_active'];

    protected $casts = [
        'brand_id' => 'integer',
        'category_id' => 'integer',
        'order' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (DeviceSeries $model) {
            if (empty($model->slug)) {
                $slug = Str::slug($model->name);
                $count = static::withTrashed()->where('slug', $slug)->count();
                $model->slug = $count > 0 ? "{$slug}-" . ($count + 1) : $slug;
            }
        });
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
