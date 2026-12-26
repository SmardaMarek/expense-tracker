<?php

declare(strict_types=1);

namespace Tests\Unit\Statements;

use App\Enums\StatementBank;
use App\Statements\BalanceCheck;
use App\Statements\ParsedStatement;
use App\Statements\ParsedTransaction;
use App\Statements\Parsers\AirBankStatementParser;
use App\Statements\Parsers\CsobStatementParser;
use PHPUnit\Framework\TestCase;

class AirBankStatementParserTest extends TestCase
{
    public function test_each_parser_recognizes_only_its_own_bank(): void
    {
        $csob = (string) file_get_contents(__DIR__.'/../../Fixtures/Statements/csob-invented.txt');

        $this->assertTrue((new AirBankStatementParser)->supports($this->fixture()));
        $this->assertFalse((new AirBankStatementParser)->supports($csob));
        $this->assertFalse((new CsobStatementParser)->supports($this->fixture()));
    }

    public function test_it_reads_the_header(): void
    {
        $statement = $this->parse();

        $this->assertSame(StatementBank::AirBank, $statement->bank);
        $this->assertSame('2000145399/3030', $statement->accountNumber);
        $this->assertSame('2026-10-01', $statement->periodFrom->toDateString());
        $this->assertSame('2026-10-31', $statement->periodTo->toDateString());
        $this->assertSame(1_000_000, $statement->openingBalance);
        $this->assertSame(5_011_605, $statement->closingBalance);
    }

    public function test_it_reads_every_transaction_across_pages_and_balances(): void
    {
        $statement = $this->parse();

        BalanceCheck::verify($statement);

        $this->assertCount(10, $statement->transactions);
    }

    public function test_a_card_payment_uses_the_merchant_and_never_the_cardholder(): void
    {
        $card = $this->transaction('900000000001');

        $this->assertTrue($card->isCardPayment);
        $this->assertSame('OBCHOD U LIPY Dlouhá 12/3', $card->counterpartyName);
        $this->assertSame('Praha, 11000, CZE', $card->message);
        $this->assertSame('2026-10-01', $card->transactedOn->toDateString());
        $this->assertSame('2026-10-02', $card->postedOn->toDateString());
        $this->assertSame(-25_050, $card->amount);
        $this->assertNull($card->counterpartyAccount);
    }

    public function test_an_incoming_payment_without_details(): void
    {
        $income = $this->transaction('900000000002');

        $this->assertSame(4_500_000, $income->amount);
        $this->assertSame('Příchozí úhrada', $income->typeLabel);
        $this->assertSame('ZAMĚSTNAVATEL S.R.O.', $income->counterpartyName);
        $this->assertSame('1234567890/0100', $income->counterpartyAccount);
        $this->assertNull($income->message);
        $this->assertFalse($income->isCardPayment);
    }

    public function test_an_outgoing_payment_separates_the_symbols_from_the_message(): void
    {
        $payment = $this->transaction('900000000003');

        $this->assertSame('Petr Testovací', $payment->counterpartyName);
        $this->assertSame('19-2000145399/0800', $payment->counterpartyAccount);
        $this->assertSame('123456', $payment->variableSymbol);
        $this->assertSame('Vyúčtování energií', $payment->message);
        $this->assertFalse($payment->isCardPayment);
    }

    public function test_a_payment_without_a_recipient_name_keeps_the_account(): void
    {
        $payment = $this->transaction('900000000004');

        $this->assertNull($payment->counterpartyName);
        $this->assertSame('1234567899/0300', $payment->counterpartyAccount);
        $this->assertSame('2026', $payment->variableSymbol);
        $this->assertNull($payment->message);
    }

    public function test_a_fee_becomes_its_own_expense(): void
    {
        $fee = $this->transaction('900000000005-fee');

        $this->assertSame(-1_000, $fee->amount);
        $this->assertSame('Poplatek · Platba kartou', $fee->message);
        $this->assertFalse($fee->isCardPayment);
        $this->assertSame(-12_345, $this->transaction('900000000005')->amount);
    }

    public function test_a_bank_reward_keeps_its_description(): void
    {
        $reward = $this->transaction('900000000008');

        $this->assertSame('Air Bank', $reward->counterpartyName);
        $this->assertSame('Odměna za 09/2026 za placení kartou.', $reward->message);
    }

    public function test_a_cash_deposit_by_card_is_not_a_card_payment(): void
    {
        $deposit = $this->transaction('900000000009');

        $this->assertFalse($deposit->isCardPayment);
        $this->assertNull($deposit->counterpartyName);
        $this->assertSame('Vklad hotovosti · Pobočka: Air Bank Testovací 1, Praha, 11000', $deposit->message);
    }

    private function transaction(string $reference): ParsedTransaction
    {
        $matching = array_filter($this->parse()->transactions, fn (ParsedTransaction $transaction): bool => $transaction->reference === $reference);
        $this->assertCount(1, $matching);

        return array_values($matching)[0];
    }

    private function parse(): ParsedStatement
    {
        return (new AirBankStatementParser)->parse($this->fixture());
    }

    private function fixture(): string
    {
        return (string) file_get_contents(__DIR__.'/../../Fixtures/Statements/air-bank-invented.txt');
    }
}
