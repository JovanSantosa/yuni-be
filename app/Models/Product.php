<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'category_id',
        'brand_id',
        'device_series_id',
        'name',
        'slug',
        'description',
        'price',
        'cost_price',
        'condition',
        'is_serialized',
        'stock',
        'stock_room330',
        'stock_room281',
        'is_featured',
        'is_active',
        'branch',
        'wa_message_template',
        'meta_title',
        'meta_description',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'cost_price' => 'decimal:2',
        'stock' => 'integer',
        'stock_room330' => 'integer',
        'stock_room281' => 'integer',
        'is_serialized' => 'boolean',
        'is_featured' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Product $model) {
            if (empty($model->slug)) {
                $slug = Str::slug($model->name);
                $count = static::withTrashed()->where('slug', $slug)->count();
                $model->slug = $count > 0 ? "{$slug}-" . ($count + 1) : $slug;
            }
        });
    }

    // ── Relationships ──

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function deviceSeries(): BelongsTo
    {
        return $this->belongsTo(DeviceSeries::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class);
    }

    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function availableUnits(): HasMany
    {
        return $this->hasMany(ProductUnit::class)->where('status', 'available');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->whereNull('product_unit_id')->orderBy('order');
    }

    public function allImages(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('order');
    }

    // ── Scopes ──

    /**
     * Scope products visible on public storefronts (active product in an active category).
     */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->whereHas('category', fn (Builder $q) => $q->where('is_active', true));
    }

    // ── Accessors ──

    protected function stockStatus(): Attribute
    {
        return Attribute::make(
            get: function () {
                $lowThreshold = (int) Setting::get('low_stock_threshold', 3);

                if ($this->stock <= 0) {
                    return 'Stok Habis';
                }
                if ($this->stock <= $lowThreshold) {
                    return 'Stok Menipis';
                }

                return 'Tersedia';
            },
        );
    }

    protected function metaTitleResolved(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->meta_title ?: $this->name,
        );
    }

    protected function metaDescriptionResolved(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->meta_description
                ?: Str::limit(strip_tags($this->description ?? ''), 150),
        );
    }
}
