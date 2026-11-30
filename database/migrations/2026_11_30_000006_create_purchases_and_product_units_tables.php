<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 50)->unique();
            $table->enum('source_type', ['supplier', 'customer_buyback'])->default('supplier');
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->enum('branch', ['room330', 'room281'])->default('room330');
            $table->date('purchase_date')->index();
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->decimal('remaining_debt', 14, 2)->default(0);
            $table->enum('payment_status', ['paid', 'partial', 'unpaid'])->default('paid')->index();
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->date('due_date')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained('purchases')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->integer('qty')->default(1);
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('purchase_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained('purchases')->cascadeOnDelete();
            $table->date('payment_date');
            $table->decimal('amount', 14, 2);
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('product_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('purchase_item_id')->nullable()->constrained('purchase_items')->nullOnDelete();
            $table->string('imei_1', 30)->nullable()->index();
            $table->string('imei_2', 30)->nullable();
            $table->string('serial_number', 60)->nullable()->index();
            $table->string('tac', 8)->nullable()->index();
            $table->string('storage', 30)->nullable();
            $table->string('ram', 30)->nullable();
            $table->string('color', 50)->nullable();
            $table->string('region_code', 20)->nullable();
            $table->enum('condition', ['new', 'used'])->default('used');
            $table->unsignedTinyInteger('battery_health')->nullable();
            $table->string('cosmetic_grade', 40)->nullable();
            $table->string('completeness', 60)->nullable();
            $table->string('icloud_status', 40)->nullable();
            $table->text('condition_notes')->nullable();
            $table->decimal('cost_price', 12, 2)->default(0);
            $table->decimal('repair_cost', 12, 2)->default(0);
            $table->decimal('selling_price', 12, 2)->nullable();
            $table->enum('branch', ['room330', 'room281'])->default('room330')->index();
            $table->enum('status', ['available', 'reserved', 'sold', 'in_service', 'returned'])->default('available')->index();
            $table->integer('warranty_days')->default(30);
            $table->timestamp('sold_at')->nullable();
            $table->date('warranty_until')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('unit_repairs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_unit_id')->constrained('product_units')->cascadeOnDelete();
            $table->date('repair_date');
            $table->decimal('cost', 12, 2);
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('description');
            $table->timestamps();
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_unit_id')->nullable()->constrained('product_units')->nullOnDelete();
            $table->integer('qty')->default(1);
            $table->enum('from_branch', ['room330', 'room281']);
            $table->enum('to_branch', ['room330', 'room281']);
            $table->timestamp('transferred_at');
            $table->string('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('unit_repairs');
        Schema::dropIfExists('product_units');
        Schema::dropIfExists('purchase_payments');
        Schema::dropIfExists('purchase_items');
        Schema::dropIfExists('purchases');
    }
};
