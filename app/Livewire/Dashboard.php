<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Livewire\Concerns\FiltersByAccount;
use App\Livewire\Concerns\NavigatesMonths;
use App\Models\BankAccount;
use App\Reports\DashboardCharts;
use App\Reports\MonthlySummary;
use App\Reports\TrendPoint;
use App\Reports\YearlyCategory;
use App\Reports\YearlySummary;
use App\Transactions\TransactionFilter;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Title('Dashboard')]
class Dashboard extends Component
{
    use FiltersByAccount;
    use NavigatesMonths;

    public const MONTH = 'month';

    public const YEAR = 'year';

    private const YEAR_PATTERN = '/^20\d{2}$/';

    #[Url(except: self::MONTH)]
    public string $period = self::MONTH;

    #[Url(except: '')]
    public string $year = '';

    public function showPeriod(string $period, YearlySummary $yearlySummary): void
    {
        if ($period === self::YEAR && $this->period !== self::YEAR) {
            $this->year = $this->month === '' ? '' : (string) $this->selectedMonth()->year;
            $this->period = self::YEAR;
        }

        if ($period === self::MONTH && $this->showsYear()) {
            $year = $this->selectedYear($yearlySummary);

            if ($year !== $this->selectedMonth()->year) {
                $this->month = $yearlySummary->latestMonth($year, $this->filter()) ?? "{$year}-01";
            }

            $this->period = self::MONTH;
            $this->year = '';
        }
    }

    public function previousYear(YearlySummary $yearlySummary): void
    {
        $this->year = (string) ($this->selectedYear($yearlySummary) - 1);
    }

    public function nextYear(YearlySummary $yearlySummary): void
    {
        $this->year = (string) ($this->selectedYear($yearlySummary) + 1);
    }

    public function resetFilters(): void
    {
        $this->reset('account', 'owner');
    }

    public function render(MonthlySummary $monthlySummary, YearlySummary $yearlySummary): View
    {
        $showsYear = $this->showsYear();

        return view('livewire.dashboard', [
            'hasAccounts' => BankAccount::query()->active()->exists(),
            'showsYear' => $showsYear,
            'periodOptions' => [self::MONTH => __('Month'), self::YEAR => __('Year')],
            'accountFilterOptions' => $this->accountFilterOptions(),
            'ownerFilterOptions' => $this->ownerFilterOptions(),
            'filtersActive' => $this->account !== '' || $this->owner !== '',
            ...($showsYear ? $this->yearData($yearlySummary) : $this->monthData($monthlySummary)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function monthData(MonthlySummary $monthlySummary): array
    {
        $filter = $this->filter();
        $summary = $monthlySummary->build($filter);
        $charts = new DashboardCharts($filter);

        return [
            'periodLabel' => $this->monthLabel(),
            'summary' => $summary,
            'dueRecurring' => $summary->dueRecurring(),
            'charts' => $charts,
            'donut' => $charts->expenseDonut($summary->expenseCategories, $summary->current->expenses),
            'trend' => $charts->trend($summary->trend),
            'flow' => $charts->flow($summary),
            'exportUrl' => route('export', $this->urlParameters($filter->month->format('Y-m'))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function yearData(YearlySummary $yearlySummary): array
    {
        $filter = $this->filter();
        $summary = $yearlySummary->build($this->selectedYear($yearlySummary), $filter);
        $charts = new DashboardCharts($filter);

        return [
            'periodLabel' => (string) $summary->year,
            'summary' => $summary,
            'donut' => $charts->expenseDonut(
                array_map(fn (YearlyCategory $category) => $category->total, $summary->categories),
                $summary->totals->expenses,
                linked: false,
            ),
            'trend' => $charts->trend($summary->months),
            'monthUrl' => fn (TrendPoint $point): string => route('dashboard', $this->urlParameters($point->month)),
            'categoryMonthUrl' => fn (YearlyCategory $category): string => (new DashboardCharts(
                $this->filter($category->peakMonth->month),
            ))->categoryUrl($category->total->categoryId),
        ];
    }

    private function filter(?string $month = null): TransactionFilter
    {
        return TransactionFilter::fromInput($month ?? $this->month, $this->account, $this->owner, '', '');
    }

    /**
     * @return array<string, string>
     */
    private function urlParameters(string $month): array
    {
        return array_filter(['month' => $month, 'account' => $this->account, 'owner' => $this->owner]);
    }

    private function showsYear(): bool
    {
        return $this->period === self::YEAR;
    }

    private function selectedYear(YearlySummary $yearlySummary): int
    {
        return preg_match(self::YEAR_PATTERN, $this->year) === 1 ? (int) $this->year : $yearlySummary->latestYear();
    }
}
