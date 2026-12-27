<?php

declare(strict_types=1);

namespace Tests\Feature\Recurring;

use App\Enums\PaymentFrequency;
use App\Enums\TransactionType;
use App\Models\BankAccount;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Recurring\PaymentCandidate;
use App\Recurring\RecurringMatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecurringMatcherTest extends TestCase
{
    use RefreshDatabase;

    private const LANDLORD = '19-2000145399/0800';

    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-10-20 12:00:00');
        $this->account = BankAccount::factory()->create();
    }

    public function test_it_recognizes_a_payment_by_the_recipient_account(): void
    {
        $rent = $this->payment(['counterparty_account' => self::LANDLORD]);

        $this->assertMatches(['a' => $rent], [$this->candidate('a', account: self::LANDLORD)]);
    }

    public function test_it_recognizes_a_payment_by_its_text(): void
    {
        $netflix = $this->payment(['amount' => 25_900, 'match_text' => 'Netflix']);

        $this->assertMatches(['a' => $netflix], [$this->candidate('a', amount: -25_900, text: 'NETFLIX.COM')]);
    }

    public function test_it_uses_the_payment_name_when_nothing_else_is_set(): void
    {
        $rent = $this->payment(['name' => 'Nájem']);

        $this->assertMatches(['a' => $rent], [
            $this->candidate('a', text: 'Najem rijen'),
            $this->candidate('b', text: 'Jiná platba'),
        ]);
    }

    public function test_it_recognizes_every_week_of_a_weekly_payment_once(): void
    {
        $cleaning = $this->payment(['frequency' => PaymentFrequency::Weekly, 'due_day' => 5, 'match_text' => 'Uklid']);
        Transaction::factory()->forRecurring($cleaning)->on('2026-10-02')->create();
        $on = fn (string $key, string $date): PaymentCandidate => $this->candidate($key, text: 'Uklid', date: $date);

        $this->assertMatches(['b' => $cleaning, 'c' => $cleaning], [
            $on('a', '2026-10-03'),
            $on('b', '2026-10-09'),
            $on('c', '2026-10-16'),
        ]);
    }

    public function test_every_filled_criterion_must_fit(): void
    {
        $this->payment(['name' => 'Nájem', 'counterparty_account' => self::LANDLORD, 'match_text' => '123456']);

        $this->assertMatches([], [
            $this->candidate('a', account: self::LANDLORD, text: 'Najem'),
            $this->candidate('b', account: '1234567890/0100', text: '123456'),
        ]);
    }

    public function test_a_slightly_different_amount_still_matches_but_a_very_different_one_does_not(): void
    {
        $energy = $this->payment(['amount' => 200_000, 'counterparty_account' => self::LANDLORD]);

        $this->assertMatches(['a' => $energy], [$this->candidate('a', amount: -240_000, account: self::LANDLORD)]);
        $this->assertMatches([], [$this->candidate('a', amount: -240_100, account: self::LANDLORD)]);
    }

    public function test_the_closest_amount_wins_when_two_payments_share_a_recipient(): void
    {
        $rent = $this->payment(['amount' => 1_500_000, 'counterparty_account' => self::LANDLORD]);
        $energy = $this->payment(['amount' => 1_400_000, 'counterparty_account' => self::LANDLORD]);

        $this->assertMatches(['a' => $energy, 'b' => $rent], [
            $this->candidate('a', amount: -1_400_000, account: self::LANDLORD),
            $this->candidate('b', amount: -1_650_000, account: self::LANDLORD),
        ]);
    }

    public function test_a_payment_that_fits_two_items_equally_is_left_alone(): void
    {
        $this->payment(['counterparty_account' => self::LANDLORD]);
        $this->payment(['counterparty_account' => self::LANDLORD]);

        $this->assertMatches([], [$this->candidate('a', account: self::LANDLORD)]);
    }

    public function test_only_one_payment_is_linked_per_month(): void
    {
        $rent = $this->payment(['counterparty_account' => self::LANDLORD]);

        $this->assertMatches(['b' => $rent], [
            $this->candidate('a', date: '2026-10-16', account: self::LANDLORD),
            $this->candidate('b', date: '2026-10-14', account: self::LANDLORD),
        ]);
    }

    public function test_a_month_that_is_already_paid_is_not_linked_again(): void
    {
        $rent = $this->payment(['counterparty_account' => self::LANDLORD]);
        Transaction::factory()->forRecurring($rent)->on('2026-10-13')->create();

        $this->assertMatches([], [$this->candidate('a', account: self::LANDLORD)]);
        $this->assertMatches(['a' => $rent], [$this->candidate('a', date: '2026-11-15', account: self::LANDLORD)]);
    }

    public function test_a_month_paid_only_by_a_replaceable_payment_is_still_open(): void
    {
        $rent = $this->payment(['counterparty_account' => self::LANDLORD]);
        $manual = Transaction::factory()->forRecurring($rent)->on('2026-10-13')->create();

        $matches = app(RecurringMatcher::class)->match($this->account, [$this->candidate('a', account: self::LANDLORD)], [$manual->id]);

        $this->assertSame($rent->id, $matches['a']->id);
    }

    public function test_an_early_payment_belongs_to_the_next_month(): void
    {
        $rent = $this->payment(['due_day' => 1, 'counterparty_account' => self::LANDLORD]);
        Transaction::factory()->forRecurring($rent)->on('2026-10-01')->create();

        $this->assertMatches(['a' => $rent], [$this->candidate('a', date: '2026-10-30', account: self::LANDLORD)]);
    }

    public function test_a_payment_before_the_first_period_is_not_linked(): void
    {
        $this->payment([
            'frequency' => PaymentFrequency::Yearly,
            'start_month' => '2027-03-01',
            'counterparty_account' => self::LANDLORD,
        ]);

        $this->assertMatches([], [$this->candidate('a', account: self::LANDLORD)]);
    }

    public function test_a_transfer_between_own_accounts_only_matches_a_recurring_transfer(): void
    {
        $this->payment(['counterparty_account' => self::LANDLORD]);
        $transfer = $this->candidate('a', account: self::LANDLORD, type: TransactionType::Transfer);

        $this->assertMatches([], [$transfer]);

        $savings = RecurringPayment::factory()->transfer()->create([
            'bank_account_id' => $this->account->id,
            'counterparty_account' => self::LANDLORD,
        ]);
        $this->assertMatches(['a' => $savings], [$transfer]);
    }

    public function test_incoming_money_archived_items_and_other_accounts_are_ignored(): void
    {
        $this->payment(['counterparty_account' => self::LANDLORD, 'archived_at' => now()]);
        RecurringPayment::factory()->create(['counterparty_account' => self::LANDLORD]);

        $this->assertMatches([], [$this->candidate('a', account: self::LANDLORD)]);

        $this->payment(['counterparty_account' => self::LANDLORD]);
        $this->assertMatches([], [$this->candidate('a', amount: 1_500_000, account: self::LANDLORD, type: TransactionType::Income)]);
    }

    /**
     * @param  array<string, RecurringPayment>  $expected
     * @param  list<PaymentCandidate>  $candidates
     */
    private function assertMatches(array $expected, array $candidates): void
    {
        $matches = array_map(fn (RecurringPayment $payment): int => $payment->id, app(RecurringMatcher::class)->match($this->account, $candidates));
        $expected = array_map(fn (RecurringPayment $payment): int => $payment->id, $expected);
        ksort($matches);
        ksort($expected);

        $this->assertSame($expected, $matches);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function payment(array $attributes): RecurringPayment
    {
        return RecurringPayment::factory()->create(['bank_account_id' => $this->account->id, ...$attributes]);
    }

    private function candidate(
        string $key,
        int $amount = -1_500_000,
        string $date = '2026-10-15',
        ?string $account = null,
        string $text = '',
        TransactionType $type = TransactionType::Expense,
    ): PaymentCandidate {
        return new PaymentCandidate($key, CarbonImmutable::parse($date), $amount, $type, $account, $text);
    }
}
