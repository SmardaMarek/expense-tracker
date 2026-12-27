<?php

declare(strict_types=1);

namespace Tests\Feature\Statements;

use App\Categorization\TransactionCategorizer;
use App\Enums\PaymentFrequency;
use App\Enums\TransactionSource;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\RecurringPayment;
use App\Models\StatementImport;
use App\Models\Transaction;
use App\Recurring\RecordPayment;
use App\Statements\ParsedStatement;
use App\Statements\Parsers\AirBankStatementParser;
use App\Statements\Parsers\CsobStatementParser;
use App\Statements\StatementImporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManualPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private const CARD_AMOUNT = -1_234_500;

    private const RENT_AMOUNT = -150_000;

    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = BankAccount::factory()->create(['account_number' => '123456789/0300']);
    }

    public function test_merging_keeps_what_the_user_entered_and_takes_the_bank_data(): void
    {
        $category = Category::factory()->create();
        $manual = $this->manual('2026-08-31', self::RENT_AMOUNT, [
            'category_id' => $category->id,
            'counterparty_name' => 'Domácí',
            'note' => 'Moje poznámka',
            'is_hidden' => true,
        ]);

        $import = $this->import();

        $manual->refresh();
        $this->assertSame(6, Transaction::query()->count());
        $this->assertSame(6, $import->imported_count);
        $this->assertSame($category->id, $manual->category_id);
        $this->assertSame('Domácí', $manual->counterparty_name);
        $this->assertSame('Moje poznámka', $manual->note);
        $this->assertTrue($manual->is_hidden);
        $this->assertSame(TransactionSource::Manual, $manual->source);
        $this->assertSame('2026-09-02', $manual->booked_on->toDateString());
        $this->assertSame('2026-09-02', $manual->posted_on->toDateString());
        $this->assertSame('10001', $manual->bank_reference);
        $this->assertSame($import->id, $manual->statement_import_id);
        $this->assertSame('2000145399/0800', $manual->counterparty_account);
        $this->assertSame('123456', $manual->variable_symbol);
        $this->assertSame('Najem zari', $manual->message);
    }

    public function test_importing_again_after_a_merge_skips_every_row(): void
    {
        $this->manual('2026-09-02', self::RENT_AMOUNT);
        $this->import();

        $second = $this->import();

        $this->assertSame(6, $second->skipped_count);
        $this->assertDatabaseCount('transactions', 6);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('differentPayments')]
    public function test_a_different_payment_is_not_merged(string $date, int $amount, array $attributes = []): void
    {
        $manual = $this->manual($date, $amount, $attributes);

        $this->import();

        $this->assertDatabaseCount('transactions', 7);
        $this->assertSame($attributes['import_key'] ?? null, $manual->refresh()->import_key);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2?: array<string, mixed>}>
     */
    public static function differentPayments(): array
    {
        return [
            'six days away' => ['2026-09-08', self::RENT_AMOUNT],
            'another amount' => ['2026-09-02', self::RENT_AMOUNT - 100],
            'opposite direction' => ['2026-09-02', -self::RENT_AMOUNT, ['type' => 'income']],
            'already imported' => ['2026-09-02', self::RENT_AMOUNT, ['import_key' => 'other', 'source' => TransactionSource::Import]],
        ];
    }

    public function test_a_payment_on_another_account_is_not_merged(): void
    {
        Transaction::factory()->on('2026-09-02')->create(['amount' => self::RENT_AMOUNT]);

        $this->import();

        $this->assertDatabaseCount('transactions', 7);
    }

    public function test_one_row_merges_only_with_the_closest_manual_payment(): void
    {
        $far = $this->manual('2026-08-30', self::RENT_AMOUNT);
        $close = $this->manual('2026-09-03', self::RENT_AMOUNT);

        $this->import();

        $this->assertNull($far->refresh()->import_key);
        $this->assertNotNull($close->refresh()->import_key);
        $this->assertDatabaseCount('transactions', 7);
    }

    public function test_one_manual_payment_merges_with_only_one_of_two_identical_rows(): void
    {
        BankAccount::factory()->create(['account_number' => '2000145399/3030']);
        Transaction::factory()
            ->forAccount(BankAccount::query()->where('account_number', '2000145399/3030')->firstOrFail())
            ->on('2026-10-11')
            ->create(['amount' => -5_000]);
        $statement = (new AirBankStatementParser)->parse((string) file_get_contents(base_path('tests/Fixtures/Statements/air-bank-invented.txt')));

        app(StatementImporter::class)->import($statement, 'hash');
        $second = app(StatementImporter::class)->import($statement, 'hash');

        $this->assertSame(2, Transaction::query()->where('amount', -5_000)->count());
        $this->assertSame(10, $second->skipped_count);
        $this->assertDatabaseCount('transactions', 10);
    }

    public function test_a_recorded_recurring_payment_is_merged_even_with_another_amount(): void
    {
        $category = Category::factory()->create();
        $rent = $this->rent(['amount' => 160_000, 'category_id' => $category->id]);
        $recorded = app(RecordPayment::class)->handle($rent, CarbonImmutable::parse('2026-09-01'));

        $this->import();

        $recorded->refresh();
        $this->assertDatabaseCount('transactions', 6);
        $this->assertSame(self::RENT_AMOUNT, $recorded->amount);
        $this->assertSame($rent->id, $recorded->recurring_payment_id);
        $this->assertSame($category->id, $recorded->category_id);
        $this->assertSame('10001', $recorded->bank_reference);
    }

    public function test_a_recurring_payment_recorded_for_another_month_is_left_alone(): void
    {
        $rent = $this->rent(['amount' => 160_000]);
        $recorded = app(RecordPayment::class)->handle($rent, CarbonImmutable::parse('2026-08-01'));

        $this->import();

        $this->assertNull($recorded->refresh()->import_key);
        $this->assertSame(2, Transaction::query()->where('recurring_payment_id', $rent->id)->count());
    }

    public function test_a_weekly_payment_recorded_for_the_previous_week_is_left_alone(): void
    {
        $weekly = $this->rent(['frequency' => PaymentFrequency::Weekly, 'due_day' => 3]);
        $previousWeek = $this->manual('2026-08-28', self::RENT_AMOUNT, ['recurring_payment_id' => $weekly->id]);

        $this->import();

        $this->assertNull($previousWeek->refresh()->import_key);
        $this->assertSame(2, $weekly->transactions()->count());
    }

    public function test_an_unlinked_manual_payment_gets_the_recognized_recurring_payment_and_its_category(): void
    {
        $category = Category::factory()->create();
        $rent = $this->rent(['category_id' => $category->id]);
        $manual = $this->manual('2026-09-02', self::RENT_AMOUNT);

        $this->import();

        $this->assertSame($rent->id, $manual->refresh()->recurring_payment_id);
        $this->assertSame($category->id, $manual->category_id);
    }

    public function test_a_name_typed_by_the_user_is_never_sent_to_ai(): void
    {
        config(['services.gemini.key' => 'test-key']);
        Category::factory()->create(['name' => 'Bydlení']);
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '{}']]]]]])]);
        $named = $this->manual('2026-09-28', self::CARD_AMOUNT, ['counterparty_name' => 'Janin stolek']);
        $unnamed = $this->manual('2026-09-01', -123_456, ['counterparty_name' => null]);

        $import = $this->import();
        app(TransactionCategorizer::class)->categorize(Transaction::query()->where('statement_import_id', $import->id));

        $this->assertFalse($named->refresh()->is_card_payment);
        $this->assertTrue($unnamed->refresh()->is_card_payment);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => str_contains(mb_strtolower($request->body()), 'stolek'));
    }

    public function test_deleting_the_import_keeps_merged_payments_so_they_can_be_merged_again(): void
    {
        $manual = $this->manual('2026-09-28', self::CARD_AMOUNT, ['counterparty_name' => null]);
        $import = $this->import();

        $deleted = app(StatementImporter::class)->revert($import);

        $manual->refresh();
        $this->assertSame(5, $deleted);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertNull($manual->import_key);
        $this->assertNull($manual->posted_on);
        $this->assertNull($manual->bank_reference);
        $this->assertNull($manual->statement_import_id);
        $this->assertFalse($manual->is_card_payment);

        $this->import();

        $this->assertDatabaseCount('transactions', 6);
        $this->assertTrue($manual->refresh()->is_card_payment);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function manual(string $date, int $amount, array $attributes = []): Transaction
    {
        return Transaction::factory()->forAccount($this->account)->on($date)->create(['amount' => $amount, ...$attributes]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function rent(array $attributes = []): RecurringPayment
    {
        return RecurringPayment::factory()->create([
            'name' => 'Nájem',
            'bank_account_id' => $this->account->id,
            'amount' => 150_000,
            'due_day' => 1,
            'start_month' => '2026-01-01',
            ...$attributes,
        ]);
    }

    private function import(): StatementImport
    {
        return app(StatementImporter::class)->import($this->statement(), 'hash');
    }

    private function statement(): ParsedStatement
    {
        return (new CsobStatementParser)->parse((string) file_get_contents(base_path('tests/Fixtures/Statements/csob-invented.txt')));
    }
}
