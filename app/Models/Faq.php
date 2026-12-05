<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Faq extends Model
{
    use HasFactory;

    protected $fillable = [
        'question',
        'answer',
        'is_active',
        'order',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'order' => 'integer',
        ];
    }

    public static function resolveLocalized(mixed $value, ?string $locale = null): string
    {
        return (string) Setting::resolveLocalizedValue($value, $locale);
    }

    public function getQuestionLocalizedAttribute(): string
    {
        return self::resolveLocalized($this->question);
    }

    public function getAnswerLocalizedAttribute(): string
    {
        return self::resolveLocalized($this->answer);
    }
}
