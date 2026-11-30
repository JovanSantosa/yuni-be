<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InstallmentPlan extends Model
{
    protected $fillable = [
        'sale_id',
        'customer_id',
        'total_sale_amount',
        'dp_amount',
        'financed_principal',
        'admin_fee',
        'total_receivable',
        'tenor_months',
        'monthly_amount',
        'remaining_balance',
        'start_date',
        'next_due_date',
        'status',
        'notes',
    ];

    protected $casts = [
        'total_sale_amount' => 'decimal:2',
        'dp_amount' => 'decimal:2',
        'financed_principal' => 'decimal:2',
        'admin_fee' => 'decimal:2',
        'total_receivable' => 'decimal:2',
        'tenor_months' => 'integer',
        'monthly_amount' => 'decimal:2',
        'remaining_balance' => 'decimal:2',
        'start_date' => 'date:Y-m-d',
        'next_due_date' => 'date:Y-m-d',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(InstallmentPayment::class)->orderBy('installment_number');
    }
}
