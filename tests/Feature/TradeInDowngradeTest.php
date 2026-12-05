<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeInDowngradeTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_checkout_supports_trade_in_downgrade_with_balanced_journals(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $accounting = app(AccountingService::class);
        $accounting->ensureSystemAccounts();

        $cashAcc = Account::where('code', '1001')->firstOrFail();
        $category = Category::create(['name' => 'Handphone', 'slug' => 'handphone', 'is_active' => true]);
        $brand = Brand::create(['name' => 'Apple', 'slug' => 'apple', 'is_active' => true]);

        $soldProduct = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'iPhone 13 128GB',
            'slug' => 'iphone-13-128gb',
            'price' => 12000,
            'cost_price' => 9000,
            'condition' => 'used',
            'branch' => 'room330',
            'is_serialized' => true,
            'is_active' => true,
        ]);

        $tradeInProduct = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'iPhone 15 Pro Max',
            'slug' => 'iphone-15-pro-max',
            'price' => 26000,
            'cost_price' => 20000,
            'condition' => 'used',
            'branch' => 'room330',
            'is_serialized' => true,
            'is_active' => true,
        ]);

        $soldUnit = ProductUnit::create([
            'product_id' => $soldProduct->id,
            'imei_1' => '354032840000116',
            'condition' => 'used',
            'cost_price' => 9000,
            'selling_price' => 12000,
            'branch' => 'room330',
            'status' => 'available',
            'warranty_days' => 30,
        ]);

        $customer = Customer::create(['name' => 'Andi Downgrade', 'phone' => '0988000111']);

        // Installment must be rejected when trade-in exceeds total sale amount
        $this->postJson('/api/admin/pos/checkout', [
            'branch' => 'room330',
            'customer_id' => $customer->id,
            'payment_type' => 'installment',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'items' => [[
                'product_id' => $soldProduct->id,
                'product_unit_id' => $soldUnit->id,
                'qty' => 1,
                'unit_price' => 12000,
            ]],
            'trade_ins' => [[
                'product_id' => $tradeInProduct->id,
                'agreed_value' => 20000,
                'imei_1' => '354032840000223',
            ]],
            'installment' => [
                'dp_amount' => 0,
                'tenor_months' => 3,
                'admin_fee' => 0,
            ],
        ])->assertStatus(422);

        // Full downgrade checkout succeeds: sold 12,000, trade-in 20,000 => store pays 8,000 to customer
        $res = $this->postJson('/api/admin/pos/checkout', [
            'branch' => 'room330',
            'customer_id' => $customer->id,
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'items' => [[
                'product_id' => $soldProduct->id,
                'product_unit_id' => $soldUnit->id,
                'qty' => 1,
                'unit_price' => 12000,
            ]],
            'trade_ins' => [[
                'product_id' => $tradeInProduct->id,
                'agreed_value' => 20000,
                'imei_1' => '354032840000223',
            ]],
        ])->assertStatus(201);

        $res->assertJsonPath('data.total_amount', '12000.00')
            ->assertJsonPath('data.trade_in_amount', '20000.00')
            ->assertJsonPath('data.paid_amount', '0.00')
            ->assertJsonPath('data.trade_in_payout', 8000);

        $this->assertDatabaseHas('product_units', [
            'imei_1' => '354032840000116',
            'status' => 'sold',
        ]);

        $this->assertDatabaseHas('product_units', [
            'imei_1' => '354032840000223',
            'status' => 'available',
            'cost_price' => 20000,
        ]);

        // Verify accounting balances: 1001 cash (-8,000), 1201 inventory (+20,000 - 9,000 = +11,000), 4001 revenue (+12,000), 5001 COGS (+9,000)
        $balances = collect($accounting->computeAccountBalances())->keyBy('code');
        $this->assertEquals(-8000.0, (float) $balances['1001']['balance']);
        $this->assertEquals(11000.0, (float) $balances['1201']['balance']);
        $this->assertEquals(12000.0, (float) $balances['4001']['balance']);
        $this->assertEquals(9000.0, (float) $balances['5001']['balance']);

        $bs = $accounting->getBalanceSheet(now()->toDateString());
        $this->assertTrue($bs['is_balanced']);

        // Sales index summary tracks total_trade_in_payout cleanly
        $this->getJson('/api/admin/sales')
            ->assertStatus(200)
            ->assertJsonPath('summary.total_trade_in_payout', 8000);
    }
}
