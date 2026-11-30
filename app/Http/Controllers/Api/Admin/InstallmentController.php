<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\InstallmentPlan;
use App\Services\PosSaleService;
use Illuminate\Http\Request;

class InstallmentController extends Controller
{
    public function index(Request $request)
    {
        $query = InstallmentPlan::with([
            'sale',
            'customer' => fn ($q) => $q->withTrashed(),
            'payments.account',
        ]);

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        return response()->json(
            $query->orderByRaw("CASE WHEN status = 'overdue' THEN 0 WHEN status = 'active' THEN 1 ELSE 2 END")
                ->orderBy('next_due_date')
                ->paginate(20)
        );
    }

    public function show(InstallmentPlan $installment)
    {
        return response()->json([
            'data' => $installment->load([
                'sale.items.product',
                'sale.items.productUnit',
                'customer' => fn ($q) => $q->withTrashed(),
                'payments.account',
            ]),
        ]);
    }

    public function pay(Request $request, InstallmentPlan $installment, PosSaleService $posService)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'payment_date' => ['required', 'date'],
            'account_id' => ['required', 'exists:accounts,id'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $payment = $posService->payInstallment($installment, $data);

        return response()->json([
            'message' => 'Pembayaran angsuran berhasil dicatat.',
            'data' => $payment,
            'plan' => $installment->fresh()->load('payments.account'),
        ]);
    }
}
