<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TacDevice extends Model
{
    protected $primaryKey = 'tac';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'tac',
        'brand_name',
        'model_name',
        'marketing_name',
        'device_type',
        'source',
    ];
}
