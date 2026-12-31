<?php

declare(strict_types=1);

namespace Tests\Feature\Statements;

use App\Backup\DatabaseSnapshot;
use App\Livewire\StatementImports;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\RecurringPayment;
use App\Models\StatementImport;
use App\Models\Transaction;
use App\Statements\PdfTextExtractor;
use App\Statements\StatementException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class StatementImportPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_uploading_a_statement_shows_a_preview_without_saving_anything(): void
    {
        BankAccount::factory()->create(['account_number' => '123456789/0300', 'name' => 'Osobní ČSOB']);
        $this->fakeStatementText($this->fixture());

        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSet('failure', null)
            ->assertSee('Zkontrolujte před importem')
            ->assertSee('Osobní ČSOB')
            ->assertSee('Zůstatky sedí')
            ->assertSee('Importovat 6 transakcí')
            ->assertSee('ALBERT 1234 PRAHA');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_the_preview_shows_recognized_recurring_payments(): void
    {
        $account = BankAccount::factory()->create(['account_number' => '123456789/0300']);
        RecurringPayment::factory()->create([
            'name' => 'Nájem bytu',
            'match_text' => 'najem',
            'bank_account_id' => $account->id,
            'amount' => 150_000,
            'due_day' => 1,
            'category_id' => Category::factory()->create(['name' => 'Bydlení'])->id,
        ]);
        $this->fakeStatementText($this->fixture());

        $component = Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSee('Pravidelné platby: 1')
            ->assertSee('Bydlení')
            ->assertSee('Nájem bytu');

        $component->call('toggleHidden', $component->get('preview')['rows'][0]['key'])
            ->assertSee('Bydlení')
            ->assertDontSee('Nájem bytu')
            ->assertSee('Skrytá platba');
    }

    public function test_confirming_imports_the_transactions_and_discards_the_file(): void
    {
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $this->fakeStatementText($this->fixture());

        $component = Livewire::test(StatementImports::class)->set('statement', $this->pdf());
        $component->call('import')
            ->assertSet('preview', null)
            ->assertSet('statement', null)
            ->assertSee('Importováno transakcí: 6');

        $this->assertDatabaseCount('transactions', 6);
        $this->assertDatabaseCount('statement_imports', 1);
    }

    public function test_importing_an_older_statement_moves_the_start_of_a_recurring_payment(): void
    {
        $account = BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $rent = RecurringPayment::factory()->create([
            'match_text' => 'najem', 'bank_account_id' => $account->id, 'amount' => 150_000, 'due_day' => 1, 'start_month' => '2026-12-01',
        ]);
        $this->fakeStatementText($this->fixture());

        Livewire::test(StatementImports::class)->set('statement', $this->pdf())->call('import');

        $this->assertSame(1, $rent->transactions()->count());
        $this->assertSame('2026-09-01', $rent->refresh()->start_month->toDateString());
    }

    public function test_the_import_is_followed_by_a_backup(): void
    {
        $root = sys_get_temp_dir().'/import-backup-'.Str::uuid();
        File::makeDirectory($root);
        File::put($root.'/source.sqlite', '');
        config([
            'backup.folder' => $root.'/copies',
            'database.connections.import_backup' => ['driver' => 'sqlite', 'database' => $root.'/source.sqlite', 'prefix' => ''],
        ]);
        DB::connection('import_backup')->statement('create table payments (id integer primary key)');
        $this->app->bind(DatabaseSnapshot::class, fn (): DatabaseSnapshot => new DatabaseSnapshot(DB::connection('import_backup')));
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $this->fakeStatementText($this->fixture());

        Livewire::test(StatementImports::class)->set('statement', $this->pdf())->call('import')
            ->assertSee("Data jsou zálohovaná do {$root}/copies.");

        $this->assertCount(1, File::files($root.'/copies'));
        DB::purge('import_backup');
        File::deleteDirectory($root);
    }

    public function test_the_import_succeeds_when_the_backup_fails(): void
    {
        config(['backup.folder' => base_path('composer.json')]);
        Exceptions::fake();
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $this->fakeStatementText($this->fixture());

        Livewire::test(StatementImports::class)->set('statement', $this->pdf())->call('import')
            ->assertSee('Importováno transakcí: 6')
            ->assertSee('se nepovedla');

        $this->assertDatabaseCount('transactions', 6);
    }

    public function test_importing_categorizes_card_payments_with_ai(): void
    {
        config(['services.gemini.key' => 'test-key']);
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $groceries = Category::factory()->create(['name' => 'Potraviny']);
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"1": "Potraviny"}']]]]]])]);
        $this->fakeStatementText($this->fixture());

        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->call('import')
            ->assertSee('Zařazeno podle dřívějších plateb: 0, pomocí AI: 1, zbývá na vás: 5.');

        $this->assertDatabaseHas('transactions', ['bank_reference' => '10002', 'is_card_payment' => true, 'is_ai_categorized' => true, 'category_id' => $groceries->id]);
        $this->assertDatabaseHas('transactions', ['bank_reference' => '10001', 'is_card_payment' => false, 'category_id' => null]);
    }

    public function test_the_import_succeeds_when_ai_is_unavailable(): void
    {
        config(['services.gemini.key' => 'test-key']);
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        Category::factory()->create();
        Http::fake(['*' => Http::response([], 429)]);
        $this->fakeStatementText($this->fixture());

        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->call('import')
            ->assertSee('Importováno transakcí: 6')
            ->assertSee('Bezplatný limit Gemini je vyčerpaný');

        $this->assertDatabaseCount('transactions', 6);
    }

    public function test_a_second_upload_of_the_same_statement_shows_everything_as_already_imported(): void
    {
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $this->fakeStatementText($this->fixture());
        Livewire::test(StatementImports::class)->set('statement', $this->pdf())->call('import');

        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSee('Už importované: 6')
            ->assertSee('Není co importovat');
    }

    public function test_an_unknown_account_shows_an_error_and_discards_the_file(): void
    {
        $this->fakeStatementText($this->fixture());

        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSet('preview', null)
            ->assertSet('statement', null)
            ->assertSee('není mezi vašimi bankovními účty');
    }

    public function test_an_unsupported_statement_is_reported(): void
    {
        BankAccount::factory()->create();
        $this->fakeStatementText('Nějaký jiný dokument bez výpisu');

        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSee('Tento formát výpisu zatím není podporovaný');
    }

    public function test_an_unreadable_file_is_reported(): void
    {
        $this->app->instance(PdfTextExtractor::class, new class implements PdfTextExtractor
        {
            public function extract(string $path): string
            {
                throw StatementException::unreadable();
            }
        });

        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSee('Soubor se nepodařilo přečíst jako PDF výpis');
    }

    public function test_a_statement_with_a_broken_balance_is_not_imported(): void
    {
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $this->fakeStatementText(str_replace('10002 -1 234,56 7 265,44', '10002 -1 234,56 7 265,45', $this->fixture()));

        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSee('Kontrola zůstatků nesouhlasí na řádku 2');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_only_pdf_files_are_accepted(): void
    {
        Livewire::test(StatementImports::class)
            ->set('statement', UploadedFile::fake()->create('vypis.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'))
            ->assertHasErrors('statement');
    }

    public function test_rows_can_be_hidden_in_the_preview_before_importing(): void
    {
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $this->fakeStatementText($this->fixture());

        $component = Livewire::test(StatementImports::class)->set('statement', $this->pdf());
        $ikeaKey = collect($component->get('preview')['rows'])->firstWhere('name', 'IKEA PRAHA')['key'];

        $component->call('toggleHidden', $ikeaKey)
            ->assertSee('Skryté: 1')
            ->assertSee('Skrytá platba')
            ->call('import');

        $this->assertDatabaseHas('transactions', ['counterparty_name' => 'IKEA PRAHA', 'is_hidden' => true]);
        $this->assertSame(5, Transaction::query()->where('is_hidden', false)->count());
    }

    public function test_hiding_a_row_twice_shows_it_again(): void
    {
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $this->fakeStatementText($this->fixture());

        $component = Livewire::test(StatementImports::class)->set('statement', $this->pdf());
        $key = $component->get('preview')['rows'][0]['key'];

        $component->call('toggleHidden', $key)->call('toggleHidden', $key)->assertSet('hidden_keys', []);
    }

    public function test_the_preview_marks_payments_merged_with_manual_entries(): void
    {
        $account = BankAccount::factory()->create(['account_number' => '123456789/0300']);
        Transaction::factory()->forAccount($account)->on('2026-09-28')->create(['amount' => -1_234_500, 'counterparty_name' => 'Nábytek']);
        $this->fakeStatementText($this->fixture());

        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSee('Nové: 5')
            ->assertSee('Sloučené s ručně zadanými: 1')
            ->assertSee('Sloučí se s ručně zadanou platbou')
            ->assertSee('Importovat 6 transakcí')
            ->call('import')
            ->assertSee('Sloučeno s ručně zadanými platbami: 1.');

        $this->assertDatabaseCount('transactions', 6);
    }

    public function test_the_preview_does_not_reveal_a_payment_merged_with_a_hidden_entry(): void
    {
        $account = BankAccount::factory()->create(['account_number' => '123456789/0300']);
        Transaction::factory()->forAccount($account)->on('2026-09-28')->create(['amount' => -1_234_500, 'counterparty_name' => 'Tajný dárek', 'is_hidden' => true]);
        $this->fakeStatementText($this->fixture());

        $component = Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSee('Skrytá platba')
            ->assertDontSee('Tajný dárek')
            ->assertDontSee('IKEA PRAHA');
        $this->assertStringNotContainsString('IKEA', (string) json_encode($component->get('preview')));

        $component->call('import');
        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSee('Už importované: 6')
            ->assertDontSee('IKEA PRAHA');
    }

    public function test_the_confirmation_does_not_count_merged_manual_entries(): void
    {
        $account = BankAccount::factory()->create(['account_number' => '123456789/0300']);
        Transaction::factory()->forAccount($account)->on('2026-09-28')->create(['amount' => -1_234_500]);
        $this->fakeStatementText($this->fixture());
        Livewire::test(StatementImports::class)->set('statement', $this->pdf())->call('import');

        Livewire::test(StatementImports::class)
            ->assertSee('Opravdu smazat tento import a jeho transakce (5)?')
            ->call('deleteImport', StatementImport::query()->value('id'))
            ->assertSee('Import byl smazán i s jeho transakcemi (5).');

        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_an_air_bank_statement_is_recognized(): void
    {
        BankAccount::factory()->create(['account_number' => '2000145399/3030', 'name' => 'Osobní Air Bank']);
        $this->fakeStatementText((string) file_get_contents(base_path('tests/Fixtures/Statements/air-bank-invented.txt')));

        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSet('failure', null)
            ->assertSee('Osobní Air Bank')
            ->assertSee('Importovat 10 transakcí')
            ->assertDontSee('Jana Testovací');
    }

    public function test_deleting_an_import_removes_only_its_own_transactions(): void
    {
        $account = BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $manual = Transaction::factory()->forAccount($account)->create();
        $this->fakeStatementText($this->fixture());
        Livewire::test(StatementImports::class)->set('statement', $this->pdf())->call('import');
        $import = StatementImport::query()->firstOrFail();

        Livewire::test(StatementImports::class)
            ->assertSeeHtml('wire:click="deleteImport('.$import->id.')"')
            ->call('deleteImport', $import->id)
            ->assertSee('Import byl smazán i s jeho transakcemi (6).')
            ->assertDontSee('Historie importů');

        $this->assertModelMissing($import);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertModelExists($manual);
    }

    public function test_a_deleted_import_can_be_imported_again(): void
    {
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $this->fakeStatementText($this->fixture());
        Livewire::test(StatementImports::class)->set('statement', $this->pdf())->call('import');
        Livewire::test(StatementImports::class)->call('deleteImport', StatementImport::query()->value('id'));

        Livewire::test(StatementImports::class)
            ->set('statement', $this->pdf())
            ->assertSee('Importovat 6 transakcí');
    }

    public function test_deleting_a_later_import_keeps_rows_owned_by_the_earlier_one(): void
    {
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $this->fakeStatementText($this->fixture());
        Livewire::test(StatementImports::class)->set('statement', $this->pdf())->call('import');
        Livewire::test(StatementImports::class)->set('statement', $this->pdf())->call('import');
        $second = StatementImport::query()->latest('id')->firstOrFail();

        Livewire::test(StatementImports::class)->call('deleteImport', $second->id);

        $this->assertDatabaseCount('transactions', 6);
        $this->assertDatabaseCount('statement_imports', 1);
    }

    public function test_the_confirmation_names_how_many_transactions_will_be_deleted(): void
    {
        BankAccount::factory()->create(['account_number' => '123456789/0300']);
        $this->fakeStatementText($this->fixture());
        Livewire::test(StatementImports::class)->set('statement', $this->pdf())->call('import');

        Livewire::test(StatementImports::class)
            ->assertSee('Opravdu smazat tento import a jeho transakce (6)?');
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->create('vypis.pdf', 50, 'application/pdf');
    }

    private function fixture(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/Statements/csob-invented.txt'));
    }

    private function fakeStatementText(string $text): void
    {
        $this->app->instance(PdfTextExtractor::class, new readonly class($text) implements PdfTextExtractor
        {
            public function __construct(private string $text) {}

            public function extract(string $path): string
            {
                return $this->text;
            }
        });
    }
}
