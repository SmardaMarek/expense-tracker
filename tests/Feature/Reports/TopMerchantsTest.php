<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Models\BankAccount;
use App\Models\Transaction;
use App\Reports\MerchantAmount;
use App\Reports\MonthlySummary;
use App\Reports\TopMerchants;
use App\Transactions\TransactionFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TopMerchantsTest extends TestCase
{
    use RefreshDatabase;

    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = BankAccount::factory()->create();
    }

    public function test_it_groups_card_payments_by_merchant_and_shows_the_latest_name(): void
    {
        $this->expense(['counterparty_name' => 'OBCHOD ALFA 123', 'is_card_payment' => true, 'amount' => -10_000, 'booked_on' => '2026-10-20']);
        $this->expense(['counterparty_name' => 'Obchod Alfa 456', 'is_card_payment' => true, 'amount' => -5_000, 'booked_on' => '2026-10-21']);
        $this->expense(['counterparty_name' => 'Kavárna Beta', 'is_card_payment' => true, 'amount' => -20_000]);

        $this->assertEquals([
            new MerchantAmount('Kavárna Beta', 1, 20_000),
            new MerchantAmount('Obchod Alfa 456', 2, 15_000),
        ], $this->build()->rows);
    }

    public function test_it_groups_bank_transfers_by_account_and_falls_back_to_the_name(): void
    {
        $this->expense(['counterparty_name' => 'Pronajímatel', 'counterparty_account' => '1234567899/0300', 'amount' => -30_000, 'booked_on' => '2026-10-01']);
        $this->expense(['counterparty_name' => 'Jan Vymyšlený', 'counterparty_account' => '1234567899/0300', 'amount' => -30_000, 'booked_on' => '2026-10-02']);
        $this->expense(['counterparty_name' => 'Pronajímatel', 'counterparty_account' => '19-1234567899/0100', 'amount' => -20_000]);
        $this->expense(['counterparty_name' => 'Trafika', 'amount' => -6_000, 'booked_on' => '2026-10-03']);
        $this->expense(['counterparty_name' => ' TRAFIKA', 'amount' => -4_000, 'booked_on' => '2026-10-02']);

        $this->assertEquals([
            new MerchantAmount('Jan Vymyšlený', 2, 60_000),
            new MerchantAmount('Pronajímatel', 1, 20_000),
            new MerchantAmount('Trafika', 2, 10_000),
        ], $this->build()->rows);
    }

    public function test_payments_without_a_name_show_the_account_the_message_or_a_placeholder(): void
    {
        $this->expense(['counterparty_name' => null, 'counterparty_account' => '1234567899/0300', 'amount' => -300]);
        $this->expense(['counterparty_name' => null, 'message' => 'Vedení účtu', 'amount' => -200]);
        $this->expense(['counterparty_name' => null, 'amount' => -100]);

        $names = array_map(fn (MerchantAmount $row): string => $row->name, $this->build()->rows);

        $this->assertSame(['1234567899/0300', 'Vedení účtu', 'Bez příjemce'], $names);
    }

    public function test_names_made_only_of_numbers_stay_apart(): void
    {
        $this->expense(['counterparty_name' => '1111', 'is_card_payment' => true]);
        $this->expense(['counterparty_name' => '2222', 'is_card_payment' => true]);

        $this->assertCount(2, $this->build()->rows);
    }

    public function test_it_ignores_incomes_transfers_and_other_months(): void
    {
        Transaction::factory()->income()->forAccount($this->account)->on('2026-10-10')->create();
        Transaction::factory()->transferOut()->forAccount($this->account)->on('2026-10-10')->create();
        $this->expense(['booked_on' => '2026-09-30']);
        $this->expense(['booked_on' => '2026-11-01']);

        $this->assertEquals(new TopMerchants, $this->build());
    }

    public function test_hidden_payments_are_left_out_and_reported(): void
    {
        $this->expense(['counterparty_name' => 'Klenotnictví', 'is_hidden' => true]);
        $this->expense(['counterparty_name' => 'Pekárna', 'amount' => -100]);

        $merchants = $this->build();

        $this->assertEquals([new MerchantAmount('Pekárna', 1, 100)], $merchants->rows);
        $this->assertTrue($merchants->hiddenLeftOut);
    }

    public function test_it_keeps_only_the_ten_largest(): void
    {
        foreach (range(1, 12) as $number) {
            $this->expense(['counterparty_name' => 'Obchod '.chr(64 + $number), 'amount' => -$number * 100]);
        }

        $rows = $this->build()->rows;

        $this->assertCount(TopMerchants::LIMIT, $rows);
        $this->assertSame([1_200, 300], [$rows[0]->amount, $rows[9]->amount]);
    }

    public function test_it_respects_the_account_filter(): void
    {
        $other = BankAccount::factory()->create();
        $this->expense(['counterparty_name' => 'Pekárna']);
        $this->expense(['counterparty_name' => 'Květinářství', 'bank_account_id' => $other->id, 'amount' => -700]);

        $this->assertEquals([new MerchantAmount('Květinářství', 1, 700)], $this->build((string) $other->id)->rows);
    }

    private function build(string $account = ''): TopMerchants
    {
        return app(MonthlySummary::class)->build(TransactionFilter::fromInput('2026-10', $account, '', '', ''))->topMerchants;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function expense(array $attributes): void
    {
        Transaction::factory()->forAccount($this->account)->on('2026-10-10')->create($attributes);
    }
}
