<?php

declare(strict_types=1);

namespace App\Recurring;

use App\Categorization\MerchantName;
use App\Enums\PaymentFrequency;
use App\Models\Setting;
use App\Models\Transaction;
use App\Text\SearchableText;
use App\Transactions\Recipient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class RecurringSuggestions
{
    private const HISTORY_MONTHS = 30;

    private const MAX_AMOUNT_DIFFERENCE_PERCENT = 10;

    private const MIN_MATCH_TEXT_LENGTH = 3;

    private const RHYTHMS = [
        ['frequency' => PaymentFrequency::Weekly, 'days' => [5, 9], 'payments' => 4],
        ['frequency' => PaymentFrequency::Monthly, 'days' => [25, 36], 'payments' => 3],
        ['frequency' => PaymentFrequency::Quarterly, 'days' => [83, 100], 'payments' => 3],
        ['frequency' => PaymentFrequency::HalfYearly, 'days' => [173, 192], 'payments' => 3],
        ['frequency' => PaymentFrequency::Yearly, 'days' => [355, 376], 'payments' => 2],
    ];

    /**
     * @return list<RecurringSuggestion>
     */
    public function all(): array
    {
        $transactions = Transaction::query()
            ->with('bankAccount:id,name')
            ->whereNull('recurring_payment_id')
            ->where('is_hidden', false)
            ->where('amount', '<', 0)
            ->where('booked_on', '>=', now()->subMonths(self::HISTORY_MONTHS)->toDateString())
            ->whereHas('bankAccount', fn ($query) => $query->whereNull('archived_at'))
            ->orderByDesc('booked_on')
            ->orderByDesc('id')
            ->get();
        $dismissed = $this->dismissed();
        $latestByAccount = Transaction::query()->groupBy('bank_account_id')->selectRaw('bank_account_id, max(booked_on) as latest')->pluck('latest', 'bank_account_id');

        return $transactions
            ->groupBy(fn (Transaction $transaction): string => $transaction->bank_account_id.'|'.Recipient::key($transaction))
            ->flatMap(fn (Collection $payments, string $recipient): array => array_map(
                fn (Collection $similar): ?RecurringSuggestion => $this->suggestion(
                    $similar,
                    $recipient,
                    CarbonImmutable::parse($latestByAccount[$similar->first()->bank_account_id]),
                ),
                $this->groupByAmount($payments),
            ))
            ->filter()
            ->reject(fn (RecurringSuggestion $suggestion): bool => in_array($suggestion->key, $dismissed, true))
            ->sortByDesc(fn (RecurringSuggestion $suggestion): int => $suggestion->amount() * $suggestion->frequency->paymentsPerYear())
            ->values()
            ->all();
    }

    public function find(string $key): ?RecurringSuggestion
    {
        return collect($this->all())->first(fn (RecurringSuggestion $suggestion): bool => $suggestion->key === $key);
    }

    public function dismiss(string $key): void
    {
        Setting::query()->updateOrCreate(
            ['key' => Setting::DISMISSED_SUGGESTIONS],
            ['value' => json_encode(array_values(array_unique([...$this->dismissed(), $key])), JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * @return list<string>
     */
    private function dismissed(): array
    {
        return json_decode(Setting::query()->find(Setting::DISMISSED_SUGGESTIONS)->value ?? '[]', true) ?: [];
    }

    /**
     * @param  Collection<int, Transaction>  $latestFirst
     * @return list<Collection<int, Transaction>>
     */
    private function groupByAmount(Collection $latestFirst): array
    {
        $groups = [];

        foreach ($latestFirst as $transaction) {
            foreach ($groups as $group) {
                $previous = $group->last();

                if ($previous->type === $transaction->type
                    && abs($previous->amount - $transaction->amount) * 100 <= abs($previous->amount) * self::MAX_AMOUNT_DIFFERENCE_PERCENT) {
                    $group->push($transaction);

                    continue 2;
                }
            }

            $groups[] = collect([$transaction]);
        }

        return $groups;
    }

    /**
     * @param  Collection<int, Transaction>  $latestFirst
     */
    private function suggestion(Collection $latestFirst, string $recipient, CarbonImmutable $accountLatest): ?RecurringSuggestion
    {
        foreach (self::RHYTHMS as ['frequency' => $frequency, 'days' => [$shortest, $longest], 'payments' => $required]) {
            $run = $this->regularRun($latestFirst, $shortest, $longest);
            $latest = $run->first();

            if ($run->count() < $required || $latest->booked_on->toImmutable()->diffInDays($accountLatest) > $longest) {
                continue;
            }

            return new RecurringSuggestion(
                md5("{$recipient}|{$latest->type->value}|{$frequency->value}"),
                Recipient::label($run),
                $frequency,
                $this->usualDay($run, $frequency),
                $run->count(),
                $latest,
                $this->matchText($run),
            );
        }

        return null;
    }

    /**
     * @param  Collection<int, Transaction>  $latestFirst
     * @return Collection<int, Transaction>
     */
    private function regularRun(Collection $latestFirst, int $shortest, int $longest): Collection
    {
        $run = $latestFirst->take(1)->values();

        foreach ($latestFirst->skip(1) as $transaction) {
            $days = (int) $transaction->booked_on->diffInDays($run->last()->booked_on);

            if ($days < $shortest || $days > $longest) {
                break;
            }

            $run->push($transaction);
        }

        return $run;
    }

    /**
     * @param  Collection<int, Transaction>  $run
     */
    private function usualDay(Collection $run, PaymentFrequency $frequency): int
    {
        return (int) $run
            ->countBy(fn (Transaction $transaction): int => $frequency === PaymentFrequency::Weekly
                ? $transaction->booked_on->dayOfWeekIso
                : $transaction->booked_on->day)
            ->sortDesc()
            ->keys()
            ->first();
    }

    /**
     * @param  Collection<int, Transaction>  $run
     */
    private function matchText(Collection $run): ?string
    {
        $latest = $run->first();

        if (! $latest->is_card_payment && $latest->counterparty_account !== null) {
            return null;
        }

        $name = (string) ($latest->counterparty_name ?? $latest->message);
        $simplified = MerchantName::simplify($name);
        $words = collect(explode(' ', $simplified))->sortByDesc(fn (string $word): int => strlen($word));

        return collect([$simplified, ...$words, $name])->first(
            fn (string $text): bool => strlen($text) >= self::MIN_MATCH_TEXT_LENGTH && $run->every(
                fn (Transaction $transaction): bool => SearchableText::containsPhrase(PaymentCandidate::fromTransaction($transaction)->text, $text),
            ),
        );
    }
}
