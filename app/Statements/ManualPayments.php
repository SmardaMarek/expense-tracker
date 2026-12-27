<?php

declare(strict_types=1);

namespace App\Statements;

use App\Enums\PaymentFrequency;
use App\Enums\TransactionSource;
use App\Models\BankAccount;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class ManualPayments
{
    private const MAX_DAYS_APART = 5;

    /**
     * @param  list<PreviewRow>  $rows
     * @return Collection<int, Transaction>
     */
    public function waitingForBank(BankAccount $account, array $rows): Collection
    {
        if ($rows === []) {
            return new Collection;
        }

        $dates = collect($rows)->map(fn (PreviewRow $row) => $row->transaction->transactedOn);

        return Transaction::query()
            ->where('bank_account_id', $account->id)
            ->where('source', TransactionSource::Manual)
            ->whereNull('import_key')
            ->where(fn (Builder $query) => $query
                ->whereNotNull('recurring_payment_id')
                ->orWhere(fn (Builder $nearby) => $nearby
                    ->where('booked_on', '>=', $dates->min()->subDays(self::MAX_DAYS_APART)->toDateString())
                    ->where('booked_on', '<', $dates->max()->addDays(self::MAX_DAYS_APART + 1)->toDateString())))
            ->with(['category', 'recurringPayment.category'])
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, Transaction>  $manual
     * @param  list<PreviewRow>  $rows
     * @return array<string, Transaction>
     */
    public function match(Collection $manual, array $rows): array
    {
        $matches = [];

        foreach ($rows as $row) {
            $transaction = $this->recordedFor($row, $manual->except($this->ids($matches)));

            if ($transaction !== null) {
                $matches[$row->importKey] = $transaction;
            }
        }

        $pairs = [];

        foreach ($rows as $row) {
            foreach ($manual as $transaction) {
                $days = $this->daysApart($row, $transaction);

                if ($transaction->amount === $row->transaction->amount && $days <= self::MAX_DAYS_APART && $this->recurringFits($row, $transaction)) {
                    $pairs[] = ['days' => $days, 'row' => $row, 'transaction' => $transaction];
                }
            }
        }

        usort($pairs, fn (array $a, array $b): int => $a['days'] <=> $b['days']);

        foreach ($pairs as ['row' => $row, 'transaction' => $transaction]) {
            if (! isset($matches[$row->importKey]) && ! in_array($transaction->id, $this->ids($matches), true)) {
                $matches[$row->importKey] = $transaction;
            }
        }

        return $matches;
    }

    /**
     * @param  Collection<int, Transaction>  $manual
     */
    private function recordedFor(PreviewRow $row, Collection $manual): ?Transaction
    {
        $payment = $row->recurringPayment;

        if ($payment === null) {
            return null;
        }

        return $manual
            ->filter(fn (Transaction $transaction): bool => $transaction->recurring_payment_id === $payment->id
                && $transaction->amount < 0
                && $this->isInSamePeriod($payment, $row, $transaction))
            ->sortBy(fn (Transaction $transaction): array => [
                abs($transaction->amount - $row->transaction->amount),
                $this->daysApart($row, $transaction),
            ])
            ->first();
    }

    private function isInSamePeriod(RecurringPayment $payment, PreviewRow $row, Transaction $transaction): bool
    {
        $schedule = $payment->schedule();
        $period = $schedule->periodFor($row->transaction->transactedOn);

        return $period !== null && ($schedule->periodFor($transaction->booked_on->toImmutable())?->equalTo($period) ?? false);
    }

    private function recurringFits(PreviewRow $row, Transaction $transaction): bool
    {
        $payment = $row->recurringPayment;

        if ($payment === null || $transaction->recurring_payment_id === null) {
            return true;
        }

        return $transaction->recurring_payment_id === $payment->id
            && ($payment->frequency !== PaymentFrequency::Weekly || $this->isInSamePeriod($payment, $row, $transaction));
    }

    private function daysApart(PreviewRow $row, Transaction $transaction): int
    {
        return (int) abs($row->transaction->transactedOn->startOfDay()->diffInDays($transaction->booked_on));
    }

    /**
     * @param  array<string, Transaction>  $transactions
     * @return list<int>
     */
    private function ids(array $transactions): array
    {
        return array_values(array_map(fn (Transaction $transaction): int => $transaction->id, $transactions));
    }
}
