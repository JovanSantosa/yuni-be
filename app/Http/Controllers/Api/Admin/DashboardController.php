<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\InstallmentPlan;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\ServicePayment;
use App\Models\Setting;
use App\Services\AccountingService;
use App\Services\InventorySyncService;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public function index(InventorySyncService $inventorySync, AccountingService $accounting)
    {
        $lowThreshold = (int) Setting::get('low_stock_threshold', 3);
        $today = Carbon::today()->toDateString();
        $monthStart = Carbon::now()->startOfMonth()->toDateString();
        $monthEnd = Carbon::now()->endOfMonth()->toDateString();

        $todayActiveSalesQuery = Sale::whereDate('sale_date', $today)
            ->where(function ($q) {
                $q->whereIn('status', ['completed', 'partial_refund'])
                    ->orWhere(function ($rq) {
                        $rq->where('status', 'refunded')
                            ->whereHas('returns', fn ($retQ) => $retQ->where('return_type', 'refund'));
                    });
            });
        $todayReturnedSaleIds = (clone $todayActiveSalesQuery)
            ->whereIn('status', ['partial_refund', 'refunded'])
            ->pluck('id');
        $todayRefundedAmount = $todayReturnedSaleIds->isNotEmpty()
            ? (float) SaleReturn::whereIn('sale_id', $todayReturnedSaleIds)
                ->where('return_type', 'refund')
                ->sum('refund_amount')
            : 0.0;
        $todaySales = max(0.0, (float) (clone $todayActiveSalesQuery)->sum('total_amount') - $todayRefundedAmount);
        $todayServicePayments = (float) ServicePayment::whereDate('payment_date', $today)->sum('amount');

        $monthPnl = $accounting->getProfitAndLoss($monthStart, $monthEnd);

        $activeReceivables = (float) InstallmentPlan::whereIn('status', ['active', 'overdue'])->sum('remaining_balance');
        $overdueInstallments = InstallmentPlan::where('status', 'active')
            ->whereDate('next_due_date', '<', $today)
            ->count()
            + InstallmentPlan::where('status', 'overdue')->count();

        $supplierDebt = (float) Purchase::where('remaining_debt', '>', 0)->sum('remaining_debt');

        return response()->json([
            'data' => [
                'total_products' => Product::count(),
                'total_categories' => Category::count(),
                'out_of_stock' => Product::where('stock', '<=', 0)->count(),
                'low_stock' => Product::where('stock', '>', 0)->where('stock', '<=', $lowThreshold)->count(),
                'featured_products' => Product::where('is_featured', true)->count(),
                // ERP Metrics (TWD)
                'available_units_count' => ProductUnit::where('status', 'available')->count(),
                'inventory_asset_value' => $inventorySync->totalInventoryValuation(),
                'today_revenue' => round($todaySales + $todayServicePayments, 2),
                'month_revenue' => $monthPnl['revenue']['net_revenue'],
                'month_gross_profit' => $monthPnl['gross_profit'],
                'month_net_profit' => $monthPnl['net_profit'],
                'active_receivables' => round($activeReceivables, 2),
                'overdue_installments_count' => $overdueInstallments,
                'supplier_debt_balance' => round($supplierDebt, 2),
            ],
        ]);
    }
}
