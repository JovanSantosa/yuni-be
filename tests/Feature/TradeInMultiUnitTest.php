<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\TradeIn;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeInMultiUnitTest extends TestCase
{
    use RefreshDatabase;

    private Account $cashAcc;

    private Product $soldProduct;

    private Product $tradeInProduct;

    private ProductUnit $soldUnit;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create());
        $accounting = app(AccountingService::class);
        $accounting->ensureSystemAccounts();

        $this->cashAcc = Account::where('code', '1001')->firstOrFail();
        $category = Category::create(['name' => 'Handphone', 'slug' => 'handphone', 'is_active' => true]);
        $brand = Brand::create(['name' => 'Apple', 'slug' => 'apple', 'is_active' => true]);

        $this->soldProduct = Product::create([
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

        $this->tradeInProduct = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'iPad 9th Gen',
            'slug' => 'ipad-9th-gen',
            'price' => 8000,
            'cost_price' => 5000,
            'condition' => 'used',
            'branch' => 'room330',
            'is_serialized' => true,
            'is_active' => true,
        ]);

        $this->soldUnit = ProductUnit::create([
            'product_id' => $this->soldProduct->id,
            'imei_1' => '354032840000116',
            'condition' => 'used',
            'cost_price' => 9000,
            'selling_price' => 12000,
            'branch' => 'room330',
            'status' => 'available',
            'warranty_days' => 30,
        ]);
    }

    private function checkoutPayload(array $tradeIns, array $extra = []): array
    {
        return array_merge([
            'branch' => 'room330',
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'account_id' => $this->cashAcc->id,
            'items' => [[
                'product_id' => $this->soldProduct->id,
                'product_unit_id' => $this->soldUnit->id,
                'qty' => 1,
                'unit_price' => 12000,
            ]],
            'trade_ins' => $tradeIns,
        ], $extra);
    }

    private function tradeIn(array $overrides): array
    {
        return array_merge([
            'product_id' => $this->tradeInProduct->id,
            'agreed_value' => 1000,
        ], $overrides);
    }

    public function test_checkout_with_multiple_trade_in_units_sums_values_and_balances_journal(): void
    {
        $res = $this->postJson('/api/admin/pos/checkout', $this->checkoutPayload([
            $this->tradeIn(['agreed_value' => 2000, 'imei_1' => '354032840000223']),
            $this->tradeIn(['agreed_value' => 3000, 'serial_number' => 'ipadsn0001']),
            $this->tradeIn(['agreed_value' => 4000, 'imei_1' => '354032840000314']),
        ]))->assertStatus(201);

        // sold 12,000 - trade-ins (2,000 + 3,000 + 4,000) => customer pays 3,000
        $res->assertJsonPath('data.total_amount', '12000.00')
            ->assertJsonPath('data.trade_in_amount', '9000.00')
            ->assertJsonPath('data.paid_amount', '3000.00')
            ->assertJsonPath('data.trade_in_payout', 0)
            ->assertJsonCount(3, 'data.trade_ins');

        $sale = Sale::firstOrFail();
        $this->assertSame(3, TradeIn::where('sale_id', $sale->id)->count());

        foreach (['354032840000223' => 2000, '354032840000314' => 4000] as $imei => $value) {
            $this->assertDatabaseHas('product_units', [
                'imei_1' => $imei,
                'status' => 'available',
                'cost_price' => $value,
            ]);
        }
        $this->assertDatabaseHas('product_units', [
            'serial_number' => 'IPADSN0001',
            'status' => 'available',
            'cost_price' => 3000,
        ]);

        $accounting = app(AccountingService::class);
        $balances = collect($accounting->computeAccountBalances())->keyBy('code');
        $this->assertEquals(3000.0, (float) $balances['1001']['balance']);
        // inventory: +9,000 trade-ins, -9,000 cost of the sold unit
        $this->assertEquals(0.0, (float) $balances['1201']['balance']);
        $this->assertEquals(12000.0, (float) $balances['4001']['balance']);
        $this->assertEquals(9000.0, (float) $balances['5001']['balance']);
        $this->assertTrue($accounting->getBalanceSheet(now()->toDateString())['is_balanced']);
    }

    public function test_downgrade_with_multiple_trade_in_units_pays_difference_from_cash(): void
    {
        $res = $this->postJson('/api/admin/pos/checkout', $this->checkoutPayload([
            $this->tradeIn(['agreed_value' => 15000, 'imei_1' => '354032840000223']),
            $this->tradeIn(['agreed_value' => 10000, 'imei_1' => '354032840000314']),
        ]))->assertStatus(201);

        // trade-ins 25,000 > sale 12,000 => store pays 13,000
        $res->assertJsonPath('data.trade_in_amount', '25000.00')
            ->assertJsonPath('data.paid_amount', '0.00')
            ->assertJsonPath('data.trade_in_payout', 13000);

        $accounting = app(AccountingService::class);
        $balances = collect($accounting->computeAccountBalances())->keyBy('code');
        $this->assertEquals(-13000.0, (float) $balances['1001']['balance']);
        $this->assertEquals(16000.0, (float) $balances['1201']['balance']);
        $this->assertTrue($accounting->getBalanceSheet(now()->toDateString())['is_balanced']);

        $this->getJson('/api/admin/sales')
            ->assertStatus(200)
            ->assertJsonPath('summary.total_trade_in_payout', 13000);
    }

    public function test_many_trade_in_units_are_accepted_without_an_upper_limit(): void
    {
        $tradeIns = [];
        for ($i = 1; $i <= 12; $i++) {
            $tradeIns[] = $this->tradeIn([
                'agreed_value' => 500,
                'serial_number' => 'BULK'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            ]);
        }

        $this->postJson('/api/admin/pos/checkout', $this->checkoutPayload($tradeIns))
            ->assertStatus(201)
            ->assertJsonPath('data.trade_in_amount', '6000.00')
            ->assertJsonPath('data.paid_amount', '6000.00')
            ->assertJsonCount(12, 'data.trade_ins');

        $this->assertSame(12, TradeIn::count());
        $this->assertTrue(app(AccountingService::class)->getBalanceSheet(now()->toDateString())['is_balanced']);
    }

    public function test_duplicate_identifier_between_trade_in_units_rolls_back_the_whole_checkout(): void
    {
        $unitsBefore = ProductUnit::count();

        $this->postJson('/api/admin/pos/checkout', $this->checkoutPayload([
            $this->tradeIn(['imei_1' => '354032840000223']),
            $this->tradeIn(['imei_1' => '354032840000223']),
        ]))->assertStatus(422);

        $this->postJson('/api/admin/pos/checkout', $this->checkoutPayload([
            $this->tradeIn(['serial_number' => 'DUPSN0001']),
            $this->tradeIn(['serial_number' => ' dupsn0001 ']),
        ]))->assertStatus(422);

        $this->assertSame(0, Sale::count());
        $this->assertSame(0, TradeIn::count());
        $this->assertSame($unitsBefore, ProductUnit::count());
        $this->assertSame('available', $this->soldUnit->fresh()->status);
    }

    public function test_one_trade_in_without_identifier_rejects_the_whole_checkout(): void
    {
        $this->postJson('/api/admin/pos/checkout', $this->checkoutPayload([
            $this->tradeIn(['imei_1' => '354032840000223']),
            $this->tradeIn([]),
        ]))->assertStatus(422);

        $this->assertSame(0, Sale::count());
        $this->assertSame(0, TradeIn::count());
    }

    public function test_installment_is_rejected_when_combined_trade_in_exceeds_total(): void
    {
        $customer = Customer::create(['name' => 'Budi Cicilan', 'phone' => '0988000222']);

        // each trade-in is below the 12,000 sale, but together they exceed it
        $this->postJson('/api/admin/pos/checkout', $this->checkoutPayload([
            $this->tradeIn(['agreed_value' => 7000, 'imei_1' => '354032840000223']),
            $this->tradeIn(['agreed_value' => 7000, 'imei_1' => '354032840000314']),
        ], [
            'payment_type' => 'installment',
            'customer_id' => $customer->id,
            'installment' => ['dp_amount' => 0, 'tenor_months' => 3, 'admin_fee' => 0],
        ]))->assertStatus(422);

        $this->assertSame(0, Sale::count());
        $this->assertSame(0, TradeIn::count());
    }
}
