<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 50)->unique();
            $table->enum('branch', ['room330', 'room281'])->default('room330')->index();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->timestamp('sale_date')->index();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('trade_in_amount', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->enum('payment_type', ['full', 'installment'])->default('full')->index();
            $table->enum('payment_method', ['cash', 'transfer', 'linepay', 'mixed'])->default('cash');
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->decimal('total_cogs', 14, 2)->default(0);
            $table->decimal('gross_profit', 14, 2)->default(0);
            $table->enum('status', ['completed', 'void', 'refunded'])->default('completed')->index();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_unit_id')->nullable()->constrained('product_units')->nullOnDelete();
            $table->integer('qty')->default(1);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('unit_cogs', 12, 2)->default(0);
            $table->decimal('subtotal', 14, 2);
            $table->integer('warranty_days')->default(0);
            $table->date('warranty_until')->nullable();
            $table->timestamps();
        });

        Schema::create('trade_ins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('product_unit_id')->constrained('product_units')->restrictOnDelete();
            $table->decimal('agreed_value', 12, 2);
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('installment_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->decimal('total_sale_amount', 14, 2);
            $table->decimal('dp_amount', 14, 2)->default(0);
            $table->decimal('financed_principal', 14, 2);
            $table->decimal('admin_fee', 14, 2)->default(0);
            $table->decimal('total_receivable', 14, 2);
            $table->integer('tenor_months');
            $table->decimal('monthly_amount', 14, 2);
            $table->decimal('remaining_balance', 14, 2);
            $table->date('start_date');
            $table->date('next_due_date')->nullable()->index();
            $table->enum('status', ['active', 'completed', 'overdue'])->default('active')->index();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('installment_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('installment_plan_id')->constrained('installment_plans')->cascadeOnDelete();
            $table->integer('installment_number');
            $table->date('payment_date');
            $table->decimal('amount', 14, 2);
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('sale_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained('sale_items')->restrictOnDelete();
            $table->foreignId('product_unit_id')->nullable()->constrained('product_units')->nullOnDelete();
            $table->enum('return_type', ['refund', 'exchange'])->default('refund');
            $table->string('reason');
            $table->decimal('refund_amount', 14, 2)->default(0);
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('replacement_unit_id')->nullable()->constrained('product_units')->nullOnDelete();
            $table->timestamp('returned_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_returns');
        Schema::dropIfExists('installment_payments');
        Schema::dropIfExists('installment_plans');
        Schema::dropIfExists('trade_ins');
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');
    }
};
