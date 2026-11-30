<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category_id' => ['sometimes', 'exists:categories,id'],
            'brand_id' => ['nullable', 'exists:brands,id'],
            'device_series_id' => ['nullable', 'exists:device_series,id'],
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['sometimes', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'condition' => ['sometimes', 'in:new,used'],
            'is_serialized' => ['boolean'],
            'stock' => ['sometimes', 'integer', 'min:0'],
            'stock_room330' => ['nullable', 'integer', 'min:0'],
            'stock_room281' => ['nullable', 'integer', 'min:0'],
            'branch' => ['sometimes', 'in:room330,room281,both'],
            'is_featured' => ['boolean'],
            'is_active' => ['boolean'],
            'wa_message_template' => ['nullable', 'string', 'max:255'],
            'meta_title' => ['nullable', 'string', 'max:60'],
            'meta_description' => ['nullable', 'string', 'max:160'],
        ];
    }
}
