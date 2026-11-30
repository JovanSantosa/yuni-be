<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Brand extends Model
{
    use SoftDeletes;

    protected $fillable = ['name', 'slug', 'order', 'is_active'];

    protected $casts = [
        'order' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Brand $model) {
            if (empty($model->slug)) {
                $slug = Str::slug($model->name);
                $count = static::withTrashed()->where('slug', $slug)->count();
                $model->slug = $count > 0 ? "{$slug}-" . ($count + 1) : $slug;
            }
        });
    }

    public function deviceSeries(): HasMany
    {
        return $this->hasMany(DeviceSeries::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
