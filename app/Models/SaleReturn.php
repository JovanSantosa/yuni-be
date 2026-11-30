<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleReturn extends Model
{
    protected $fillable = [
        'sale_id',
        'sale_item_id',
        'product_unit_id',
        'return_type',
        'reason',
        'refund_amount',
        'account_id',
        'replacement_unit_id',
        'returned_at',
    ];

    protected $casts = [
        'refund_amount' => 'decimal:2',
        'returned_at' => 'datetime',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class);
    }

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class);
    }

    public function replacementUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'replacement_unit_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
