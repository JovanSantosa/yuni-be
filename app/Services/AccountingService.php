<?php

namespace App\Services;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use Database\Seeders\AccountSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AccountingService
{
    public function ensureSystemAccounts(): void
    {
        if (! Account::where('code', '1001')->exists() || ! Account::where('code', '4004')->exists()) {
            (new AccountSeeder())->run();
        }
    }

    public function accountByCode(string $code): Account
    {
        $this->ensureSystemAccounts();

        return Account::where('code', $code)->firstOrFail();
    }

    public function cashAccountForBranch(string $branch): Account
    {
        return $this->accountByCode($branch === 'room281' ? '1002' : '1001');
    }

    /**
     * Post a strictly balanced double-entry journal entry.
     *
     * @param  array<int, array{account_id?: int, code?: string, debit?: float, credit?: float, memo?: string}>  $lines
     */
    public function postJournal(
        string $date,
        string $description,
        array $lines,
        ?string $refType = null,
        ?int $refId = null
    ): JournalEntry {
        $this->ensureSystemAccounts();

        $normalizedLines = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach ($lines as $line) {
            $debit = round((float) ($line['debit'] ?? 0), 2);
            $credit = round((float) ($line['credit'] ?? 0), 2);

            if ($debit <= 0 && $credit <= 0) {
                continue;
            }

            $accountId = $line['account_id'] ?? $this->accountByCode($line['code'])->id;

            $normalizedLines[] = [
                'account_id' => $accountId,
                'debit' => $debit,
                'credit' => $credit,
                'memo' => $line['memo'] ?? null,
            ];

            $totalDebit += $debit;
            $totalCredit += $credit;
        }

        if (empty($normalizedLines)) {
            throw new InvalidArgumentException('Journal entry must have at least one non-zero line.');
        }

        if (abs($totalDebit - $totalCredit) > 0.01) {
            throw new InvalidArgumentException(
                "Unbalanced journal entry: debit ({$totalDebit}) != credit ({$totalCredit})."
            );
        }

        $prefix = 'JRN-' . date('Ymd', strtotime($date)) . '-';
        $seq = ((int) JournalEntry::max('id')) + 1;
        while (JournalEntry::where('entry_number', $prefix . str_pad((string) $seq, 5, '0', STR_PAD_LEFT))->exists()) {
            $seq++;
        }
        $entryNumber = $prefix . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);

        $entry = JournalEntry::create([
            'entry_number' => $entryNumber,
            'entry_date' => $date,
            'reference_type' => $refType,
            'reference_id' => $refId,
            'description' => $description,
            'created_by' => Auth::id(),
        ]);

        foreach ($normalizedLines as $lineData) {
            JournalLine::create(array_merge($lineData, [
                'journal_entry_id' => $entry->id,
            ]));
        }

        return $entry->load('lines.account');
    }

    /**
     * Compute account balances either within a date range (P&L) or cumulatively up to a date (Balance Sheet).
     */
    public function computeAccountBalances(?string $startDate = null, ?string $endDate = null): array
    {
        $this->ensureSystemAccounts();

        $query = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->select(
                'journal_lines.account_id',
                DB::raw('COALESCE(SUM(journal_lines.debit), 0) as total_debit'),
                DB::raw('COALESCE(SUM(journal_lines.credit), 0) as total_credit')
            )
            ->groupBy('journal_lines.account_id');

        if ($startDate) {
            $query->whereDate('journal_entries.entry_date', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('journal_entries.entry_date', '<=', $endDate);
        }

        $sums = $query->get()->keyBy('account_id');

        return Account::orderBy('code')->get()->map(function (Account $account) use ($sums) {
            $row = $sums->get($account->id);
            $debit = (float) ($row->total_debit ?? 0);
            $credit = (float) ($row->total_credit ?? 0);

            $isDebitNormal = in_array($account->type, ['asset', 'cogs', 'expense'], true)
                || $account->subtype === 'contra_revenue'
                || $account->subtype === 'drawing';

            $balance = $isDebitNormal ? ($debit - $credit) : ($credit - $debit);

            return [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'subtype' => $account->subtype,
                'branch' => $account->branch,
                'debit' => round($debit, 2),
                'credit' => round($credit, 2),
                'balance' => round($balance, 2),
            ];
        })->all();
    }

    /**
     * Generate Income Statement (Laba Rugi) for a date range.
     */
    public function getProfitAndLoss(string $startDate, string $endDate): array
    {
        $balances = collect($this->computeAccountBalances($startDate, $endDate));

        $salesRevenue = (float) ($balances->firstWhere('code', '4001')['balance'] ?? 0);
        $installmentFeeRevenue = (float) ($balances->firstWhere('code', '4002')['balance'] ?? 0);
        $serviceRevenue = (float) ($balances->firstWhere('code', '4004')['balance'] ?? 0);
        $salesDiscountAndReturn = (float) ($balances->firstWhere('code', '4003')['balance'] ?? 0);

        $netRevenue = round($salesRevenue + $installmentFeeRevenue + $serviceRevenue - $salesDiscountAndReturn, 2);
        $cogs = round((float) ($balances->firstWhere('code', '5001')['balance'] ?? 0), 2);
        $grossProfit = round($netRevenue - $cogs, 2);

        $expenseAccounts = $balances->where('type', 'expense')->values()->all();
        $totalExpenses = round((float) collect($expenseAccounts)->sum('balance'), 2);
        $netProfit = round($grossProfit - $totalExpenses, 2);

        return [
            'period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'revenue' => [
                'sales' => $salesRevenue,
                'installment_fees' => $installmentFeeRevenue,
                'service_revenue' => $serviceRevenue,
                'discounts_and_returns' => $salesDiscountAndReturn,
                'net_revenue' => $netRevenue,
            ],
            'cogs' => $cogs,
            'gross_profit' => $grossProfit,
            'expenses' => $expenseAccounts,
            'total_expenses' => $totalExpenses,
            'net_profit' => $netProfit,
        ];
    }

    /**
     * Generate Balance Sheet (Neraca Bisnis) as of a target date.
     */
    public function getBalanceSheet(string $asOfDate): array
    {
        $balances = collect($this->computeAccountBalances(null, $asOfDate));

        $assets = $balances->where('type', 'asset')->values();
        $liabilities = $balances->where('type', 'liability')->values();

        $paidInCapital = (float) ($balances->firstWhere('code', '3001')['balance'] ?? 0);
        $drawings = (float) ($balances->firstWhere('code', '3002')['balance'] ?? 0);
        $retainedEarnings = (float) ($balances->firstWhere('code', '3003')['balance'] ?? 0);

        $pnlAllTime = $this->getProfitAndLoss('1970-01-01', $asOfDate);
        $currentNetProfit = $pnlAllTime['net_profit'];

        $totalAssets = round((float) $assets->sum('balance'), 2);
        $totalLiabilities = round((float) $liabilities->sum('balance'), 2);
        $totalEquity = round($paidInCapital - $drawings + $retainedEarnings + $currentNetProfit, 2);
        $totalLiabilitiesAndEquity = round($totalLiabilities + $totalEquity, 2);

        return [
            'as_of_date' => $asOfDate,
            'assets' => [
                'accounts' => $assets->all(),
                'total' => $totalAssets,
            ],
            'liabilities' => [
                'accounts' => $liabilities->all(),
                'total' => $totalLiabilities,
            ],
            'equity' => [
                'paid_in_capital' => $paidInCapital,
                'drawings' => $drawings,
                'retained_earnings' => $retainedEarnings,
                'current_net_profit' => $currentNetProfit,
                'total' => $totalEquity,
            ],
            'total_liabilities_and_equity' => $totalLiabilitiesAndEquity,
            'is_balanced' => abs($totalAssets - $totalLiabilitiesAndEquity) < 0.01,
        ];
    }
}
