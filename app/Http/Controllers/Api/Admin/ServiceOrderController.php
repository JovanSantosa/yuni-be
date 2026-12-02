<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ServiceOrder;
use App\Services\ServiceOrderService;
use Illuminate\Http\Request;

class ServiceOrderController extends Controller
{
    public function index(Request $request)
    {
        $query = ServiceOrder::with(['customer', 'costAccount', 'paymentAccount', 'payments.account']);

        if ($request->filled('branch') && $request->branch !== 'all') {
            $query->where('branch', $request->branch);
        }

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        if ($request->filled('payment_status') && $request->payment_status !== 'all') {
            $query->where('payment_status', $request->payment_status);
        }

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('service_number', 'like', "%{$s}%")
                    ->orWhere('device_type', 'like', "%{$s}%")
                    ->orWhere('imei_or_sn', 'like', "%{$s}%")
                    ->orWhere('service_description', 'like', "%{$s}%")
                    ->orWhereHas('customer', function ($cq) use ($s) {
                        $cq->where('name', 'like', "%{$s}%")
                            ->orWhere('phone', 'like', "%{$s}%")
                            ->orWhere('whatsapp', 'like', "%{$s}%");
                    });
            });
        }

        $summaryBase = ServiceOrder::query()
            ->when($request->filled('branch') && $request->branch !== 'all', fn ($q) => $q->where('branch', $request->branch))
            ->where('status', '!=', 'cancelled');

        $summary = [
            'active_count' => (clone $summaryBase)->whereIn('status', ['queued', 'in_progress', 'completed'])->count(),
            'unpaid_count' => (clone $summaryBase)->whereIn('payment_status', ['unpaid', 'partial'])->count(),
            'total_paid' => round((float) (clone $summaryBase)->sum('paid_amount'), 2),
            'total_cost' => round((float) (clone $summaryBase)->sum('service_cost'), 2),
            'total_fee' => round((float) (clone $summaryBase)->sum('service_fee'), 2),
        ];
        $summary['net_profit'] = round($summary['total_paid'] - $summary['total_cost'], 2);

        $perPage = max(1, min((int) ($request->per_page ?? 20), 100));
        $paginated = $query->orderByDesc('received_at')->orderByDesc('id')->paginate($perPage);

        return response()->json(array_merge($paginated->toArray(), [
            'summary' => $summary,
        ]));
    }

    public function store(Request $request, ServiceOrderService $service)
    {
        $data = $request->validate([
            'branch' => ['required', 'in:room330,room281'],
            'customer_id' => ['required', 'exists:customers,id'],
            'device_type' => ['required', 'string', 'max:120'],
            'imei_or_sn' => ['nullable', 'string', 'max:60'],
            'service_description' => ['required', 'string'],
            'account_security_note' => ['nullable', 'string'],
            'service_cost' => ['nullable', 'numeric', 'min:0'],
            'cost_account_id' => ['nullable', 'exists:accounts,id'],
            'service_fee' => ['nullable', 'numeric', 'min:0'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'in:cash,transfer,linepay,mixed'],
            'payment_account_id' => ['nullable', 'exists:accounts,id'],
            'status' => ['nullable', 'in:queued,in_progress,completed,picked_up,cancelled'],
            'received_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $order = $service->create($data);

        return response()->json([
            'message' => 'Order servis berhasil dicatat.',
            'data' => $order,
        ], 201);
    }

    public function show(ServiceOrder $serviceOrder)
    {
        return response()->json([
            'data' => $serviceOrder->load(['customer', 'costAccount', 'paymentAccount', 'payments.account']),
        ]);
    }

    public function update(Request $request, ServiceOrder $serviceOrder, ServiceOrderService $service)
    {
        $data = $request->validate([
            'branch' => ['sometimes', 'in:room330,room281'],
            'customer_id' => ['sometimes', 'exists:customers,id'],
            'device_type' => ['sometimes', 'string', 'max:120'],
            'imei_or_sn' => ['nullable', 'string', 'max:60'],
            'service_description' => ['sometimes', 'string'],
            'account_security_note' => ['nullable', 'string'],
            'service_cost' => ['sometimes', 'numeric', 'min:0'],
            'cost_account_id' => ['nullable', 'exists:accounts,id'],
            'service_fee' => ['sometimes', 'numeric', 'min:0'],
            'status' => ['sometimes', 'in:queued,in_progress,completed,picked_up,cancelled'],
            'notes' => ['nullable', 'string'],
        ]);

        $updated = $service->update($serviceOrder, $data);

        return response()->json([
            'message' => 'Data servis berhasil diperbarui.',
            'data' => $updated,
        ]);
    }

    public function storePayment(Request $request, ServiceOrder $serviceOrder, ServiceOrderService $service)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'payment_date' => ['nullable', 'date'],
            'payment_method' => ['required', 'in:cash,transfer,linepay,mixed'],
            'account_id' => ['required', 'exists:accounts,id'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $payment = $service->recordPayment($serviceOrder, $data);

        return response()->json([
            'message' => 'Pembayaran servis berhasil dicatat.',
            'data' => $payment,
            'order' => $serviceOrder->fresh()->load(['customer', 'costAccount', 'paymentAccount', 'payments.account']),
        ], 201);
    }

    public function destroy(ServiceOrder $serviceOrder)
    {
        if ((float) $serviceOrder->paid_amount > 0 || (float) $serviceOrder->cost_journaled_amount > 0) {
            return response()->json([
                'message' => 'Order servis yang sudah memiliki transaksi pembayaran atau modal kas tidak bisa dihapus. Ubah status menjadi Batal jika diperlukan.',
            ], 422);
        }

        $serviceOrder->delete();

        return response()->json(['message' => 'Order servis berhasil dihapus.']);
    }
}
