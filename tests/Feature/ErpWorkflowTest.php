<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeviceSeries;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\TacDevice;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ErpWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function actAsAdmin(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_imei_lookup_tac_and_luhn_validation(): void
    {
        $this->actAsAdmin();

        TacDevice::create([
            'tac' => '35403284',
            'brand_name' => 'Apple',
            'model_name' => 'A3106',
            'marketing_name' => 'iPhone 15 Pro Max',
        ]);

        // Valid Luhn IMEI with TAC 35403284
        // 35403284000001 -> check digit calculation:
        // digits: 3,5,4,0,3,2,8,4,0,0,0,0,0,1
        // odd idx (1-based even): 5*2=10(1), 0*2=0, 2*2=4, 4*2=8, 0, 0, 1*2=2 -> sum = 3+1+4+0+3+4+8+8+0+0+0+0+0+2 = 33 -> check = 7
        $validImei = '354032840000017';

        $res = $this->postJson('/api/admin/imei/lookup', [
            'imei' => $validImei,
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.is_valid_luhn', true)
            ->assertJsonPath('data.tac', '35403284')
            ->assertJsonPath('data.source', 'local_tac')
            ->assertJsonPath('data.suggested.brand_name', 'Apple')
            ->assertJsonPath('data.suggested.model_name', 'iPhone 15 Pro Max');

        // Invalid Luhn
        $badRes = $this->postJson('/api/admin/imei/lookup', [
            'imei' => '354032840000018',
        ]);
        $badRes->assertStatus(200)->assertJsonPath('data.is_valid_luhn', false);
    }

    public function test_end_to_end_erp_procurement_pos_tradein_installment_and_balanced_accounting(): void
    {
        $this->actAsAdmin();
        app(AccountingService::class)->ensureSystemAccounts();

        $cat = Category::create(['name' => 'Handphone', 'slug' => 'handphone', 'is_active' => true, 'order' => 1]);
        $brand = Brand::create(['name' => 'Apple', 'slug' => 'apple', 'is_active' => true, 'order' => 1]);
        $series = DeviceSeries::create([
            'brand_id' => $brand->id,
            'category_id' => $cat->id,
            'name' => 'iPhone 15 Pro',
            'slug' => 'iphone-15-pro',
            'is_active' => true,
            'order' => 1,
        ]);

        $product = Product::create([
            'category_id' => $cat->id,
            'brand_id' => $brand->id,
            'device_series_id' => $series->id,
            'name' => 'iPhone 15 Pro 256GB',
            'price' => 28000,
            'condition' => 'used',
            'is_serialized' => true,
            'stock' => 0,
            'branch' => 'room330',
            'is_active' => true,
        ]);

        $series13 = DeviceSeries::create([
            'brand_id' => $brand->id,
            'category_id' => $cat->id,
            'name' => 'iPhone 13',
            'slug' => 'iphone-13',
            'is_active' => true,
            'order' => 2,
        ]);

        $tradeInModel = Product::create([
            'category_id' => $cat->id,
            'brand_id' => $brand->id,
            'device_series_id' => $series13->id,
            'name' => 'iPhone 13 128GB',
            'price' => 12000,
            'condition' => 'used',
            'is_serialized' => true,
            'stock' => 0,
            'branch' => 'room330',
            'is_active' => true,
        ]);

        $supplier = Supplier::create(['name' => 'Taichung Gadget Wholesale']);
        $customer = Customer::create(['name' => 'Budi Santoso', 'phone' => '0912345678']);

        // 1. Capital injection 100,000 TWD into Kas Room 330 (1001)
        $kas330 = app(AccountingService::class)->accountByCode('1001');
        $rentExpenseAcc = app(AccountingService::class)->accountByCode('6001');

        $this->postJson('/api/admin/capital-movements', [
            'type' => 'injection',
            'account_id' => $kas330->id,
            'amount' => 100000,
            'movement_date' => '2026-11-30',
            'notes' => 'Modal Awal',
        ])->assertStatus(201);

        // 2. Purchase 1 unit (20,000 TWD, paid 15,000, debt 5,000)
        $purchaseRes = $this->postJson('/api/admin/purchases', [
            'source_type' => 'supplier',
            'supplier_id' => $supplier->id,
            'branch' => 'room330',
            'purchase_date' => '2026-11-30',
            'account_id' => $kas330->id,
            'paid_amount' => 15000,
            'items' => [
                [
                    'product_id' => $product->id,
                    'units' => [
                        [
                            'imei_1' => '355496790000011',
                            'imei_2' => '355496790000029',
                            'storage' => '256GB',
                            'color' => 'Natural Titanium',
                            'condition' => 'used',
                            'battery_health' => 92,
                            'cosmetic_grade' => 'Like New',
                            'cost_price' => 20000,
                        ],
                    ],
                ],
            ],
        ])->assertStatus(201);

        $unitId = $purchaseRes->json('data.items.0.units.0.id');
        $this->assertEquals(1, $product->fresh()->stock);

        // Verify duplicate check catches IMEI 2 as well
        $this->postJson('/api/admin/imei/lookup', ['imei' => '355496790000029'])
            ->assertStatus(200)
            ->assertJsonPath('data.duplicate_active', true);

        // 3. Add repair cost 1,000 TWD to unit (HPP becomes 21,000)
        $this->postJson("/api/admin/units/{$unitId}/repairs", [
            'repair_date' => '2026-11-30',
            'cost' => 1000,
            'account_id' => $kas330->id,
            'description' => 'Ganti baterai baru',
        ])->assertStatus(201);

        // 4. Verify public catalog filters & security (cost_price and imei_1 must NOT leak publicly)
        $this->getJson('/api/catalog-filters?category=handphone&brand=apple')
            ->assertStatus(200)
            ->assertJsonPath('series.0.slug', 'iphone-15-pro');

        $publicRes = $this->getJson('/api/products?brand=apple&series=iphone-15-pro')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $publicProduct = $publicRes->json('data.0');
        $this->assertArrayNotHasKey('cost_price', $publicProduct);
        $this->assertArrayNotHasKey('imei_1', $publicProduct['available_units'][0]);

        // 5. POS Checkout with Trade-In (8,000) + Discount (1,000) + Direct Store Installment (DP 9,000, Admin Fee 500)
        // Subtotal 28,000 - Discount 1,000 = Total Net 27,000
        // Trade-in 8,000 -> Net after trade-in 19,000
        // DP 9,000 -> Financed 10,000 + Admin Fee 500 = Receivable 10,500
        $saleRes = $this->postJson('/api/admin/pos/checkout', [
            'branch' => 'room330',
            'customer_id' => $customer->id,
            'sale_date' => '2026-11-30',
            'discount_amount' => 1000,
            'payment_type' => 'installment',
            'payment_method' => 'cash',
            'account_id' => $kas330->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_unit_id' => $unitId,
                    'unit_price' => 28000,
                    'warranty_days' => 30,
                ],
            ],
            'trade_ins' => [
                [
                    'product_id' => $tradeInModel->id,
                    'agreed_value' => 8000,
                    'imei_1' => '353907100000019',
                    'storage' => '128GB',
                    'color' => 'Midnight',
                ],
            ],
            'installment' => [
                'dp_amount' => 9000,
                'tenor_months' => 3,
                'admin_fee' => 500,
            ],
        ])->assertStatus(201);

        $planId = $saleRes->json('data.installment_plan.id');
        $this->assertEquals(0, $product->fresh()->stock);
        $this->assertEquals(1, $tradeInModel->fresh()->stock);

        // 6. Receive 1st installment payment (3,500 TWD)
        $this->postJson("/api/admin/installments/{$planId}/pay", [
            'amount' => 3500,
            'payment_date' => '2026-11-30',
            'account_id' => $kas330->id,
        ])->assertStatus(200);

        // 7. Record operational expense (Rent 4,000 TWD)
        $this->postJson('/api/admin/expenses', [
            'branch' => 'room330',
            'account_id' => $kas330->id,
            'expense_account_id' => $rentExpenseAcc->id,
            'amount' => 4000,
            'expense_date' => '2026-11-30',
            'description' => 'Sewa Room 330',
        ])->assertStatus(201);

        // 8. Verify every single journal entry is strictly balanced (Debit == Credit)
        foreach (JournalEntry::with('lines')->get() as $entry) {
            $debit = round($entry->lines->sum('debit'), 2);
            $credit = round($entry->lines->sum('credit'), 2);
            $this->assertEquals($debit, $credit, "Journal {$entry->entry_number} is unbalanced.");
        }

        // 9. Verify Profit & Loss
        // Revenue = 28,000 + 500 - 1,000 = 27,500; COGS = 21,000; Gross Profit = 6,500; Expense = 4,000; Net Profit = 2,500
        $pnl = $this->getJson('/api/admin/reports/profit-loss?start_date=2026-11-01&end_date=2026-11-30')
            ->assertStatus(200)
            ->json('data');

        $this->assertEquals(27500, $pnl['revenue']['net_revenue']);
        $this->assertEquals(21000, $pnl['cogs']);
        $this->assertEquals(6500, $pnl['gross_profit']);
        $this->assertEquals(2500, $pnl['net_profit']);

        // 10. Verify Balance Sheet is strictly balanced (Assets == Liabilities + Equity)
        // Cash = 100,000 - 15,000 - 1,000 + 9,000 + 3,500 - 4,000 = 92,500
        // Receivable = 10,500 - 3,500 = 7,000
        // Inventory = 8,000 (trade-in unit)
        // Total Assets = 92,500 + 7,000 + 8,000 = 107,500
        // Liabilities = 5,000 (supplier debt)
        // Equity = 100,000 (capital) + 2,500 (net profit) = 102,500
        // L + E = 107,500
        $bs = $this->getJson('/api/admin/reports/balance-sheet?as_of_date=2026-11-30')
            ->assertStatus(200)
            ->json('data');

        $this->assertTrue($bs['is_balanced']);
        $this->assertEquals(107500, $bs['assets']['total']);
        $this->assertEquals(5000, $bs['liabilities']['total']);
        $this->assertEquals(102500, $bs['equity']['total']);
    }

    public function test_serialized_product_condition_and_price_resolve_from_units(): void
    {
        $this->actAsAdmin();
        $cat = Category::create(['name' => 'Handphone', 'slug' => 'handphone', 'is_active' => true, 'order' => 1]);

        $productRes = $this->postJson('/api/admin/products', [
            'category_id' => $cat->id,
            'name' => 'iPhone 16 Pro',
            'price' => 0,
            'is_serialized' => true,
            'is_active' => true,
        ])->assertStatus(201);

        $productId = $productRes->json('data.id');

        $this->postJson('/api/admin/units', [
            'product_id' => $productId,
            'imei_1' => '358471220000011',
            'condition' => 'new',
            'cost_price' => 30000,
            'selling_price' => 34000,
            'branch' => 'room330',
        ])->assertStatus(201);

        $this->postJson('/api/admin/units', [
            'product_id' => $productId,
            'imei_1' => '358471220000029',
            'condition' => 'used',
            'cost_price' => 23000,
            'selling_price' => 26500,
            'branch' => 'room281',
        ])->assertStatus(201);

        // Both ?condition=new and ?condition=used should match this product
        $this->getJson('/api/products?condition=new')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->getJson('/api/products?condition=used')->assertStatus(200)->assertJsonCount(1, 'data');

        $res = $this->getJson('/api/products')->assertStatus(200);
        $res->assertJsonPath('data.0.condition_summary', 'both');
        $res->assertJsonPath('data.0.has_price_range', true);
        $res->assertJsonPath('data.0.price', '26500.00');
    }

    public function test_unified_one_step_store_with_unit_creates_product_unit_and_balanced_opening_capital(): void
    {
        $this->actAsAdmin();
        $cat = Category::create(['name' => 'Handphone', 'slug' => 'handphone', 'is_active' => true, 'order' => 1]);
        $brand = Brand::create(['name' => 'Apple', 'slug' => 'apple', 'is_active' => true, 'order' => 1]);
        $series = DeviceSeries::create([
            'brand_id' => $brand->id,
            'category_id' => $cat->id,
            'name' => 'iPhone 15 Series',
            'slug' => 'iphone-15-series',
            'is_active' => true,
            'order' => 1,
        ]);

        $res = $this->postJson('/api/admin/products/with-unit', [
            'category_id' => $cat->id,
            'brand_id' => $brand->id,
            'device_series_id' => $series->id,
            'name' => 'iPhone 15 Pro Max 256GB Natural Titanium',
            'price' => 27000,
            'is_serialized' => true,
            'is_active' => true,
            'record_as_opening_capital' => true,
            'unit' => [
                'imei_1' => '357336095149305',
                'imei_2' => '357336095027246',
                'storage' => '256GB',
                'color' => 'Natural Titanium',
                'condition' => 'used',
                'battery_health' => 91,
                'cost_price' => 22000,
                'selling_price' => 27000,
                'branch' => 'room330',
            ],
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.stock', 1)
            ->assertJsonPath('data.stock_room330', 1);

        $bs = $this->getJson('/api/admin/reports/balance-sheet?as_of_date=' . now()->toDateString())
            ->assertStatus(200)
            ->json('data');

        $this->assertTrue($bs['is_balanced']);
        $this->assertEquals(22000, $bs['assets']['total']);
        $this->assertEquals(22000, $bs['equity']['paid_in_capital']);
    }

    public function test_purchase_opening_stock_creates_units_and_balanced_capital_without_cutting_cash(): void
    {
        $this->actAsAdmin();
        $cat = Category::create(['name' => 'Handphone', 'slug' => 'handphone', 'is_active' => true, 'order' => 1]);
        $brand = Brand::create(['name' => 'Apple', 'slug' => 'apple', 'is_active' => true, 'order' => 1]);
        $series = DeviceSeries::create([
            'brand_id' => $brand->id,
            'category_id' => $cat->id,
            'name' => 'iPhone X Series',
            'slug' => 'iphone-x-series',
            'is_active' => true,
            'order' => 1,
        ]);

        $product = Product::create([
            'category_id' => $cat->id,
            'brand_id' => $brand->id,
            'device_series_id' => $series->id,
            'name' => 'iPhone XR 128GB Coral',
            'slug' => 'iphone-xr-128gb-coral',
            'price' => 3500,
            'condition' => 'used',
            'branch' => 'room330',
            'is_serialized' => true,
            'is_active' => true,
            'stock' => 0,
            'stock_room330' => 0,
            'stock_room281' => 0,
        ]);

        $res = $this->postJson('/api/admin/purchases', [
            'source_type' => 'opening_stock',
            'branch' => 'room330',
            'purchase_date' => now()->toDateString(),
            'notes' => 'Stok awal etalase Room 330',
            'items' => [
                [
                    'product_id' => $product->id,
                    'units' => [
                        [
                            'imei_1' => '357336095149305',
                            'imei_2' => '357336095027246',
                            'storage' => '128GB',
                            'color' => 'Coral',
                            'condition' => 'used',
                            'battery_health' => 88,
                            'cost_price' => 1500,
                            'selling_price' => 3500,
                        ],
                    ],
                ],
            ],
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.source_type', 'opening_stock')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.paid_amount', '0.00')
            ->assertJsonPath('data.remaining_debt', '0.00');

        $product->refresh();
        $this->assertEquals(1, $product->stock);
        $this->assertEquals(1, $product->stock_room330);
        $this->assertEquals(0, $product->stock_room281);

        $bs = $this->getJson('/api/admin/reports/balance-sheet?as_of_date=' . now()->toDateString())
            ->assertStatus(200)
            ->json('data');

        $this->assertTrue($bs['is_balanced']);
        $assetsByCode = collect($bs['assets']['accounts'])->keyBy('code');
        $this->assertEquals(1500, $assetsByCode['1201']['balance'] ?? 0);
        $this->assertEquals(0, collect($bs['assets']['accounts'])->filter(fn ($a) => str_starts_with($a['code'], '11'))->sum('balance'));
        $this->assertEquals(1500, $bs['assets']['total']);
        $this->assertEquals(0, $bs['liabilities']['total']);
        $this->assertEquals(1500, $bs['equity']['paid_in_capital']);
    }

    public function test_unit_images_upload_public_fallback_and_delete(): void
    {
        Storage::fake('public');
        $this->actAsAdmin();

        $cat = Category::create(['name' => 'Handphone', 'slug' => 'handphone', 'is_active' => true, 'order' => 1]);
        $brand = Brand::create(['name' => 'Apple', 'slug' => 'apple', 'is_active' => true, 'order' => 1]);
        $product = Product::create([
            'category_id' => $cat->id,
            'brand_id' => $brand->id,
            'name' => 'iPhone 15 Pro',
            'slug' => 'iphone-15-pro',
            'price' => 25000,
            'condition' => 'used',
            'branch' => 'room330',
            'is_serialized' => true,
            'is_active' => true,
            'stock' => 0,
            'stock_room330' => 0,
            'stock_room281' => 0,
        ]);

        $purchaseRes = $this->postJson('/api/admin/purchases', [
            'source_type' => 'opening_stock',
            'branch' => 'room330',
            'purchase_date' => now()->toDateString(),
            'items' => [
                [
                    'product_id' => $product->id,
                    'units' => [
                        [
                            'imei_1' => '357336095149305',
                            'color' => 'Blue Titanium',
                            'condition' => 'used',
                            'cost_price' => 20000,
                            'selling_price' => 25000,
                        ],
                        [
                            'imei_1' => '357336095027246',
                            'color' => 'Natural Titanium',
                            'condition' => 'used',
                            'cost_price' => 21000,
                            'selling_price' => 26000,
                        ],
                    ],
                ],
            ],
        ])->assertStatus(201);

        $unit1Id = $purchaseRes->json('data.items.0.units.0.id');
        $unit2Id = $purchaseRes->json('data.items.0.units.1.id');

        $upload1 = $this->post('/api/admin/units/' . $unit1Id . '/images', [
            'images' => [UploadedFile::fake()->image('unit1.jpg', 300, 300)],
        ])->assertStatus(201);

        $img1Id = $upload1->json('data.0.id');
        Storage::disk('public')->assertExists($upload1->json('data.0.image_path'));

        $this->post('/api/admin/units/' . $unit2Id . '/images', [
            'images' => [UploadedFile::fake()->image('unit2.png', 300, 300)],
        ])->assertStatus(201);

        // Admin product endpoint keeps catalog-level images empty while unit endpoint carries per-unit photos
        $this->getJson('/api/admin/products')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.0.images')
            ->assertJsonCount(1, 'data.0.available_units.0.images')
            ->assertJsonCount(1, 'data.0.available_units.1.images');

        // Public product detail exposes per-unit images AND falls back top-level cover images from available units
        $this->getJson('/api/products/iphone-15-pro')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data.images')
            ->assertJsonCount(1, 'data.available_units.0.images')
            ->assertJsonCount(1, 'data.available_units.1.images');

        // Admin units endpoint filtered by product_id returns each unit's images with URLs
        $this->getJson('/api/admin/units?product_id=' . $product->id)
            ->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonCount(1, 'data.0.images')
            ->assertJsonCount(1, 'data.1.images');

        // Deleting unit 1 image removes both record and stored file
        $this->deleteJson("/api/admin/units/{$unit1Id}/images/{$img1Id}")
            ->assertStatus(200);

        Storage::disk('public')->assertMissing($upload1->json('data.0.image_path'));

        $this->getJson('/api/products/iphone-15-pro')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.images');

        // Uploading a catalog cover photo prioritizes catalog cover while keeping unit images intact
        $coverRes = $this->post("/api/admin/products/{$product->id}/images", [
            'images' => [UploadedFile::fake()->image('cover.jpg', 400, 400)],
        ])->assertStatus(200);

        $this->getJson('/api/products/iphone-15-pro')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.images')
            ->assertJsonPath('data.images.0.id', $coverRes->json('data.0.id'))
            ->assertJsonPath('data.images.0.product_unit_id', null)
            ->assertJsonCount(1, 'data.available_units.1.images');
    }

    public function test_backend_prevents_duplicate_drawer_and_double_sale_checkout(): void
    {
        $this->actAsAdmin();

        $openRes = $this->postJson('/api/admin/cash-drawers/open', ['branch' => 'room330'])
            ->assertStatus(201);
        $drawerId = $openRes->json('data.id');

        // Duplicate open drawer for same branch is blocked
        $this->postJson('/api/admin/cash-drawers/open', ['branch' => 'room330'])
            ->assertStatus(422);

        // Close drawer once succeeds, closing twice is blocked
        $this->postJson("/api/admin/cash-drawers/{$drawerId}/close", ['actual_cash' => 0])
            ->assertStatus(200);
        $this->postJson("/api/admin/cash-drawers/{$drawerId}/close", ['actual_cash' => 0])
            ->assertStatus(422);

        // Selling the exact same serialized IMEI unit twice is blocked
        $cat = Category::create(['name' => 'Handphone', 'slug' => 'handphone', 'is_active' => true, 'order' => 1]);
        $product = Product::create([
            'category_id' => $cat->id,
            'name' => 'iPhone 14',
            'slug' => 'iphone-14',
            'price' => 18000,
            'condition' => 'used',
            'branch' => 'room330',
            'is_serialized' => true,
            'is_active' => true,
        ]);
        $unitRes = $this->postJson('/api/admin/units', [
            'product_id' => $product->id,
            'imei_1' => '357336095149305',
            'condition' => 'used',
            'cost_price' => 14000,
            'selling_price' => 18000,
            'branch' => 'room330',
        ])->assertStatus(201);
        $unitId = $unitRes->json('data.id');

        $payload = [
            'branch' => 'room330',
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'product_unit_id' => $unitId, 'qty' => 1, 'unit_price' => 18000]],
        ];

        $this->postJson('/api/admin/pos/checkout', $payload)->assertStatus(201);
        $this->postJson('/api/admin/pos/checkout', $payload)->assertStatus(422);
    }

    public function test_deleting_catalog_product_cascades_unsold_units_and_blocks_sold_products(): void
    {
        Storage::fake('public');
        $this->actAsAdmin();

        $cat = Category::create(['name' => 'Handphone', 'slug' => 'handphone', 'is_active' => true, 'order' => 1]);
        $prodA = Product::create([
            'category_id' => $cat->id,
            'name' => 'iPhone 13 Mini',
            'slug' => 'iphone-13-mini',
            'price' => 12000,
            'condition' => 'used',
            'branch' => 'room330',
            'is_serialized' => true,
            'is_active' => true,
        ]);

        $unitRes = $this->postJson('/api/admin/units', [
            'product_id' => $prodA->id,
            'imei_1' => '357336095149305',
            'condition' => 'used',
            'cost_price' => 9000,
            'selling_price' => 12000,
            'branch' => 'room330',
        ])->assertStatus(201);
        $unitAId = $unitRes->json('data.id');

        $imgRes = $this->post("/api/admin/units/{$unitAId}/images", [
            'images' => [UploadedFile::fake()->image('mini.jpg', 300, 300)],
        ])->assertStatus(201);
        Storage::disk('public')->assertExists($imgRes->json('data.0.image_path'));

        // Deleting catalog product also removes its unsold units and frees the IMEI + unit images
        $this->deleteJson("/api/admin/products/{$prodA->id}")->assertStatus(200);

        $this->getJson('/api/admin/units?status=all')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        Storage::disk('public')->assertMissing($imgRes->json('data.0.image_path'));

        // Re-creating a product & using the same IMEI now succeeds cleanly
        $prodB = Product::create([
            'category_id' => $cat->id,
            'name' => 'iPhone 13 Mini Baru',
            'slug' => 'iphone-13-mini-baru',
            'price' => 13000,
            'condition' => 'used',
            'branch' => 'room330',
            'is_serialized' => true,
            'is_active' => true,
        ]);
        $unitBRes = $this->postJson('/api/admin/units', [
            'product_id' => $prodB->id,
            'imei_1' => '357336095149305',
            'condition' => 'used',
            'cost_price' => 9500,
            'selling_price' => 13000,
            'branch' => 'room330',
        ])->assertStatus(201);

        // Once sold, deleting the catalog product is blocked (422) to protect historical sales records
        $this->postJson('/api/admin/pos/checkout', [
            'branch' => 'room330',
            'payment_type' => 'full',
            'payment_method' => 'cash',
            'items' => [[
                'product_id' => $prodB->id,
                'product_unit_id' => $unitBRes->json('data.id'),
                'qty' => 1,
                'unit_price' => 13000,
            ]],
        ])->assertStatus(201);

        $this->deleteJson("/api/admin/products/{$prodB->id}")->assertStatus(422);
    }

    public function test_date_fields_serialize_as_ymd_without_midnight_utc_suffix(): void
    {
        $this->actAsAdmin();
        $this->postJson('/api/admin/cash-drawers/open', ['branch' => 'room330'])->assertStatus(201);

        $cat = Category::create(['name' => 'Aksesoris', 'slug' => 'aksesoris', 'is_active' => true, 'order' => 1]);
        $acc = Product::create([
            'category_id' => $cat->id,
            'name' => 'Kabel Data USB-C',
            'slug' => 'kabel-data-usb-c',
            'price' => 300,
            'condition' => 'new',
            'branch' => 'room330',
            'is_serialized' => false,
            'is_active' => true,
        ]);

        $purchaseRes = $this->postJson('/api/admin/purchases', [
            'source_type' => 'opening_stock',
            'branch' => 'room330',
            'purchase_date' => '2026-11-30',
            'due_date' => '2026-12-30',
            'items' => [['product_id' => $acc->id, 'qty' => 2, 'unit_cost' => 150]],
        ])->assertStatus(201);

        $purchaseRes
            ->assertJsonPath('data.purchase_date', '2026-11-30')
            ->assertJsonPath('data.due_date', '2026-12-30');
    }

    public function test_customer_photo_with_arc_upload_replace_and_remove(): void
    {
        $this->actAsAdmin();
        Storage::fake('public');

        // 1. Create customer with ARC selfie photo
        $createRes = $this->post('/api/admin/customers', [
            'name' => 'Siti ARC',
            'phone' => '0912345678',
            'whatsapp' => '0912345678',
            'id_number' => 'FA12345678',
            'address' => 'Taichung',
            'photo' => UploadedFile::fake()->image('selfie-arc.jpg', 800, 600),
        ], ['Accept' => 'application/json']);

        $createRes->assertStatus(201);
        $customerId = $createRes->json('data.id');
        $firstPath = $createRes->json('data.photo_path');
        $this->assertNotEmpty($firstPath);
        $this->assertNotEmpty($createRes->json('data.photo_url'));
        Storage::disk('public')->assertExists($firstPath);

        // 2. Replace customer photo via POST + _method=PUT
        $replaceRes = $this->post("/api/admin/customers/{$customerId}", [
            '_method' => 'PUT',
            'name' => 'Siti ARC Updated',
            'photo' => UploadedFile::fake()->image('selfie-arc-2.png', 900, 700),
        ], ['Accept' => 'application/json']);

        $replaceRes->assertStatus(200);
        $secondPath = $replaceRes->json('data.photo_path');
        $this->assertNotEquals($firstPath, $secondPath);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);

        // 3. Remove customer photo explicitly
        $removeRes = $this->post("/api/admin/customers/{$customerId}", [
            '_method' => 'PUT',
            'remove_photo' => '1',
        ], ['Accept' => 'application/json']);

        $removeRes->assertStatus(200)
            ->assertJsonPath('data.photo_path', null)
            ->assertJsonPath('data.photo_url', null);
        Storage::disk('public')->assertMissing($secondPath);
    }
}
