<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_orders', function (Blueprint $table) {
            $table->id();
            $table->string('service_number', 40)->unique();
            $table->enum('branch', ['room330', 'room281'])->default('room330')->index();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('device_type', 120);
            $table->string('imei_or_sn', 60)->nullable()->index();
            $table->text('service_description');
            $table->text('account_security_note')->nullable();
            $table->decimal('service_cost', 12, 2)->default(0);
            $table->decimal('cost_journaled_amount', 12, 2)->default(0);
            $table->foreignId('cost_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->decimal('service_fee', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->enum('payment_method', ['cash', 'transfer', 'linepay', 'mixed'])->nullable();
            $table->foreignId('payment_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->enum('status', ['queued', 'in_progress', 'completed', 'picked_up', 'cancelled'])
                ->default('queued')
                ->index();
            $table->enum('payment_status', ['unpaid', 'partial', 'paid'])->default('unpaid')->index();
            $table->timestamp('received_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('service_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_order_id')->constrained('service_orders')->cascadeOnDelete();
            $table->date('payment_date')->index();
            $table->decimal('amount', 12, 2);
            $table->enum('payment_method', ['cash', 'transfer', 'linepay', 'mixed'])->default('cash');
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Ensure 4004 service revenue account exists on already-seeded production DBs
        if (DB::table('accounts')->where('code', '1001')->exists()) {
            DB::table('accounts')->updateOrInsert(
                ['code' => '4004'],
                [
                    'name' => 'Pendapatan Jasa Servis',
                    'type' => 'revenue',
                    'subtype' => 'service',
                    'branch' => null,
                    'is_system' => true,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_payments');
        Schema::dropIfExists('service_orders');
    }
};
