<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\Transaction;

final readonly class YearlySummaryData
{
    /**
     * @param  list<TrendPoint>  $months
     * @param  list<TrendPoint>  $finishedMonths
     * @param  list<YearlyCategory>  $categories
     * @param  list<YearlyRecurringCost>  $recurringCosts
     * @param  list<Transaction>  $largestExpenses
     */
    public function __construct(
        public int $year,
        public Totals $totals,
        public Totals $finishedTotals,
        public array $months,
        public array $finishedMonths,
        public int $finishedDays,
        public array $categories,
        public array $recurringCosts,
        public int $recurringExpenses,
        public array $largestExpenses,
        public TopMerchants $topMerchants,
        public bool $isEmpty,
    ) {}

    public function monthlyAverage(int $finishedAmount): ?int
    {
        return $this->finishedMonths === [] ? null : (int) round($finishedAmount / count($this->finishedMonths));
    }

    public function dailyExpenses(): ?int
    {
        return $this->finishedDays === 0 ? null : (int) round($this->finishedTotals->expenses / $this->finishedDays);
    }

    public function putAside(): int
    {
        return $this->totals->saved + $this->totals->invested;
    }

    public function putAsideShare(): ?float
    {
        return $this->totals->income > 0 ? $this->putAside() / $this->totals->income : null;
    }

    public function recurringShare(): ?float
    {
        return $this->totals->expenses > 0 ? $this->recurringExpenses / $this->totals->expenses : null;
    }

    public function mostExpensiveMonth(): ?TrendPoint
    {
        return collect($this->finishedMonths)->sortByDesc(fn (TrendPoint $point): int => $point->totals->expenses)->first();
    }

    public function bestMonth(): ?TrendPoint
    {
        return collect($this->finishedMonths)->sortByDesc(fn (TrendPoint $point): int => $point->totals->balance())->first();
    }
}
