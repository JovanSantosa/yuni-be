<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('brand_id')->nullable()->after('category_id')->constrained('brands')->nullOnDelete();
            $table->foreignId('device_series_id')->nullable()->after('brand_id')->constrained('device_series')->nullOnDelete();
            $table->boolean('is_serialized')->default(true)->after('condition');
            $table->decimal('cost_price', 12, 2)->default(0)->after('price');
            $table->integer('stock_room330')->default(0)->after('stock');
            $table->integer('stock_room281')->default(0)->after('stock_room330');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('device_series_id');
            $table->dropConstrainedForeignId('brand_id');
            $table->dropColumn(['is_serialized', 'cost_price', 'stock_room330', 'stock_room281']);
        });
    }
};
