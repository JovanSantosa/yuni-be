<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ServiceOrder extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'service_number',
        'branch',
        'customer_id',
        'device_type',
        'imei_or_sn',
        'service_description',
        'account_security_note',
        'service_cost',
        'cost_journaled_amount',
        'cost_account_id',
        'service_fee',
        'paid_amount',
        'payment_method',
        'payment_account_id',
        'status',
        'payment_status',
        'received_at',
        'completed_at',
        'picked_up_at',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'service_cost' => 'decimal:2',
        'cost_journaled_amount' => 'decimal:2',
        'service_fee' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'received_at' => 'datetime',
        'completed_at' => 'datetime',
        'picked_up_at' => 'datetime',
    ];

    protected $appends = ['remaining_balance', 'estimated_profit'];

    public function getRemainingBalanceAttribute(): float
    {
        return round(max(0, (float) $this->service_fee - (float) $this->paid_amount), 2);
    }

    public function getEstimatedProfitAttribute(): float
    {
        $revenue = (float) $this->service_fee > 0 ? (float) $this->service_fee : (float) $this->paid_amount;

        return round($revenue - (float) $this->service_cost, 2);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function costAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'cost_account_id');
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'payment_account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ServicePayment::class)->orderBy('payment_date')->orderBy('id');
    }
}
