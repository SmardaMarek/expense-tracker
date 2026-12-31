<?php

declare(strict_types=1);

namespace Tests\Feature\Recurring;

use App\Livewire\RecurringPayments;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Recurring\RecurringSuggestion;
use App\Recurring\RecurringSuggestions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecurringSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-31 12:00:00');
        $this->account = BankAccount::factory()->create();
    }

    /**
     * @param  list<string>  $dates
     */
    #[DataProvider('rhythms')]
    public function test_it_finds_the_rhythm_of_payments(array $dates, ?string $expected, int $expectedDay = 0): void
    {
        $this->payments($dates);

        $suggestion = $this->suggestions()[0] ?? null;

        $this->assertSame($expected, $suggestion?->frequency->value);
        $this->assertSame($expectedDay, $suggestion->dueDay ?? 0);
    }

    /**
     * @return array<string, array{0: list<string>, 1: ?string, 2?: int}>
     */
    public static function rhythms(): array
    {
        return [
            'monthly, moved by a weekend' => [['2026-10-15', '2026-11-16', '2026-12-15'], 'monthly', 15],
            'weekly' => [['2026-12-04', '2026-12-11', '2026-12-18', '2026-12-25'], 'weekly', 5],
            'quarterly' => [['2026-06-10', '2026-09-10', '2026-12-10'], 'quarterly', 10],
            'yearly' => [['2025-12-05', '2026-12-05'], 'yearly', 5],
            'only twice' => [['2026-11-15', '2026-12-15'], null],
            'irregular' => [['2026-10-02', '2026-11-20', '2026-12-03'], null],
            'several times a month' => [['2026-10-01', '2026-10-12', '2026-11-01', '2026-11-14', '2026-12-01', '2026-12-13'], null],
        ];
    }

    public function test_a_payment_that_stopped_is_not_suggested(): void
    {
        $this->payments(['2026-07-15', '2026-08-15', '2026-09-15']);
        Transaction::factory()->forAccount($this->account)->on('2026-12-20')->create();

        $this->assertSame([], $this->suggestions());
    }

    public function test_hidden_and_linked_payments_are_left_out(): void
    {
        $dates = ['2026-10-15', '2026-11-15', '2026-12-15'];
        $this->payments($dates, ['is_hidden' => true]);
        $this->payments($dates, [
            'counterparty_name' => 'SPOTIFY',
            'recurring_payment_id' => RecurringPayment::factory()->create(['bank_account_id' => $this->account->id])->id,
        ]);

        $this->assertSame([], $this->suggestions());
    }

    public function test_two_regular_payments_to_one_recipient_are_told_apart_by_amount(): void
    {
        $dates = ['2026-10-01', '2026-11-01', '2026-12-01'];
        $recipient = ['is_card_payment' => false, 'counterparty_account' => '19-2000145399/0800'];
        $this->payments($dates, ['amount' => -1_500_000, ...$recipient]);
        $this->payments($dates, ['amount' => -300_000, ...$recipient]);

        $this->assertSame([1_500_000, 300_000], array_map(fn (RecurringSuggestion $suggestion): int => $suggestion->amount(), $this->suggestions()));
    }

    public function test_accepting_fills_the_form_and_saving_links_the_payments(): void
    {
        $category = Category::factory()->create();
        $this->payments(['2026-10-15', '2026-11-15', '2026-12-15'], ['category_id' => $category->id]);

        Livewire::test(RecurringPayments::class)
            ->assertSee('Tohle vypadá na pravidelné platby')
            ->call('acceptSuggestion', $this->suggestions()[0]->key)
            ->assertSet('form.amount', '259,00')
            ->assertSet('form.frequency', 'monthly')
            ->assertSet('form.due_day', '15')
            ->assertSet('form.category_id', (string) $category->id)
            ->assertSet('form.match_text', 'netflix.com')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Propojeno dřívějších plateb: 3.')
            ->assertDontSee('Tohle vypadá na pravidelné platby');
    }

    public function test_a_dismissed_suggestion_does_not_come_back(): void
    {
        $this->payments(['2026-10-15', '2026-11-15', '2026-12-15']);

        Livewire::test(RecurringPayments::class)
            ->call('dismissSuggestion', $this->suggestions()[0]->key)
            ->assertDontSee('Tohle vypadá na pravidelné platby');

        $this->assertSame([], $this->suggestions());
    }

    /**
     * @param  list<string>  $dates
     * @param  array<string, mixed>  $attributes
     */
    private function payments(array $dates, array $attributes = []): void
    {
        foreach ($dates as $index => $date) {
            Transaction::factory()->forAccount($this->account)->on($date)->create([
                'amount' => -25_900, 'counterparty_name' => "NETFLIX.COM 10{$index}", 'is_card_payment' => true, ...$attributes,
            ]);
        }
    }

    /**
     * @return list<RecurringSuggestion>
     */
    private function suggestions(): array
    {
        return app(RecurringSuggestions::class)->all();
    }
}
