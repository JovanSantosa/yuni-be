<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InstallmentPlan;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PartialRefundTest extends TestCase
{
    use RefreshDatabase;

    private function seedCatalog(string $branch = 'room330'): array
    {
        $accounting = app(AccountingService::class);
        $accounting->ensureSystemAccounts();

        $cashAcc = Account::where('code', '1001')->firstOrFail();
        $category = Category::create(['name' => 'Handphone', 'slug' => 'handphone-' . $branch, 'is_active' => true]);
        $accCategory = Category::create(['name' => 'Aksesoris', 'slug' => 'aksesoris-' . $branch, 'is_active' => true]);
        $brand = Brand::create(['name' => 'Apple', 'slug' => 'apple-' . $branch, 'is_active' => true]);

        $phone = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'iPhone 14 128GB',
            'slug' => 'iphone-14-128gb-' . $branch,
            'price' => 15000,
            'cost_price' => 11000,
            'condition' => 'used',
            'branch' => $branch,
            'is_serialized' => true,
            'is_active' => true,
        ]);

        $unit = ProductUnit::create([
            'product_id' => $phone->id,
            'imei_1' => '354032840001001',
            'condition' => 'used',
            'cost_price' => 11000,
            'selling_price' => 15000,
            'branch' => $branch,
            'status' => 'available',
            'warranty_days' => 30,
        ]);

        $accessory = Product::create([
            'category_id' => $accCategory->id,
            'brand_id' => $brand->id,
            'name' => 'MagSafe Case',
            'slug' => 'magsafe-case-' . $branch,
            'price' => 500,
            'cost_price' => 200,
            'stock' => 10,
            'stock_room330' => $branch === 'room330' ? 10 : 0,
            'stock_room281' => $branch === 'room281' ? 10 : 0,
            'condition' => 'new',
            'branch' => $branch,
            'is_serialized' => false,
            'is_active' => true,
        ]);

        $customer = Customer::create(['name' => 'Budi Partial', 'phone' => '0911222333']);

        return compact('accounting', 'cashAcc', 'phone', 'unit', 'accessory', 'customer');
    }

    public function test_partial_refund_on_multi_item_cash_sale_updates_status_stock_summary_and_blocks_duplicate(): void
    {
        Sanctum::actingAs(User::factory()->create());
        extract($this->seedCatalog('room330'));

        $checkout = $this->postJson('/api/admin/pos/checkout', [
            'branch' => 'room330',
            'customer_id' => $customer->id,
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'items' => [
                [
                    'product_id' => $phone->id,
                    'product_unit_id' => $unit->id,
                    'qty' => 1,
                    'unit_price' => 15000,
                ],
                [
                    'product_id' => $accessory->id,
                    'qty' => 2,
                    'unit_price' => 500,
                ],
            ],
        ])->assertStatus(201)->json('data');

        $sale = Sale::with('items')->findOrFail($checkout['id']);
        $phoneItem = $sale->items->firstWhere('product_id', $phone->id);
        $accItem = $sale->items->firstWhere('product_id', $accessory->id);

        $this->assertEquals(8, $accessory->fresh()->stock_room330);

        // 1. Partial refund only the accessory
        $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_id' => $accItem->id,
            'return_type' => 'refund',
            'reason' => 'Case tidak cocok',
            'restock' => true,
            'refund_amount' => 1000,
            'account_id' => $cashAcc->id,
        ])->assertStatus(201);

        $this->assertEquals('partial_refund', $sale->fresh()->status);
        $this->assertEquals('sold', $unit->fresh()->status);
        $this->assertEquals(10, $accessory->fresh()->stock_room330);

        // 2. Duplicate refund on the same non-IMEI accessory item must be rejected
        $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_id' => $accItem->id,
            'return_type' => 'refund',
            'reason' => 'Retur ulang duplikat',
            'restock' => true,
            'refund_amount' => 1000,
            'account_id' => $cashAcc->id,
        ])->assertStatus(422);

        // 3. Summary endpoint reflects net remaining item (15,000 rev, 11,000 COGS, 4,000 profit, 1,000 refunded)
        $today = now()->toDateString();
        $salesRes = $this->getJson("/api/admin/sales?start_date={$today}&end_date={$today}")
            ->assertOk()
            ->json();

        $this->assertEquals(1, $salesRes['summary']['completed_count']);
        $this->assertEquals(1, $salesRes['summary']['refunded_count']);
        $this->assertEquals(15000.0, (float) $salesRes['summary']['total_revenue']);
        $this->assertEquals(11000.0, (float) $salesRes['summary']['total_cogs']);
        $this->assertEquals(4000.0, (float) $salesRes['summary']['gross_profit']);
        $this->assertEquals(15000.0, (float) $salesRes['summary']['total_paid']);
        $this->assertEquals(1000.0, (float) $salesRes['summary']['refunded_amount']);

        // Status filter separates partial_refund and completed
        $this->assertCount(1, $this->getJson('/api/admin/sales?status=partial_refund')->assertOk()->json('data'));
        $this->assertCount(0, $this->getJson('/api/admin/sales?status=completed')->assertOk()->json('data'));

        // 4. Refund remaining phone item -> Sale becomes fully 'refunded'
        $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_id' => $phoneItem->id,
            'return_type' => 'refund',
            'reason' => 'Pelanggan batal beli HP',
            'restock' => true,
            'refund_amount' => 15000,
            'account_id' => $cashAcc->id,
        ])->assertStatus(201);

        $this->assertEquals('refunded', $sale->fresh()->status);
        $this->assertEquals('available', $unit->fresh()->status);

        // Already fully refunded -> further return rejected
        $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_id' => $phoneItem->id,
            'return_type' => 'refund',
            'reason' => 'Retur ulang',
            'restock' => true,
            'refund_amount' => 15000,
            'account_id' => $cashAcc->id,
        ])->assertStatus(422);

        $this->assertTrue($accounting->getBalanceSheet(now()->toDateString())['is_balanced']);
    }

    public function test_partial_refund_on_installment_sale_reduces_remaining_balance_instead_of_cancelling_plan(): void
    {
        Sanctum::actingAs(User::factory()->create());
        extract($this->seedCatalog('room330'));

        $checkout = $this->postJson('/api/admin/pos/checkout', [
            'branch' => 'room330',
            'customer_id' => $customer->id,
            'payment_type' => 'installment',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'items' => [
                [
                    'product_id' => $phone->id,
                    'product_unit_id' => $unit->id,
                    'qty' => 1,
                    'unit_price' => 15000,
                ],
                [
                    'product_id' => $accessory->id,
                    'qty' => 2,
                    'unit_price' => 500,
                ],
            ],
            'installment' => [
                'dp_amount' => 5000,
                'tenor_months' => 4,
                'admin_fee' => 0,
            ],
        ])->assertStatus(201)->json('data');

        $sale = Sale::with('items')->findOrFail($checkout['id']);
        $phoneItem = $sale->items->firstWhere('product_id', $phone->id);
        $accItem = $sale->items->firstWhere('product_id', $accessory->id);
        $plan = InstallmentPlan::where('sale_id', $sale->id)->firstOrFail();
        $this->assertEquals(11000.0, (float) $plan->remaining_balance);

        // Partial refund accessory (1,000) -> reduces remaining_balance from 11,000 to 10,000; plan stays active
        $firstReturn = $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_id' => $accItem->id,
            'return_type' => 'refund',
            'reason' => 'Retur aksesoris cicilan',
            'restock' => true,
            'refund_amount' => 1000,
            'account_id' => $cashAcc->id,
        ])->assertStatus(201)->json('data');

        $plan->refresh();
        $this->assertEquals('partial_refund', $sale->fresh()->status);
        $this->assertEquals('active', $plan->status);
        $this->assertEquals(10000.0, (float) $plan->remaining_balance);
        $this->assertNull(SaleReturn::findOrFail($firstReturn['id'])->account_id);

        // Refund remaining phone item (15,000) -> clears remaining 10,000 + cash refunds 5,000 DP
        $secondReturn = $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_id' => $phoneItem->id,
            'return_type' => 'refund',
            'reason' => 'Retur HP cicilan',
            'restock' => true,
            'refund_amount' => 15000,
            'account_id' => $cashAcc->id,
        ])->assertStatus(201)->json('data');

        $plan->refresh();
        $this->assertEquals('refunded', $sale->fresh()->status);
        $this->assertEquals('cancelled', $plan->status);
        $this->assertEquals(0.0, (float) $plan->remaining_balance);
        $this->assertEquals($cashAcc->id, SaleReturn::findOrFail($secondReturn['id'])->account_id);
        $this->assertTrue($accounting->getBalanceSheet(now()->toDateString())['is_balanced']);
    }

    public function test_exchange_return_rejects_non_imei_and_other_branch_replacement_unit(): void
    {
        Sanctum::actingAs(User::factory()->create());
        extract($this->seedCatalog('room330'));

        $otherBranchUnit = ProductUnit::create([
            'product_id' => $phone->id,
            'imei_1' => '354032840009999',
            'condition' => 'used',
            'cost_price' => 11000,
            'selling_price' => 15000,
            'branch' => 'room281',
            'status' => 'available',
            'warranty_days' => 30,
        ]);

        $sameBranchUnit = ProductUnit::create([
            'product_id' => $phone->id,
            'imei_1' => '354032840008888',
            'condition' => 'used',
            'cost_price' => 11200,
            'selling_price' => 15000,
            'branch' => 'room330',
            'status' => 'available',
            'warranty_days' => 30,
        ]);

        $checkout = $this->postJson('/api/admin/pos/checkout', [
            'branch' => 'room330',
            'customer_id' => $customer->id,
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'items' => [
                [
                    'product_id' => $phone->id,
                    'product_unit_id' => $unit->id,
                    'qty' => 1,
                    'unit_price' => 15000,
                ],
                [
                    'product_id' => $accessory->id,
                    'qty' => 1,
                    'unit_price' => 500,
                ],
            ],
        ])->assertStatus(201)->json('data');

        $sale = Sale::with('items')->findOrFail($checkout['id']);
        $phoneItem = $sale->items->firstWhere('product_id', $phone->id);
        $accItem = $sale->items->firstWhere('product_id', $accessory->id);

        // Non-IMEI exchange rejected
        $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_id' => $accItem->id,
            'return_type' => 'exchange',
            'reason' => 'Tukar aksesoris',
            'restock' => true,
            'replacement_unit_id' => $sameBranchUnit->id,
        ])->assertStatus(422);

        // Different branch replacement unit rejected
        $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_id' => $phoneItem->id,
            'return_type' => 'exchange',
            'reason' => 'Klaim garansi beda cabang',
            'restock' => true,
            'replacement_unit_id' => $otherBranchUnit->id,
        ])->assertStatus(422);

        // Same branch replacement unit succeeds
        $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_id' => $phoneItem->id,
            'return_type' => 'exchange',
            'reason' => 'Klaim garansi normal',
            'restock' => true,
            'replacement_unit_id' => $sameBranchUnit->id,
        ])->assertStatus(201);

        $this->assertEquals('sold', $sameBranchUnit->fresh()->status);
        $this->assertEquals('available', $unit->fresh()->status);
    }

    public function test_batch_refund_supports_refunding_multiple_items_at_once(): void
    {
        Sanctum::actingAs(User::factory()->create());
        extract($this->seedCatalog('room330'));

        $secondUnit = ProductUnit::create([
            'product_id' => $phone->id,
            'imei_1' => '354032840007777',
            'condition' => 'used',
            'cost_price' => 11000,
            'selling_price' => 15000,
            'branch' => 'room330',
            'status' => 'available',
            'warranty_days' => 30,
        ]);

        // 3-item invoice: 2 HP + 1 accessory
        $checkout = $this->postJson('/api/admin/pos/checkout', [
            'branch' => 'room330',
            'customer_id' => $customer->id,
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'items' => [
                [
                    'product_id' => $phone->id,
                    'product_unit_id' => $unit->id,
                    'qty' => 1,
                    'unit_price' => 15000,
                ],
                [
                    'product_id' => $phone->id,
                    'product_unit_id' => $secondUnit->id,
                    'qty' => 1,
                    'unit_price' => 15000,
                ],
                [
                    'product_id' => $accessory->id,
                    'qty' => 2,
                    'unit_price' => 500,
                ],
            ],
        ])->assertStatus(201)->json('data');

        $sale = Sale::with('items')->findOrFail($checkout['id']);
        $unit1Item = $sale->items->firstWhere('product_unit_id', $unit->id);
        $unit2Item = $sale->items->firstWhere('product_unit_id', $secondUnit->id);
        $accItem = $sale->items->firstWhere('product_id', $accessory->id);

        // Batch exchange must be rejected
        $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_ids' => [$unit1Item->id, $unit2Item->id],
            'return_type' => 'exchange',
            'reason' => 'Tukar sekaligus tidak diizinkan',
            'restock' => true,
            'replacement_unit_id' => $secondUnit->id,
        ])->assertStatus(422);

        // Refund 2 of 3 items at once -> partial_refund
        $batchRes = $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_ids' => [$unit1Item->id, $accItem->id],
            'return_type' => 'refund',
            'reason' => 'Retur HP 1 dan aksesoris sekaligus',
            'restock' => true,
            'refund_amount' => 16000,
            'account_id' => $cashAcc->id,
        ])->assertStatus(201)->json();

        $this->assertCount(2, $batchRes['returns']);
        $this->assertEquals('partial_refund', $sale->fresh()->status);
        $this->assertEquals('available', $unit->fresh()->status);
        $this->assertEquals('sold', $secondUnit->fresh()->status);
        $this->assertEquals(10, $accessory->fresh()->stock_room330);

        // Attempt to batch-refund including an already refunded item -> rejected
        $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_ids' => [$unit2Item->id, $accItem->id],
            'return_type' => 'refund',
            'reason' => 'Duplikat aksesoris',
            'restock' => true,
            'refund_amount' => 16000,
            'account_id' => $cashAcc->id,
        ])->assertStatus(422);

        // Refund remaining item via sale_item_ids (size 1) -> transitions to 'refunded'
        $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_ids' => [$unit2Item->id],
            'return_type' => 'refund',
            'reason' => 'Retur HP terakhir',
            'restock' => true,
            'refund_amount' => 15000,
            'account_id' => $cashAcc->id,
        ])->assertStatus(201);

        $this->assertEquals('refunded', $sale->fresh()->status);
        $this->assertEquals('available', $secondUnit->fresh()->status);
        $this->assertTrue($accounting->getBalanceSheet(now()->toDateString())['is_balanced']);
    }

    public function test_custom_refund_amount_retains_exact_margin_in_sales_summary_and_pnl(): void
    {
        Sanctum::actingAs(User::factory()->create());
        extract($this->seedCatalog('room330'));

        // HPP 1,000, Jual 2,000 => Laba awal 1,000
        $customPhone = Product::create([
            'category_id' => $phone->category_id,
            'brand_id' => $phone->brand_id,
            'name' => 'HP Custom Margin',
            'slug' => 'hp-custom-margin',
            'price' => 2000,
            'cost_price' => 1000,
            'condition' => 'used',
            'branch' => 'room330',
            'is_serialized' => true,
            'is_active' => true,
        ]);

        $unitA = ProductUnit::create([
            'product_id' => $customPhone->id,
            'imei_1' => '354032840005551',
            'condition' => 'used',
            'cost_price' => 1000,
            'selling_price' => 2000,
            'branch' => 'room330',
            'status' => 'available',
            'warranty_days' => 30,
        ]);

        $checkout = $this->postJson('/api/admin/pos/checkout', [
            'branch' => 'room330',
            'customer_id' => $customer->id,
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'items' => [[
                'product_id' => $customPhone->id,
                'product_unit_id' => $unitA->id,
                'qty' => 1,
                'unit_price' => 2000,
            ]],
        ])->assertStatus(201)->json('data');

        $sale = Sale::with('items')->findOrFail($checkout['id']);
        $item = $sale->items->first();

        // Refund 1,000 (from 2,000 sale, COGS 1,000, restock = true) => margin remains 1,000
        $this->postJson("/api/admin/sales/{$sale->id}/return", [
            'sale_item_id' => $item->id,
            'return_type' => 'refund',
            'reason' => 'Potongan refund sebagian harga',
            'restock' => true,
            'refund_amount' => 1000,
            'account_id' => $cashAcc->id,
        ])->assertStatus(201);

        $this->assertEquals('refunded', $sale->fresh()->status);

        $today = now()->toDateString();
        $res = $this->getJson("/api/admin/sales?start_date={$today}&end_date={$today}")
            ->assertOk()
            ->json();

        $summary = $res['summary'];
        $this->assertEquals(1000.0, (float) $summary['total_revenue']);
        $this->assertEquals(0.0, (float) $summary['total_cogs']);
        $this->assertEquals(1000.0, (float) $summary['gross_profit']);
        $this->assertEquals(1000.0, (float) $summary['total_paid']);
        $this->assertEquals(1000.0, (float) $summary['refunded_amount']);

        $this->assertEquals(0.0, (float) $res['data'][0]['net_total_cogs']);
        $this->assertEquals(1000.0, (float) $res['data'][0]['net_gross_profit']);

        $pnl = $accounting->getProfitAndLoss($today, $today);
        $this->assertEquals(1000.0, (float) $pnl['revenue']['net_revenue']);
        $this->assertEquals(0.0, (float) $pnl['cogs']);
        $this->assertEquals(1000.0, (float) $pnl['gross_profit']);

        $dashboard = $this->getJson('/api/admin/dashboard')->assertOk()->json('data');
        $this->assertEquals(1000.0, (float) $dashboard['today_revenue']);
    }
}
