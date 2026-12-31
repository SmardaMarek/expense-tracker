<?php

declare(strict_types=1);

namespace App\Reports;

use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Transactions\TransactionFilter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class YearlySummary
{
    public const LARGEST_EXPENSES = 10;

    private const MONTHS_IN_YEAR = 12;

    private const MONTH_KEY = 'Y-m';

    public function build(int $year, TransactionFilter $filter): YearlySummaryData
    {
        $start = CarbonImmutable::create($year, 1, 1)->startOfDay();
        $transactions = $filter->applyAccountScope(Transaction::query())
            ->with(['category:id,name,type,purpose', 'recurringPayment'])
            ->where('booked_on', '>=', $start->toDateString())
            ->where('booked_on', '<', $start->addYear()->toDateString())
            ->get();
        $byMonth = $transactions->groupBy(fn (Transaction $transaction): string => $transaction->booked_on->format(self::MONTH_KEY));
        $months = $this->months($start, $byMonth);
        $finished = array_values(array_filter($months, fn (TrendPoint $point): bool => $byMonth->has($point->month) && $this->isFinished($point)));
        $finishedKeys = array_map(fn (TrendPoint $point): string => $point->month, $finished);
        $finishedTransactions = $byMonth->toBase()->only($finishedKeys)->flatten(1);
        $expenses = $transactions->filter(fn (Transaction $transaction): bool => $transaction->type === TransactionType::Expense);

        return new YearlySummaryData(
            year: $year,
            totals: Totals::of($transactions),
            finishedTotals: Totals::of($finishedTransactions),
            months: $months,
            finishedMonths: $finished,
            finishedDays: array_sum(array_map(fn (string $month): int => CarbonImmutable::parse($month.'-01')->daysInMonth, $finishedKeys)),
            categories: $this->categories($expenses, $months, $finishedKeys),
            recurringCosts: $this->recurringCosts($expenses),
            recurringExpenses: -(int) $expenses->whereNotNull('recurring_payment_id')->sum('amount'),
            largestExpenses: $expenses
                ->where('is_hidden', false)
                ->whereNull('recurring_payment_id')
                ->sortBy('amount')
                ->take(self::LARGEST_EXPENSES)
                ->values()
                ->all(),
            topMerchants: TopMerchants::of($transactions),
            isEmpty: $transactions->isEmpty(),
        );
    }

    public function latestYear(): int
    {
        $latest = Transaction::query()->where('booked_on', '<', now()->addYear()->startOfYear()->toDateString())->max('booked_on');

        return $latest === null ? now()->year : CarbonImmutable::parse($latest)->year;
    }

    public function latestMonth(int $year, TransactionFilter $filter): ?string
    {
        $latest = $filter->applyAccountScope(Transaction::query())
            ->where('booked_on', '>=', CarbonImmutable::create($year, 1, 1)->toDateString())
            ->where('booked_on', '<', CarbonImmutable::create($year + 1, 1, 1)->toDateString())
            ->max('booked_on');

        return $latest === null ? null : CarbonImmutable::parse($latest)->format(self::MONTH_KEY);
    }

    /**
     * @param  Collection<string, Collection<int, Transaction>>  $byMonth
     * @return list<TrendPoint>
     */
    private function months(CarbonImmutable $start, Collection $byMonth): array
    {
        return array_map(function (int $offset) use ($start, $byMonth): TrendPoint {
            $month = $start->addMonths($offset);
            $key = $month->format(self::MONTH_KEY);

            return new TrendPoint(
                $key,
                $month->locale(app()->getLocale())->isoFormat('MMMM'),
                Totals::of($byMonth->get($key, collect())),
            );
        }, range(0, self::MONTHS_IN_YEAR - 1));
    }

    private function isFinished(TrendPoint $point): bool
    {
        return CarbonImmutable::parse($point->month.'-01')->endOfMonth()->lt(CarbonImmutable::today());
    }

    /**
     * @param  Collection<int, Transaction>  $expenses
     * @param  list<TrendPoint>  $months
     * @param  list<string>  $finishedKeys
     * @return list<YearlyCategory>
     */
    private function categories(Collection $expenses, array $months, array $finishedKeys): array
    {
        $points = array_column($months, null, 'month');
        $byCategory = $expenses->groupBy(fn (Transaction $transaction): int => $transaction->category_id ?? 0);

        return array_map(function (CategoryAmount $total) use ($byCategory, $points, $finishedKeys): YearlyCategory {
            $byMonth = $byCategory->get($total->categoryId ?? 0)->toBase()
                ->groupBy(fn (Transaction $transaction): string => $transaction->booked_on->format(self::MONTH_KEY))
                ->map(fn (Collection $group): int => -(int) $group->sum('amount'))
                ->sortDesc();

            return new YearlyCategory(
                $total,
                $finishedKeys === [] ? null : (int) round($byMonth->only($finishedKeys)->sum() / count($finishedKeys)),
                $points[$byMonth->keys()->first()],
                $byMonth->first(),
            );
        }, CategoryAmount::listOf($expenses, TransactionType::Expense));
    }

    /**
     * @param  Collection<int, Transaction>  $expenses
     * @return list<YearlyRecurringCost>
     */
    private function recurringCosts(Collection $expenses): array
    {
        return $expenses
            ->where('is_hidden', false)
            ->whereNotNull('recurring_payment_id')
            ->groupBy('recurring_payment_id')
            ->map(function (Collection $payments): YearlyRecurringCost {
                $recurring = $payments->first()->recurringPayment;

                return new YearlyRecurringCost(
                    $recurring->name,
                    $recurring->frequency->label(),
                    $payments->count(),
                    -(int) $payments->sum('amount'),
                    $recurring->amount * $recurring->frequency->paymentsPerYear(),
                );
            })
            ->sortByDesc(fn (YearlyRecurringCost $cost): int => $cost->fullYear)
            ->values()
            ->all();
    }
}
