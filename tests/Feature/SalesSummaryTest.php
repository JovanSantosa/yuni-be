<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Sale;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SalesSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_index_filters_by_date_range_and_returns_accurate_summary(): void
    {
        Sanctum::actingAs(User::factory()->create());
        app(AccountingService::class)->ensureSystemAccounts();
        $cashAcc = Account::where('code', '1001')->firstOrFail();

        Sale::create([
            'invoice_number' => 'INV-20261115-0001',
            'branch' => 'room330',
            'sale_date' => '2026-11-15 12:00:00',
            'subtotal' => 20000,
            'discount_amount' => 0,
            'trade_in_amount' => 0,
            'total_amount' => 20000,
            'paid_amount' => 20000,
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'total_cogs' => 15000,
            'gross_profit' => 5000,
            'status' => 'completed',
        ]);

        Sale::create([
            'invoice_number' => 'INV-20261201-0002',
            'branch' => 'room330',
            'sale_date' => '2026-12-01 14:00:00',
            'subtotal' => 10000,
            'discount_amount' => 500,
            'trade_in_amount' => 0,
            'total_amount' => 9500,
            'paid_amount' => 9500,
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'total_cogs' => 7000,
            'gross_profit' => 2500,
            'status' => 'completed',
        ]);

        Sale::create([
            'invoice_number' => 'INV-20261202-0003',
            'branch' => 'room330',
            'sale_date' => '2026-12-02 10:00:00',
            'subtotal' => 8000,
            'discount_amount' => 0,
            'trade_in_amount' => 0,
            'total_amount' => 8000,
            'paid_amount' => 8000,
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'total_cogs' => 6000,
            'gross_profit' => 2000,
            'status' => 'refunded',
        ]);

        $this->getJson('/api/admin/sales?start_date=2026-12-01&end_date=2026-12-02&per_page=10')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('summary.completed_count', 1)
            ->assertJsonPath('summary.refunded_count', 1)
            ->assertJsonPath('summary.total_revenue', 9500)
            ->assertJsonPath('summary.total_cogs', 7000)
            ->assertJsonPath('summary.gross_profit', 2500)
            ->assertJsonPath('summary.total_discount', 500)
            ->assertJsonPath('summary.refunded_amount', 8000);
    }
}
