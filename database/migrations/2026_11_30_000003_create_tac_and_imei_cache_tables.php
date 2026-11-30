<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tac_devices', function (Blueprint $table) {
            $table->string('tac', 8)->primary();
            $table->string('brand_name')->index();
            $table->string('model_name');
            $table->string('marketing_name')->nullable();
            $table->string('device_type')->default('smartphone');
            $table->string('source')->default('seed');
            $table->timestamps();
        });

        Schema::create('imei_lookup_caches', function (Blueprint $table) {
            $table->id();
            $table->string('imei', 25)->unique();
            $table->string('provider', 50);
            $table->json('payload');
            $table->timestamp('fetched_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imei_lookup_caches');
        Schema::dropIfExists('tac_devices');
    }
};
