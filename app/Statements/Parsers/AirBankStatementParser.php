<?php

declare(strict_types=1);

namespace App\Statements\Parsers;

use App\Banking\CzechAccountNumber;
use App\Enums\StatementBank;
use App\Statements\ParsedStatement;
use App\Statements\ParsedTransaction;
use App\Statements\StatementAmount;
use App\Statements\StatementException;
use App\Statements\StatementParser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class AirBankStatementParser implements StatementParser
{
    private const ACCOUNT = '(?:\d{1,6}-)?\d{2,10} ?\/ ?\d{4}';

    private const OWN_ACCOUNT = '/Číslo účtu: ((?:\d{1,6}-)?\d{2,10} ?\/ ?3030)/u';

    private const PERIOD_DATE = '(\d{1,2})\. ?(\d{1,2})\. ?(\d{4})';

    private const ROW_DATE = '(\d{2})\.(\d{2})\.(\d{4})';

    private const TABLE_HEADER = 'Kód transakce';

    private const PAGE_BREAK = '/\n[^\n]*Pokračování na straně.*?Detaily\t[^\n]*/su';

    private const CARD_NUMBER = '/^\d{4,6}\*+\d{4}$/';

    private const SYMBOLS = '/(?:^|\s)((?:VS|KS|SS)\d+(?:\s*\/\s*(?:VS|KS|SS)\d+)*)$/u';

    private const EMPTY_DETAILS = '/^ *\t *$/m';

    private const CARD_PAYMENT = 'Platba kartou';

    private const FEE = 'Poplatek';

    private const FEE_REFERENCE_SUFFIX = '-fee';

    private const MAX_NAME_LENGTH = 150;

    private const MAX_MESSAGE_LENGTH = 255;

    private const MAX_VARIABLE_SYMBOL_LENGTH = 10;

    public function supports(string $text): bool
    {
        $text = $this->normalize($text);

        return preg_match(self::OWN_ACCOUNT, $text) === 1 && str_contains($text, self::TABLE_HEADER);
    }

    public function parse(string $text): ParsedStatement
    {
        $text = $this->normalize($text);

        if (preg_match('/Období výpisu: *'.self::PERIOD_DATE.' *[-–] *'.self::PERIOD_DATE.'/u', $text, $period) !== 1) {
            throw StatementException::missing('the statement period');
        }

        if (preg_match(self::OWN_ACCOUNT, $text, $account) !== 1) {
            throw StatementException::missing('the account number');
        }

        return new ParsedStatement(
            bank: StatementBank::AirBank,
            accountNumber: $this->accountNumber($account[1]),
            periodFrom: CarbonImmutable::create((int) $period[3], (int) $period[2], (int) $period[1]),
            periodTo: CarbonImmutable::create((int) $period[6], (int) $period[5], (int) $period[4]),
            openingBalance: $this->balance('Počáteční zůstatek', $text, 'the opening balance'),
            closingBalance: $this->balance('Konečný zůstatek', $text, 'the closing balance'),
            transactions: $this->transactions(preg_replace(self::PAGE_BREAK, '', $text) ?? $text),
        );
    }

    private function normalize(string $text): string
    {
        return str_replace(["\r", "\u{00A0}"], ['', ' '], $text);
    }

    private function balance(string $label, string $text, string $description): int
    {
        if (preg_match('/'.$label.': *('.StatementAmount::PATTERN.')/u', $text, $match) !== 1) {
            throw StatementException::missing($description);
        }

        return StatementAmount::toHaler($match[1]);
    }

    /**
     * @return list<ParsedTransaction>
     */
    private function transactions(string $text): array
    {
        $amount = '('.StatementAmount::PATTERN.')';
        $pattern = '/^'.self::ROW_DATE.' *\n'.self::ROW_DATE.' *\n(.*?)\n[ \t]*\n'.$amount.' *\n[ \t]*\n'.$amount.' *$/msu';
        preg_match_all($pattern, $text, $rows, PREG_SET_ORDER);
        $transactions = [];

        foreach ($rows as $row) {
            $transaction = $this->transaction(
                CarbonImmutable::create((int) $row[3], (int) $row[2], (int) $row[1]),
                CarbonImmutable::create((int) $row[6], (int) $row[5], (int) $row[4]),
                $row[7],
                StatementAmount::toHaler($row[8]),
            );
            $transactions[] = $transaction;
            $fee = abs(StatementAmount::toHaler($row[9]));

            if ($fee !== 0) {
                $transactions[] = $this->fee($transaction, $fee);
            }
        }

        return $transactions;
    }

    private function transaction(CarbonImmutable $postedOn, CarbonImmutable $transactedOn, string $body, int $amount): ParsedTransaction
    {
        $groups = $this->groups($body);
        $typeLines = array_shift($groups) ?? [];
        $reference = array_pop($typeLines);
        $typeLabel = implode(' ', $typeLines);
        $hasParty = count($groups) > 1 || preg_match(self::EMPTY_DETAILS, $body) === 1 || $this->endsWithAccountOrCard($groups[0] ?? []);
        $party = $hasParty ? (array_shift($groups) ?? []) : [];
        $details = implode(' ', array_merge(...$groups));
        $lastPartyLine = (string) end($party);

        if (preg_match(self::CARD_NUMBER, $lastPartyLine) === 1) {
            return $this->cardTransaction($postedOn, $transactedOn, $amount, $reference, $typeLabel, $details);
        }

        $account = preg_match('/^'.self::ACCOUNT.'$/', $lastPartyLine) === 1 ? $this->accountNumber((string) array_pop($party)) : null;
        [$message, $variableSymbol] = $this->messageAndVariableSymbol($details);
        $name = implode(' ', $party);

        return new ParsedTransaction(
            postedOn: $postedOn,
            transactedOn: $transactedOn,
            amount: $amount,
            balanceAfter: null,
            reference: $reference,
            typeLabel: $typeLabel,
            counterpartyName: $this->limited($name, self::MAX_NAME_LENGTH),
            counterpartyAccount: $account,
            variableSymbol: $variableSymbol,
            message: $this->limited($message === '' && $name === '' && $account === null ? $typeLabel : $message, self::MAX_MESSAGE_LENGTH),
        );
    }

    private function cardTransaction(
        CarbonImmutable $postedOn,
        CarbonImmutable $transactedOn,
        int $amount,
        ?string $reference,
        string $typeLabel,
        string $details,
    ): ParsedTransaction {
        $parts = array_values(array_filter(array_map('trim', explode(',', $details)), fn (string $part): bool => $part !== ''));
        $merchant = $typeLabel === self::CARD_PAYMENT ? array_shift($parts) : null;
        $message = implode(', ', $parts);

        if ($merchant === null) {
            $message = $message === '' ? $typeLabel : $typeLabel.' · '.$message;
        }

        return new ParsedTransaction(
            postedOn: $postedOn,
            transactedOn: $transactedOn,
            amount: $amount,
            balanceAfter: null,
            reference: $reference,
            typeLabel: $typeLabel,
            counterpartyName: $this->limited($merchant ?? '', self::MAX_NAME_LENGTH),
            counterpartyAccount: null,
            variableSymbol: null,
            message: $this->limited($message, self::MAX_MESSAGE_LENGTH),
            isCardPayment: $merchant !== null,
        );
    }

    private function fee(ParsedTransaction $transaction, int $fee): ParsedTransaction
    {
        return new ParsedTransaction(
            postedOn: $transaction->postedOn,
            transactedOn: $transaction->transactedOn,
            amount: -$fee,
            balanceAfter: null,
            reference: $transaction->reference.self::FEE_REFERENCE_SUFFIX,
            typeLabel: self::FEE,
            counterpartyName: null,
            counterpartyAccount: null,
            variableSymbol: null,
            message: self::FEE.' · '.$transaction->typeLabel,
        );
    }

    /**
     * @return list<list<string>>
     */
    private function groups(string $body): array
    {
        $groups = [[]];

        foreach (explode("\n", $body) as $line) {
            $line = trim($line);

            if ($line === '') {
                $groups[] = [];

                continue;
            }

            $groups[array_key_last($groups)][] = preg_replace('/\s+/u', ' ', $line) ?? $line;
        }

        return array_values(array_filter($groups, fn (array $group): bool => $group !== []));
    }

    /**
     * @param  list<string>  $lines
     */
    private function endsWithAccountOrCard(array $lines): bool
    {
        $last = (string) end($lines);

        return preg_match('/^'.self::ACCOUNT.'$/', $last) === 1 || preg_match(self::CARD_NUMBER, $last) === 1;
    }

    /**
     * @return array{string, string|null}
     */
    private function messageAndVariableSymbol(string $details): array
    {
        if (preg_match(self::SYMBOLS, $details, $symbols) !== 1) {
            return [$details, null];
        }

        $message = trim(mb_substr($details, 0, mb_strlen($details) - mb_strlen($symbols[1])));
        $variableSymbol = preg_match('/VS(\d+)/', $symbols[1], $match) === 1 && strlen($match[1]) <= self::MAX_VARIABLE_SYMBOL_LENGTH
            ? $match[1]
            : null;

        return [$message, $variableSymbol];
    }

    private function accountNumber(string $account): string
    {
        $compact = str_replace(' ', '', $account);

        return CzechAccountNumber::parse($compact)?->toString() ?? $compact;
    }

    private function limited(string $text, int $length): ?string
    {
        return $text === '' ? null : Str::limit($text, $length, '');
    }
}
