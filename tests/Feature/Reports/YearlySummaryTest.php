<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\CategoryPurpose;
use App\Livewire\Dashboard;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\Member;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Money\Amount;
use App\Reports\YearlySummary;
use App\Reports\YearlySummaryData;
use App\Transactions\TransactionFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class YearlySummaryTest extends TestCase
{
    use RefreshDatabase;

    private BankAccount $account;

    private Category $food;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-10 12:00:00');
        $this->account = BankAccount::factory()->ownedBy(Member::factory()->create())->create();
        $this->food = Category::factory()->create(['name' => 'Potraviny']);
    }

    public function test_averages_use_only_finished_months_with_transactions(): void
    {
        $this->expense('2026-10-05', 100_000);
        $this->expense('2026-11-05', 300_000);
        $this->expense('2026-12-05', 900_000);

        $summary = $this->build();

        $this->assertSame(1_300_000, $summary->totals->expenses);
        $this->assertCount(2, $summary->finishedMonths);
        $this->assertSame(200_000, $summary->monthlyAverage($summary->finishedTotals->expenses));
        $this->assertSame((int) round(400_000 / 61), $summary->dailyExpenses());
        $this->assertSame('2026-11', $summary->mostExpensiveMonth()?->month);
    }

    public function test_a_category_shows_its_average_over_all_finished_months_and_its_highest_month(): void
    {
        $this->expense('2026-10-05', 100_000, ['category_id' => $this->food->id]);
        $this->expense('2026-11-05', 50_000);

        $food = $this->build()->categories[0];

        $this->assertSame(['Potraviny', 100_000, 50_000], [$food->total->name, $food->total->amount, $food->monthlyAverage]);
        $this->assertSame(['2026-10', 100_000], [$food->peakMonth->month, $food->peakAmount]);
    }

    public function test_other_years_and_transfers_do_not_count_as_expenses(): void
    {
        $this->expense('2025-12-31', 100_000);
        $this->expense('2027-01-01', 100_000);
        Transaction::factory()->forAccount($this->account)->transferOut()->on('2026-11-01')->create([
            'amount' => -200_000,
            'category_id' => Category::factory()->transfer()->create(['purpose' => CategoryPurpose::Investment])->id,
        ]);
        Transaction::factory()->forAccount($this->account)->income()->on('2026-11-01')->create(['amount' => 1_000_000]);

        $summary = $this->build();

        $this->assertSame(0, $summary->totals->expenses);
        $this->assertSame(200_000, $summary->putAside());
        $this->assertSame(0.2, $summary->putAsideShare());
    }

    public function test_recurring_payments_are_projected_to_a_year_and_kept_out_of_one_off_expenses(): void
    {
        $netflix = RecurringPayment::factory()->create(['name' => 'Netflix', 'amount' => 25_900, 'bank_account_id' => $this->account->id]);
        Transaction::factory()->forRecurring($netflix)->on('2026-11-15')->create();
        $this->expense('2026-11-20', 74_100, ['counterparty_name' => 'IKEA']);

        $summary = $this->build();

        $this->assertSame([25_900, 310_800], [$summary->recurringCosts[0]->paid, $summary->recurringCosts[0]->fullYear]);
        $this->assertSame(0.259, $summary->recurringShare());
        $this->assertSame(['IKEA'], array_map(fn (Transaction $expense) => $expense->counterparty_name, $summary->largestExpenses));
    }

    public function test_hidden_payments_count_in_totals_but_are_never_named(): void
    {
        $gift = RecurringPayment::factory()->create(['name' => 'Splátka prstenu', 'bank_account_id' => $this->account->id]);
        Transaction::factory()->forRecurring($gift)->on('2026-11-15')->create(['amount' => -500_000, 'counterparty_name' => 'KLENOTY', 'is_hidden' => true]);

        $this->assertSame(500_000, $this->build()->totals->expenses);
        Livewire::test(Dashboard::class, ['period' => Dashboard::YEAR])
            ->assertSee(Amount::format(500_000))
            ->assertDontSee('Splátka prstenu')
            ->assertDontSee('KLENOTY')
            ->assertSee('Skryté platby jsou započítané v součtech');
    }

    public function test_the_year_view_opens_the_latest_year_with_transactions_and_filters_by_owner(): void
    {
        $this->travelTo('2027-01-02 12:00:00');
        $this->expense('2026-11-05', 123_400, ['counterparty_name' => 'IKEA']);

        Livewire::test(Dashboard::class, ['period' => Dashboard::YEAR])
            ->assertSee('2026')
            ->assertSee('IKEA')
            ->assertSee('Listopad')
            ->set('owner', TransactionFilter::SHARED)
            ->assertSee('V tomto roce nejsou žádné transakce.')
            ->call('resetFilters')
            ->call('nextYear')
            ->assertSet('year', '2027')
            ->assertDontSee('IKEA')
            ->call('previousYear')
            ->assertSee('IKEA');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function expense(string $date, int $amount, array $attributes = []): void
    {
        Transaction::factory()->forAccount($this->account)->on($date)->create(['amount' => -$amount, ...$attributes]);
    }

    private function build(): YearlySummaryData
    {
        return app(YearlySummary::class)->build(2026, TransactionFilter::fromInput('', '', '', '', ''));
    }
}
