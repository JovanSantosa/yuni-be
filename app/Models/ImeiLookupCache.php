<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImeiLookupCache extends Model
{
    protected $fillable = [
        'imei',
        'provider',
        'payload',
        'fetched_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'fetched_at' => 'datetime',
    ];
}
