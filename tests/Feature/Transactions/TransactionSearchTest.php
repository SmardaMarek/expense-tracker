<?php

declare(strict_types=1);

namespace Tests\Feature\Transactions;

use App\Livewire\Transactions;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Transactions\TransactionList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TransactionSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-10-15 12:00:00');
    }

    #[DataProvider('visibleTexts')]
    public function test_it_finds_a_transaction_by(string $search): void
    {
        $found = $this->detailedTransaction();
        Transaction::factory()->create(['counterparty_name' => 'Jiný obchod', 'amount' => -99900]);

        $component = Livewire::test(Transactions::class)->set('search', $search);

        $this->assertShown([$found->id], $component);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function visibleTexts(): array
    {
        return [
            'counterparty without diacritics' => ['zlatnictvi SPERK'],
            'counterparty account' => ['2000145399'],
            'variable symbol' => ['77123'],
            'message' => ['prsten'],
            'note' => ['výročí'],
            'category' => ['darky'],
            'bank account' => ['spolecny'],
            'recurring payment' => ['splátka'],
            'whole amount' => ['1234,50'],
            'amount with a space' => ['1 234,50'],
            'amount with a dot' => ['1234.5'],
            'amount in koruny' => ['1234'],
            'amount as displayed' => ["\u{2212}1\u{00A0}234,50\u{00A0}Kč"],
        ];
    }

    #[DataProvider('hiddenTexts')]
    public function test_a_hidden_payment_is_not_found_by(string $search): void
    {
        $this->detailedTransaction(['is_hidden' => true]);

        $component = Livewire::test(Transactions::class)->set('search', $search);

        $this->assertShown([], $component);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hiddenTexts(): array
    {
        return [
            'counterparty' => ['sperk'],
            'counterparty account' => ['2000145399'],
            'variable symbol' => ['77123'],
            'message' => ['prsten'],
            'note' => ['vyroci'],
            'recurring payment' => ['splatka'],
        ];
    }

    #[DataProvider('visibleHiddenTexts')]
    public function test_a_hidden_payment_is_found_by(string $search): void
    {
        $hidden = $this->detailedTransaction(['is_hidden' => true]);

        $component = Livewire::test(Transactions::class)->set('search', $search);

        $this->assertShown([$hidden->id], $component);
        $component->assertDontSeeHtml('Zlatnictví');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function visibleHiddenTexts(): array
    {
        return [
            'category' => ['dárky'],
            'bank account' => ['společný'],
            'amount' => ['1 234,50'],
        ];
    }

    public function test_it_searches_other_months_only_when_asked(): void
    {
        $october = Transaction::factory()->create(['counterparty_name' => 'Lékárna']);
        $may = Transaction::factory()->on('2026-05-02')->create(['counterparty_name' => 'Lékárna']);

        $component = Livewire::test(Transactions::class)
            ->assertDontSee('Hledat ve všech měsících')
            ->set('search', 'lekarna')
            ->assertSee('Hledat ve všech měsících');
        $this->assertShown([$october->id], $component);

        $component->set('all_months', true);
        $this->assertShown([$october->id, $may->id], $component);

        $component->set('search', '')->assertSet('all_months', false);
        $this->assertShown([$october->id], $component);
    }

    public function test_searching_all_months_respects_the_other_filters(): void
    {
        Transaction::factory()->on('2026-05-02')->create(['counterparty_name' => 'Lékárna']);
        $income = Transaction::factory()->income()->on('2026-05-02')->create(['counterparty_name' => 'Lékárna']);

        $component = Livewire::test(Transactions::class)
            ->set('type', 'income')
            ->set('search', 'lekarna')
            ->set('all_months', true);

        $this->assertShown([$income->id], $component);
    }

    public function test_all_months_shows_only_the_newest_matches(): void
    {
        $account = BankAccount::factory()->create();
        $oldest = Transaction::factory()->forAccount($account)->on('2020-01-01')->create(['counterparty_name' => 'Pekárna', 'amount' => -1]);
        Transaction::factory()->forAccount($account)->count(TransactionList::ALL_MONTHS_LIMIT)->create(['counterparty_name' => 'Pekárna']);

        Livewire::test(Transactions::class)
            ->set('search', 'pekarna')
            ->assertDontSee('nejnovějších výsledků')
            ->set('all_months', true)
            ->set('sort', 'amount')
            ->assertViewHas('transactions', fn ($shown): bool => $shown->count() === 200 && ! $shown->contains('id', $oldest->id))
            ->assertSee('Zobrazeno jen 200 nejnovějších výsledků.');
    }

    public function test_a_search_without_results_says_so(): void
    {
        Transaction::factory()->create();

        Livewire::test(Transactions::class)
            ->set('search', 'neexistuje')
            ->assertSee('Hledání neodpovídá žádná transakce.');
    }

    public function test_automatic_categorization_touches_only_the_rows_found(): void
    {
        $category = Category::factory()->create();
        foreach (['ALBERT PRAHA', 'BILLA BRNO'] as $merchant) {
            Transaction::factory()->inCategory($category)->on('2026-08-01')->create(['counterparty_name' => $merchant, 'is_card_payment' => true]);
        }
        $found = Transaction::factory()->create(['counterparty_name' => 'ALBERT PRAHA', 'is_card_payment' => true]);
        $other = Transaction::factory()->create(['counterparty_name' => 'BILLA BRNO', 'is_card_payment' => true]);

        Livewire::test(Transactions::class)
            ->set('search', 'albert')
            ->call('categorize');

        $this->assertSame($category->id, $found->refresh()->category_id);
        $this->assertNull($other->refresh()->category_id);
    }

    public function test_it_shows_the_newest_transactions_first_by_default(): void
    {
        $older = Transaction::factory()->on('2026-10-02')->create();
        $first = Transaction::factory()->on('2026-10-10')->create();
        $second = Transaction::factory()->on('2026-10-10')->create();

        $component = Livewire::test(Transactions::class);
        $this->assertShown([$second->id, $first->id, $older->id], $component);

        $component->call('sortBy', 'date');
        $this->assertShown([$older->id, $first->id, $second->id], $component);
    }

    #[DataProvider('sortableColumns')]
    public function test_it_sorts_by(string $column): void
    {
        $ids = [];
        foreach ([['Zahrada', 300], ['Čaj', 100], ['Dům', 200]] as [$name, $amount]) {
            $ids[$name] = Transaction::factory()
                ->forAccount(BankAccount::factory()->create(['name' => $name]))
                ->inCategory(Category::factory()->create(['name' => $name]))
                ->create(['counterparty_name' => $name, 'amount' => $amount])
                ->id;
        }

        $component = Livewire::test(Transactions::class)->call('sortBy', $column);
        $this->assertShown([$ids['Čaj'], $ids['Dům'], $ids['Zahrada']], $component);

        $component->call('sortBy', $column);
        $this->assertShown([$ids['Zahrada'], $ids['Dům'], $ids['Čaj']], $component);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sortableColumns(): array
    {
        return [
            'description' => ['description'],
            'category' => ['category'],
            'bank account' => ['account'],
            'amount' => ['amount'],
        ];
    }

    public function test_rows_with_the_same_value_stay_newest_first_in_both_directions(): void
    {
        $account = BankAccount::factory()->create();
        $older = Transaction::factory()->forAccount($account)->on('2026-10-02')->create();
        $newer = Transaction::factory()->forAccount($account)->on('2026-10-10')->create();

        $component = Livewire::test(Transactions::class)->call('sortBy', 'account');
        $this->assertShown([$newer->id, $older->id], $component);

        $component->call('sortBy', 'account');
        $this->assertShown([$newer->id, $older->id], $component);
    }

    public function test_hidden_payments_are_sorted_by_their_visible_label(): void
    {
        $hidden = Transaction::factory()->create(['counterparty_name' => 'Aaa', 'is_hidden' => true]);
        $before = Transaction::factory()->create(['counterparty_name' => 'Pekárna']);
        $after = Transaction::factory()->create(['counterparty_name' => 'Tabák']);

        $component = Livewire::test(Transactions::class)->call('sortBy', 'description');

        $this->assertShown([$before->id, $hidden->id, $after->id], $component);
    }

    public function test_an_unknown_sort_column_is_ignored(): void
    {
        Livewire::test(Transactions::class)
            ->call('sortBy', 'counterparty_account')
            ->assertSet('sort', 'date');
    }

    public function test_search_and_sorting_are_read_from_the_url_and_cleared_with_the_filters(): void
    {
        Livewire::withQueryParams(['search' => 'lekarna', 'all_months' => '1', 'sort' => 'amount', 'direction' => 'asc'])
            ->test(Transactions::class)
            ->assertSet('search', 'lekarna')
            ->assertSet('all_months', true)
            ->assertSet('sort', 'amount')
            ->assertSet('direction', 'asc')
            ->assertSee('Zrušit filtry')
            ->call('resetFilters')
            ->assertSet('search', '')
            ->assertSet('all_months', false)
            ->assertSet('sort', 'date')
            ->assertSet('direction', 'desc');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function detailedTransaction(array $attributes = []): Transaction
    {
        $account = BankAccount::factory()->create(['name' => 'Společný účet']);

        return Transaction::factory()
            ->forAccount($account)
            ->inCategory(Category::factory()->create(['name' => 'Dárky']))
            ->create([
                'amount' => -123450,
                'counterparty_name' => 'Zlatnictví Šperk',
                'counterparty_account' => '19-2000145399/0800',
                'variable_symbol' => '77123',
                'message' => 'Prsten',
                'note' => 'Výročí',
                'recurring_payment_id' => RecurringPayment::factory()->create(['name' => 'Splátka', 'bank_account_id' => $account->id])->id,
                ...$attributes,
            ]);
    }

    /**
     * @param  list<int>  $ids
     */
    private function assertShown(array $ids, Testable $component): void
    {
        $this->assertSame($ids, $component->viewData('transactions')->pluck('id')->all());
    }
}
