<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\BankAccount;
use App\Models\Member;
use App\Models\Transaction;
use App\Recurring\RecurringState;
use App\Reports\CategoryAmount;
use App\Reports\MonthlySummary;
use App\Reports\MonthlySummaryData;
use App\Transactions\TransactionFilter;
use Illuminate\Support\Collection;

final readonly class MonthlyExport
{
    public function __construct(private MonthlySummary $monthlySummary) {}

    public function contents(TransactionFilter $filter): string
    {
        $summary = $this->monthlySummary->build($filter);
        $transactions = $filter->apply(Transaction::query())
            ->with(['bankAccount.member', 'category', 'recurringPayment'])
            ->orderBy('booked_on')
            ->orderBy('id')
            ->get();

        return Workbook::render(function (Workbook $workbook) use ($filter, $summary, $transactions): void {
            $this->writeSummary($workbook, $filter, $summary);
            $this->writeFixedExpenses($workbook, $summary);
            $this->writeVariableExpenses($workbook, $summary);
            $this->writeTransactions($workbook, $transactions);
        });
    }

    private function writeSummary(Workbook $workbook, TransactionFilter $filter, MonthlySummaryData $summary): void
    {
        $workbook->sheet(__('Summary'), [34, 20, 20, 20, 20, 20]);

        $workbook->row(Workbook::text(__('Period'), bold: true), Workbook::text($filter->month->locale(app()->getLocale())->isoFormat('MMMM YYYY')));
        $workbook->row(Workbook::text(__('Owner'), bold: true), Workbook::text($this->ownerLabel($filter)));
        $workbook->row(Workbook::text(__('Bank account'), bold: true), Workbook::text($this->accountLabel($filter)));
        $workbook->blankRow();

        $workbook->headings(__('Summary'), __('Amount'));

        $figures = [
            [__('Incomes'), $summary->current->income],
            [__('Expenses'), $summary->current->expenses],
            [__('Balance'), $summary->current->balance()],
            [__('Saved'), $summary->current->saved],
            [__('Invested'), $summary->current->invested],
            [__('Account movement'), $summary->current->movement],
            [__('Fixed expenses'), $summary->fixedExpenses],
            [__('Left after fixed costs'), $summary->leftAfterFixed()],
        ];

        foreach ($figures as [$label, $amount]) {
            $workbook->row(Workbook::text($label), Workbook::amount($amount));
        }

        $workbook->blankRow();
        $this->writeCategories($workbook, __('Expenses by category'), $summary->expenseCategories);
        $workbook->blankRow();
        $this->writeCategories($workbook, __('Incomes by category'), $summary->incomeCategories);

        if ($summary->owners === []) {
            return;
        }

        $workbook->blankRow();
        $workbook->headings(__('Owner'), __('Incomes'), __('Expenses'), __('Balance'), __('Transfers out'), __('Transfers in'));

        foreach ($summary->owners as $owner) {
            $workbook->row(
                Workbook::text($owner->name),
                Workbook::amount($owner->totals->income),
                Workbook::amount($owner->totals->expenses),
                Workbook::amount($owner->totals->balance()),
                Workbook::amount($owner->transfersOut),
                Workbook::amount($owner->transfersIn),
            );
        }
    }

    private function writeFixedExpenses(Workbook $workbook, MonthlySummaryData $summary): void
    {
        $workbook->sheet(__('Fixed expenses'), [34, 26, 26, 16, 18, 18]);

        [$transfers, $expenses] = collect($summary->dueRecurring())
            ->partition(fn (RecurringState $state): bool => $state->payment->kind->isTransfer());

        $this->writeRecurring($workbook, __('Recurring payment'), $expenses);
        $workbook->row(
            Workbook::text(__('Fixed expenses in total (paid, or expected while unpaid)'), bold: true),
            Workbook::text(null),
            Workbook::text(null),
            Workbook::text(null),
            Workbook::text(null),
            Workbook::amount($summary->fixedExpenses, bold: true),
        );

        if ($transfers->isNotEmpty()) {
            $workbook->blankRow();
            $this->writeRecurring($workbook, __('Regular transfer (not an expense)'), $transfers);
        }
    }

    /**
     * @param  Collection<int, RecurringState>  $states
     */
    private function writeRecurring(Workbook $workbook, string $heading, Collection $states): void
    {
        $workbook->headings($heading, __('Category'), __('Bank account'), __('Status'), __('Expected'), __('Paid'));

        foreach ($states as $state) {
            $workbook->row(
                Workbook::text($state->payment->name),
                Workbook::text($state->payment->category?->name),
                Workbook::text($state->payment->bankAccount->name),
                Workbook::text($state->status->label()),
                Workbook::amount($state->payment->amount),
                Workbook::amount($state->status->isSettled() ? $state->paidAmount : null),
            );
        }
    }

    private function writeVariableExpenses(Workbook $workbook, MonthlySummaryData $summary): void
    {
        $workbook->sheet(__('Variable expenses'), [34, 20]);

        $this->writeCategories($workbook, __('Category'), $summary->variableExpenseCategories);
        $workbook->blankRow();
        $workbook->row(Workbook::text(__('Expenses not linked to a recurring payment.')));
    }

    /**
     * @param  list<CategoryAmount>  $rows
     */
    private function writeCategories(Workbook $workbook, string $heading, array $rows): void
    {
        $workbook->headings($heading, __('Amount'));

        foreach ($rows as $row) {
            $workbook->row(Workbook::text($row->name), Workbook::amount($row->amount));
        }

        $total = array_sum(array_map(fn (CategoryAmount $row): int => $row->amount, $rows));

        $workbook->row(Workbook::text(__('Total'), bold: true), Workbook::amount($total, bold: true));
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     */
    private function writeTransactions(Workbook $workbook, Collection $transactions): void
    {
        $widths = [13, 24, 16, 20, 24, 34, 24, 18, 40, 30, 24, 18];

        $workbook->sheet(__('Transactions'), $widths);
        $workbook->filterableTable(count($widths), $transactions->count());
        $workbook->headings(
            __('Date'),
            __('Bank account'),
            __('Owner'),
            __('Kind'),
            __('Category'),
            __('Counterparty'),
            __('Counterparty account'),
            __('Variable symbol'),
            __('Message'),
            __('Note'),
            __('Recurring payment'),
            __('Amount'),
        );

        foreach ($transactions as $transaction) {
            $isHidden = $transaction->is_hidden;

            $workbook->row(
                Workbook::date($transaction->booked_on),
                Workbook::text($transaction->bankAccount->name),
                Workbook::text($transaction->bankAccount->owner_name),
                Workbook::text($transaction->kind()->label()),
                Workbook::text($transaction->category->name ?? __('Uncategorized')),
                Workbook::text($isHidden ? __('Hidden payment') : $transaction->counterparty_name),
                Workbook::text($isHidden ? null : $transaction->counterparty_account),
                Workbook::text($isHidden ? null : $transaction->variable_symbol),
                Workbook::text($isHidden ? null : $transaction->message),
                Workbook::text($isHidden ? null : $transaction->note),
                Workbook::text($isHidden ? null : $transaction->recurringPayment?->name),
                Workbook::amount($transaction->amount),
            );
        }
    }

    private function ownerLabel(TransactionFilter $filter): string
    {
        return match ($filter->owner) {
            null => __('Everyone'),
            TransactionFilter::SHARED => __('Shared'),
            default => Member::query()->find((int) $filter->owner)->name ?? '—',
        };
    }

    private function accountLabel(TransactionFilter $filter): string
    {
        return $filter->accountId === null
            ? __('All accounts')
            : BankAccount::query()->find($filter->accountId)->name ?? '—';
    }
}
