<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductUnit extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'product_id',
        'purchase_item_id',
        'imei_1',
        'imei_2',
        'serial_number',
        'tac',
        'storage',
        'ram',
        'color',
        'region_code',
        'condition',
        'battery_health',
        'cosmetic_grade',
        'completeness',
        'icloud_status',
        'condition_notes',
        'cost_price',
        'repair_cost',
        'selling_price',
        'branch',
        'status',
        'warranty_days',
        'sold_at',
        'warranty_until',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'purchase_item_id' => 'integer',
        'battery_health' => 'integer',
        'cost_price' => 'decimal:2',
        'repair_cost' => 'decimal:2',
        'selling_price' => 'decimal:2',
        'warranty_days' => 'integer',
        'sold_at' => 'datetime',
        'warranty_until' => 'date:Y-m-d',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function purchaseItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseItem::class);
    }

    public function repairs(): HasMany
    {
        return $this->hasMany(UnitRepair::class)->orderByDesc('repair_date');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('order');
    }

    protected function totalCost(): Attribute
    {
        return Attribute::make(
            get: fn () => (float) $this->cost_price + (float) $this->repair_cost,
        );
    }

    protected function resolvedPrice(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->selling_price !== null
                ? (float) $this->selling_price
                : (float) ($this->product?->price ?? 0),
        );
    }
}
