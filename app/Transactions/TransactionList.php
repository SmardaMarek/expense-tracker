<?php

declare(strict_types=1);

namespace App\Transactions;

use App\Models\Transaction;
use App\Money\Amount;
use App\Text\SearchableText;
use Illuminate\Support\Collection;

final class TransactionList
{
    public const SORTABLE = ['date', 'description', 'category', 'account', 'amount'];

    public const DEFAULT_SORT = 'date';

    public const ALL_MONTHS_LIMIT = 200;

    private const AMOUNT_NOISE_PATTERN = '/^[+\-\x{2212}]|[\s\x{00A0}\x{202F}]+|kč$/iu';

    private const AMOUNT_PATTERN = '/^\d+(,\d{0,2})?$/';

    public function find(TransactionFilter $filter, string $search, bool $allMonths, string $sort, bool $descending): TransactionListResult
    {
        $needle = SearchableText::normalize($search);
        $searchesAllMonths = $allMonths && $needle !== '';
        $query = Transaction::query()->with(['bankAccount.member', 'category', 'recurringPayment:id,name']);

        $transactions = ($searchesAllMonths ? $filter->applyToAllMonths($query) : $filter->apply($query))
            ->orderByDesc('booked_on')
            ->orderByDesc('id')
            ->get()
            ->toBase();

        if ($needle !== '') {
            $amount = $this->amountNeedle($search);
            $transactions = $transactions->filter(fn (Transaction $transaction): bool => $this->matches($transaction, $needle, $amount))->values();
        }

        $capped = $searchesAllMonths && $transactions->count() > self::ALL_MONTHS_LIMIT;

        return new TransactionListResult(
            $this->sort($capped ? $transactions->take(self::ALL_MONTHS_LIMIT) : $transactions, $sort, $descending),
            $capped,
        );
    }

    private function matches(Transaction $transaction, string $needle, ?string $amount): bool
    {
        if ($amount !== null && str_starts_with(Amount::toInput($transaction->amount), $amount)) {
            return true;
        }

        $texts = [$transaction->category?->name, $transaction->bankAccount->name];

        if (! $transaction->is_hidden) {
            array_push($texts, $transaction->recurringPayment?->name, ...array_values($transaction->only(Transaction::HIDDEN_FIELDS)));
        }

        return str_contains(SearchableText::normalize(implode("\n", $texts)), $needle);
    }

    private function amountNeedle(string $search): ?string
    {
        $compact = str_replace('.', ',', preg_replace(self::AMOUNT_NOISE_PATTERN, '', trim($search)) ?? '');

        return preg_match(self::AMOUNT_PATTERN, $compact) === 1 ? $compact : null;
    }

    /**
     * @param  Collection<int, Transaction>  $newestFirst
     * @return Collection<int, Transaction>
     */
    private function sort(Collection $newestFirst, string $sort, bool $descending): Collection
    {
        $transactions = $descending ? $newestFirst->reverse()->values() : $newestFirst;

        $sorted = match ($sort) {
            'description' => $this->sortByText($transactions, $this->description(...)),
            'category' => $this->sortByText($transactions, fn (Transaction $transaction): string => $transaction->category->name ?? ''),
            'account' => $this->sortByText($transactions, fn (Transaction $transaction): string => $transaction->bankAccount->name),
            'amount' => $transactions->sortBy('amount'),
            default => $newestFirst->reverse(),
        };

        return ($descending ? $sorted->reverse() : $sorted)->values();
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     * @param  callable(Transaction): string  $text
     * @return Collection<int, Transaction>
     */
    private function sortByText(Collection $transactions, callable $text): Collection
    {
        return $transactions
            ->map(fn (Transaction $transaction): array => ['text' => $text($transaction), 'transaction' => $transaction])
            ->sortByLocale('text')
            ->pluck('transaction');
    }

    private function description(Transaction $transaction): string
    {
        return $transaction->is_hidden
            ? __('Hidden payment')
            : $transaction->counterparty_name ?? $transaction->message ?? '';
    }
}
