<?php

namespace App\Observers;

use App\Models\Banner;
use App\Models\Brand;
use App\Models\CapitalMovement;
use App\Models\CashDrawer;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeviceSeries;
use App\Models\Expense;
use App\Models\Faq;
use App\Models\InstallmentPayment;
use App\Models\InstallmentPlan;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\ServiceOrder;
use App\Models\ServicePayment;
use App\Models\Setting;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\Testimonial;
use App\Models\UnitRepair;
use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Model;

class ActivityModelObserver
{
    /**
     * Models excluded from noisy timestamp/internal-only change tracking.
     */
    private const IGNORED_ATTRIBUTES = [
        'created_at',
        'updated_at',
        'deleted_at',
        'cost_journaled_amount',
    ];

    /**
     * System settings updated automatically by background syncs (logged separately).
     */
    private const IGNORED_SETTING_KEYS = [
        'google_sheets_last_synced_at',
        'google_sheets_last_error',
        'google_sheets_last_summary',
    ];

    /**
     * @var array<class-string<Model>, array{module: string, label: string, ref: string}>
     */
    public const OBSERVED_MODELS = [
        Sale::class => ['module' => 'sales', 'label' => 'Penjualan POS', 'ref' => 'invoice_number'],
        SaleReturn::class => ['module' => 'sales', 'label' => 'Retur Penjualan', 'ref' => 'id'],
        InstallmentPlan::class => ['module' => 'installments', 'label' => 'Kontrak Cicilan', 'ref' => 'id'],
        InstallmentPayment::class => ['module' => 'installments', 'label' => 'Pembayaran Cicilan', 'ref' => 'id'],
        ServiceOrder::class => ['module' => 'services', 'label' => 'Servis Unit HP', 'ref' => 'service_number'],
        ServicePayment::class => ['module' => 'services', 'label' => 'Pembayaran Servis', 'ref' => 'id'],
        Product::class => ['module' => 'inventory', 'label' => 'Produk Katalog', 'ref' => 'name'],
        ProductUnit::class => ['module' => 'inventory', 'label' => 'Unit IMEI', 'ref' => 'imei_1'],
        ProductImage::class => ['module' => 'inventory', 'label' => 'Foto Produk/Unit', 'ref' => 'image_path'],
        Purchase::class => ['module' => 'inventory', 'label' => 'Stok Masuk / PO', 'ref' => 'invoice_number'],
        PurchasePayment::class => ['module' => 'inventory', 'label' => 'Pembayaran Hutang PO', 'ref' => 'id'],
        StockTransfer::class => ['module' => 'inventory', 'label' => 'Transfer Cabang', 'ref' => 'id'],
        UnitRepair::class => ['module' => 'inventory', 'label' => 'Servis Unit Internal', 'ref' => 'description'],
        Category::class => ['module' => 'inventory', 'label' => 'Kategori', 'ref' => 'name'],
        Brand::class => ['module' => 'inventory', 'label' => 'Brand', 'ref' => 'name'],
        DeviceSeries::class => ['module' => 'inventory', 'label' => 'Seri Device', 'ref' => 'name'],
        Customer::class => ['module' => 'contacts', 'label' => 'Pelanggan', 'ref' => 'name'],
        Supplier::class => ['module' => 'contacts', 'label' => 'Supplier', 'ref' => 'name'],
        CashDrawer::class => ['module' => 'finance', 'label' => 'Laci Kas', 'ref' => 'branch'],
        Expense::class => ['module' => 'finance', 'label' => 'Beban Operasional', 'ref' => 'description'],
        CapitalMovement::class => ['module' => 'finance', 'label' => 'Mutasi Modal/Prive', 'ref' => 'type'],
        Banner::class => ['module' => 'system', 'label' => 'Banner', 'ref' => 'title'],
        Faq::class => ['module' => 'system', 'label' => 'FAQ', 'ref' => 'id'],
        Testimonial::class => ['module' => 'system', 'label' => 'Testimoni', 'ref' => 'name'],
        Setting::class => ['module' => 'system', 'label' => 'Pengaturan', 'ref' => 'key'],
    ];

    public function __construct(private ActivityLogger $logger) {}

    public function created(Model $model): void
    {
        if ($this->shouldIgnoreSetting($model)) {
            return;
        }

        $meta = self::OBSERVED_MODELS[get_class($model)] ?? null;
        if (! $meta) {
            return;
        }

        $ref = $this->resolveSubjectLabel($model, $meta['ref']);
        $action = 'created';
        $description = "Menambah {$meta['label']}" . ($ref ? " ({$ref})" : '');

        if ($model instanceof CashDrawer) {
            $action = 'drawer_opened';
            $description = "Membuka Laci Kas {$model->branch} (Kas awal: {$model->opening_cash})";
        } elseif ($model instanceof StockTransfer) {
            $action = 'transferred';
            $description = "Transfer stok dari {$model->from_branch} ke {$model->to_branch} (Qty: {$model->qty})";
        } elseif ($model instanceof ServicePayment) {
            $action = 'payment_recorded';
            $description = "Mencatat pembayaran servis sebesar {$model->amount} ({$model->payment_method})";
        } elseif ($model instanceof InstallmentPayment) {
            $action = 'payment_recorded';
            $description = "Mencatat angsuran cicilan ke-{$model->installment_number} sebesar {$model->amount}";
        } elseif ($model instanceof PurchasePayment) {
            $action = 'payment_recorded';
            $description = "Membayar hutang pembelian sebesar {$model->amount}";
        }

        $this->logger->log(
            module: $meta['module'],
            action: $action,
            description: $description,
            subject: $model,
            subjectLabel: $ref,
            branch: $this->resolveBranch($model),
            properties: ['new' => $this->extractSafeAttributes($model)],
        );
    }

    public function updated(Model $model): void
    {
        if ($this->shouldIgnoreSetting($model)) {
            return;
        }

        $meta = self::OBSERVED_MODELS[get_class($model)] ?? null;
        if (! $meta) {
            return;
        }

        $changes = $model->getChanges();
        $old = [];
        $new = [];

        foreach ($changes as $key => $newValue) {
            if (in_array($key, self::IGNORED_ATTRIBUTES, true)) {
                continue;
            }
            $old[$key] = $model->getOriginal($key);
            $new[$key] = $newValue;
        }

        if (empty($new)) {
            return;
        }

        // Skip internal initial-zero Sale calculation update inside PosSaleService::checkout
        if ($model instanceof Sale && (float) ($old['total_amount'] ?? -1) === 0.0 && isset($new['total_amount'])) {
            return;
        }

        $ref = $this->resolveSubjectLabel($model, $meta['ref']);
        $action = 'updated';
        $description = "Memperbarui {$meta['label']}" . ($ref ? " ({$ref})" : '');

        if ($model instanceof ServiceOrder && isset($new['status'])) {
            $action = 'status_changed';
            $description = "Mengubah status Servis {$ref}: {$old['status']} → {$new['status']}";
        } elseif ($model instanceof CashDrawer && ($new['status'] ?? null) === 'closed') {
            $action = 'drawer_closed';
            $description = "Menutup Laci Kas {$model->branch} (Fisik: {$model->actual_cash}, Selisih: {$model->discrepancy})";
        } elseif (
            $model instanceof Product
            && empty(array_diff(array_keys($new), ['stock', 'stock_room330', 'stock_room281']))
        ) {
            $action = 'stock_synced';
            $description = "Sinkronisasi stok {$ref} (Total: {$model->stock})";
        }

        $this->logger->log(
            module: $meta['module'],
            action: $action,
            description: $description,
            subject: $model,
            subjectLabel: $ref,
            branch: $this->resolveBranch($model),
            properties: ['old' => $old, 'new' => $new],
        );
    }

    public function deleted(Model $model): void
    {
        if ($this->shouldIgnoreSetting($model)) {
            return;
        }

        $meta = self::OBSERVED_MODELS[get_class($model)] ?? null;
        if (! $meta) {
            return;
        }

        $ref = $this->resolveSubjectLabel($model, $meta['ref']);

        $this->logger->log(
            module: $meta['module'],
            action: 'deleted',
            description: "Menghapus {$meta['label']}" . ($ref ? " ({$ref})" : ''),
            subject: $model,
            subjectLabel: $ref,
            branch: $this->resolveBranch($model),
            properties: ['old' => $this->extractSafeAttributes($model)],
        );
    }

    private function shouldIgnoreSetting(Model $model): bool
    {
        return $model instanceof Setting && in_array($model->key, self::IGNORED_SETTING_KEYS, true);
    }

    private function resolveSubjectLabel(Model $model, string $refField): string
    {
        $val = $model->getAttribute($refField);
        if ($val === null || $val === '') {
            if ($model instanceof ProductUnit) {
                $val = $model->serial_number ?: ('Unit #' . $model->getKey());
            } elseif ($model instanceof Banner) {
                $val = 'Banner #' . $model->getKey();
            } else {
                $val = '#' . $model->getKey();
            }
        }

        return (string) $val;
    }

    private function resolveBranch(Model $model): ?string
    {
        if (isset($model->branch) && $model->branch !== '') {
            return (string) $model->branch;
        }
        if ($model instanceof StockTransfer) {
            return "{$model->from_branch}->{$model->to_branch}";
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractSafeAttributes(Model $model): array
    {
        $attrs = $model->getAttributes();
        foreach (self::IGNORED_ATTRIBUTES as $ignored) {
            unset($attrs[$ignored]);
        }

        return $attrs;
    }
}
