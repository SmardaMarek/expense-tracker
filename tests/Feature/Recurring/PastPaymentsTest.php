<?php

declare(strict_types=1);

namespace Tests\Feature\Recurring;

use App\Enums\TransactionType;
use App\Livewire\RecurringPayments;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Recurring\PastPayments;
use App\Recurring\RecurringOverview;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PastPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-31 12:00:00');
        $this->account = BankAccount::factory()->create();
    }

    public function test_adding_a_payment_links_earlier_ones_and_starts_with_the_first(): void
    {
        foreach (['2026-10-15', '2026-11-15', '2026-12-15'] as $date) {
            $this->netflix($date);
        }
        $other = $this->netflix('2026-11-20', ['counterparty_name' => 'ALBERT']);

        Livewire::test(RecurringPayments::class)
            ->call('create')
            ->set('form.name', 'Netflix')
            ->set('form.amount', '259')
            ->set('form.due_day', '15')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Propojeno dřívějších plateb: 3.');

        $payment = RecurringPayment::query()->firstOrFail();
        $this->assertSame(3, $payment->transactions()->count());
        $this->assertSame('2026-10-01', $payment->start_month->toDateString());
        $this->assertNull($other->refresh()->recurring_payment_id);
        $states = app(RecurringOverview::class)->forMonth(CarbonImmutable::parse('2026-10-01'));
        $this->assertTrue($states[0]->isPaid());
    }

    public function test_an_edit_links_again_only_when_the_recognition_changes(): void
    {
        $payment = $this->payment(['match_text' => 'Spotify']);
        $transaction = $this->netflix('2026-12-15');

        Livewire::test(RecurringPayments::class)
            ->call('edit', $payment->id)
            ->set('form.match_text', 'Netflix')
            ->call('save');
        $this->assertSame($payment->id, $transaction->refresh()->recurring_payment_id);

        $transaction->update(['recurring_payment_id' => null]);
        Livewire::test(RecurringPayments::class)
            ->call('edit', $payment->id)
            ->set('form.end_month', '2027-06')
            ->call('save');
        $this->assertNull($transaction->refresh()->recurring_payment_id);
    }

    public function test_it_replaces_an_ai_category_but_keeps_one_chosen_by_the_user(): void
    {
        [$subscriptions, $fun] = Category::factory()->count(2)->create();
        $byAi = $this->netflix('2026-11-15', ['category_id' => $fun->id, 'is_ai_categorized' => true]);
        $byUser = $this->netflix('2026-12-15', ['category_id' => $fun->id]);

        $this->link($this->payment(['category_id' => $subscriptions->id]));

        $this->assertSame([$subscriptions->id, false], [$byAi->refresh()->category_id, $byAi->is_ai_categorized]);
        $this->assertSame($fun->id, $byUser->refresh()->category_id);
    }

    public function test_a_regular_transfer_turns_payments_into_transfers_unless_the_user_chose_an_expense_category(): void
    {
        $holiday = $this->netflix('2026-11-15', ['category_id' => Category::factory()->create()->id]);
        $investment = $this->netflix('2026-12-15');

        $linked = $this->link(RecurringPayment::factory()->transfer()->create([
            'name' => 'Netflix', 'amount' => 25_900, 'bank_account_id' => $this->account->id, 'start_month' => '2026-12-01',
        ]));

        $this->assertSame(1, $linked);
        $this->assertSame(TransactionType::Transfer, $investment->refresh()->type);
        $this->assertSame([TransactionType::Expense, null], [$holiday->refresh()->type, $holiday->recurring_payment_id]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function netflix(string $date, array $attributes = []): Transaction
    {
        return Transaction::factory()->forAccount($this->account)->on($date)->create([
            'amount' => -25_900, 'counterparty_name' => 'NETFLIX.COM', ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function payment(array $attributes = []): RecurringPayment
    {
        return RecurringPayment::factory()->create([
            'name' => 'Netflix', 'amount' => 25_900, 'bank_account_id' => $this->account->id, 'start_month' => '2026-12-01', ...$attributes,
        ]);
    }

    private function link(RecurringPayment $payment): int
    {
        return app(PastPayments::class)->link($payment);
    }
}
