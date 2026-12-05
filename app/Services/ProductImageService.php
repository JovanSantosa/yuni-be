<?php

namespace App\Services;

use App\Models\ProductImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Laravel\Facades\Image;

class ProductImageService
{
    public const MAX_IMAGES_PER_TARGET = 5;

    /**
     * Store uploaded image files (encoded to WebP max-width 1200px) for a product catalog entry or a specific unit.
     *
     * @param  array<int, \Illuminate\Http\UploadedFile>  $files
     * @return array<int, ProductImage>
     */
    public function storeUploadedImages(array $files, int $productId, ?int $productUnitId = null): array
    {
        $existingQuery = ProductImage::where('product_id', $productId);
        if ($productUnitId !== null) {
            $existingQuery->where('product_unit_id', $productUnitId);
        } else {
            $existingQuery->whereNull('product_unit_id');
        }

        $currentCount = $existingQuery->count();
        $remainingSlots = self::MAX_IMAGES_PER_TARGET - $currentCount;

        if ($remainingSlots <= 0) {
            throw ValidationException::withMessages([
                'images' => [__('admin.images_max_limit')],
            ]);
        }

        if (count($files) > $remainingSlots) {
            throw ValidationException::withMessages([
                'images' => [__('admin.images_remaining_slots', ['slots' => $remainingSlots])],
            ]);
        }

        $directory = $productUnitId !== null
            ? "products/{$productId}/units/{$productUnitId}"
            : "products/{$productId}";

        Storage::disk('public')->makeDirectory($directory);

        $created = [];
        foreach ($files as $index => $file) {
            $filename = uniqid() . '.webp';
            $fullPath = Storage::disk('public')->path("{$directory}/{$filename}");

            $image = Image::decode($file);
            $image->scaleDown(width: 1200);
            $image->save($fullPath, quality: 80);

            $created[] = ProductImage::create([
                'product_id' => $productId,
                'product_unit_id' => $productUnitId,
                'image_path' => "{$directory}/{$filename}",
                'order' => $currentCount + $index,
            ]);
        }

        return $created;
    }

    /**
     * Delete a ProductImage record and remove its local stored file if present.
     */
    public function deleteImage(ProductImage $image): void
    {
        $path = $image->image_path;
        if ($path && ! str_starts_with($path, 'http://') && ! str_starts_with($path, 'https://')) {
            Storage::disk('public')->delete($path);
        }

        $image->delete();
    }
}
