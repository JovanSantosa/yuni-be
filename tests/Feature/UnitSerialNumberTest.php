<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UnitSerialNumberTest extends TestCase
{
    use RefreshDatabase;

    private Product $ipad;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create());

        $category = Category::create(['name' => 'Tablet', 'slug' => 'tablet', 'is_active' => true]);
        $brand = Brand::create(['name' => 'Apple', 'slug' => 'apple', 'is_active' => true]);
        $this->ipad = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'iPad 10th Gen WiFi 64GB',
            'slug' => 'ipad-10th-gen-wifi-64gb',
            'price' => 12000,
            'cost_price' => 0,
            'condition' => 'used',
            'branch' => 'room330',
            'is_serialized' => true,
            'is_active' => true,
        ]);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'product_id' => $this->ipad->id,
            'condition' => 'used',
            'cost_price' => 8000,
            'branch' => 'room330',
        ], $override);
    }

    public function test_ipad_without_imei_can_be_saved_with_alphanumeric_serial_number(): void
    {
        $this->postJson('/api/admin/units', $this->payload(['serial_number' => ' dmpx k2abc1 ']))
            ->assertStatus(201)
            ->assertJsonPath('data.serial_number', 'DMPXK2ABC1')
            ->assertJsonPath('data.imei_1', null);

        $this->assertDatabaseHas('product_units', ['serial_number' => 'DMPXK2ABC1', 'imei_1' => null]);
    }

    public function test_unit_requires_imei_or_serial_number(): void
    {
        $this->postJson('/api/admin/units', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['imei_1']);

        $this->assertSame(0, ProductUnit::count());
    }

    public function test_letters_in_imei_field_are_kept_as_serial_number_not_stripped(): void
    {
        $this->postJson('/api/admin/units', $this->payload(['imei_1' => 'F9FXK2ABC1']))
            ->assertStatus(201)
            ->assertJsonPath('data.serial_number', 'F9FXK2ABC1')
            ->assertJsonPath('data.imei_1', null);
    }

    public function test_letters_in_imei_2_or_conflicting_serial_are_rejected(): void
    {
        $this->postJson('/api/admin/units', $this->payload(['imei_1' => '354032840000116', 'imei_2' => 'ABC123']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['imei_2']);

        $this->postJson('/api/admin/units', $this->payload(['imei_1' => 'F9FXK2ABC1', 'serial_number' => 'OTHER99999']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['imei_1']);
    }

    public function test_duplicate_active_serial_number_is_rejected_case_insensitively(): void
    {
        $this->postJson('/api/admin/units', $this->payload(['serial_number' => 'DMPXK2ABC1']))->assertStatus(201);

        $this->postJson('/api/admin/units', $this->payload(['serial_number' => 'dmpxk2abc1']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['serial_number']);

        // Once the first unit is sold, the serial number is no longer "active" and may be re-registered (e.g. buyback).
        ProductUnit::where('serial_number', 'DMPXK2ABC1')->update(['status' => 'sold']);
        $this->postJson('/api/admin/units', $this->payload(['serial_number' => 'DMPXK2ABC1']))->assertStatus(201);
    }

    public function test_update_checks_duplicates_and_keeps_legacy_units_without_identifier_editable(): void
    {
        $a = ProductUnit::create($this->unitRow(['serial_number' => 'AAA111AAA1']));
        $b = ProductUnit::create($this->unitRow(['serial_number' => 'BBB222BBB2']));
        $legacy = ProductUnit::create($this->unitRow([]));

        // Same SN as another active unit -> rejected
        $this->putJson("/api/admin/units/{$b->id}", ['serial_number' => 'aaa111aaa1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['serial_number']);

        // Clearing the last identifier of a unit that had one -> rejected
        $this->putJson("/api/admin/units/{$a->id}", ['imei_1' => null, 'serial_number' => null])
            ->assertStatus(422);

        // Saving own unchanged SN while editing price works (self is ignored)
        $this->putJson("/api/admin/units/{$a->id}", ['serial_number' => 'AAA111AAA1', 'selling_price' => 9000])
            ->assertOk();

        // Legacy unit with neither IMEI nor SN stays editable
        $this->putJson("/api/admin/units/{$legacy->id}", ['imei_1' => null, 'serial_number' => null, 'selling_price' => 9500])
            ->assertOk();
    }

    public function test_pos_trade_in_keeps_serial_number_and_requires_an_identifier(): void
    {
        $accounting = app(AccountingService::class);
        $accounting->ensureSystemAccounts();
        $cashAcc = Account::where('code', '1001')->firstOrFail();

        $sold = ProductUnit::create($this->unitRow(['imei_1' => '354032840000116', 'selling_price' => 12000]));

        $checkout = fn (array $tradeIn) => $this->postJson('/api/admin/pos/checkout', [
            'branch' => 'room330',
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'items' => [[
                'product_id' => $this->ipad->id,
                'product_unit_id' => $sold->id,
                'qty' => 1,
                'unit_price' => 12000,
            ]],
            'trade_ins' => [array_merge([
                'product_id' => $this->ipad->id,
                'agreed_value' => 3000,
            ], $tradeIn)],
        ]);

        $checkout([])->assertStatus(422);
        $this->assertSame('available', $sold->fresh()->status);

        $checkout(['serial_number' => 'ipad5trade01'])->assertStatus(201);

        $this->assertDatabaseHas('product_units', ['serial_number' => 'IPAD5TRADE01', 'status' => 'available', 'cost_price' => 3000]);
    }

    private function unitRow(array $extra): array
    {
        return array_merge([
            'product_id' => $this->ipad->id,
            'condition' => 'used',
            'cost_price' => 8000,
            'selling_price' => 12000,
            'branch' => 'room330',
            'status' => 'available',
            'warranty_days' => 30,
        ], $extra);
    }
}
