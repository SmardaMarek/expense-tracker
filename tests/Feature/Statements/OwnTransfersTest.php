<?php

declare(strict_types=1);

namespace Tests\Feature\Statements;

use App\Enums\StatementBank;
use App\Enums\TransactionType;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Statements\ParsedStatement;
use App\Statements\ParsedTransaction;
use App\Statements\StatementImporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OwnTransfersTest extends TestCase
{
    use RefreshDatabase;

    private BankAccount $personal;

    private BankAccount $shared;

    protected function setUp(): void
    {
        parent::setUp();

        $this->personal = BankAccount::factory()->create();
        $this->shared = BankAccount::factory()->create();
    }

    #[DataProvider('importOrders')]
    public function test_both_sides_without_an_account_number_become_a_transfer(bool $personalFirst): void
    {
        $imports = [
            fn () => $this->import($this->personal, [$this->row(-500_000, '2026-10-05')]),
            fn () => $this->import($this->shared, [$this->row(500_000, '2026-10-07')]),
        ];

        foreach ($personalFirst ? $imports : array_reverse($imports) as $import) {
            $import();
        }

        $this->assertSame(2, Transaction::query()->where('type', TransactionType::Transfer)->count());
    }

    #[DataProvider('importOrders')]
    public function test_one_side_with_an_account_number_is_enough(bool $personalFirst): void
    {
        $imports = [
            fn () => $this->import($this->personal, [$this->row(-500_000, '2026-10-05', $this->shared->account_number)]),
            fn () => $this->import($this->shared, [$this->row(500_000, '2026-10-05')]),
        ];

        foreach ($personalFirst ? $imports : array_reverse($imports) as $import) {
            $import();
        }

        $this->assertSame(2, Transaction::query()->where('type', TransactionType::Transfer)->count());
    }

    public function test_a_payment_to_an_own_account_with_an_iban_is_a_transfer(): void
    {
        BankAccount::factory()->create(['account_number' => 'LT121000011101001000']);

        $this->import($this->personal, [$this->row(-500_000, '2026-10-05', 'LT12 1000 0111 0100 1000')]);

        $this->assertSame(1, Transaction::query()->where('type', TransactionType::Transfer)->count());
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function importOrders(): array
    {
        return ['personal account first' => [true], 'shared account first' => [false]];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('unrelatedOtherSides')]
    public function test_an_other_side_that_is_not_a_transfer_leaves_both_alone(array $attributes): void
    {
        $existing = $this->existing($this->personal, $attributes);

        $this->import($this->shared, [$this->row(500_000, '2026-10-05')]);

        $this->assertSame(TransactionType::Expense, $existing->refresh()->type);
        $this->assertSame(TransactionType::Income, $this->imported()->type);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unrelatedOtherSides(): array
    {
        return [
            'card payment' => [['is_card_payment' => true]],
            'sent to someone else' => [['counterparty_account' => '19-2000145399/0800']],
            'four days away' => [['booked_on' => '2026-10-01']],
            'another amount' => [['amount' => -500_100]],
        ];
    }

    public function test_a_categorized_payment_is_not_converted(): void
    {
        $existing = $this->existing($this->personal, ['category_id' => Category::factory()->create()->id]);

        $this->import($this->shared, [$this->row(500_000, '2026-10-05')]);

        $this->assertSame(TransactionType::Expense, $existing->refresh()->type);
        $this->assertSame(TransactionType::Income, $this->imported()->type);
    }

    public function test_a_recurring_payment_is_not_converted(): void
    {
        $payment = RecurringPayment::factory()->create(['bank_account_id' => $this->personal->id]);
        $existing = $this->existing($this->personal, ['recurring_payment_id' => $payment->id]);

        $this->import($this->shared, [$this->row(500_000, '2026-10-05')]);

        $this->assertSame(TransactionType::Expense, $existing->refresh()->type);
    }

    public function test_a_card_payment_row_is_not_a_transfer(): void
    {
        $existing = $this->existing($this->personal, ['amount' => 500_000, 'type' => TransactionType::Income]);

        $this->import($this->shared, [$this->row(-500_000, '2026-10-05', isCardPayment: true)]);

        $this->assertSame(TransactionType::Income, $existing->refresh()->type);
        $this->assertSame(TransactionType::Expense, $this->imported()->type);
    }

    public function test_several_possible_other_sides_are_left_alone(): void
    {
        $this->existing($this->personal);
        $this->existing(BankAccount::factory()->create());

        $this->import($this->shared, [$this->row(500_000, '2026-10-05')]);

        $this->assertDatabaseMissing('transactions', ['type' => TransactionType::Transfer->value]);
    }

    public function test_two_rows_that_fit_the_same_other_side_are_left_alone(): void
    {
        $this->existing($this->personal);

        $this->import($this->shared, [$this->row(500_000, '2026-10-05'), $this->row(500_000, '2026-10-06')]);

        $this->assertDatabaseMissing('transactions', ['type' => TransactionType::Transfer->value]);
    }

    public function test_a_transfer_that_already_has_its_other_side_does_not_claim_a_second_one(): void
    {
        $this->import($this->personal, [$this->row(-500_000, '2026-10-05')]);
        $this->import($this->shared, [$this->row(500_000, '2026-10-05')]);

        $this->import($this->shared, [$this->row(500_000, '2026-10-07')]);

        $this->assertSame(TransactionType::Income, $this->imported()->type);
    }

    public function test_a_merged_manual_payment_can_be_one_side_of_a_transfer(): void
    {
        $manual = $this->existing($this->shared, ['amount' => 500_000, 'type' => TransactionType::Income]);
        $existing = $this->existing($this->personal);

        $this->import($this->shared, [$this->row(500_000, '2026-10-05')]);

        $this->assertDatabaseCount('transactions', 2);
        $this->assertSame(TransactionType::Transfer, $manual->refresh()->type);
        $this->assertSame(TransactionType::Transfer, $existing->refresh()->type);
    }

    public function test_the_preview_does_not_change_the_other_side(): void
    {
        $existing = $this->existing($this->personal);

        $preview = app(StatementImporter::class)->preview($this->statement($this->shared, [$this->row(500_000, '2026-10-05')]));

        $this->assertSame(TransactionType::Transfer, $preview->rows[0]->type);
        $this->assertSame(TransactionType::Expense, $existing->refresh()->type);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function existing(BankAccount $account, array $attributes = []): Transaction
    {
        return Transaction::factory()->forAccount($account)->on('2026-10-05')->create(['amount' => -500_000, ...$attributes]);
    }

    private function imported(): Transaction
    {
        return Transaction::query()->whereNotNull('import_key')->latest('id')->firstOrFail();
    }

    private function row(int $amount, string $date, ?string $account = null, bool $isCardPayment = false): ParsedTransaction
    {
        $day = CarbonImmutable::parse($date);

        return new ParsedTransaction($day, $day, $amount, null, $date.$amount, 'Úhrada', null, $account, null, null, $isCardPayment);
    }

    /**
     * @param  list<ParsedTransaction>  $rows
     */
    private function import(BankAccount $account, array $rows): void
    {
        app(StatementImporter::class)->import($this->statement($account, $rows), 'hash');
    }

    /**
     * @param  list<ParsedTransaction>  $rows
     */
    private function statement(BankAccount $account, array $rows): ParsedStatement
    {
        $month = CarbonImmutable::parse('2026-10-01');

        return new ParsedStatement(StatementBank::Csob, $account->account_number, $month, $month->endOfMonth(), 0, 0, $rows);
    }
}
