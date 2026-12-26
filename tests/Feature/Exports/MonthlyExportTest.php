<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Enums\PaymentFrequency;
use App\Exports\MonthlyExport;
use App\Exports\Workbook;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\Member;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Reports\MonthlySummary;
use App\Reports\MonthlySummaryData;
use App\Transactions\TransactionFilter;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class MonthlyExportTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    private Member $petr;

    private BankAccount $personal;

    private BankAccount $shared;

    private RecurringPayment $rent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-10-20 12:00:00');
        $this->path = (string) tempnam(sys_get_temp_dir(), 'export-test');
    }

    protected function tearDown(): void
    {
        File::delete($this->path);

        parent::tearDown();
    }

    public function test_the_route_downloads_the_filtered_month(): void
    {
        $this->seedHousehold();

        $response = $this->get(route('export', ['month' => '2026-10', 'owner' => TransactionFilter::SHARED]));

        $response->assertOk();
        $response->assertDownload('vydaje-2026-10.xlsx');
        $sheets = $this->read($response->streamedContent());
        $this->assertSame(['Souhrn', 'Fixní výdaje', 'Variabilní výdaje', 'Transakce'], array_keys($sheets));
        $this->assertSame([$this->shared->name], array_values(array_unique(array_column(array_slice($sheets['Transakce'], 1), 1))));
    }

    public function test_the_summary_matches_the_dashboard_figures(): void
    {
        $this->seedHousehold();
        $summary = $this->summary();

        $rows = $this->export()['Souhrn'];
        $figures = array_column($rows, 1, 0);

        $this->assertSame(['Období', 'říjen 2026'], array_slice($rows[0], 0, 2));
        $this->assertEquals($summary->current->income / 100, $figures['Příjmy']);
        $this->assertEquals($summary->current->expenses / 100, $figures['Výdaje']);
        $this->assertEquals($summary->current->balance() / 100, $figures['Bilance']);
        $this->assertEquals($summary->current->saved / 100, $figures['Ušetřeno']);
        $this->assertEquals($summary->current->invested / 100, $figures['Investováno']);
        $this->assertEquals($summary->current->movement / 100, $figures['Pohyb na účtech']);
        $this->assertEquals($summary->fixedExpenses / 100, $figures['Fixní výdaje']);
        $this->assertEquals($summary->leftAfterFixed() / 100, $figures['Zbývá po fixních']);
        $this->assertEquals(1_234.56, $figures['Potraviny']);
        $this->assertEquals(50_000, $figures['Mzda']);
        $this->assertContains(['Petr', 50_000, 1_734.56, 48_265.44, 0, 0], $rows);
    }

    public function test_the_filter_limits_every_sheet_and_drops_the_owner_table(): void
    {
        $this->seedHousehold();
        $summary = $this->summary((string) $this->petr->id);

        $sheets = $this->export((string) $this->petr->id);
        $figures = array_column($sheets['Souhrn'], 1, 0);

        $this->assertSame('Petr', $figures['Vlastník']);
        $this->assertEquals($summary->current->expenses / 100, $figures['Výdaje']);
        $this->assertNotContains('Převody ven', array_merge(...$sheets['Souhrn']));
        $this->assertNotContains('Nájem bytu', array_merge(...$sheets['Fixní výdaje']));
        $this->assertCount(1 + 3, $sheets['Transakce']);
    }

    public function test_fixed_expenses_list_due_payments_with_their_status(): void
    {
        $this->seedHousehold();
        RecurringPayment::factory()->create(['name' => 'Internet', 'amount' => 50_000, 'due_day' => 28, 'bank_account_id' => $this->shared->id]);
        RecurringPayment::factory()->transfer()->create(['name' => 'Na dovolenou', 'amount' => 100_000, 'bank_account_id' => $this->shared->id]);
        RecurringPayment::factory()->create(['name' => 'Pojistka', 'frequency' => PaymentFrequency::Yearly, 'start_month' => '2026-03-01', 'bank_account_id' => $this->shared->id]);

        $rows = $this->export()['Fixní výdaje'];
        $names = array_column($rows, 0);

        $this->assertContains(['Internet', '', $this->shared->name, 'Čeká', 500, ''], $rows);
        $this->assertContains(['Nájem bytu', 'Bydlení', $this->shared->name, 'Zaplaceno', 15_000, 15_500], $rows);
        $this->assertEquals($this->summary()->fixedExpenses / 100, $rows[3][5]);
        $this->assertEquals(16_000, $rows[3][5]);
        $this->assertSame(['Pravidelný převod (není výdaj)', 'Na dovolenou'], array_slice($names, 4));
    }

    public function test_variable_expenses_leave_out_payments_linked_to_recurring_ones(): void
    {
        $this->seedHousehold();

        $rows = array_column($this->export()['Variabilní výdaje'], 1, 0);

        $this->assertEquals(1_234.56, $rows['Potraviny']);
        $this->assertEquals(500, $rows['Bez kategorie']);
        $this->assertEquals(1_734.56, $rows['Celkem']);
        $this->assertArrayNotHasKey('Bydlení', $rows);
    }

    public function test_transactions_have_real_dates_and_numeric_amounts_that_add_up(): void
    {
        $this->seedHousehold();

        $this->export();
        $rows = array_slice($this->cells('Transakce'), 1);

        $this->assertInstanceOf(DateTimeInterface::class, $rows[0]->cells[0]->getValue());
        $this->assertSame('2026-10-05', $rows[0]->cells[0]->getValue()->format('Y-m-d'));
        $this->assertContainsOnlyInstancesOf(NumericCell::class, array_map(fn (Row $row) => $row->cells[11], $rows));
        $this->assertEqualsWithDelta(
            $this->summary()->current->movement / 100,
            array_sum(array_map(fn (Row $row) => $row->cells[11]->getValue(), $rows)),
            0.001,
        );
        $styles = $this->entry('xl/styles.xml');
        $this->assertStringContainsString('#,##0.00\ &quot;Kč&quot;', $styles);
        $this->assertStringContainsString('d\.\ m\.\ yyyy', $styles);
    }

    public function test_hidden_payments_reveal_nothing_about_the_recipient(): void
    {
        $this->seedHousehold();
        Transaction::factory()->forRecurring($this->rent)->on('2026-10-19')->create([
            'amount' => -77_700,
            'is_hidden' => true,
            'counterparty_name' => 'TAJNE-JMENO',
            'counterparty_account' => 'TAJNY-UCET',
            'variable_symbol' => '987654321',
            'message' => 'TAJNA-ZPRAVA',
            'note' => 'TAJNA-POZNAMKA',
        ]);

        $sheets = $this->export();
        $hidden = array_values(array_filter($sheets['Transakce'], fn (array $row): bool => $row[5] === 'Skrytá platba'));

        $this->assertCount(1, $hidden);
        $this->assertSame(['Skrytá platba', '', '', '', '', '', -777], array_slice($hidden[0], 5));

        $everything = json_encode($sheets, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('TAJN', $everything);
        $this->assertStringNotContainsString('987654321', $everything);
    }

    public function test_statement_text_is_never_written_as_a_formula(): void
    {
        $account = BankAccount::factory()->create(['name' => '=1+1']);
        Transaction::factory()->forAccount($account)->on('2026-10-10')->create([
            'counterparty_name' => '=HYPERLINK("http://example.test")',
            'counterparty_account' => '+420',
            'variable_symbol' => '0012345678',
            'message' => '-5+5',
            'note' => '@SUM(A1:A2) <b>&amp;',
        ]);

        $row = $this->export()['Transakce'][1];

        $this->assertSame('=1+1', $row[1]);
        $this->assertSame(['=HYPERLINK("http://example.test")', '+420', '0012345678', '-5+5', '@SUM(A1:A2) <b>&amp;'], array_slice($row, 5, 5));

        foreach (range(1, 4) as $sheet) {
            $this->assertStringNotContainsString('<f>', $this->entry("xl/worksheets/sheet{$sheet}.xml"));
        }
    }

    public function test_an_empty_month_still_produces_a_readable_file(): void
    {
        $this->assertCount(1, $this->export()['Transakce']);
    }

    public function test_temporary_files_are_deleted_even_after_a_failure(): void
    {
        $this->export();
        $this->assertSame([], glob(storage_path(Workbook::WORKING_FOLDER.'/*')));

        try {
            Workbook::render(function (Workbook $workbook): void {
                $workbook->headings('Test');

                throw new RuntimeException('Broken on purpose');
            });
            $this->fail('The failure should not be swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Broken on purpose', $exception->getMessage());
        }

        $this->assertSame([], glob(storage_path(Workbook::WORKING_FOLDER.'/*')));
    }

    private function filter(string $owner): TransactionFilter
    {
        return TransactionFilter::fromInput('2026-10', '', $owner, '', '');
    }

    private function summary(string $owner = ''): MonthlySummaryData
    {
        return app(MonthlySummary::class)->build($this->filter($owner));
    }

    /**
     * @return array<string, list<array<int, mixed>>>
     */
    private function export(string $owner = ''): array
    {
        return $this->read(app(MonthlyExport::class)->contents($this->filter($owner)));
    }

    /**
     * @return array<string, list<array<int, mixed>>>
     */
    private function read(string $contents): array
    {
        File::put($this->path, $contents);
        $sheets = [];

        foreach (['Souhrn', 'Fixní výdaje', 'Variabilní výdaje', 'Transakce'] as $name) {
            $sheets[$name] = array_map(fn (Row $row): array => $row->toArray(), $this->cells($name));
        }

        return $sheets;
    }

    /**
     * @return list<Row>
     */
    private function cells(string $sheetName): array
    {
        $reader = new Reader(new Options);
        $reader->open($this->path);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            if ($sheet->getName() === $sheetName) {
                $rows = iterator_to_array($sheet->getRowIterator(), false);
            }
        }

        $reader->close();

        return $rows;
    }

    private function entry(string $name): string
    {
        $archive = new ZipArchive;
        $archive->open($this->path);
        $contents = (string) $archive->getFromName($name);
        $archive->close();

        return $contents;
    }

    private function seedHousehold(): void
    {
        $this->petr = Member::factory()->create(['name' => 'Petr']);
        $this->personal = BankAccount::factory()->ownedBy($this->petr)->create();
        $this->shared = BankAccount::factory()->create();
        $groceries = Category::factory()->create(['name' => 'Potraviny']);
        $housing = Category::factory()->create(['name' => 'Bydlení']);
        $salary = Category::factory()->income()->create(['name' => 'Mzda']);
        $this->rent = RecurringPayment::factory()->create([
            'name' => 'Nájem bytu',
            'amount' => 1_500_000,
            'bank_account_id' => $this->shared->id,
            'category_id' => $housing->id,
        ]);

        Transaction::factory()->income()->forAccount($this->personal)->inCategory($salary)->on('2026-10-05')->create(['amount' => 5_000_000]);
        Transaction::factory()->forAccount($this->personal)->inCategory($groceries)->on('2026-10-06')->create(['amount' => -123_456]);
        Transaction::factory()->forAccount($this->personal)->on('2026-10-07')->create(['amount' => -50_000]);
        Transaction::factory()->forRecurring($this->rent)->inCategory($housing)->on('2026-10-15')->create(['amount' => -1_550_000]);
        Transaction::factory()->forAccount($this->personal)->on('2026-09-07')->create(['amount' => -99_900]);
    }
}
