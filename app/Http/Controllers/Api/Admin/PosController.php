<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Sale;
use App\Models\SaleReturn;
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
            'returns',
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

        $activeCountBase = (clone $query)->whereIn('status', ['completed', 'partial_refund']);
        $activeFinancialBase = (clone $query)->where(function ($q) {
            $q->whereIn('status', ['completed', 'partial_refund'])
                ->orWhere(function ($rq) {
                    $rq->where('status', 'refunded')
                        ->whereHas('returns', fn ($retQ) => $retQ->where('return_type', 'refund'));
                });
        });

        $returnedSaleIds = (clone $query)
            ->whereIn('status', ['partial_refund', 'refunded'])
            ->whereHas('returns', fn ($q) => $q->where('return_type', 'refund'))
            ->pluck('id');

        $returnRefundRevenue = 0.0;
        $returnCashRefund = 0.0;
        $returnedCogs = 0.0;

        if ($returnedSaleIds->isNotEmpty()) {
            $refundRows = SaleReturn::with(['saleItem', 'productUnit'])
                ->whereIn('sale_id', $returnedSaleIds)
                ->where('return_type', 'refund')
                ->get();

            $cogsLookup = $this->buildReturnCogsLookup($refundRows->pluck('id')->all());

            $returnRefundRevenue = round((float) $refundRows->sum('refund_amount'), 2);
            $returnCashRefund = round((float) $refundRows->whereNotNull('account_id')->sum('refund_amount'), 2);
            $returnedCogs = round((float) $refundRows->sum(fn (SaleReturn $ret) => $this->resolveReturnedCogs($ret, $cogsLookup)), 2);
        }

        $totalRevenue = round((float) (clone $activeFinancialBase)->sum('total_amount') - $returnRefundRevenue, 2);
        $totalCogs = round((float) (clone $activeFinancialBase)->sum('total_cogs') - $returnedCogs, 2);
        $grossProfit = round((float) (clone $activeFinancialBase)->sum('gross_profit') - $returnRefundRevenue + $returnedCogs, 2);
        $totalPaid = round(max(0, (float) (clone $activeFinancialBase)->sum('paid_amount') - $returnCashRefund), 2);
        $totalTradeInPayout = round((float) (clone $activeCountBase)
            ->selectRaw('COALESCE(SUM(CASE WHEN trade_in_amount > total_amount THEN trade_in_amount - total_amount ELSE 0 END), 0) as payout_total')
            ->value('payout_total'), 2);
        $totalDiscount = round((float) (clone $activeCountBase)->sum('discount_amount'), 2);
        $completedCount = (clone $activeCountBase)->count();

        $legacyRefundedBase = (clone $query)
            ->where('status', 'refunded')
            ->whereDoesntHave('returns', fn ($q) => $q->where('return_type', 'refund'));
        $refundedCount = (clone $query)->whereIn('status', ['refunded', 'partial_refund'])->count();
        $refundedAmount = round((float) (clone $legacyRefundedBase)->sum('total_amount') + $returnRefundRevenue, 2);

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
        $paginated = $query->with(['returns.saleItem', 'returns.productUnit'])
            ->orderByDesc('sale_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        $pageReturnIds = $paginated->getCollection()
            ->flatMap(fn (Sale $s) => $s->returns->where('return_type', 'refund')->pluck('id'))
            ->unique()
            ->values()
            ->all();
        $pageCogsLookup = $this->buildReturnCogsLookup($pageReturnIds);

        $paginated->getCollection()->transform(function (Sale $s) use ($pageCogsLookup) {
            $refunds = $s->returns->where('return_type', 'refund');
            if ($s->status === 'refunded' && $refunds->isEmpty()) {
                $s->setAttribute('net_total_amount', 0.0);
                $s->setAttribute('net_total_cogs', 0.0);
                $s->setAttribute('net_gross_profit', 0.0);

                return $s;
            }

            $refundSum = round((float) $refunds->sum('refund_amount'), 2);
            $cogsBackSum = round((float) $refunds->sum(fn (SaleReturn $ret) => $this->resolveReturnedCogs($ret, $pageCogsLookup)), 2);

            $s->setAttribute('net_total_amount', round((float) $s->total_amount - $refundSum, 2));
            $s->setAttribute('net_total_cogs', round((float) $s->total_cogs - $cogsBackSum, 2));
            $s->setAttribute('net_gross_profit', round((float) $s->gross_profit - $refundSum + $cogsBackSum, 2));

            return $s;
        });

        return response()->json(array_merge($paginated->toArray(), [
            'summary' => $summary,
        ]));
    }

    /**
     * @param  array<int, int|string>  $returnIds
     * @return array{journaled: \Illuminate\Support\Collection, cogs_by_id: \Illuminate\Support\Collection}
     */
    private function buildReturnCogsLookup(array $returnIds): array
    {
        if (empty($returnIds)) {
            return ['journaled' => collect(), 'cogs_by_id' => collect()];
        }

        $cogsById = JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.reference_type', SaleReturn::class)
            ->whereIn('journal_entries.reference_id', $returnIds)
            ->where('accounts.code', '5001')
            ->selectRaw('journal_entries.reference_id as return_id, SUM(journal_lines.credit) as cogs_back')
            ->groupBy('journal_entries.reference_id')
            ->pluck('cogs_back', 'return_id');

        $journaled = JournalEntry::query()
            ->where('reference_type', SaleReturn::class)
            ->whereIn('reference_id', $returnIds)
            ->pluck('reference_id')
            ->flip();

        return ['journaled' => $journaled, 'cogs_by_id' => $cogsById];
    }

    private function resolveReturnedCogs(SaleReturn $ret, array $lookup): float
    {
        if ($lookup['journaled']->has($ret->id)) {
            return (float) ($lookup['cogs_by_id'][$ret->id] ?? 0.0);
        }
        if ($ret->productUnit && $ret->productUnit->status === 'returned') {
            return 0.0;
        }

        return $ret->saleItem
            ? (float) $ret->saleItem->unit_cogs * ($ret->saleItem->product_unit_id ? 1 : (int) $ret->saleItem->qty)
            : 0.0;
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
            'trade_ins.*.serial_number' => ['nullable', 'string', 'max:60'],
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
            'sale_item_id' => ['required_without:sale_item_ids', 'nullable', 'exists:sale_items,id'],
            'sale_item_ids' => ['required_without:sale_item_id', 'nullable', 'array', 'min:1'],
            'sale_item_ids.*' => ['integer', 'distinct', 'exists:sale_items,id'],
            'return_type' => ['required', 'in:refund,exchange'],
            'reason' => ['required', 'string', 'max:255'],
            'restock' => ['boolean'],
            'refund_amount' => ['nullable', 'numeric', 'min:0'],
            'account_id' => ['nullable', 'exists:accounts,id'],
            'replacement_unit_id' => ['required_if:return_type,exchange', 'nullable', 'exists:product_units,id'],
        ]);

        if (! empty($data['sale_item_ids']) && count($data['sale_item_ids']) > 1) {
            $returns = $posService->processReturnBatch($sale, $data);

            return response()->json([
                'message' => __('admin.return_batch_success', ['count' => count($returns)]),
                'data' => $returns[0],
                'returns' => $returns,
            ], 201);
        }

        if (empty($data['sale_item_id']) && ! empty($data['sale_item_ids'])) {
            $data['sale_item_id'] = $data['sale_item_ids'][0];
        }

        $return = $posService->processReturn($sale, $data);

        return response()->json([
            'message' => __('admin.return_single_success'),
            'data' => $return,
        ], 201);
    }
}
