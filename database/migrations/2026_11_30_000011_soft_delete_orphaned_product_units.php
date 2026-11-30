<?php

use App\Models\ProductUnit;
use App\Services\ProductImageService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $imageService = app(ProductImageService::class);

        // Soft-delete any unsold units left orphaned by previously soft-deleted catalog products.
        ProductUnit::whereNull('deleted_at')
            ->whereNotIn('status', ['sold', 'reserved'])
            ->whereDoesntHave('product')
            ->with('images')
            ->get()
            ->each(function (ProductUnit $unit) use ($imageService) {
                $unit->images->each(fn ($img) => $imageService->deleteImage($img));
                $unit->delete();
            });
    }

    public function down(): void
    {
        // Orphaned units cleanup is non-destructive (soft delete) and does not restore deleted catalogs.
    }
};
