<?php

namespace App\Services;

use App\Models\Account;
use App\Models\ServiceOrder;
use App\Models\ServicePayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceOrderService
{
    public function __construct(private AccountingService $accounting) {}

    /**
     * Create a new customer repair/service order with optional initial payment and service cost.
     */
    public function create(array $data): ServiceOrder
    {
        return DB::transaction(function () use ($data) {
            $this->accounting->ensureSystemAccounts();

            $branch = $data['branch'] ?? 'room330';
            $receivedAt = isset($data['received_at']) ? Carbon::parse($data['received_at']) : now();
            $dateStr = $receivedAt->toDateString();

            $serviceCost = round(max(0, (float) ($data['service_cost'] ?? 0)), 2);
            $serviceFee = round(max(0, (float) ($data['service_fee'] ?? 0)), 2);
            $paidAmount = round(max(0, (float) ($data['paid_amount'] ?? 0)), 2);

            if ($serviceFee <= 0 && $paidAmount > 0) {
                $serviceFee = $paidAmount;
            }

            if ($serviceFee > 0 && $paidAmount > $serviceFee) {
                throw ValidationException::withMessages([
                    'paid_amount' => ['Nominal dibayar pelanggan tidak boleh melebihi harga jasa servis.'],
                ]);
            }

            $status = $data['status'] ?? 'queued';
            $paymentStatus = $this->resolvePaymentStatus($serviceFee, $paidAmount);

            $costAccountId = null;
            if ($serviceCost > 0) {
                $costAccount = ! empty($data['cost_account_id'])
                    ? Account::findOrFail($data['cost_account_id'])
                    : $this->accounting->cashAccountForBranch($branch);
                $costAccountId = $costAccount->id;
            }

            $paymentAccountId = null;
            $paymentMethod = $data['payment_method'] ?? null;
            if ($paidAmount > 0) {
                $payAccount = ! empty($data['payment_account_id'])
                    ? Account::findOrFail($data['payment_account_id'])
                    : $this->accounting->cashAccountForBranch($branch);
                $paymentAccountId = $payAccount->id;
                $paymentMethod = $paymentMethod ?: 'cash';
            }

            $serviceNumber = $this->generateServiceNumber($receivedAt);

            $order = ServiceOrder::create([
                'service_number' => $serviceNumber,
                'branch' => $branch,
                'customer_id' => $data['customer_id'],
                'device_type' => trim($data['device_type']),
                'imei_or_sn' => ! empty($data['imei_or_sn']) ? trim($data['imei_or_sn']) : null,
                'service_description' => trim($data['service_description']),
                'account_security_note' => isset($data['account_security_note']) && trim((string) $data['account_security_note']) !== ''
                    ? trim((string) $data['account_security_note'])
                    : null,
                'service_cost' => $serviceCost,
                'cost_journaled_amount' => $serviceCost,
                'cost_account_id' => $costAccountId,
                'service_fee' => $serviceFee,
                'paid_amount' => $paidAmount,
                'payment_method' => $paymentMethod,
                'payment_account_id' => $paymentAccountId,
                'status' => $status,
                'payment_status' => $paymentStatus,
                'received_at' => $receivedAt,
                'completed_at' => in_array($status, ['completed', 'picked_up'], true) ? $receivedAt : null,
                'picked_up_at' => $status === 'picked_up' ? $receivedAt : null,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                'created_by' => Auth::id(),
            ]);

            if ($serviceCost > 0 && $costAccountId) {
                $this->postCostJournal($order, $serviceCost, $costAccountId, $dateStr, 'Modal servis');
            }

            if ($paidAmount > 0 && $paymentAccountId) {
                ServicePayment::create([
                    'service_order_id' => $order->id,
                    'payment_date' => $dateStr,
                    'amount' => $paidAmount,
                    'payment_method' => $paymentMethod,
                    'account_id' => $paymentAccountId,
                    'notes' => $paidAmount >= $serviceFee ? 'Pembayaran lunas awal' : 'DP servis',
                    'created_by' => Auth::id(),
                ]);

                $this->postRevenueJournal($order, $paidAmount, $paymentAccountId, $dateStr, 'Pembayaran servis');
            }

            return $order->load(['customer', 'costAccount', 'paymentAccount', 'payments.account']);
        });
    }

    /**
     * Update an existing service order, keeping service cost journal entries in sync.
     */
    public function update(ServiceOrder $order, array $data): ServiceOrder
    {
        return DB::transaction(function () use ($order, $data) {
            $this->accounting->ensureSystemAccounts();
            $locked = ServiceOrder::lockForUpdate()->findOrFail($order->id);

            $nextStatus = $data['status'] ?? $locked->status;
            $nextFee = array_key_exists('service_fee', $data)
                ? round(max(0, (float) $data['service_fee']), 2)
                : (float) $locked->service_fee;

            if ($nextFee < (float) $locked->paid_amount) {
                throw ValidationException::withMessages([
                    'service_fee' => ['Harga jasa tidak boleh lebih kecil dari nominal yang sudah dibayar pelanggan.'],
                ]);
            }

            $nextCost = array_key_exists('service_cost', $data)
                ? round(max(0, (float) $data['service_cost']), 2)
                : (float) $locked->service_cost;

            $branch = $data['branch'] ?? $locked->branch;
            $costAccountId = $data['cost_account_id'] ?? $locked->cost_account_id;
            $costDelta = round($nextCost - (float) $locked->cost_journaled_amount, 2);

            if (abs($costDelta) > 0.009) {
                $resolvedCostAccountId = $costAccountId ?: $this->accounting->cashAccountForBranch($branch)->id;
                $costAccountId = $resolvedCostAccountId;
                $dateStr = now()->toDateString();

                if ($costDelta > 0) {
                    $this->postCostJournal($locked, $costDelta, $resolvedCostAccountId, $dateStr, 'Penambahan modal servis');
                } else {
                    $this->postCostReversalJournal($locked, abs($costDelta), $resolvedCostAccountId, $dateStr, 'Koreksi modal servis');
                }
            }

            $completedAt = $locked->completed_at;
            $pickedUpAt = $locked->picked_up_at;
            if ($nextStatus === 'completed' && ! $completedAt) {
                $completedAt = now();
            }
            if ($nextStatus === 'picked_up') {
                if (! $completedAt) {
                    $completedAt = now();
                }
                if (! $pickedUpAt) {
                    $pickedUpAt = now();
                }
            }

            $locked->update([
                'branch' => $branch,
                'customer_id' => $data['customer_id'] ?? $locked->customer_id,
                'device_type' => isset($data['device_type']) ? trim($data['device_type']) : $locked->device_type,
                'imei_or_sn' => array_key_exists('imei_or_sn', $data)
                    ? (! empty($data['imei_or_sn']) ? trim($data['imei_or_sn']) : null)
                    : $locked->imei_or_sn,
                'service_description' => isset($data['service_description'])
                    ? trim($data['service_description'])
                    : $locked->service_description,
                'account_security_note' => array_key_exists('account_security_note', $data)
                    ? (! empty($data['account_security_note']) ? trim((string) $data['account_security_note']) : null)
                    : $locked->account_security_note,
                'service_cost' => $nextCost,
                'cost_journaled_amount' => $nextCost,
                'cost_account_id' => $costAccountId,
                'service_fee' => $nextFee,
                'status' => $nextStatus,
                'payment_status' => $this->resolvePaymentStatus($nextFee, (float) $locked->paid_amount),
                'completed_at' => $completedAt,
                'picked_up_at' => $pickedUpAt,
                'notes' => array_key_exists('notes', $data)
                    ? (! empty($data['notes']) ? trim((string) $data['notes']) : null)
                    : $locked->notes,
            ]);

            return $locked->load(['customer', 'costAccount', 'paymentAccount', 'payments.account']);
        });
    }

    /**
     * Record a DP or settlement payment from the customer and post revenue journal.
     */
    public function recordPayment(ServiceOrder $order, array $data): ServicePayment
    {
        return DB::transaction(function () use ($order, $data) {
            $this->accounting->ensureSystemAccounts();
            $locked = ServiceOrder::lockForUpdate()->findOrFail($order->id);

            if ($locked->status === 'cancelled') {
                throw ValidationException::withMessages([
                    'status' => ['Tidak bisa mencatat pembayaran untuk order servis yang dibatalkan.'],
                ]);
            }

            $amount = round((float) $data['amount'], 2);
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => ['Nominal pembayaran harus lebih dari 0.'],
                ]);
            }

            $currentPaid = (float) $locked->paid_amount;
            $currentFee = (float) $locked->service_fee;

            if ($currentFee > 0 && ($currentPaid + $amount) - $currentFee > 0.01) {
                $remaining = round(max(0, $currentFee - $currentPaid), 2);
                throw ValidationException::withMessages([
                    'amount' => ["Nominal melebihi sisa tagihan servis ({$remaining})."],
                ]);
            }

            $nextFee = $currentFee > 0 ? $currentFee : round($currentPaid + $amount, 2);
            $nextPaid = round($currentPaid + $amount, 2);
            $paymentDate = $data['payment_date'] ?? now()->toDateString();
            $paymentMethod = $data['payment_method'] ?? 'cash';
            $accountId = ! empty($data['account_id'])
                ? Account::findOrFail($data['account_id'])->id
                : $this->accounting->cashAccountForBranch($locked->branch)->id;

            $payment = ServicePayment::create([
                'service_order_id' => $locked->id,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'account_id' => $accountId,
                'notes' => ! empty($data['notes']) ? trim((string) $data['notes']) : null,
                'created_by' => Auth::id(),
            ]);

            $locked->update([
                'service_fee' => $nextFee,
                'paid_amount' => $nextPaid,
                'payment_method' => $paymentMethod,
                'payment_account_id' => $accountId,
                'payment_status' => $this->resolvePaymentStatus($nextFee, $nextPaid),
            ]);

            $this->postRevenueJournal(
                $locked,
                $amount,
                $accountId,
                $paymentDate,
                $nextPaid >= $nextFee ? 'Pelunasan servis' : 'Pembayaran DP servis'
            );

            return $payment->load('account');
        });
    }

    private function resolvePaymentStatus(float $serviceFee, float $paidAmount): string
    {
        if ($paidAmount <= 0) {
            return 'unpaid';
        }
        if ($serviceFee > 0 && $paidAmount >= $serviceFee) {
            return 'paid';
        }

        return 'partial';
    }

    private function generateServiceNumber(Carbon $date): string
    {
        $prefix = 'SRV-' . $date->format('Ymd') . '-';
        $seq = ((int) ServiceOrder::withTrashed()->max('id')) + 1;

        while (ServiceOrder::withTrashed()->where('service_number', $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT))->exists()) {
            $seq++;
        }

        return $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    private function postCostJournal(ServiceOrder $order, float $amount, int $accountId, string $date, string $label): void
    {
        $this->accounting->postJournal(
            $date,
            "{$label} {$order->service_number} ({$order->device_type})",
            [
                ['code' => '6004', 'debit' => $amount, 'memo' => "{$label} {$order->service_number}"],
                ['account_id' => $accountId, 'credit' => $amount, 'memo' => "{$label} {$order->service_number}"],
            ],
            ServiceOrder::class,
            $order->id
        );
    }

    private function postCostReversalJournal(ServiceOrder $order, float $amount, int $accountId, string $date, string $label): void
    {
        $this->accounting->postJournal(
            $date,
            "{$label} {$order->service_number} ({$order->device_type})",
            [
                ['account_id' => $accountId, 'debit' => $amount, 'memo' => "{$label} {$order->service_number}"],
                ['code' => '6004', 'credit' => $amount, 'memo' => "{$label} {$order->service_number}"],
            ],
            ServiceOrder::class,
            $order->id
        );
    }

    private function postRevenueJournal(ServiceOrder $order, float $amount, int $accountId, string $date, string $label): void
    {
        $this->accounting->postJournal(
            $date,
            "{$label} {$order->service_number} ({$order->device_type})",
            [
                ['account_id' => $accountId, 'debit' => $amount, 'memo' => "{$label} {$order->service_number}"],
                ['code' => '4004', 'credit' => $amount, 'memo' => "Pendapatan jasa servis {$order->service_number}"],
            ],
            ServiceOrder::class,
            $order->id
        );
    }
}
