<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseService
{
    public function __construct(
        private AccountingService $accounting,
        private InventorySyncService $inventorySync,
        private ImeiLookupService $imeiLookup,
    ) {}

    public function createPurchase(array $data): Purchase
    {
        return DB::transaction(function () use ($data) {
            $this->accounting->ensureSystemAccounts();

            $branch = $data['branch'];
            $purchaseDate = $data['purchase_date'] ?? now()->toDateString();
            if (! empty($data['invoice_number'])) {
                $invoiceNumber = $data['invoice_number'];
            } else {
                $prefix = 'PO-' . date('Ymd', strtotime($purchaseDate)) . '-';
                $seq = ((int) Purchase::max('id')) + 1;
                while (Purchase::where('invoice_number', $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT))->exists()) {
                    $seq++;
                }
                $invoiceNumber = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
            }
            $defaultWarranty = (int) Setting::get('default_warranty_days', 30);

            $purchase = Purchase::create([
                'invoice_number' => $invoiceNumber,
                'source_type' => $data['source_type'] ?? 'supplier',
                'supplier_id' => $data['supplier_id'] ?? null,
                'customer_id' => $data['customer_id'] ?? null,
                'branch' => $branch,
                'purchase_date' => $purchaseDate,
                'total_amount' => 0,
                'paid_amount' => 0,
                'remaining_debt' => 0,
                'payment_status' => 'paid',
                'account_id' => $data['account_id'] ?? null,
                'due_date' => $data['due_date'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $totalAmount = 0.0;

            foreach ($data['items'] as $itemData) {
                $product = Product::with(['brand', 'deviceSeries'])->lockForUpdate()->findOrFail($itemData['product_id']);

                if ($product->is_serialized) {
                    $unitsInput = $itemData['units'] ?? [];
                    if (empty($unitsInput)) {
                        throw ValidationException::withMessages([
                            'items' => ["Produk {$product->name} memerlukan minimal 1 data unit (IMEI/SN)."],
                        ]);
                    }

                    $itemSubtotal = collect($unitsInput)->sum(fn ($u) => (float) ($u['cost_price'] ?? 0));
                    $qty = count($unitsInput);
                    $avgUnitCost = $qty > 0 ? round($itemSubtotal / $qty, 2) : 0;

                    $purchaseItem = PurchaseItem::create([
                        'purchase_id' => $purchase->id,
                        'product_id' => $product->id,
                        'qty' => $qty,
                        'unit_cost' => $avgUnitCost,
                        'subtotal' => $itemSubtotal,
                    ]);

                    foreach ($unitsInput as $unitInput) {
                        $imei1 = ! empty($unitInput['imei_1']) ? $this->imeiLookup->normalize($unitInput['imei_1']) : null;
                        if ($imei1 && $this->imeiLookup->findActiveDuplicate($imei1)) {
                            throw ValidationException::withMessages([
                                'imei_1' => ["IMEI {$imei1} sudah terdaftar sebagai unit aktif di gudang."],
                            ]);
                        }

                        ProductUnit::create([
                            'product_id' => $product->id,
                            'purchase_item_id' => $purchaseItem->id,
                            'imei_1' => $imei1,
                            'imei_2' => ! empty($unitInput['imei_2']) ? $this->imeiLookup->normalize($unitInput['imei_2']) : null,
                            'serial_number' => $unitInput['serial_number'] ?? null,
                            'tac' => $imei1 && strlen($imei1) >= 8 ? substr($imei1, 0, 8) : null,
                            'storage' => $unitInput['storage'] ?? null,
                            'ram' => $unitInput['ram'] ?? null,
                            'color' => $unitInput['color'] ?? null,
                            'region_code' => $unitInput['region_code'] ?? null,
                            'condition' => $unitInput['condition'] ?? $product->condition ?? 'used',
                            'battery_health' => $unitInput['battery_health'] ?? null,
                            'cosmetic_grade' => $unitInput['cosmetic_grade'] ?? null,
                            'completeness' => $unitInput['completeness'] ?? null,
                            'icloud_status' => $unitInput['icloud_status'] ?? 'Clean',
                            'condition_notes' => $unitInput['condition_notes'] ?? null,
                            'cost_price' => (float) ($unitInput['cost_price'] ?? 0),
                            'repair_cost' => 0,
                            'selling_price' => isset($unitInput['selling_price']) && $unitInput['selling_price'] !== ''
                                ? (float) $unitInput['selling_price']
                                : null,
                            'branch' => $branch,
                            'status' => 'available',
                            'warranty_days' => (int) ($unitInput['warranty_days'] ?? $defaultWarranty),
                        ]);

                        if ($imei1 && $product->brand) {
                            $this->imeiLookup->rememberTac(
                                $imei1,
                                $product->brand->name,
                                $product->deviceSeries?->name ?? $product->name
                            );
                        }
                    }

                    $totalAmount += $itemSubtotal;
                } else {
                    $qty = max(1, (int) ($itemData['qty'] ?? 1));
                    $unitCost = (float) ($itemData['unit_cost'] ?? 0);
                    $itemSubtotal = round($qty * $unitCost, 2);

                    PurchaseItem::create([
                        'purchase_id' => $purchase->id,
                        'product_id' => $product->id,
                        'qty' => $qty,
                        'unit_cost' => $unitCost,
                        'subtotal' => $itemSubtotal,
                    ]);

                    // Update weighted average cost price for non-serialized inventory
                    $oldStock = max(0, (int) $product->stock);
                    $oldVal = $oldStock * (float) $product->cost_price;
                    $newTotalStock = $oldStock + $qty;
                    $product->cost_price = $newTotalStock > 0
                        ? round(($oldVal + $itemSubtotal) / $newTotalStock, 2)
                        : $unitCost;

                    if ($branch === 'room281') {
                        $product->stock_room281 += $qty;
                    } else {
                        $product->stock_room330 += $qty;
                    }
                    $product->save();

                    $totalAmount += $itemSubtotal;
                }

                $this->inventorySync->syncProductStock($product);
            }

            $sourceType = $data['source_type'] ?? 'supplier';
            $isOpeningStock = $sourceType === 'opening_stock';

            $paidAmount = $isOpeningStock
                ? 0.0
                : min($totalAmount, max(0, (float) ($data['paid_amount'] ?? $totalAmount)));
            $remainingDebt = $isOpeningStock
                ? 0.0
                : round(max(0, $totalAmount - $paidAmount), 2);
            $paymentStatus = ($isOpeningStock || $remainingDebt <= 0)
                ? 'paid'
                : ($paidAmount > 0 ? 'partial' : 'unpaid');

            $paymentAccount = (! $isOpeningStock && $paidAmount > 0)
                ? ($data['account_id'] ? \App\Models\Account::findOrFail($data['account_id']) : $this->accounting->cashAccountForBranch($branch))
                : null;

            $purchase->update([
                'total_amount' => round($totalAmount, 2),
                'paid_amount' => round($paidAmount, 2),
                'remaining_debt' => $remainingDebt,
                'payment_status' => $paymentStatus,
                'account_id' => $paymentAccount?->id,
            ]);

            if ($paidAmount > 0 && $paymentAccount) {
                PurchasePayment::create([
                    'purchase_id' => $purchase->id,
                    'payment_date' => $purchaseDate,
                    'amount' => $paidAmount,
                    'account_id' => $paymentAccount->id,
                    'notes' => 'Pembayaran awal pembelian',
                ]);
            }

            if ($totalAmount > 0) {
                $journalLines = [
                    ['code' => '1201', 'debit' => $totalAmount, 'memo' => "Persediaan masuk {$purchase->invoice_number}"],
                ];

                if ($isOpeningStock) {
                    $journalLines[] = [
                        'code' => '3001',
                        'credit' => $totalAmount,
                        'memo' => "Stok awal modal owner {$purchase->invoice_number}",
                    ];
                } else {
                    if ($paidAmount > 0 && $paymentAccount) {
                        $journalLines[] = [
                            'account_id' => $paymentAccount->id,
                            'credit' => $paidAmount,
                            'memo' => "Pembayaran pembelian {$purchase->invoice_number}",
                        ];
                    }

                    if ($remainingDebt > 0) {
                        $journalLines[] = [
                            'code' => '2001',
                            'credit' => $remainingDebt,
                            'memo' => "Hutang supplier {$purchase->invoice_number}",
                        ];
                    }
                }

                $journalDesc = $isOpeningStock
                    ? "Stok Awal Barang {$purchase->invoice_number}"
                    : "Pembelian Stok {$purchase->invoice_number}";

                $this->accounting->postJournal(
                    $purchaseDate,
                    $journalDesc,
                    $journalLines,
                    Purchase::class,
                    $purchase->id
                );
            }

            return $purchase->load(['supplier', 'customer', 'items.product', 'items.units', 'payments.account']);
        });
    }

    public function payDebt(Purchase $purchase, array $data): PurchasePayment
    {
        return DB::transaction(function () use ($purchase, $data) {
            $purchase = Purchase::lockForUpdate()->findOrFail($purchase->id);
            $amount = round((float) $data['amount'], 2);

            if ($amount <= 0 || $amount > (float) $purchase->remaining_debt) {
                throw ValidationException::withMessages([
                    'amount' => ['Nominal pembayaran harus lebih dari 0 dan tidak melebihi sisa hutang.'],
                ]);
            }

            $paymentDate = $data['payment_date'] ?? now()->toDateString();

            $payment = PurchasePayment::create([
                'purchase_id' => $purchase->id,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'account_id' => $data['account_id'],
                'notes' => $data['notes'] ?? null,
            ]);

            $newPaid = round((float) $purchase->paid_amount + $amount, 2);
            $newRemaining = round(max(0, (float) $purchase->total_amount - $newPaid), 2);
            $purchase->update([
                'paid_amount' => $newPaid,
                'remaining_debt' => $newRemaining,
                'payment_status' => $newRemaining <= 0 ? 'paid' : 'partial',
            ]);

            $this->accounting->postJournal(
                $paymentDate,
                "Pembayaran Hutang {$purchase->invoice_number}",
                [
                    ['code' => '2001', 'debit' => $amount, 'memo' => "Pelunasan {$purchase->invoice_number}"],
                    ['account_id' => $data['account_id'], 'credit' => $amount, 'memo' => "Bayar hutang {$purchase->invoice_number}"],
                ],
                PurchasePayment::class,
                $payment->id
            );

            return $payment->load('account');
        });
    }
}
