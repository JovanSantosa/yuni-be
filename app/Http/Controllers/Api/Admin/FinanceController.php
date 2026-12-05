<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CapitalMovement;
use App\Models\CashDrawer;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Services\AccountingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinanceController extends Controller
{
    public function accounts(AccountingService $accounting)
    {
        return response()->json([
            'data' => $accounting->computeAccountBalances(),
        ]);
    }

    public function expenses(Request $request)
    {
        $query = Expense::with(['paymentAccount', 'expenseAccount']);
        if ($request->filled('branch') && $request->branch !== 'all') {
            $query->where('branch', $request->branch);
        }

        return response()->json($query->orderByDesc('expense_date')->orderByDesc('id')->paginate(25));
    }

    public function storeExpense(Request $request, AccountingService $accounting)
    {
        $data = $request->validate([
            'branch' => ['required', 'in:room330,room281,general'],
            'account_id' => ['required', 'exists:accounts,id'],
            'expense_account_id' => ['required', 'exists:accounts,id'],
            'amount' => ['required', 'numeric', 'min:1'],
            'expense_date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:255'],
        ]);

        $expense = DB::transaction(function () use ($data, $accounting) {
            $expenseAccount = Account::findOrFail($data['expense_account_id']);
            if ($expenseAccount->type !== 'expense') {
                throw ValidationException::withMessages([
                    'expense_account_id' => [__('admin.finance_expense_account_invalid')],
                ]);
            }

            $expense = Expense::create($data);

            $accounting->postJournal(
                $data['expense_date'],
                "Pengeluaran: {$data['description']}",
                [
                    ['account_id' => $expenseAccount->id, 'debit' => $data['amount'], 'memo' => $data['description']],
                    ['account_id' => $data['account_id'], 'credit' => $data['amount'], 'memo' => $data['description']],
                ],
                Expense::class,
                $expense->id
            );

            return $expense->load(['paymentAccount', 'expenseAccount']);
        });

        return response()->json(['data' => $expense], 201);
    }

    public function capitalMovements()
    {
        return response()->json([
            'data' => CapitalMovement::with('account')->orderByDesc('movement_date')->orderByDesc('id')->get(),
        ]);
    }

    public function storeCapitalMovement(Request $request, AccountingService $accounting)
    {
        $data = $request->validate([
            'type' => ['required', 'in:injection,withdrawal'],
            'account_id' => ['required', 'exists:accounts,id'],
            'amount' => ['required', 'numeric', 'min:1'],
            'movement_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $movement = DB::transaction(function () use ($data, $accounting) {
            $movement = CapitalMovement::create($data);
            $amount = round((float) $data['amount'], 2);

            if ($data['type'] === 'injection') {
                $lines = [
                    ['account_id' => $data['account_id'], 'debit' => $amount, 'memo' => 'Setoran modal owner'],
                    ['code' => '3001', 'credit' => $amount, 'memo' => $data['notes'] ?? 'Suntik modal'],
                ];
                $desc = 'Suntik Modal Owner';
            } else {
                $lines = [
                    ['code' => '3002', 'debit' => $amount, 'memo' => $data['notes'] ?? 'Penarikan prive'],
                    ['account_id' => $data['account_id'], 'credit' => $amount, 'memo' => 'Penarikan dana owner'],
                ];
                $desc = 'Penarikan Prive Owner';
            }

            $accounting->postJournal($data['movement_date'], $desc, $lines, CapitalMovement::class, $movement->id);

            return $movement->load('account');
        });

        return response()->json(['data' => $movement], 201);
    }

    public function cashDrawers(AccountingService $accounting)
    {
        $accounting->ensureSystemAccounts();
        $drawers = CashDrawer::with('account')->orderByDesc('opened_at')->limit(30)->get();

        // Attach current live cash balance for open drawers
        $balances = collect($accounting->computeAccountBalances())->keyBy('id');
        $drawers->transform(function (CashDrawer $drawer) use ($balances) {
            if ($drawer->status === 'open') {
                $drawer->setAttribute('live_account_balance', $balances->get($drawer->account_id)['balance'] ?? 0);
            }

            return $drawer;
        });

        return response()->json(['data' => $drawers]);
    }

    public function openDrawer(Request $request, AccountingService $accounting)
    {
        $data = $request->validate([
            'branch' => ['required', 'in:room330,room281'],
            'opening_cash' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $drawer = DB::transaction(function () use ($data, $accounting) {
            $existing = CashDrawer::where('branch', $data['branch'])
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                throw ValidationException::withMessages([
                    'branch' => [__('admin.finance_drawer_already_open', ['branch' => $data['branch']])],
                ]);
            }

            $cashAccount = $accounting->cashAccountForBranch($data['branch']);
            $balances = collect($accounting->computeAccountBalances())->keyBy('id');
            $ledgerBalance = (float) ($balances->get($cashAccount->id)['balance'] ?? 0);

            return CashDrawer::create([
                'branch' => $data['branch'],
                'account_id' => $cashAccount->id,
                'opened_at' => now(),
                'opening_cash' => $data['opening_cash'] ?? $ledgerBalance,
                'status' => 'open',
                'notes' => $data['notes'] ?? null,
            ]);
        });

        return response()->json(['data' => $drawer->load('account')], 201);
    }

    public function closeDrawer(Request $request, CashDrawer $cashDrawer, AccountingService $accounting)
    {
        $data = $request->validate([
            'actual_cash' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $closedDrawer = DB::transaction(function () use ($cashDrawer, $data, $accounting) {
            $lockedDrawer = CashDrawer::lockForUpdate()->findOrFail($cashDrawer->id);
            if ($lockedDrawer->status !== 'open') {
                throw ValidationException::withMessages(['drawer' => [__('admin.finance_drawer_already_closed')]]);
            }

            $balances = collect($accounting->computeAccountBalances())->keyBy('id');
            $expectedCash = round((float) ($balances->get($lockedDrawer->account_id)['balance'] ?? 0), 2);
            $actualCash = round((float) $data['actual_cash'], 2);

            $lockedDrawer->update([
                'closed_at' => now(),
                'expected_cash' => $expectedCash,
                'actual_cash' => $actualCash,
                'discrepancy' => round($actualCash - $expectedCash, 2),
                'status' => 'closed',
                'notes' => $data['notes'] ?? $lockedDrawer->notes,
            ]);

            return $lockedDrawer;
        });

        return response()->json(['data' => $closedDrawer->load('account')]);
    }

    public function profitLoss(Request $request, AccountingService $accounting)
    {
        $startDate = $request->query('start_date', Carbon::now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', Carbon::now()->endOfMonth()->toDateString());

        return response()->json([
            'data' => $accounting->getProfitAndLoss($startDate, $endDate),
        ]);
    }

    public function balanceSheet(Request $request, AccountingService $accounting)
    {
        $asOfDate = $request->query('as_of_date', Carbon::today()->toDateString());

        return response()->json([
            'data' => $accounting->getBalanceSheet($asOfDate),
        ]);
    }

    public function journals(Request $request)
    {
        $query = JournalEntry::with('lines.account')
            ->orderByDesc('entry_date')
            ->orderByDesc('id');

        if ($request->filled('start_date')) {
            $query->whereDate('entry_date', '>=', $request->query('start_date'));
        }
        if ($request->filled('end_date')) {
            $query->whereDate('entry_date', '<=', $request->query('end_date'));
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('entry_number', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhereHas('lines', function ($lineQ) use ($search) {
                        $lineQ->where('memo', 'like', "%{$search}%")
                            ->orWhereHas('account', function ($accQ) use ($search) {
                                $accQ->where('code', 'like', "%{$search}%")
                                    ->orWhere('name', 'like', "%{$search}%");
                            });
                    });
            });
        }

        return response()->json($query->paginate(30));
    }
}
