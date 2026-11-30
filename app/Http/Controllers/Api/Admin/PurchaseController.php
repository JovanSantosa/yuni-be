<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Services\PurchaseService;
use Illuminate\Http\Request;

class PurchaseController extends Controller
{
    public function index(Request $request)
    {
        $query = Purchase::with([
            'supplier' => fn ($q) => $q->withTrashed(),
            'customer' => fn ($q) => $q->withTrashed(),
            'items.product',
            'payments',
        ]);

        if ($request->filled('payment_status') && $request->payment_status !== 'all') {
            $query->where('payment_status', $request->payment_status);
        }
        if ($request->filled('branch') && $request->branch !== 'all') {
            $query->where('branch', $request->branch);
        }

        return response()->json(
            $query->orderByDesc('purchase_date')->orderByDesc('id')->paginate(20)
        );
    }

    public function show(Purchase $purchase)
    {
        return response()->json([
            'data' => $purchase->load([
                'supplier' => fn ($q) => $q->withTrashed(),
                'customer' => fn ($q) => $q->withTrashed(),
                'account',
                'items.product',
                'items.units',
                'payments.account',
            ]),
        ]);
    }

    public function store(Request $request, PurchaseService $purchaseService)
    {
        $data = $request->validate([
            'source_type' => ['required', 'in:supplier,customer_buyback,opening_stock'],
            'supplier_id' => ['nullable', 'exists:suppliers,id'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'branch' => ['required', 'in:room330,room281'],
            'purchase_date' => ['required', 'date'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'account_id' => ['nullable', 'exists:accounts,id'],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.qty' => ['nullable', 'integer', 'min:1'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.units' => ['nullable', 'array'],
            'items.*.units.*.imei_1' => ['nullable', 'string', 'max:30'],
            'items.*.units.*.imei_2' => ['nullable', 'string', 'max:30'],
            'items.*.units.*.serial_number' => ['nullable', 'string', 'max:60'],
            'items.*.units.*.storage' => ['nullable', 'string', 'max:30'],
            'items.*.units.*.ram' => ['nullable', 'string', 'max:30'],
            'items.*.units.*.color' => ['nullable', 'string', 'max:50'],
            'items.*.units.*.region_code' => ['nullable', 'string', 'max:20'],
            'items.*.units.*.condition' => ['nullable', 'in:new,used'],
            'items.*.units.*.battery_health' => ['nullable', 'integer', 'min:0', 'max:100'],
            'items.*.units.*.cosmetic_grade' => ['nullable', 'string', 'max:40'],
            'items.*.units.*.completeness' => ['nullable', 'string', 'max:60'],
            'items.*.units.*.icloud_status' => ['nullable', 'string', 'max:40'],
            'items.*.units.*.condition_notes' => ['nullable', 'string'],
            'items.*.units.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.units.*.selling_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.units.*.warranty_days' => ['nullable', 'integer', 'min:0'],
        ]);

        $purchase = $purchaseService->createPurchase($data);

        return response()->json(['data' => $purchase], 201);
    }

    public function payDebt(Request $request, Purchase $purchase, PurchaseService $purchaseService)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'payment_date' => ['required', 'date'],
            'account_id' => ['required', 'exists:accounts,id'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $payment = $purchaseService->payDebt($purchase, $data);

        return response()->json([
            'message' => 'Pembayaran hutang berhasil dicatat.',
            'data' => $payment,
            'purchase' => $purchase->fresh()->load('payments.account'),
        ]);
    }
}
