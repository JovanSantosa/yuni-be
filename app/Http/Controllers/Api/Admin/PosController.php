<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Services\PosSaleService;
use Illuminate\Http\Request;

class PosController extends Controller
{
    public function sales(Request $request)
    {
        $query = Sale::with([
            'customer' => fn ($q) => $q->withTrashed(),
            'account',
            'items.product',
            'items.productUnit',
            'installmentPlan',
            'tradeIns',
        ]);

        if ($request->filled('branch') && $request->branch !== 'all') {
            $query->where('branch', $request->branch);
        }
        if ($request->filled('payment_type') && $request->payment_type !== 'all') {
            $query->where('payment_type', $request->payment_type);
        }
        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('invoice_number', 'like', "%{$s}%")
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"));
            });
        }

        return response()->json(
            $query->orderByDesc('sale_date')->orderByDesc('id')->paginate(20)
        );
    }

    public function saleShow(Sale $sale)
    {
        return response()->json([
            'data' => $sale->load([
                'customer' => fn ($q) => $q->withTrashed(),
                'account',
                'items.product',
                'items.productUnit',
                'tradeIns.productUnit.product',
                'installmentPlan.payments.account',
                'returns.productUnit',
                'returns.replacementUnit',
            ]),
        ]);
    }

    public function checkout(Request $request, PosSaleService $posService)
    {
        $data = $request->validate([
            'branch' => ['required', 'in:room330,room281'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'sale_date' => ['nullable', 'date'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_type' => ['required', 'in:full,installment'],
            'payment_method' => ['required', 'in:cash,transfer,linepay,mixed'],
            'account_id' => ['nullable', 'exists:accounts,id'],
            'notes' => ['nullable', 'string'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'exists:products,id'],
            'items.*.product_unit_id' => ['nullable', 'exists:product_units,id'],
            'items.*.qty' => ['nullable', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.warranty_days' => ['nullable', 'integer', 'min:0'],

            'trade_ins' => ['nullable', 'array'],
            'trade_ins.*.product_id' => ['required_with:trade_ins', 'exists:products,id'],
            'trade_ins.*.agreed_value' => ['required_with:trade_ins', 'numeric', 'min:0'],
            'trade_ins.*.imei_1' => ['nullable', 'string', 'max:30'],
            'trade_ins.*.imei_2' => ['nullable', 'string', 'max:30'],
            'trade_ins.*.storage' => ['nullable', 'string', 'max:30'],
            'trade_ins.*.color' => ['nullable', 'string', 'max:50'],
            'trade_ins.*.battery_health' => ['nullable', 'integer', 'min:0', 'max:100'],
            'trade_ins.*.cosmetic_grade' => ['nullable', 'string', 'max:40'],
            'trade_ins.*.icloud_status' => ['nullable', 'string', 'max:40'],
            'trade_ins.*.condition_notes' => ['nullable', 'string'],
            'trade_ins.*.selling_price' => ['nullable', 'numeric', 'min:0'],

            'installment' => ['nullable', 'array'],
            'installment.dp_amount' => ['nullable', 'numeric', 'min:0'],
            'installment.tenor_months' => ['nullable', 'integer', 'min:1', 'max:60'],
            'installment.admin_fee' => ['nullable', 'numeric', 'min:0'],
            'installment.notes' => ['nullable', 'string'],
        ]);

        $sale = $posService->checkout($data);

        return response()->json(['data' => $sale], 201);
    }

    public function processReturn(Request $request, Sale $sale, PosSaleService $posService)
    {
        $data = $request->validate([
            'sale_item_id' => ['required', 'exists:sale_items,id'],
            'return_type' => ['required', 'in:refund,exchange'],
            'reason' => ['required', 'string', 'max:255'],
            'restock' => ['boolean'],
            'refund_amount' => ['nullable', 'numeric', 'min:0'],
            'account_id' => ['nullable', 'exists:accounts,id'],
            'replacement_unit_id' => ['required_if:return_type,exchange', 'nullable', 'exists:product_units,id'],
        ]);

        $return = $posService->processReturn($sale, $data);

        return response()->json([
            'message' => 'Retur / klaim garansi berhasil diproses.',
            'data' => $return,
        ], 201);
    }
}
