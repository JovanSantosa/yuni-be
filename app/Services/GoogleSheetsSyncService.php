<?php

namespace App\Services;

use App\Models\CapitalMovement;
use App\Models\CashDrawer;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\InstallmentPayment;
use App\Models\InstallmentPlan;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\ServiceOrder;
use App\Models\ServicePayment;
use App\Models\Setting;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\TradeIn;
use App\Models\UnitRepair;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class GoogleSheetsSyncService
{
    public function __construct(
        private readonly GoogleSheetsClient $client,
        private readonly AccountingService $accounting,
        private readonly SpreadsheetImageHelper $imageHelper,
    ) {}

    public function getSpreadsheetId(): string
    {
        $fromSetting = (string) (Setting::get('google_sheets_spreadsheet_id', '') ?? '');
        if ($fromSetting !== '') {
            return GoogleSheetsClient::extractSpreadsheetId($fromSetting);
        }

        return GoogleSheetsClient::extractSpreadsheetId((string) (config('services.google_sheets.spreadsheet_id') ?? ''));
    }

    public function isAutoSyncEnabled(): bool
    {
        $val = Setting::get('google_sheets_auto_sync', '0');

        return in_array((string) $val, ['1', 'true', 'yes'], true);
    }

    public function isConfigured(): bool
    {
        return $this->getSpreadsheetId() !== '' && $this->client->hasCredentials();
    }

    /**
     * Test connectivity & permissions to the configured Google Spreadsheet.
     *
     * @return array{spreadsheet_id: string, title: string, service_account_email: string|null, existing_tabs: array<int, string>}
     */
    public function testConnection(?string $overrideSpreadsheetId = null): array
    {
        $spreadsheetId = $overrideSpreadsheetId
            ? GoogleSheetsClient::extractSpreadsheetId($overrideSpreadsheetId)
            : $this->getSpreadsheetId();

        if ($spreadsheetId === '') {
            throw new \RuntimeException('Spreadsheet ID / link Google Spreadsheet belum diisi.');
        }

        $meta = $this->client->getSpreadsheetMetadata($spreadsheetId);

        return [
            'spreadsheet_id' => $spreadsheetId,
            'title' => $meta['title'],
            'service_account_email' => $this->client->getServiceAccountEmail(),
            'existing_tabs' => array_keys($meta['sheets']),
        ];
    }

    /**
     * Synchronize all ERP datasets into the target Google Spreadsheet.
     *
     * @return array{title: string, sheets_synced: int, total_rows: int, synced_at: string}
     */
    public function syncAll(): array
    {
        $spreadsheetId = $this->getSpreadsheetId();
        if ($spreadsheetId === '') {
            throw new \RuntimeException('Spreadsheet ID belum dikonfigurasi.');
        }

        $lock = Cache::lock('google_sheets_full_sync_lock', 90);
        if (! $lock->get()) {
            throw new \RuntimeException('Sinkronisasi sedang berjalan di proses lain, silakan tunggu beberapa detik.');
        }

        try {
            $dataset = $this->buildStructuredDataset();
            $result = $this->client->syncSheets(
                $spreadsheetId,
                $dataset['sheets'],
                $dataset['image_columns']
            );
            $syncedAt = now('Asia/Taipei')->format('Y-m-d H:i:s');

            Setting::set('google_sheets_last_synced_at', $syncedAt);
            Setting::set('google_sheets_last_error', '');
            Setting::set('google_sheets_last_summary', json_encode([
                'title' => $result['title'],
                'sheets_synced' => $result['sheets_synced'],
                'total_rows' => $result['total_rows'],
            ], JSON_UNESCAPED_UNICODE));

            return array_merge($result, ['synced_at' => $syncedAt]);
        } catch (Throwable $e) {
            Setting::set('google_sheets_last_error', $e->getMessage());
            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * Schedule an asynchronous after-response sync when auto-sync is enabled.
     * Never throws or slows down POS / admin API responses on transient Google network issues.
     */
    public function dispatchAutoSyncIfEnabled(): void
    {
        if (! $this->isAutoSyncEnabled() || ! $this->isConfigured()) {
            return;
        }

        dispatch(function () {
            try {
                app(self::class)->syncAll();
            } catch (Throwable $e) {
                Log::warning('Google Sheets auto-sync failed: ' . $e->getMessage());
            }
        })->afterResponse();
    }

    /**
     * Build complete 22-tab dataset payload covering every ERP domain in full detail,
     * including =IMAGE() formula columns and raw local paths for Excel physical embedding.
     *
     * @return array{
     *   sheets: array<string, array<int, array<int, string|int|float|bool|null>>>,
     *   image_columns: array<string, array{col_index: int, formulas: array<int, string>}>,
     *   image_paths: array<string, array{col_index: int, paths: array<int, string|null>}>
     * }
     */
    public function buildStructuredDataset(): array
    {
        $products = $this->buildProductCatalogRows();
        $units = $this->buildUnitRows();
        $installments = $this->buildInstallmentPlanRows();
        $customers = $this->buildCustomerRows();

        $sheets = [
            '00_Ringkasan' => $this->buildSummaryRows(),
            '01_Produk_Etalase' => $products['rows'],
            '02_Unit_IMEI' => $units['rows'],
            '03_Penjualan' => $this->buildSaleHeaderRows(),
            '04_Penjualan_Item' => $this->buildSaleItemRows(),
            '05_TradeIn' => $this->buildTradeInRows(),
            '06_Retur_Garansi' => $this->buildSaleReturnRows(),
            '07_Cicilan_Kontrak' => $installments['rows'],
            '08_Cicilan_Bayar' => $this->buildInstallmentPaymentRows(),
            '09_Pembelian_PO' => $this->buildPurchaseHeaderRows(),
            '10_Pembelian_Item' => $this->buildPurchaseItemRows(),
            '11_Pembayaran_Hutang' => $this->buildPurchasePaymentRows(),
            '12_Mutasi_Cabang' => $this->buildStockTransferRows(),
            '13_Servis_Unit' => $this->buildUnitRepairRows(),
            '14_Pelanggan' => $customers['rows'],
            '15_Supplier' => $this->buildSupplierRows(),
            '16_Saldo_Akun_COA' => $this->buildAccountBalanceRows(),
            '17_Beban_dan_Modal' => $this->buildExpenseAndCapitalRows(),
            '18_Laci_Kas' => $this->buildCashDrawerRows(),
            '19_Jurnal_Umum' => $this->buildJournalLineRows(),
            '20_Servis_Pelanggan' => $this->buildServiceOrderRows(),
            '21_Servis_Bayar' => $this->buildServicePaymentRows(),
        ];

        $imageColumns = [
            '01_Produk_Etalase' => ['col_index' => 16, 'formulas' => $products['formulas']],
            '02_Unit_IMEI' => ['col_index' => 29, 'formulas' => $units['formulas']],
            '07_Cicilan_Kontrak' => ['col_index' => 5, 'formulas' => $installments['formulas']],
            '14_Pelanggan' => ['col_index' => 5, 'formulas' => $customers['formulas']],
        ];

        $imagePaths = [
            '01_Produk_Etalase' => ['col_index' => 16, 'paths' => $products['paths']],
            '02_Unit_IMEI' => ['col_index' => 29, 'paths' => $units['paths']],
            '07_Cicilan_Kontrak' => ['col_index' => 5, 'paths' => $installments['paths']],
            '14_Pelanggan' => ['col_index' => 5, 'paths' => $customers['paths']],
        ];

        return [
            'sheets' => $sheets,
            'image_columns' => $imageColumns,
            'image_paths' => $imagePaths,
        ];
    }

    /**
     * Backwards-compatible scalar sheet map accessor.
     *
     * @return array<string, array<int, array<int, string|int|float|bool|null>>>
     */
    public function buildAllSheetsPayload(): array
    {
        return $this->buildStructuredDataset()['sheets'];
    }

    private function buildSummaryRows(): array
    {
        $now = now('Asia/Taipei');
        $today = $now->toDateString();
        $monthStart = $now->copy()->startOfMonth()->toDateString();

        $balanceSheet = $this->accounting->getBalanceSheet($today);
        $pnlMonth = $this->accounting->getProfitAndLoss($monthStart, $today);

        $avail330 = ProductUnit::where('branch', 'room330')->where('status', 'available')->count();
        $avail281 = ProductUnit::where('branch', 'room281')->where('status', 'available')->count();
        $availCostValue = (float) ProductUnit::where('status', 'available')
            ->selectRaw('COALESCE(SUM(cost_price + repair_cost), 0) as total')
            ->value('total');

        $activeReceivable = (float) InstallmentPlan::whereIn('status', ['active', 'overdue'])->sum('remaining_balance');
        $unpaidDebt = (float) Purchase::whereIn('payment_status', ['unpaid', 'partial'])->sum('remaining_debt');

        return [
            ['Metrik ERP Yuni Counter', 'Nilai', 'Keterangan / Periode'],
            ['Terakhir Diperbarui', $now->format('Y-m-d H:i:s'), 'Zona Waktu Asia/Taipei'],
            ['Total Aset (Neraca)', (float) $balanceSheet['assets']['total'], "Per {$today}"],
            ['Total Kewajiban / Hutang', (float) $balanceSheet['liabilities']['total'], "Per {$today}"],
            ['Total Ekuitas', (float) $balanceSheet['equity']['total'], "Per {$today}"],
            ['Status Neraca', $balanceSheet['is_balanced'] ? 'SEIMBANG (BALANCED)' : 'TIDAK SEIMBANG', 'Aktiva vs Kewajiban + Ekuitas'],
            ['Omset Penjualan (Bulan Ini)', (float) $pnlMonth['revenue']['sales'], "{$monthStart} s/d {$today}"],
            ['Pendapatan Admin/Bunga Cicilan', (float) $pnlMonth['revenue']['installment_fees'], "{$monthStart} s/d {$today}"],
            ['Pendapatan Jasa Servis HP (Bulan Ini)', (float) ($pnlMonth['revenue']['service_revenue'] ?? 0), "{$monthStart} s/d {$today}"],
            ['Diskon & Retur Penjualan', (float) $pnlMonth['revenue']['discounts_and_returns'], "{$monthStart} s/d {$today}"],
            ['Omset Bersih (Bulan Ini)', (float) $pnlMonth['revenue']['net_revenue'], "{$monthStart} s/d {$today}"],
            ['HPP / Modal Terjual (Bulan Ini)', (float) $pnlMonth['cogs'], "{$monthStart} s/d {$today}"],
            ['Laba Kotor (Bulan Ini)', (float) $pnlMonth['gross_profit'], "{$monthStart} s/d {$today}"],
            ['Total Beban Operasional', (float) $pnlMonth['total_expenses'], "{$monthStart} s/d {$today}"],
            ['Laba Bersih (Bulan Ini)', (float) $pnlMonth['net_profit'], "{$monthStart} s/d {$today}"],
            ['Unit IMEI Tersedia (Room 330)', $avail330, 'Status available'],
            ['Unit IMEI Tersedia (Room 281)', $avail281, 'Status available'],
            ['Total Unit IMEI Tersedia', $avail330 + $avail281, 'Gabungan 2 cabang'],
            ['Nilai Modal Persediaan Unit Siap Jual', round($availCostValue, 2), 'cost_price + repair_cost'],
            ['Piutang Cicilan Pelanggan Aktif', round($activeReceivable, 2), 'Status active / overdue'],
            ['Hutang Pembelian Supplier Belum Lunas', round($unpaidDebt, 2), 'Status unpaid / partial'],
        ];
    }

    private function buildProductCatalogRows(): array
    {
        $rows = [[
            'ID Produk', 'Nama Produk', 'Slug', 'Kategori', 'Brand', 'Seri Device',
            'Tipe Pelacakan', 'Kondisi', 'Harga Tampil (NT$)', 'Harga Modal Default (NT$)',
            'Stok Room 330', 'Stok Room 281', 'Total Stok', 'Aktif', 'Unggulan', 'Jumlah Foto',
            'Foto Utama (Preview)', 'Link Foto Utama',
        ]];
        $formulas = [];
        $paths = [];

        Product::with(['category', 'brand', 'deviceSeries', 'images'])
            ->orderBy('id')
            ->chunk(200, function ($products) use (&$rows, &$formulas, &$paths) {
                foreach ($products as $p) {
                    $firstImg = $p->images->first();
                    $meta = $this->resolvePhotoCellMeta($firstImg?->image_path, (string) ($firstImg?->url ?? ''));
                    $formulas[] = $meta['formula'];
                    $paths[] = $meta['path'];

                    $rows[] = [
                        (int) $p->id,
                        (string) $p->name,
                        (string) $p->slug,
                        (string) ($p->category?->name ?? ''),
                        (string) ($p->brand?->name ?? ''),
                        (string) ($p->deviceSeries?->name ?? ''),
                        $p->is_serialized ? 'Per-IMEI (Serialized)' : 'Aksesoris (Qty)',
                        (string) $p->condition,
                        (float) $p->price,
                        (float) ($p->cost_price ?? 0),
                        (int) ($p->stock_room330 ?? 0),
                        (int) ($p->stock_room281 ?? 0),
                        (int) ($p->stock ?? 0),
                        $p->is_active ? 'Ya' : 'Tidak',
                        $p->is_featured ? 'Ya' : 'Tidak',
                        $p->images->count(),
                        '',
                        $meta['url'],
                    ];
                }
            });

        return ['rows' => $rows, 'formulas' => $formulas, 'paths' => $paths];
    }

    private function buildUnitRows(): array
    {
        $rows = [[
            'ID Unit', 'Produk', 'Brand', 'Seri', 'IMEI 1', 'IMEI 2', 'Serial Number', 'TAC',
            'Storage', 'RAM', 'Warna', 'Region Code', 'Kondisi', 'Battery Health (%)',
            'Grade Fisik', 'Kelengkapan', 'Status iCloud', 'Catatan Kondisi',
            'Harga Beli (NT$)', 'Biaya Servis (NT$)', 'Total HPP (NT$)', 'Harga Jual Unit (NT$)',
            'Cabang', 'Status', 'Garansi (Hari)', 'Tanggal Terjual', 'Garansi s/d',
            'No. PO Asal', 'Sumber PO', 'Foto Unit (Preview)', 'Link Foto Unit',
        ]];
        $formulas = [];
        $paths = [];

        ProductUnit::with([
            'product' => fn ($q) => $q->withTrashed()->with(['brand', 'deviceSeries']),
            'purchaseItem.purchase',
            'images',
        ])
            ->orderByDesc('id')
            ->chunk(200, function ($units) use (&$rows, &$formulas, &$paths) {
                foreach ($units as $u) {
                    $cost = (float) $u->cost_price;
                    $repair = (float) $u->repair_cost;
                    $firstImg = $u->images->first();
                    $meta = $this->resolvePhotoCellMeta($firstImg?->image_path, (string) ($firstImg?->url ?? ''));
                    $formulas[] = $meta['formula'];
                    $paths[] = $meta['path'];

                    $rows[] = [
                        (int) $u->id,
                        (string) ($u->product?->name ?? ''),
                        (string) ($u->product?->brand?->name ?? ''),
                        (string) ($u->product?->deviceSeries?->name ?? ''),
                        (string) ($u->imei_1 ?? ''),
                        (string) ($u->imei_2 ?? ''),
                        (string) ($u->serial_number ?? ''),
                        (string) ($u->tac ?? ''),
                        (string) ($u->storage ?? ''),
                        (string) ($u->ram ?? ''),
                        (string) ($u->color ?? ''),
                        (string) ($u->region_code ?? ''),
                        (string) $u->condition,
                        $u->battery_health !== null ? (int) $u->battery_health : '',
                        (string) ($u->cosmetic_grade ?? ''),
                        (string) ($u->completeness ?? ''),
                        (string) ($u->icloud_status ?? ''),
                        (string) ($u->condition_notes ?? ''),
                        $cost,
                        $repair,
                        round($cost + $repair, 2),
                        $u->selling_price !== null ? (float) $u->selling_price : '',
                        (string) $u->branch,
                        (string) $u->status,
                        (int) $u->warranty_days,
                        $this->fmtDateTime($u->sold_at),
                        $this->fmtDate($u->warranty_until),
                        (string) ($u->purchaseItem?->purchase?->invoice_number ?? ''),
                        (string) ($u->purchaseItem?->purchase?->source_type ?? ''),
                        '',
                        $meta['url'],
                    ];
                }
            });

        return ['rows' => $rows, 'formulas' => $formulas, 'paths' => $paths];
    }

    private function buildSaleHeaderRows(): array
    {
        $rows = [[
            'ID Sale', 'No. Invoice', 'Tanggal & Jam', 'Cabang', 'Pelanggan', 'HP / WA Pelanggan',
            'Subtotal (NT$)', 'Diskon (NT$)', 'Potongan Trade-In (NT$)', 'Total Penjualan (NT$)',
            'Tagihan Bersih (NT$)', 'Dibayar Sekarang (NT$)', 'Selisih Dibayar Toko / Downgrade (NT$)',
            'Skema Pembayaran', 'Metode Bayar', 'Akun Kas Penerima/Sumber', 'Total HPP / COGS (NT$)',
            'Laba Kotor (NT$)', 'Status', 'Catatan',
        ]];

        Sale::with(['customer' => fn ($q) => $q->withTrashed(), 'account'])
            ->orderByDesc('sale_date')
            ->orderByDesc('id')
            ->chunk(200, function ($sales) use (&$rows) {
                foreach ($sales as $s) {
                    $netPayable = round(max(0, (float) $s->total_amount - (float) $s->trade_in_amount), 2);
                    $payout = round(max(0, (float) $s->trade_in_amount - (float) $s->total_amount), 2);
                    $rows[] = [
                        (int) $s->id,
                        (string) $s->invoice_number,
                        $this->fmtDateTime($s->sale_date),
                        (string) $s->branch,
                        (string) ($s->customer?->name ?? 'Umum / Walk-in'),
                        (string) ($s->customer?->whatsapp ?? $s->customer?->phone ?? ''),
                        (float) $s->subtotal,
                        (float) $s->discount_amount,
                        (float) $s->trade_in_amount,
                        (float) $s->total_amount,
                        $netPayable,
                        (float) $s->paid_amount,
                        $payout,
                        (string) $s->payment_type,
                        (string) $s->payment_method,
                        (string) ($s->account?->name ?? ''),
                        (float) $s->total_cogs,
                        (float) $s->gross_profit,
                        (string) $s->status,
                        (string) ($s->notes ?? ''),
                    ];
                }
            });

        return $rows;
    }

    private function buildSaleItemRows(): array
    {
        $rows = [[
            'ID Item', 'No. Invoice', 'Tanggal & Jam', 'Cabang', 'Pelanggan',
            'Produk', 'ID Unit', 'IMEI 1', 'IMEI 2', 'Serial Number', 'Spesifikasi Unit',
            'Qty', 'Harga Satuan (NT$)', 'HPP Satuan (NT$)', 'Subtotal (NT$)',
            'Garansi (Hari)', 'Garansi s/d', 'Status Invoice',
        ]];

        SaleItem::with([
            'sale.customer' => fn ($q) => $q->withTrashed(),
            'product' => fn ($q) => $q->withTrashed(),
            'productUnit' => fn ($q) => $q->withTrashed(),
        ])
            ->orderByDesc('id')
            ->chunk(200, function ($items) use (&$rows) {
                foreach ($items as $it) {
                    $u = $it->productUnit;
                    $specs = $u ? implode(' / ', array_filter([$u->storage, $u->color, $u->cosmetic_grade])) : '';
                    $rows[] = [
                        (int) $it->id,
                        (string) ($it->sale?->invoice_number ?? ''),
                        $this->fmtDateTime($it->sale?->sale_date),
                        (string) ($it->sale?->branch ?? ''),
                        (string) ($it->sale?->customer?->name ?? 'Umum / Walk-in'),
                        (string) ($it->product?->name ?? ''),
                        $u ? (int) $u->id : '',
                        (string) ($u?->imei_1 ?? ''),
                        (string) ($u?->imei_2 ?? ''),
                        (string) ($u?->serial_number ?? ''),
                        $specs,
                        (int) $it->qty,
                        (float) $it->unit_price,
                        (float) $it->unit_cogs,
                        (float) $it->subtotal,
                        (int) $it->warranty_days,
                        $this->fmtDate($it->warranty_until),
                        (string) ($it->sale?->status ?? ''),
                    ];
                }
            });

        return $rows;
    }

    private function buildTradeInRows(): array
    {
        $rows = [[
            'ID Trade-In', 'No. Invoice Penjualan', 'Tanggal Transaksi', 'Cabang', 'Pelanggan',
            'Produk Trade-In', 'ID Unit Baru', 'IMEI 1', 'IMEI 2', 'Storage', 'Warna', 'Grade Fisik',
            'Nilai Disepakati (NT$)', 'Harga Jual Ulang (NT$)', 'Status Unit Saat Ini', 'Catatan',
        ]];

        TradeIn::with([
            'sale.customer' => fn ($q) => $q->withTrashed(),
            'productUnit' => fn ($q) => $q->withTrashed()->with(['product' => fn ($pq) => $pq->withTrashed()]),
        ])
            ->orderByDesc('id')
            ->chunk(200, function ($tradeIns) use (&$rows) {
                foreach ($tradeIns as $ti) {
                    $u = $ti->productUnit;
                    $rows[] = [
                        (int) $ti->id,
                        (string) ($ti->sale?->invoice_number ?? ''),
                        $this->fmtDateTime($ti->sale?->sale_date),
                        (string) ($ti->sale?->branch ?? ''),
                        (string) ($ti->sale?->customer?->name ?? 'Umum / Walk-in'),
                        (string) ($u?->product?->name ?? ''),
                        $u ? (int) $u->id : '',
                        (string) ($u?->imei_1 ?? ''),
                        (string) ($u?->imei_2 ?? ''),
                        (string) ($u?->storage ?? ''),
                        (string) ($u?->color ?? ''),
                        (string) ($u?->cosmetic_grade ?? ''),
                        (float) $ti->agreed_value,
                        $u?->selling_price !== null ? (float) $u->selling_price : '',
                        (string) ($u?->status ?? ''),
                        (string) ($ti->notes ?? ''),
                    ];
                }
            });

        return $rows;
    }

    private function buildSaleReturnRows(): array
    {
        $rows = [[
            'ID Retur', 'No. Invoice', 'Tanggal Retur', 'Jenis Retur', 'Produk Asal', 'IMEI Asal',
            'Unit Pengganti', 'IMEI Pengganti', 'Nominal Refund (NT$)', 'Akun Sumber Refund', 'Alasan Retur',
        ]];

        SaleReturn::with([
            'sale',
            'saleItem.product' => fn ($q) => $q->withTrashed(),
            'productUnit' => fn ($q) => $q->withTrashed(),
            'replacementUnit' => fn ($q) => $q->withTrashed()->with(['product' => fn ($pq) => $pq->withTrashed()]),
            'account',
        ])
            ->orderByDesc('id')
            ->chunk(200, function ($returns) use (&$rows) {
                foreach ($returns as $r) {
                    $rows[] = [
                        (int) $r->id,
                        (string) ($r->sale?->invoice_number ?? ''),
                        $this->fmtDateTime($r->returned_at),
                        (string) $r->return_type,
                        (string) ($r->saleItem?->product?->name ?? ''),
                        (string) ($r->productUnit?->imei_1 ?? $r->productUnit?->serial_number ?? ''),
                        (string) ($r->replacementUnit?->product?->name ?? ''),
                        (string) ($r->replacementUnit?->imei_1 ?? $r->replacementUnit?->serial_number ?? ''),
                        (float) $r->refund_amount,
                        (string) ($r->account?->name ?? ''),
                        (string) $r->reason,
                    ];
                }
            });

        return $rows;
    }

    private function buildInstallmentPlanRows(): array
    {
        $rows = [[
            'ID Plan', 'No. Invoice', 'Pelanggan', 'HP / WA', 'No. ARC / Paspor', 'Foto ARC (Preview)', 'Link Foto ARC',
            'Tanggal Mulai', 'Total Jual (NT$)', 'DP (NT$)', 'Pokok Cicilan (NT$)',
            'Biaya Admin/Bunga (NT$)', 'Total Piutang (NT$)', 'Tenor (Bln)', 'Angsuran/Bln (NT$)',
            'Sisa Piutang (NT$)', 'Jatuh Tempo Berikutnya', 'Status', 'Catatan',
        ]];
        $formulas = [];
        $paths = [];

        InstallmentPlan::with(['sale', 'customer' => fn ($q) => $q->withTrashed()])
            ->orderByDesc('id')
            ->chunk(200, function ($plans) use (&$rows, &$formulas, &$paths) {
                foreach ($plans as $plan) {
                    $cust = $plan->customer;
                    $meta = $this->resolvePhotoCellMeta($cust?->photo_path, (string) ($cust?->photo_url ?? ''));
                    $formulas[] = $meta['formula'];
                    $paths[] = $meta['path'];

                    $rows[] = [
                        (int) $plan->id,
                        (string) ($plan->sale?->invoice_number ?? ''),
                        (string) ($cust?->name ?? ''),
                        (string) ($cust?->whatsapp ?? $cust?->phone ?? ''),
                        (string) ($cust?->id_number ?? ''),
                        '',
                        $meta['url'],
                        $this->fmtDate($plan->start_date),
                        (float) $plan->total_sale_amount,
                        (float) $plan->dp_amount,
                        (float) $plan->financed_principal,
                        (float) $plan->admin_fee,
                        (float) $plan->total_receivable,
                        (int) $plan->tenor_months,
                        (float) $plan->monthly_amount,
                        (float) $plan->remaining_balance,
                        $this->fmtDate($plan->next_due_date),
                        (string) $plan->status,
                        (string) ($plan->notes ?? ''),
                    ];
                }
            });

        return ['rows' => $rows, 'formulas' => $formulas, 'paths' => $paths];
    }

    private function buildInstallmentPaymentRows(): array
    {
        $rows = [[
            'ID Bayar', 'ID Plan', 'No. Invoice', 'Pelanggan', 'HP / WA',
            'Angsuran Ke-#', 'Tanggal Bayar', 'Nominal Bayar (NT$)', 'Akun Penerima', 'Catatan',
        ]];

        InstallmentPayment::with([
            'plan.sale',
            'plan.customer' => fn ($q) => $q->withTrashed(),
            'account',
        ])
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->chunk(200, function ($payments) use (&$rows) {
                foreach ($payments as $pay) {
                    $cust = $pay->plan?->customer;
                    $rows[] = [
                        (int) $pay->id,
                        (int) $pay->installment_plan_id,
                        (string) ($pay->plan?->sale?->invoice_number ?? ''),
                        (string) ($cust?->name ?? ''),
                        (string) ($cust?->whatsapp ?? $cust?->phone ?? ''),
                        (int) $pay->installment_number,
                        $this->fmtDate($pay->payment_date),
                        (float) $pay->amount,
                        (string) ($pay->account?->name ?? ''),
                        (string) ($pay->notes ?? ''),
                    ];
                }
            });

        return $rows;
    }

    private function buildPurchaseHeaderRows(): array
    {
        $rows = [[
            'ID PO', 'No. PO', 'Tanggal Beli', 'Sumber Stok', 'Supplier / Penjual Buyback',
            'Cabang', 'Akun Kas', 'Total PO (NT$)', 'Sudah Dibayar (NT$)', 'Sisa Hutang (NT$)',
            'Status Pembayaran', 'Jatuh Tempo', 'Catatan',
        ]];

        Purchase::with([
            'supplier' => fn ($q) => $q->withTrashed(),
            'customer' => fn ($q) => $q->withTrashed(),
            'account',
        ])
            ->orderByDesc('purchase_date')
            ->orderByDesc('id')
            ->chunk(200, function ($purchases) use (&$rows) {
                foreach ($purchases as $po) {
                    $party = $po->supplier?->name ?? $po->customer?->name ?? 'Stok Awal / Umum';
                    $rows[] = [
                        (int) $po->id,
                        (string) $po->invoice_number,
                        $this->fmtDate($po->purchase_date),
                        (string) $po->source_type,
                        (string) $party,
                        (string) $po->branch,
                        (string) ($po->account?->name ?? ''),
                        (float) $po->total_amount,
                        (float) $po->paid_amount,
                        (float) $po->remaining_debt,
                        (string) $po->payment_status,
                        $this->fmtDate($po->due_date),
                        (string) ($po->notes ?? ''),
                    ];
                }
            });

        return $rows;
    }

    private function buildPurchaseItemRows(): array
    {
        $rows = [[
            'ID Item PO', 'No. PO', 'Tanggal Beli', 'Sumber', 'Cabang', 'Produk',
            'Qty', 'Harga Modal/Unit (NT$)', 'Subtotal (NT$)', 'Daftar IMEI 1 Masuk',
        ]];

        PurchaseItem::with([
            'purchase',
            'product' => fn ($q) => $q->withTrashed(),
            'units' => fn ($q) => $q->withTrashed(),
        ])
            ->orderByDesc('id')
            ->chunk(200, function ($items) use (&$rows) {
                foreach ($items as $it) {
                    $imeis = $it->units->map(fn ($u) => $u->imei_1 ?: $u->serial_number)->filter()->implode(', ');
                    $rows[] = [
                        (int) $it->id,
                        (string) ($it->purchase?->invoice_number ?? ''),
                        $this->fmtDate($it->purchase?->purchase_date),
                        (string) ($it->purchase?->source_type ?? ''),
                        (string) ($it->purchase?->branch ?? ''),
                        (string) ($it->product?->name ?? ''),
                        (int) $it->qty,
                        (float) $it->unit_cost,
                        (float) $it->subtotal,
                        $imeis,
                    ];
                }
            });

        return $rows;
    }

    private function buildPurchasePaymentRows(): array
    {
        $rows = [[
            'ID Bayar PO', 'No. PO', 'Supplier', 'Tanggal Bayar', 'Nominal Bayar (NT$)', 'Akun Kas', 'Catatan',
        ]];

        PurchasePayment::with([
            'purchase.supplier' => fn ($q) => $q->withTrashed(),
            'account',
        ])
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->chunk(200, function ($payments) use (&$rows) {
                foreach ($payments as $pay) {
                    $rows[] = [
                        (int) $pay->id,
                        (string) ($pay->purchase?->invoice_number ?? ''),
                        (string) ($pay->purchase?->supplier?->name ?? 'Umum'),
                        $this->fmtDate($pay->payment_date),
                        (float) $pay->amount,
                        (string) ($pay->account?->name ?? ''),
                        (string) ($pay->notes ?? ''),
                    ];
                }
            });

        return $rows;
    }

    private function buildStockTransferRows(): array
    {
        $rows = [[
            'ID Mutasi', 'Tanggal Transfer', 'Produk', 'IMEI 1 / SN', 'Qty', 'Dari Cabang', 'Ke Cabang', 'Catatan',
        ]];

        StockTransfer::with([
            'product' => fn ($q) => $q->withTrashed(),
            'productUnit' => fn ($q) => $q->withTrashed(),
        ])
            ->orderByDesc('transferred_at')
            ->orderByDesc('id')
            ->chunk(200, function ($transfers) use (&$rows) {
                foreach ($transfers as $t) {
                    $rows[] = [
                        (int) $t->id,
                        $this->fmtDateTime($t->transferred_at),
                        (string) ($t->product?->name ?? ''),
                        (string) ($t->productUnit?->imei_1 ?? $t->productUnit?->serial_number ?? '-'),
                        (int) $t->qty,
                        (string) $t->from_branch,
                        (string) $t->to_branch,
                        (string) ($t->notes ?? ''),
                    ];
                }
            });

        return $rows;
    }

    private function buildUnitRepairRows(): array
    {
        $rows = [[
            'ID Servis', 'Tanggal Servis', 'Produk', 'IMEI 1', 'Biaya Servis (NT$)', 'Akun Sumber Dana', 'Deskripsi Perbaikan',
        ]];

        UnitRepair::with([
            'productUnit' => fn ($q) => $q->withTrashed()->with(['product' => fn ($pq) => $pq->withTrashed()]),
            'account',
        ])
            ->orderByDesc('repair_date')
            ->orderByDesc('id')
            ->chunk(200, function ($repairs) use (&$rows) {
                foreach ($repairs as $rep) {
                    $rows[] = [
                        (int) $rep->id,
                        $this->fmtDate($rep->repair_date),
                        (string) ($rep->productUnit?->product?->name ?? ''),
                        (string) ($rep->productUnit?->imei_1 ?? $rep->productUnit?->serial_number ?? ''),
                        (float) $rep->cost,
                        (string) ($rep->account?->name ?? ''),
                        (string) $rep->description,
                    ];
                }
            });

        return $rows;
    }

    private function buildCustomerRows(): array
    {
        $rows = [[
            'ID Pelanggan', 'Nama', 'No. HP', 'WhatsApp', 'No. ARC / Paspor',
            'Foto + ARC (Preview)', 'Link Foto Bersama ARC',
            'Alamat', 'Total Transaksi Beli', 'Total Kontrak Cicilan', 'Catatan', 'Total Order Servis',
        ]];
        $formulas = [];
        $paths = [];

        Customer::withCount(['sales', 'installmentPlans', 'serviceOrders'])
            ->orderBy('name')
            ->chunk(200, function ($customers) use (&$rows, &$formulas, &$paths) {
                foreach ($customers as $c) {
                    $meta = $this->resolvePhotoCellMeta($c->photo_path, (string) ($c->photo_url ?? ''));
                    $formulas[] = $meta['formula'];
                    $paths[] = $meta['path'];

                    $rows[] = [
                        (int) $c->id,
                        (string) $c->name,
                        (string) ($c->phone ?? ''),
                        (string) ($c->whatsapp ?? ''),
                        (string) ($c->id_number ?? ''),
                        '',
                        $meta['url'],
                        (string) ($c->address ?? ''),
                        (int) ($c->sales_count ?? 0),
                        (int) ($c->installment_plans_count ?? 0),
                        (string) ($c->notes ?? ''),
                        (int) ($c->service_orders_count ?? 0),
                    ];
                }
            });

        return ['rows' => $rows, 'formulas' => $formulas, 'paths' => $paths];
    }

    private function buildSupplierRows(): array
    {
        $rows = [[
            'ID Supplier', 'Nama Supplier', 'Kontak', 'Alamat', 'Total PO Pembelian', 'Catatan',
        ]];

        Supplier::withCount('purchases')
            ->orderBy('name')
            ->chunk(200, function ($suppliers) use (&$rows) {
                foreach ($suppliers as $s) {
                    $rows[] = [
                        (int) $s->id,
                        (string) $s->name,
                        (string) ($s->phone ?? ''),
                        (string) ($s->address ?? ''),
                        (int) ($s->purchases_count ?? 0),
                        (string) ($s->notes ?? ''),
                    ];
                }
            });

        return $rows;
    }

    private function buildAccountBalanceRows(): array
    {
        $rows = [[
            'Kode Akun', 'Nama Akun', 'Tipe', 'Sub-Tipe', 'Cabang', 'Total Debit (NT$)', 'Total Kredit (NT$)', 'Saldo Akhir (NT$)',
        ]];

        foreach ($this->accounting->computeAccountBalances() as $acc) {
            $rows[] = [
                (string) $acc['code'],
                (string) $acc['name'],
                (string) $acc['type'],
                (string) ($acc['subtype'] ?? ''),
                (string) ($acc['branch'] ?? 'Umum'),
                (float) $acc['debit'],
                (float) $acc['credit'],
                (float) $acc['balance'],
            ];
        }

        return $rows;
    }

    private function buildExpenseAndCapitalRows(): array
    {
        $rows = [[
            'Jenis Mutasi', 'ID', 'Tanggal', 'Cabang', 'Akun Kas/Bank', 'Akun Beban / Keterangan Tipe', 'Nominal (NT$)', 'Catatan / Deskripsi',
        ]];

        Expense::with(['paymentAccount', 'expenseAccount'])
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->chunk(200, function ($expenses) use (&$rows) {
                foreach ($expenses as $exp) {
                    $rows[] = [
                        'BEBAN OPERASIONAL',
                        (int) $exp->id,
                        $this->fmtDate($exp->expense_date),
                        (string) $exp->branch,
                        (string) ($exp->paymentAccount?->name ?? ''),
                        (string) ($exp->expenseAccount?->name ?? ''),
                        (float) $exp->amount,
                        (string) $exp->description,
                    ];
                }
            });

        CapitalMovement::with('account')
            ->orderByDesc('movement_date')
            ->orderByDesc('id')
            ->chunk(200, function ($movements) use (&$rows) {
                foreach ($movements as $mov) {
                    $rows[] = [
                        $mov->type === 'injection' ? 'TAMBAH MODAL' : 'TARIK PRIVE',
                        (int) $mov->id,
                        $this->fmtDate($mov->movement_date),
                        'general',
                        (string) ($mov->account?->name ?? ''),
                        $mov->type === 'injection' ? 'Modal Disetor Owner' : 'Penarikan Prive Owner',
                        (float) $mov->amount,
                        (string) ($mov->notes ?? ''),
                    ];
                }
            });

        return $rows;
    }

    private function buildCashDrawerRows(): array
    {
        $rows = [[
            'ID Sesi', 'Cabang', 'Akun Kas', 'Waktu Buka', 'Waktu Tutup',
            'Kas Awal (NT$)', 'Kas Sistem / Expected (NT$)', 'Kas Fisik / Actual (NT$)', 'Selisih (NT$)', 'Status', 'Catatan',
        ]];

        CashDrawer::with('account')
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->chunk(200, function ($drawers) use (&$rows) {
                foreach ($drawers as $d) {
                    $rows[] = [
                        (int) $d->id,
                        (string) $d->branch,
                        (string) ($d->account?->name ?? ''),
                        $this->fmtDateTime($d->opened_at),
                        $this->fmtDateTime($d->closed_at),
                        (float) $d->opening_cash,
                        $d->expected_cash !== null ? (float) $d->expected_cash : '',
                        $d->actual_cash !== null ? (float) $d->actual_cash : '',
                        $d->discrepancy !== null ? (float) $d->discrepancy : '',
                        (string) $d->status,
                        (string) ($d->notes ?? ''),
                    ];
                }
            });

        return $rows;
    }

    private function buildJournalLineRows(): array
    {
        $rows = [[
            'No. Jurnal', 'Tanggal', 'Deskripsi Jurnal', 'Referensi Tipe', 'Referensi ID',
            'Kode Akun', 'Nama Akun', 'Debit (NT$)', 'Kredit (NT$)', 'Memo Baris',
        ]];

        JournalEntry::with('lines.account')
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->chunk(100, function ($entries) use (&$rows) {
                foreach ($entries as $entry) {
                    foreach ($entry->lines as $line) {
                        $rows[] = [
                            (string) $entry->entry_number,
                            $this->fmtDate($entry->entry_date),
                            (string) $entry->description,
                            (string) ($entry->reference_type ? class_basename($entry->reference_type) : ''),
                            $entry->reference_id !== null ? (int) $entry->reference_id : '',
                            (string) ($line->account?->code ?? ''),
                            (string) ($line->account?->name ?? ''),
                            (float) $line->debit,
                            (float) $line->credit,
                            (string) ($line->memo ?? ''),
                        ];
                    }
                }
            });

        return $rows;
    }

    private function buildServiceOrderRows(): array
    {
        $rows = [[
            'No. Servis', 'Tanggal Masuk', 'Cabang', 'Pelanggan', 'No. HP/WA',
            'Tipe Unit', 'IMEI / SN', 'Keterangan Servis', 'Status Pengerjaan',
            'Status Bayar', 'Modal Servis (NT$)', 'Akun Kas Modal',
            'Tagihan Jasa (NT$)', 'Sudah Dibayar (NT$)', 'Sisa Tagihan (NT$)',
            'Estimasi Laba (NT$)', 'Note Akun/PIN', 'Tgl Selesai', 'Tgl Diambil', 'Catatan',
        ]];

        ServiceOrder::with([
            'customer' => fn ($q) => $q->withTrashed(),
            'costAccount',
        ])
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->chunk(200, function ($orders) use (&$rows) {
                foreach ($orders as $o) {
                    $rows[] = [
                        (string) $o->service_number,
                        $this->fmtDateTime($o->received_at),
                        (string) $o->branch,
                        (string) ($o->customer?->name ?? '-'),
                        (string) ($o->customer?->phone ?? $o->customer?->whatsapp ?? ''),
                        (string) $o->device_type,
                        (string) ($o->imei_or_sn ?? ''),
                        (string) $o->service_description,
                        (string) $o->status,
                        (string) $o->payment_status,
                        (float) $o->service_cost,
                        (string) ($o->costAccount?->name ?? ''),
                        (float) $o->service_fee,
                        (float) $o->paid_amount,
                        (float) $o->remaining_balance,
                        (float) $o->estimated_profit,
                        $o->account_security_note ? 'Tersimpan di Sistem' : '-',
                        $this->fmtDateTime($o->completed_at),
                        $this->fmtDateTime($o->picked_up_at),
                        (string) ($o->notes ?? ''),
                    ];
                }
            });

        return $rows;
    }

    private function buildServicePaymentRows(): array
    {
        $rows = [[
            'ID Bayar', 'No. Servis', 'Pelanggan', 'Tipe Unit',
            'Tanggal Bayar', 'Nominal (NT$)', 'Metode', 'Akun Kas/Bank', 'Catatan',
        ]];

        ServicePayment::with([
            'serviceOrder' => fn ($q) => $q->withTrashed()->with(['customer' => fn ($cq) => $cq->withTrashed()]),
            'account',
        ])
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->chunk(200, function ($payments) use (&$rows) {
                foreach ($payments as $p) {
                    $rows[] = [
                        (int) $p->id,
                        (string) ($p->serviceOrder?->service_number ?? ''),
                        (string) ($p->serviceOrder?->customer?->name ?? '-'),
                        (string) ($p->serviceOrder?->device_type ?? ''),
                        $this->fmtDate($p->payment_date),
                        (float) $p->amount,
                        (string) $p->payment_method,
                        (string) ($p->account?->name ?? ''),
                        (string) ($p->notes ?? ''),
                    ];
                }
            });

        return $rows;
    }

    /**
     * @return array{formula: string, url: string, path: ?string}
     */
    private function resolvePhotoCellMeta(?string $relativeOrUrl, string $fallbackUrl): array
    {
        $source = $relativeOrUrl ?: $fallbackUrl;
        if (! $source) {
            return ['formula' => '', 'url' => '', 'path' => null];
        }

        $jpegUrl = $this->imageHelper->buildSignedJpegUrl($source);
        $formula = $jpegUrl !== '' ? '=IMAGE("' . str_replace('"', '""', $jpegUrl) . '")' : '';

        return [
            'formula' => $formula,
            'url' => $fallbackUrl !== '' ? $fallbackUrl : $jpegUrl,
            'path' => $relativeOrUrl,
        ];
    }

    private function fmtDate(mixed $val): string
    {
        if (! $val) {
            return '';
        }
        if ($val instanceof CarbonInterface) {
            return $val->format('Y-m-d');
        }

        return substr((string) $val, 0, 10);
    }

    private function fmtDateTime(mixed $val): string
    {
        if (! $val) {
            return '';
        }
        if ($val instanceof CarbonInterface) {
            return $val->format('Y-m-d H:i:s');
        }

        return (string) $val;
    }
}
