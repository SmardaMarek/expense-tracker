<?php

declare(strict_types=1);

namespace App\Recurring;

use App\Models\RecurringPayment;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final readonly class PastPayments
{
    public function __construct(private RecurringMatcher $matcher) {}

    public function link(RecurringPayment $payment): int
    {
        $transactions = $this->unlinked($payment);
        $matches = $this->matcher->match(
            $payment->bankAccount,
            $transactions->map(PaymentCandidate::fromTransaction(...))->values()->all(),
        );
        $matched = $transactions->filter(
            fn (Transaction $transaction): bool => ($matches[(string) $transaction->id] ?? null)?->is($payment) ?? false,
        );

        DB::transaction(function () use ($payment, $matched): void {
            $matched->each(fn (Transaction $transaction) => $transaction->update($this->attributes($transaction, $payment)));
            $this->startWithFirstPayment($payment);
        });

        return $matched->count();
    }

    public function startWithFirstPayment(RecurringPayment $payment): void
    {
        $schedule = $payment->schedule();
        $firstPeriod = $payment->transactions()
            ->get(['id', 'booked_on'])
            ->map(fn (Transaction $transaction) => $schedule->periodEvenBeforeStart($transaction->booked_on->toImmutable()))
            ->filter()
            ->min();

        if ($firstPeriod !== null && $firstPeriod->startOfMonth()->lt($payment->start_month)) {
            $payment->update(['start_month' => $firstPeriod->startOfMonth()->toDateString()]);
        }
    }

    /**
     * @return Collection<int, Transaction>
     */
    private function unlinked(RecurringPayment $payment): Collection
    {
        return Transaction::query()
            ->where('bank_account_id', $payment->bank_account_id)
            ->whereNull('recurring_payment_id')
            ->where('amount', '<', 0)
            ->where(fn (Builder $query) => $query
                ->whereNull('category_id')
                ->orWhere('is_ai_categorized', true)
                ->orWhere('type', $payment->kind->type()))
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Transaction $transaction, RecurringPayment $payment): array
    {
        $attributes = ['recurring_payment_id' => $payment->id, 'type' => $payment->kind->type()];
        $chosenByUser = $transaction->category_id !== null && ! $transaction->is_ai_categorized;
        $keepsSuggestion = $payment->category_id === null && $transaction->type === $payment->kind->type();

        if ($chosenByUser || $keepsSuggestion) {
            return $attributes;
        }

        return [...$attributes, 'category_id' => $payment->category_id, 'is_ai_categorized' => false];
    }
}
