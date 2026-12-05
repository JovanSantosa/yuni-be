<?php

namespace App\Services;

use App\Models\Account;
use App\Models\InstallmentPayment;
use App\Models\InstallmentPlan;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\Setting;
use App\Models\TradeIn;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PosSaleService
{
    public function __construct(
        private AccountingService $accounting,
        private InventorySyncService $inventorySync,
        private ImeiLookupService $imeiLookup,
    ) {}

    public function checkout(array $data): Sale
    {
        return DB::transaction(function () use ($data) {
            $this->accounting->ensureSystemAccounts();

            $branch = $data['branch'];
            $saleDate = isset($data['sale_date']) ? Carbon::parse($data['sale_date']) : now();
            $dateStr = $saleDate->toDateString();
            $paymentType = $data['payment_type'] ?? 'full';
            $paymentMethod = $data['payment_method'] ?? 'cash';
            $defaultWarranty = (int) Setting::get('default_warranty_days', 30);

            if ($paymentType === 'installment' && empty($data['customer_id'])) {
                throw ValidationException::withMessages([
                    'customer_id' => [__('admin.pos_customer_required_installment')],
                ]);
            }

            $account = ! empty($data['account_id'])
                ? Account::findOrFail($data['account_id'])
                : $this->accounting->cashAccountForBranch($branch);

            $invPrefix = 'INV-' . $saleDate->format('Ymd') . '-';
            $invSeq = ((int) Sale::max('id')) + 1;
            while (Sale::where('invoice_number', $invPrefix . str_pad((string) $invSeq, 4, '0', STR_PAD_LEFT))->exists()) {
                $invSeq++;
            }
            $invoiceNumber = $invPrefix . str_pad((string) $invSeq, 4, '0', STR_PAD_LEFT);

            $sale = Sale::create([
                'invoice_number' => $invoiceNumber,
                'branch' => $branch,
                'customer_id' => $data['customer_id'] ?? null,
                'sale_date' => $saleDate,
                'subtotal' => 0,
                'discount_amount' => 0,
                'trade_in_amount' => 0,
                'total_amount' => 0,
                'paid_amount' => 0,
                'payment_type' => $paymentType,
                'payment_method' => $paymentMethod,
                'account_id' => $account->id,
                'total_cogs' => 0,
                'gross_profit' => 0,
                'status' => 'completed',
                'notes' => $data['notes'] ?? null,
            ]);

            $subtotal = 0.0;
            $totalCogs = 0.0;
            $productsToSync = [];

            foreach ($data['items'] as $itemInput) {
                if (! empty($itemInput['product_unit_id'])) {
                    $unit = ProductUnit::with('product')->lockForUpdate()->findOrFail($itemInput['product_unit_id']);

                    if ($unit->status !== 'available') {
                        throw ValidationException::withMessages([
                            'items' => [__('admin.pos_unit_not_available', [
                                'imei' => $unit->imei_1,
                                'status' => $unit->status,
                            ])],
                        ]);
                    }
                    if ($unit->branch !== $branch) {
                        throw ValidationException::withMessages([
                            'items' => [__('admin.pos_unit_wrong_branch', [
                                'imei' => $unit->imei_1,
                                'unit_branch' => $unit->branch,
                            ])],
                        ]);
                    }

                    $unitPrice = isset($itemInput['unit_price'])
                        ? (float) $itemInput['unit_price']
                        : $unit->resolved_price;
                    $unitCogs = $unit->total_cost;
                    $warrantyDays = (int) ($itemInput['warranty_days'] ?? $unit->warranty_days ?? $defaultWarranty);
                    $warrantyUntil = $warrantyDays > 0 ? $saleDate->copy()->addDays($warrantyDays)->toDateString() : null;

                    SaleItem::create([
                        'sale_id' => $sale->id,
                        'product_id' => $unit->product_id,
                        'product_unit_id' => $unit->id,
                        'qty' => 1,
                        'unit_price' => $unitPrice,
                        'unit_cogs' => $unitCogs,
                        'subtotal' => $unitPrice,
                        'warranty_days' => $warrantyDays,
                        'warranty_until' => $warrantyUntil,
                    ]);

                    $unit->update([
                        'status' => 'sold',
                        'sold_at' => $saleDate,
                        'warranty_days' => $warrantyDays,
                        'warranty_until' => $warrantyUntil,
                    ]);

                    $subtotal += $unitPrice;
                    $totalCogs += $unitCogs;
                    $productsToSync[$unit->product_id] = $unit->product;
                } else {
                    $product = Product::lockForUpdate()->findOrFail($itemInput['product_id']);
                    if ($product->is_serialized) {
                        throw ValidationException::withMessages([
                            'items' => [__('admin.pos_serialized_unit_required', ['product' => $product->name])],
                        ]);
                    }

                    $qty = max(1, (int) ($itemInput['qty'] ?? 1));
                    $branchStock = $branch === 'room281' ? $product->stock_room281 : $product->stock_room330;

                    if ($branchStock < $qty) {
                        throw ValidationException::withMessages([
                            'items' => [__('admin.pos_stock_insufficient', [
                                'product' => $product->name,
                                'branch' => $branch,
                                'stock' => $branchStock,
                            ])],
                        ]);
                    }

                    $unitPrice = isset($itemInput['unit_price']) ? (float) $itemInput['unit_price'] : (float) $product->price;
                    $unitCogs = (float) $product->cost_price;
                    $lineSubtotal = round($unitPrice * $qty, 2);
                    $warrantyDays = (int) ($itemInput['warranty_days'] ?? 0);

                    SaleItem::create([
                        'sale_id' => $sale->id,
                        'product_id' => $product->id,
                        'product_unit_id' => null,
                        'qty' => $qty,
                        'unit_price' => $unitPrice,
                        'unit_cogs' => $unitCogs,
                        'subtotal' => $lineSubtotal,
                        'warranty_days' => $warrantyDays,
                        'warranty_until' => $warrantyDays > 0 ? $saleDate->copy()->addDays($warrantyDays)->toDateString() : null,
                    ]);

                    if ($branch === 'room281') {
                        $product->stock_room281 -= $qty;
                    } else {
                        $product->stock_room330 -= $qty;
                    }
                    $product->save();

                    $subtotal += $lineSubtotal;
                    $totalCogs += round($unitCogs * $qty, 2);
                    $productsToSync[$product->id] = $product;
                }
            }

            $discountAmount = round(max(0, (float) ($data['discount_amount'] ?? 0)), 2);
            if ($discountAmount > $subtotal) {
                throw ValidationException::withMessages([
                    'discount_amount' => [__('admin.pos_discount_exceeds_subtotal')],
                ]);
            }

            $totalAmount = round($subtotal - $discountAmount, 2);

            // Process Trade-Ins (Customer trades in their old device at POS)
            $tradeInAmount = 0.0;
            foreach ($data['trade_ins'] ?? [] as $ti) {
                $tiProduct = Product::with(['brand', 'deviceSeries'])->lockForUpdate()->findOrFail($ti['product_id']);
                $agreedValue = round(max(0, (float) $ti['agreed_value']), 2);
                $imei1 = ! empty($ti['imei_1']) ? $this->imeiLookup->normalize($ti['imei_1']) : null;

                if ($imei1 && $this->imeiLookup->findActiveDuplicate($imei1)) {
                    throw ValidationException::withMessages([
                        'trade_ins' => [__('admin.pos_trade_in_imei_active', ['imei' => $imei1])],
                    ]);
                }

                $tiUnit = ProductUnit::create([
                    'product_id' => $tiProduct->id,
                    'imei_1' => $imei1,
                    'imei_2' => ! empty($ti['imei_2']) ? $this->imeiLookup->normalize($ti['imei_2']) : null,
                    'serial_number' => $ti['serial_number'] ?? null,
                    'tac' => $imei1 && strlen($imei1) >= 8 ? substr($imei1, 0, 8) : null,
                    'storage' => $ti['storage'] ?? null,
                    'color' => $ti['color'] ?? null,
                    'region_code' => $ti['region_code'] ?? null,
                    'condition' => 'used',
                    'battery_health' => $ti['battery_health'] ?? null,
                    'cosmetic_grade' => $ti['cosmetic_grade'] ?? 'Grade A',
                    'completeness' => $ti['completeness'] ?? null,
                    'icloud_status' => $ti['icloud_status'] ?? 'Clean',
                    'condition_notes' => $ti['condition_notes'] ?? 'Unit hasil tukar tambah kasir',
                    'cost_price' => $agreedValue,
                    'repair_cost' => 0,
                    'selling_price' => isset($ti['selling_price']) && $ti['selling_price'] !== '' ? (float) $ti['selling_price'] : null,
                    'branch' => $branch,
                    'status' => 'available',
                    'warranty_days' => $defaultWarranty,
                ]);

                if ($imei1 && $tiProduct->brand) {
                    $this->imeiLookup->rememberTac($imei1, $tiProduct->brand->name, $tiProduct->deviceSeries?->name ?? $tiProduct->name);
                }

                TradeIn::create([
                    'sale_id' => $sale->id,
                    'product_unit_id' => $tiUnit->id,
                    'agreed_value' => $agreedValue,
                    'notes' => $ti['notes'] ?? null,
                ]);

                $tradeInAmount += $agreedValue;
                $productsToSync[$tiProduct->id] = $tiProduct;
            }

            if ($paymentType === 'installment' && $tradeInAmount > $totalAmount) {
                throw ValidationException::withMessages([
                    'payment_type' => [__('admin.pos_installment_disallowed_downgrade')],
                ]);
            }

            $netAfterTradeIn = round($totalAmount - $tradeInAmount, 2);
            $paidAmount = $netAfterTradeIn > 0 ? $netAfterTradeIn : 0.0;
            $tradeInPayout = $netAfterTradeIn < 0 ? abs($netAfterTradeIn) : 0.0;
            $adminFee = 0.0;
            $totalReceivable = 0.0;

            if ($paymentType === 'installment') {
                $inst = $data['installment'] ?? [];
                $dpAmount = round(max(0, (float) ($inst['dp_amount'] ?? 0)), 2);
                $tenorMonths = max(1, (int) ($inst['tenor_months'] ?? 3));
                $adminFee = round(max(0, (float) ($inst['admin_fee'] ?? 0)), 2);

                if ($dpAmount > $netAfterTradeIn) {
                    throw ValidationException::withMessages([
                        'installment.dp_amount' => [__('admin.pos_dp_exceeds_total')],
                    ]);
                }

                $financedPrincipal = round($netAfterTradeIn - $dpAmount, 2);
                $totalReceivable = round($financedPrincipal + $adminFee, 2);
                $monthlyAmount = round($totalReceivable / $tenorMonths, 2);
                $paidAmount = $dpAmount;

                InstallmentPlan::create([
                    'sale_id' => $sale->id,
                    'customer_id' => $data['customer_id'],
                    'total_sale_amount' => $totalAmount,
                    'dp_amount' => $dpAmount,
                    'financed_principal' => $financedPrincipal,
                    'admin_fee' => $adminFee,
                    'total_receivable' => $totalReceivable,
                    'tenor_months' => $tenorMonths,
                    'monthly_amount' => $monthlyAmount,
                    'remaining_balance' => $totalReceivable,
                    'start_date' => $dateStr,
                    'next_due_date' => $totalReceivable > 0 ? $saleDate->copy()->addMonth()->toDateString() : null,
                    'status' => $totalReceivable > 0 ? 'active' : 'completed',
                    'notes' => $inst['notes'] ?? null,
                ]);
            }

            $grossProfit = round($totalAmount + $adminFee - $totalCogs, 2);

            $sale->update([
                'subtotal' => round($subtotal, 2),
                'discount_amount' => $discountAmount,
                'trade_in_amount' => $tradeInAmount,
                'total_amount' => $totalAmount,
                'paid_amount' => $paidAmount,
                'total_cogs' => round($totalCogs, 2),
                'gross_profit' => $grossProfit,
            ]);

            foreach ($productsToSync as $prod) {
                $this->inventorySync->syncProductStock($prod);
            }

            // Post strictly balanced double-entry accounting journal
            $journalLines = [];
            if ($paidAmount > 0) {
                $journalLines[] = ['account_id' => $account->id, 'debit' => $paidAmount, 'memo' => "Penerimaan {$sale->invoice_number}"];
            }
            if ($tradeInPayout > 0) {
                $journalLines[] = ['account_id' => $account->id, 'credit' => $tradeInPayout, 'memo' => "Pembayaran selisih downgrade trade-in {$sale->invoice_number}"];
            }
            if ($tradeInAmount > 0) {
                $journalLines[] = ['code' => '1201', 'debit' => $tradeInAmount, 'memo' => "Stok masuk trade-in {$sale->invoice_number}"];
            }
            if ($discountAmount > 0) {
                $journalLines[] = ['code' => '4003', 'debit' => $discountAmount, 'memo' => "Diskon {$sale->invoice_number}"];
            }
            if ($totalReceivable > 0) {
                $journalLines[] = ['code' => '1101', 'debit' => $totalReceivable, 'memo' => "Piutang cicilan {$sale->invoice_number}"];
            }
            if ($subtotal > 0) {
                $journalLines[] = ['code' => '4001', 'credit' => $subtotal, 'memo' => "Penjualan {$sale->invoice_number}"];
            }
            if ($adminFee > 0) {
                $journalLines[] = ['code' => '4002', 'credit' => $adminFee, 'memo' => "Admin cicilan {$sale->invoice_number}"];
            }
            if ($totalCogs > 0) {
                $journalLines[] = ['code' => '5001', 'debit' => $totalCogs, 'memo' => "HPP {$sale->invoice_number}"];
                $journalLines[] = ['code' => '1201', 'credit' => $totalCogs, 'memo' => "Persediaan keluar {$sale->invoice_number}"];
            }

            if (! empty($journalLines)) {
                $this->accounting->postJournal(
                    $dateStr,
                    "Penjualan POS {$sale->invoice_number}",
                    $journalLines,
                    Sale::class,
                    $sale->id
                );
            }

            return $sale->load(['customer', 'account', 'items.product', 'items.productUnit', 'tradeIns.productUnit.product', 'installmentPlan.payments']);
        });
    }

    public function payInstallment(InstallmentPlan $plan, array $data): InstallmentPayment
    {
        return DB::transaction(function () use ($plan, $data) {
            $plan = InstallmentPlan::with('sale')->lockForUpdate()->findOrFail($plan->id);
            $amount = round((float) $data['amount'], 2);

            if ($amount <= 0 || $amount > (float) $plan->remaining_balance) {
                throw ValidationException::withMessages([
                    'amount' => [__('admin.installment_amount_invalid')],
                ]);
            }

            $paymentDate = $data['payment_date'] ?? now()->toDateString();
            $nextNumber = $plan->payments()->count() + 1;

            $payment = InstallmentPayment::create([
                'installment_plan_id' => $plan->id,
                'installment_number' => $nextNumber,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'account_id' => $data['account_id'],
                'notes' => $data['notes'] ?? null,
            ]);

            $newRemaining = round(max(0, (float) $plan->remaining_balance - $amount), 2);
            $isCompleted = $newRemaining <= 0;

            $plan->update([
                'remaining_balance' => $newRemaining,
                'status' => $isCompleted ? 'completed' : 'active',
                'next_due_date' => $isCompleted
                    ? null
                    : ($plan->next_due_date ? $plan->next_due_date->copy()->addMonth()->toDateString() : Carbon::parse($paymentDate)->addMonth()->toDateString()),
            ]);

            $invoiceNo = $plan->sale?->invoice_number ?? "PLAN-{$plan->id}";
            $this->accounting->postJournal(
                $paymentDate,
                "Pembayaran Cicilan ke-{$nextNumber} ({$invoiceNo})",
                [
                    ['account_id' => $data['account_id'], 'debit' => $amount, 'memo' => "Angsuran {$invoiceNo}"],
                    ['code' => '1101', 'credit' => $amount, 'memo' => "Pelunasan piutang {$invoiceNo}"],
                ],
                InstallmentPayment::class,
                $payment->id
            );

            return $payment->load('account');
        });
    }

    public function processReturn(Sale $sale, array $data): SaleReturn
    {
        $returns = $this->processReturnBatch($sale, [
            ...$data,
            'sale_item_ids' => [$data['sale_item_id']],
        ]);

        return $returns[0];
    }

    /**
     * Memproses retur 1 atau beberapa item sekaligus dalam satu transaksi DB.
     *
     * @return array<int, SaleReturn>
     */
    public function processReturnBatch(Sale $sale, array $data): array
    {
        return DB::transaction(function () use ($sale, $data) {
            $sale = Sale::with('items')->lockForUpdate()->findOrFail($sale->id);
            $rawIds = $data['sale_item_ids'] ?? (isset($data['sale_item_id']) ? [$data['sale_item_id']] : []);
            $itemIds = collect($rawIds)->map(fn ($id) => (int) $id)->unique()->values();

            if ($itemIds->isEmpty()) {
                throw ValidationException::withMessages([
                    'sale_item_ids' => [__('admin.return_min_one_item')],
                ]);
            }

            $returnType = $data['return_type'];
            if ($returnType === 'exchange' && $itemIds->count() > 1) {
                throw ValidationException::withMessages([
                    'return_type' => [__('admin.return_exchange_single_unit')],
                ]);
            }

            $saleItems = $itemIds->map(function (int $itemId) use ($sale) {
                $item = $sale->items->firstWhere('id', $itemId);
                if (! $item) {
                    throw ValidationException::withMessages([
                        'sale_item_ids' => [__('admin.return_item_not_found')],
                    ]);
                }

                return $item;
            });

            $returnedAt = now();
            $dateStr = $returnedAt->toDateString();
            $restock = (bool) ($data['restock'] ?? true);

            // Cek duplikat retur dan status unit sebelum memodifikasi apa pun
            $unitsByItemId = [];
            foreach ($saleItems as $saleItem) {
                if (SaleReturn::where('sale_item_id', $saleItem->id)->where('return_type', 'refund')->exists()) {
                    throw ValidationException::withMessages([
                        'sale_item_ids' => [__('admin.return_already_refunded')],
                    ]);
                }

                $returnedUnit = $saleItem->product_unit_id
                    ? ProductUnit::lockForUpdate()->find($saleItem->product_unit_id)
                    : null;

                if ($returnedUnit && $returnedUnit->status !== 'sold') {
                    throw ValidationException::withMessages([
                        'sale_item_ids' => [__('admin.return_unit_not_sold')],
                    ]);
                }

                $unitsByItemId[$saleItem->id] = $returnedUnit;
            }

            $replacementUnit = null;
            if ($returnType === 'exchange') {
                $onlyItem = $saleItems->first();
                $returnedUnit = $unitsByItemId[$onlyItem->id] ?? null;
                if (! $returnedUnit) {
                    throw ValidationException::withMessages([
                        'return_type' => [__('admin.return_exchange_imei_only')],
                    ]);
                }
                $replacementUnit = ProductUnit::with('product')->lockForUpdate()->findOrFail($data['replacement_unit_id']);
                if ($replacementUnit->status !== 'available') {
                    throw ValidationException::withMessages([
                        'replacement_unit_id' => [__('admin.return_replacement_unavailable')],
                    ]);
                }
                if ($replacementUnit->branch !== $sale->branch) {
                    throw ValidationException::withMessages([
                        'replacement_unit_id' => [__('admin.return_replacement_wrong_branch', [
                            'unit_branch' => $replacementUnit->branch,
                            'sale_branch' => $sale->branch,
                        ])],
                    ]);
                }
            }

            // Alokasikan nominal refund ke tiap item yang dipilih (capped maksimal sum subtotal)
            $totalSubtotal = round($saleItems->sum(fn (SaleItem $it) => (float) $it->subtotal), 2);
            $remainingRefundToAllocate = $returnType === 'refund'
                ? round(min($totalSubtotal, max(0, (float) ($data['refund_amount'] ?? $totalSubtotal))), 2)
                : 0.0;

            $alreadyRefundedIds = SaleReturn::where('sale_id', $sale->id)
                ->where('return_type', 'refund')
                ->pluck('sale_item_id');

            $finalRefundedIds = $returnType === 'refund'
                ? $alreadyRefundedIds->merge($itemIds)->unique()
                : $alreadyRefundedIds;

            $allItemsRefunded = $sale->items->every(fn (SaleItem $it) => $finalRefundedIds->contains($it->id));

            $installmentPlan = ($returnType === 'refund' && $sale->payment_type === 'installment')
                ? InstallmentPlan::where('sale_id', $sale->id)->lockForUpdate()->first()
                : null;

            $accountId = $data['account_id'] ?? $sale->account_id ?? $this->accounting->cashAccountForBranch($sale->branch)->id;
            $createdReturns = [];
            $lastIndex = $saleItems->count() - 1;

            foreach ($saleItems->values() as $idx => $saleItem) {
                $returnedUnit = $unitsByItemId[$saleItem->id] ?? null;

                if ($returnedUnit) {
                    $returnedUnit->update([
                        'status' => $restock ? 'available' : 'returned',
                        'sold_at' => null,
                        'warranty_until' => null,
                    ]);
                    $this->inventorySync->syncProductStock($returnedUnit->product);
                } else {
                    $prod = Product::lockForUpdate()->findOrFail($saleItem->product_id);
                    if ($restock && ! $prod->is_serialized) {
                        if ($sale->branch === 'room281') {
                            $prod->stock_room281 += $saleItem->qty;
                        } else {
                            $prod->stock_room330 += $saleItem->qty;
                        }
                        $prod->save();
                        $this->inventorySync->syncProductStock($prod);
                    }
                }

                if ($returnType === 'exchange' && $replacementUnit) {
                    $replacementUnit->update([
                        'status' => 'sold',
                        'sold_at' => $returnedAt,
                        'warranty_days' => $saleItem->warranty_days,
                        'warranty_until' => $saleItem->warranty_until,
                    ]);
                    $this->inventorySync->syncProductStock($replacementUnit->product);

                    $oldCogs = (float) $saleItem->unit_cogs;
                    $newCogs = $replacementUnit->total_cost;
                    $cogsDiff = round($newCogs - $oldCogs, 2);

                    if (abs($cogsDiff) >= 0.01) {
                        $lines = $cogsDiff > 0
                            ? [
                                ['code' => '5001', 'debit' => $cogsDiff, 'memo' => "Selisih HPP tukar unit {$sale->invoice_number}"],
                                ['code' => '1201', 'credit' => $cogsDiff, 'memo' => "Selisih persediaan tukar unit {$sale->invoice_number}"],
                            ]
                            : [
                                ['code' => '1201', 'debit' => abs($cogsDiff), 'memo' => "Selisih persediaan tukar unit {$sale->invoice_number}"],
                                ['code' => '5001', 'credit' => abs($cogsDiff), 'memo' => "Selisih HPP tukar unit {$sale->invoice_number}"],
                            ];
                        $this->accounting->postJournal($dateStr, "Tukar Unit Garansi {$sale->invoice_number}", $lines, Sale::class, $sale->id);
                    }
                }

                $itemRefund = 0.0;
                if ($returnType === 'refund') {
                    if ($idx === $lastIndex) {
                        $itemRefund = round(min((float) $saleItem->subtotal, $remainingRefundToAllocate), 2);
                    } elseif ($totalSubtotal > 0) {
                        $proportion = (float) $saleItem->subtotal / $totalSubtotal;
                        $itemRefund = round(min((float) $saleItem->subtotal, $remainingRefundToAllocate, $remainingRefundToAllocate * $proportion * ($saleItems->count() > 1 ? ($totalSubtotal / max(0.01, $saleItems->slice($idx)->sum('subtotal'))) : 1)), 2);
                    }
                    $remainingRefundToAllocate = round(max(0, $remainingRefundToAllocate - $itemRefund), 2);
                }

                $cashRefund = $itemRefund;
                $unpaidReceivable = 0.0;
                $isFinalInstallmentItem = $idx === $lastIndex && $allItemsRefunded;

                if ($returnType === 'refund' && $installmentPlan) {
                    $currentRemaining = max(0, (float) $installmentPlan->remaining_balance);
                    if ($isFinalInstallmentItem) {
                        $unpaidReceivable = round($currentRemaining, 2);
                        $cashRefund = round(max(0, $itemRefund - $unpaidReceivable), 2);
                        $installmentPlan->update([
                            'remaining_balance' => 0,
                            'status' => 'cancelled',
                            'next_due_date' => null,
                        ]);
                    } else {
                        $unpaidReceivable = round(min($currentRemaining, $itemRefund), 2);
                        $cashRefund = round(max(0, $itemRefund - $unpaidReceivable), 2);
                        $nextRemaining = round(max(0, $currentRemaining - $unpaidReceivable), 2);
                        $installmentPlan->update([
                            'remaining_balance' => $nextRemaining,
                            'status' => $nextRemaining <= 0 ? 'completed' : $installmentPlan->status,
                            'next_due_date' => $nextRemaining <= 0 ? null : $installmentPlan->next_due_date,
                        ]);
                    }
                }

                $saleReturn = SaleReturn::create([
                    'sale_id' => $sale->id,
                    'sale_item_id' => $saleItem->id,
                    'product_unit_id' => $returnedUnit?->id,
                    'return_type' => $returnType,
                    'reason' => $data['reason'],
                    'refund_amount' => $itemRefund,
                    'account_id' => ($returnType === 'refund' && $cashRefund > 0) ? $accountId : null,
                    'replacement_unit_id' => $replacementUnit?->id,
                    'returned_at' => $returnedAt,
                ]);

                if ($returnType === 'refund') {
                    $journalLines = [];
                    if ($cashRefund > 0) {
                        $journalLines[] = ['code' => '4003', 'debit' => $cashRefund, 'memo' => "Retur penjualan {$sale->invoice_number}"];
                        $journalLines[] = ['account_id' => $accountId, 'credit' => $cashRefund, 'memo' => "Refund kas {$sale->invoice_number}"];
                    }
                    if ($unpaidReceivable > 0) {
                        $memoReceivable = $isFinalInstallmentItem
                            ? "Pembatalan sisa piutang cicilan {$sale->invoice_number}"
                            : "Pengurangan piutang cicilan retur parsial {$sale->invoice_number}";
                        $journalLines[] = ['code' => '4003', 'debit' => $unpaidReceivable, 'memo' => $memoReceivable];
                        $journalLines[] = ['code' => '1101', 'credit' => $unpaidReceivable, 'memo' => "Tutup piutang cicilan {$sale->invoice_number}"];
                    }
                    if ($restock && (float) $saleItem->unit_cogs > 0) {
                        $cogsBack = round((float) $saleItem->unit_cogs * ($returnedUnit ? 1 : $saleItem->qty), 2);
                        $journalLines[] = ['code' => '1201', 'debit' => $cogsBack, 'memo' => "Persediaan retur {$sale->invoice_number}"];
                        $journalLines[] = ['code' => '5001', 'credit' => $cogsBack, 'memo' => "Pembalikan HPP retur {$sale->invoice_number}"];
                    }
                    if (! empty($journalLines)) {
                        $this->accounting->postJournal($dateStr, "Retur Refund {$sale->invoice_number}", $journalLines, SaleReturn::class, $saleReturn->id);
                    }
                }

                $createdReturns[] = $saleReturn->load(['productUnit', 'replacementUnit', 'account']);
            }

            if ($returnType === 'refund') {
                $sale->update(['status' => $allItemsRefunded ? 'refunded' : 'partial_refund']);
            }

            return $createdReturns;
        });
    }
}
