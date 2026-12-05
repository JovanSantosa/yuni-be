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
        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }
        if ($request->filled('start_date')) {
            $query->whereDate('sale_date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('sale_date', '<=', $request->end_date);
        }
        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('invoice_number', 'like', "%{$s}%")
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"));
            });
        }

        $completedBase = (clone $query)->where('status', 'completed');
        $totalRevenue = round((float) (clone $completedBase)->sum('total_amount'), 2);
        $totalCogs = round((float) (clone $completedBase)->sum('total_cogs'), 2);
        $grossProfit = round((float) (clone $completedBase)->sum('gross_profit'), 2);
        $totalPaid = round((float) (clone $completedBase)->sum('paid_amount'), 2);
        $totalTradeInPayout = round((float) (clone $completedBase)
            ->selectRaw('COALESCE(SUM(CASE WHEN trade_in_amount > total_amount THEN trade_in_amount - total_amount ELSE 0 END), 0) as payout_total')
            ->value('payout_total'), 2);
        $totalDiscount = round((float) (clone $completedBase)->sum('discount_amount'), 2);
        $completedCount = (clone $completedBase)->count();

        $refundedBase = (clone $query)->where('status', 'refunded');
        $refundedCount = (clone $refundedBase)->count();
        $refundedAmount = round((float) (clone $refundedBase)->sum('total_amount'), 2);

        $summary = [
            'completed_count' => $completedCount,
            'refunded_count' => $refundedCount,
            'total_revenue' => $totalRevenue,
            'total_cogs' => $totalCogs,
            'gross_profit' => $grossProfit,
            'total_paid' => $totalPaid,
            'total_trade_in_payout' => $totalTradeInPayout,
            'total_discount' => $totalDiscount,
            'refunded_amount' => $refundedAmount,
            'profit_margin' => $totalRevenue > 0 ? round(($grossProfit / $totalRevenue) * 100, 1) : 0.0,
        ];

        $perPage = max(1, min((int) ($request->per_page ?? 20), 100));
        $paginated = $query->orderByDesc('sale_date')->orderByDesc('id')->paginate($perPage);

        return response()->json(array_merge($paginated->toArray(), [
            'summary' => $summary,
        ]));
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
