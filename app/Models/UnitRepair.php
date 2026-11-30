<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UnitRepair extends Model
{
    protected $fillable = [
        'product_unit_id',
        'repair_date',
        'cost',
        'account_id',
        'description',
    ];

    protected $casts = [
        'repair_date' => 'date:Y-m-d',
        'cost' => 'decimal:2',
    ];

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
