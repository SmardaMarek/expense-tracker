<?php

declare(strict_types=1);

namespace App\Recurring;

use App\Enums\TransactionKind;
use App\Enums\TransactionType;
use App\Models\BankAccount;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Text\SearchableText;
use Illuminate\Support\Collection;

final class RecurringMatcher
{
    private const MAX_AMOUNT_DIFFERENCE_PERCENT = 20;

    private const MIN_NAME_LENGTH = 3;

    /**
     * @param  list<PaymentCandidate>  $candidates
     * @param  list<int>  $replaceableIds
     * @return array<string, RecurringPayment>
     */
    public function match(BankAccount $account, array $candidates, array $replaceableIds = []): array
    {
        $payments = RecurringPayment::query()
            ->active()
            ->where('bank_account_id', $account->id)
            ->with('category')
            ->get();

        if ($payments->isEmpty()) {
            return [];
        }

        $paidSlots = $this->paidSlots($payments, $replaceableIds);

        return collect($candidates)
            ->filter(fn (PaymentCandidate $candidate): bool => $candidate->amount < 0)
            ->flatMap(fn (PaymentCandidate $candidate): array => $this->possibleMatches($candidate, $payments))
            ->reject(fn (RecurringMatch $match): bool => isset($paidSlots[$match->slot()]))
            ->groupBy(fn (RecurringMatch $match): string => $match->candidate->key)
            ->map(fn (Collection $matches): ?RecurringMatch => $this->clearBest($matches))
            ->filter()
            ->groupBy(fn (RecurringMatch $match): string => $match->slot())
            ->map(fn (Collection $matches): RecurringMatch => $this->closest($matches))
            ->mapWithKeys(fn (RecurringMatch $match): array => [$match->candidate->key => $match->payment])
            ->all();
    }

    /**
     * @param  Collection<int, RecurringPayment>  $payments
     * @return list<RecurringMatch>
     */
    private function possibleMatches(PaymentCandidate $candidate, Collection $payments): array
    {
        $matches = [];

        foreach ($payments as $payment) {
            $difference = abs(abs($candidate->amount) - $payment->amount);
            $period = $payment->schedule()->periodEvenBeforeStart($candidate->date);

            if ($period === null
                || $difference * 100 > $payment->amount * self::MAX_AMOUNT_DIFFERENCE_PERCENT
                || ! $this->kindFits($candidate, $payment)
                || ! $this->recipientFits($candidate, $payment)) {
                continue;
            }

            $matches[] = new RecurringMatch($candidate, $payment, $period, $difference);
        }

        return $matches;
    }

    private function kindFits(PaymentCandidate $candidate, RecurringPayment $payment): bool
    {
        return $candidate->type !== TransactionType::Transfer || $payment->kind === TransactionKind::TransferOut;
    }

    private function recipientFits(PaymentCandidate $candidate, RecurringPayment $payment): bool
    {
        if ($payment->counterparty_account === null && $payment->match_text === null) {
            return mb_strlen($payment->name) >= self::MIN_NAME_LENGTH
                && SearchableText::containsPhrase($candidate->text, $payment->name);
        }

        return ($payment->counterparty_account === null || $payment->counterparty_account === $candidate->counterpartyAccount)
            && ($payment->match_text === null || SearchableText::containsPhrase($candidate->text, $payment->match_text));
    }

    /**
     * @param  Collection<int, RecurringMatch>  $matches
     */
    private function clearBest(Collection $matches): ?RecurringMatch
    {
        $smallest = $matches->min('amountDifference');
        $closest = $matches->where('amountDifference', $smallest);

        return $closest->count() === 1 ? $closest->first() : null;
    }

    /**
     * @param  Collection<int, RecurringMatch>  $matches
     */
    private function closest(Collection $matches): RecurringMatch
    {
        return $matches
            ->sortBy(fn (RecurringMatch $match): array => [$match->amountDifference, $match->candidate->date->getTimestamp()])
            ->first();
    }

    /**
     * @param  Collection<int, RecurringPayment>  $payments
     * @param  list<int>  $replaceableIds
     * @return array<string, true>
     */
    private function paidSlots(Collection $payments, array $replaceableIds): array
    {
        $byId = $payments->keyBy('id');
        $slots = [];

        Transaction::query()
            ->whereIn('recurring_payment_id', $byId->keys())
            ->whereKeyNot($replaceableIds)
            ->get(['id', 'recurring_payment_id', 'booked_on'])
            ->each(function (Transaction $transaction) use ($byId, &$slots): void {
                $payment = $byId->get($transaction->recurring_payment_id);
                $period = $payment->schedule()->periodEvenBeforeStart($transaction->booked_on->toImmutable());

                if ($period !== null) {
                    $slots[RecurringMatch::slotOf($payment, $period)] = true;
                }
            });

        return $slots;
    }
}
