<?php

declare(strict_types=1);

namespace App\Statements;

use App\Enums\TransactionType;
use App\Models\BankAccount;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

final class OwnTransfers
{
    private const MAX_DAYS_APART = 3;

    /**
     * @param  list<PreviewRow>  $rows
     * @return array<string, Transaction>
     */
    public function match(BankAccount $account, array $rows): array
    {
        $accountNumbers = BankAccount::query()->pluck('account_number', 'id')->all();
        $rows = array_values(array_filter($rows, fn (PreviewRow $row): bool => $this->mayBeTransfer($row, $account, $accountNumbers)));

        if ($rows === []) {
            return [];
        }

        $known = $this->knownTransactions($rows);
        $matches = [];

        foreach ($rows as $row) {
            $otherSide = $this->otherSide($row, $account, $known, $accountNumbers);

            if ($otherSide !== null) {
                $matches[$row->importKey] = $otherSide;
            }
        }

        $claims = array_count_values(array_map(fn (Transaction $transaction): int => $transaction->id, $matches));

        return array_filter($matches, fn (Transaction $transaction): bool => $claims[$transaction->id] === 1);
    }

    /**
     * @param  array<int, string>  $accountNumbers
     */
    private function mayBeTransfer(PreviewRow $row, BankAccount $account, array $accountNumbers): bool
    {
        $counterparty = $row->counterpartyAccount();

        if ($row->duplicate || $row->transaction->isCardPayment) {
            return false;
        }

        if ($counterparty !== null) {
            return $row->type === TransactionType::Transfer
                && $counterparty !== $account->account_number
                && in_array($counterparty, $accountNumbers, true);
        }

        return $row->type === TransactionType::Transfer
            || ($row->recurringPayment === null && $row->manual?->category_id === null);
    }

    /**
     * @param  Collection<int, Transaction>  $known
     * @param  array<int, string>  $accountNumbers
     */
    private function otherSide(PreviewRow $row, BankAccount $account, Collection $known, array $accountNumbers): ?Transaction
    {
        $counterparty = $row->counterpartyAccount();
        $date = $row->transaction->transactedOn;
        $candidates = $known->filter(fn (Transaction $transaction): bool => $transaction->bank_account_id !== $account->id
            && $transaction->amount === -$row->transaction->amount
            && $this->isNear($transaction->booked_on, $date)
            && ($counterparty === null || $accountNumbers[$transaction->bank_account_id] === $counterparty));

        if ($candidates->count() !== 1) {
            return null;
        }

        $candidate = $candidates->first();

        if (! $this->canBecomeTransfer($candidate, $account->account_number)) {
            return null;
        }

        $hasAnotherPartner = $known->contains(fn (Transaction $transaction): bool => $transaction->bank_account_id !== $candidate->bank_account_id
            && $transaction->amount === $row->transaction->amount
            && $this->isNear($transaction->booked_on, $candidate->booked_on)
            && ! $transaction->is_card_payment
            && in_array($transaction->counterparty_account, [null, $accountNumbers[$candidate->bank_account_id]], true));

        return $hasAnotherPartner ? null : $candidate;
    }

    private function canBecomeTransfer(Transaction $transaction, string $accountNumber): bool
    {
        return ! $transaction->is_card_payment
            && in_array($transaction->counterparty_account, [null, $accountNumber], true)
            && ($transaction->type === TransactionType::Transfer
                || ($transaction->category_id === null && $transaction->recurring_payment_id === null));
    }

    /**
     * @param  list<PreviewRow>  $rows
     * @return Collection<int, Transaction>
     */
    private function knownTransactions(array $rows): Collection
    {
        $rows = collect($rows);
        $dates = $rows->map(fn (PreviewRow $row): CarbonImmutable => $row->transaction->transactedOn);
        $amounts = $rows->map(fn (PreviewRow $row): int => $row->transaction->amount)->unique();

        return Transaction::query()
            ->whereIn('amount', $amounts->merge($amounts->map(fn (int $amount): int => -$amount))->unique()->values())
            ->where('booked_on', '>=', $dates->min()->subDays(2 * self::MAX_DAYS_APART)->toDateString())
            ->where('booked_on', '<', $dates->max()->addDays(2 * self::MAX_DAYS_APART + 1)->toDateString())
            ->whereKeyNot($rows->map(fn (PreviewRow $row): ?int => $row->manual?->id)->filter()->values()->all())
            ->get();
    }

    private function isNear(CarbonInterface $first, CarbonInterface $second): bool
    {
        return abs($first->toImmutable()->startOfDay()->diffInDays($second->toImmutable()->startOfDay())) <= self::MAX_DAYS_APART;
    }
}
