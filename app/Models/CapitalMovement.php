<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CapitalMovement extends Model
{
    protected $fillable = [
        'type',
        'account_id',
        'amount',
        'movement_date',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'movement_date' => 'date:Y-m-d',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
