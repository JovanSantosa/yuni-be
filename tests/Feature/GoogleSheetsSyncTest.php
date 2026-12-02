<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeviceSeries;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GoogleSheetsSyncTest extends TestCase
{
    use RefreshDatabase;

    private function makeServiceAccountJson(): string
    {
        $options = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        $winSslConfig = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf';
        if (is_file($winSslConfig)) {
            $options['config'] = $winSslConfig;
        }

        $res = openssl_pkey_new($options);
        $privateKey = '';
        openssl_pkey_export($res, $privateKey, null, $options);

        return json_encode([
            'type' => 'service_account',
            'project_id' => 'yuni-counter-test',
            'private_key_id' => 'key-123',
            'private_key' => $privateKey,
            'client_email' => 'yuni-sheets-sync@yuni-counter-test.iam.gserviceaccount.com',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], JSON_THROW_ON_ERROR);
    }

    public function test_google_sheets_config_test_and_full_20_tab_sync(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Storage::fake('local');
        Storage::fake('public');

        // Reject invalid JSON file
        $badFile = UploadedFile::fake()->createWithContent('bad.json', '{"hello":"world"}');
        $this->post('/api/admin/google-sheets/config', [
            'credentials_file' => $badFile,
            'spreadsheet_id' => 'https://docs.google.com/spreadsheets/d/SHEET_ABC_123/edit',
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // Save valid Service Account JSON & full Spreadsheet URL
        $validFile = UploadedFile::fake()->createWithContent('sa.json', $this->makeServiceAccountJson());
        $saveRes = $this->post('/api/admin/google-sheets/config', [
            'credentials_file' => $validFile,
            'spreadsheet_id' => 'https://docs.google.com/spreadsheets/d/SHEET_ABC_123/edit#gid=0',
            'auto_sync' => '1',
        ], ['Accept' => 'application/json']);

        $saveRes->assertStatus(200)
            ->assertJsonPath('data.has_credentials', true)
            ->assertJsonPath('data.service_account_email', 'yuni-sheets-sync@yuni-counter-test.iam.gserviceaccount.com')
            ->assertJsonPath('data.spreadsheet_id', 'SHEET_ABC_123')
            ->assertJsonPath('data.auto_sync', true)
            ->assertJsonPath('data.is_configured', true);

        Storage::disk('local')->assertExists('google-service-account.json');

        // Seed ERP records so sync builds real rows across all tabs
        app(AccountingService::class)->ensureSystemAccounts();
        $cashAcc = Account::where('code', '1001')->firstOrFail();

        $cat = Category::create(['name' => 'Handphone', 'slug' => 'handphone', 'is_active' => true, 'order' => 1]);
        $brand = Brand::create(['name' => 'Apple', 'slug' => 'apple', 'is_active' => true, 'order' => 1]);
        $series = DeviceSeries::create([
            'brand_id' => $brand->id,
            'category_id' => $cat->id,
            'name' => 'iPhone 15',
            'slug' => 'iphone-15',
            'is_active' => true,
            'order' => 1,
        ]);
        $prod = Product::create([
            'category_id' => $cat->id,
            'brand_id' => $brand->id,
            'device_series_id' => $series->id,
            'name' => 'iPhone 15 128GB',
            'slug' => 'iphone-15-128gb',
            'price' => 24000,
            'cost_price' => 20000,
            'condition' => 'used',
            'branch' => 'room330',
            'is_serialized' => true,
            'is_active' => true,
        ]);

        $fakeArcImg = UploadedFile::fake()->image('arc.jpg', 400, 300);
        Storage::disk('public')->put(
            'customers/customer_test.webp',
            file_get_contents($fakeArcImg->getRealPath())
        );

        $supplier = Supplier::create(['name' => 'Supplier Taichung', 'phone' => '0988111222']);
        $customer = Customer::create([
            'name' => 'Budi Santoso',
            'phone' => '0912345678',
            'whatsapp' => '0912345678',
            'id_number' => 'FA99887766',
            'photo_path' => 'customers/customer_test.webp',
        ]);

        // Disable auto_sync temporarily while creating test fixtures so Http::fake isn't triggered prematurely
        $this->post('/api/admin/google-sheets/config', ['auto_sync' => '0'], ['Accept' => 'application/json'])->assertStatus(200);

        $this->postJson('/api/admin/cash-drawers/open', [
            'branch' => 'room330',
            'opening_cash' => 10000,
        ])->assertStatus(201);

        $poRes = $this->postJson('/api/admin/purchases', [
            'source_type' => 'supplier',
            'supplier_id' => $supplier->id,
            'branch' => 'room330',
            'purchase_date' => '2026-11-30',
            'paid_amount' => 20000,
            'account_id' => $cashAcc->id,
            'items' => [[
                'product_id' => $prod->id,
                'qty' => 1,
                'unit_cost' => 20000,
                'units' => [[
                    'imei_1' => '354032840000017',
                    'storage' => '128GB',
                    'color' => 'Black',
                    'cosmetic_grade' => 'Open Box',
                    'selling_price' => 24500,
                ]],
            ]],
        ])->assertStatus(201);

        $unitId = $poRes->json('data.items.0.units.0.id');

        $this->postJson('/api/admin/pos/checkout', [
            'branch' => 'room330',
            'customer_id' => $customer->id,
            'payment_type' => 'installment',
            'payment_method' => 'cash',
            'account_id' => $cashAcc->id,
            'items' => [[
                'product_id' => $prod->id,
                'product_unit_id' => $unitId,
                'qty' => 1,
                'unit_price' => 24500,
                'warranty_days' => 30,
            ]],
            'installment' => [
                'dp_amount' => 4500,
                'tenor_months' => 4,
                'admin_fee' => 500,
            ],
        ])->assertStatus(201);

        $this->postJson('/api/admin/services', [
            'branch' => 'room330',
            'customer_id' => $customer->id,
            'device_type' => 'iPhone 15 Pro',
            'imei_or_sn' => '354032840000099',
            'service_description' => 'Ganti Baterai Original',
            'account_security_note' => 'PIN: 1234',
            'service_cost' => 800,
            'cost_account_id' => $cashAcc->id,
            'service_fee' => 2200,
            'paid_amount' => 2200,
            'payment_method' => 'cash',
            'payment_account_id' => $cashAcc->id,
            'status' => 'completed',
        ])->assertStatus(201);

        $capturedRawBatch = null;
        $capturedFormulaBatch = null;

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fake-google-token',
                'expires_in' => 3600,
                'token_type' => 'Bearer',
            ], 200),
            'https://sheets.googleapis.com/v4/spreadsheets/SHEET_ABC_123?*' => Http::response([
                'properties' => ['title' => 'Yuni Counter ERP Master'],
                'sheets' => [
                    ['properties' => ['sheetId' => 0, 'title' => '00_Ringkasan']],
                ],
            ], 200),
            'https://sheets.googleapis.com/v4/spreadsheets/SHEET_ABC_123:batchUpdate' => Http::response(['replies' => []], 200),
            'https://sheets.googleapis.com/v4/spreadsheets/SHEET_ABC_123/values:batchClear' => Http::response([], 200),
            'https://sheets.googleapis.com/v4/spreadsheets/SHEET_ABC_123/values:batchUpdate' => function ($request) use (&$capturedRawBatch, &$capturedFormulaBatch) {
                $body = $request->data();
                if (($body['valueInputOption'] ?? '') === 'RAW') {
                    $capturedRawBatch = $body;
                } elseif (($body['valueInputOption'] ?? '') === 'USER_ENTERED') {
                    $capturedFormulaBatch = $body;
                }

                return Http::response(['totalUpdatedRows' => 100], 200);
            },
        ]);

        // Test Connection endpoint
        $this->postJson('/api/admin/google-sheets/test')
            ->assertStatus(200)
            ->assertJsonPath('data.title', 'Yuni Counter ERP Master');

        // Full Sync endpoint
        $syncRes = $this->postJson('/api/admin/google-sheets/sync');
        $syncRes->assertStatus(200)
            ->assertJsonPath('data.title', 'Yuni Counter ERP Master')
            ->assertJsonPath('data.sheets_synced', 22);

        $this->assertNotNull($capturedRawBatch);
        $this->assertSame('RAW', $capturedRawBatch['valueInputOption']);
        $this->assertCount(22, $capturedRawBatch['data']);

        $serviceSheet = collect($capturedRawBatch['data'])->firstWhere('range', "'20_Servis_Pelanggan'!A1");
        $this->assertNotNull($serviceSheet);
        $this->assertSame('iPhone 15 Pro', $serviceSheet['values'][1][5]);
        $this->assertSame('Tersimpan di Sistem', $serviceSheet['values'][1][16]);

        $servicePaySheet = collect($capturedRawBatch['data'])->firstWhere('range', "'21_Servis_Bayar'!A1");
        $this->assertNotNull($servicePaySheet);
        $this->assertEquals(2200.0, (float) $servicePaySheet['values'][1][5]);

        // Verify IMEI & ARC Customer link are present in RAW dataset
        $unitSheet = collect($capturedRawBatch['data'])->firstWhere('range', "'02_Unit_IMEI'!A1");
        $this->assertSame('354032840000017', $unitSheet['values'][1][4]);
        $this->assertSame('Open Box', $unitSheet['values'][1][14]);

        $customerSheet = collect($capturedRawBatch['data'])->firstWhere('range', "'14_Pelanggan'!A1");
        $this->assertSame('Budi Santoso', $customerSheet['values'][1][1]);
        $this->assertStringContainsString('customers/customer_test.webp', (string) $customerSheet['values'][1][6]);

        // Verify =IMAGE(...) formulas were dispatched via USER_ENTERED on photo columns (clean .jpg URL, locale-safe single arg)
        $this->assertNotNull($capturedFormulaBatch);
        $custFormulaRange = collect($capturedFormulaBatch['data'])->firstWhere('range', "'14_Pelanggan'!F2:F2");
        $this->assertNotNull($custFormulaRange);
        $formula = (string) $custFormulaRange['values'][0][0];
        $this->assertStringStartsWith('=IMAGE("', $formula);
        $this->assertStringEndsWith('/customers/customer_test.webp.jpg")', $formula);

        // Extract signed .jpg image URL from formula and test JPEG transcode route + tamper guard
        preg_match('/=IMAGE\("([^"]+)"\)/', $formula, $m);
        $signedPath = (string) parse_url($m[1], PHP_URL_PATH);
        $imgRes = $this->get($signedPath);
        $imgRes->assertStatus(200)
            ->assertHeader('Content-Type', 'image/jpeg');

        $this->get('/api/media/sheet-image/invalid/customers/customer_test.webp.jpg')
            ->assertStatus(403);
        $this->get('/api/media/sheet-image?path=customers/customer_test.webp&sig=invalid')
            ->assertStatus(403);

        // Test offline Excel (.xlsx) download with physical embedded customer ARC photo
        $excelRes = $this->get('/api/admin/google-sheets/export-excel');
        $excelRes->assertStatus(200);
        $tempXlsx = $excelRes->getFile()->getPathname();
        $workbook = \PhpOffice\PhpSpreadsheet\IOFactory::load($tempXlsx);
        $this->assertSame(22, $workbook->getSheetCount());
        $pelangganSheet = $workbook->getSheetByName('14_Pelanggan');
        $this->assertNotNull($pelangganSheet);
        $this->assertCount(1, $pelangganSheet->getDrawingCollection());
        $unitExcelSheet = $workbook->getSheetByName('02_Unit_IMEI');
        $this->assertSame('354032840000017', $unitExcelSheet->getCell('E2')->getValue());

        // Status endpoint reflects last sync metadata
        $this->getJson('/api/admin/google-sheets/status')
            ->assertStatus(200)
            ->assertJsonPath('data.last_summary.sheets_synced', 22)
            ->assertJsonPath('data.last_error', '');
    }
}
