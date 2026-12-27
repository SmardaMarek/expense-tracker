<?php

declare(strict_types=1);

namespace Tests\Unit\Banking;

use App\Banking\AccountNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AccountNumberTest extends TestCase
{
    #[DataProvider('accountNumbers')]
    public function test_it_normalizes_czech_numbers_and_ibans(string $input, ?string $expected): void
    {
        $this->assertSame($expected, AccountNumber::normalize($input));
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function accountNumbers(): array
    {
        return [
            'Czech number' => ['000019-2000145399 / 0800', '19-2000145399/0800'],
            'Czech IBAN becomes a Czech number' => ['CZ65 0800 0000 1920 0014 5399', '19-2000145399/0800'],
            'foreign IBAN' => ['LT12 1000 0111 0100 1000', 'LT121000011101001000'],
            'lower case with hard spaces' => ["lt12\u{A0}1000\u{A0}0111\u{A0}0100\u{A0}1000", 'LT121000011101001000'],
            'IBAN with letters in the account part' => ['GB82 WEST 1234 5698 7654 32', 'GB82WEST12345698765432'],
            'wrong check digits' => ['LT13 1000 0111 0100 1000', null],
            'swapped digits' => ['LT12 1000 0111 0010 1000', null],
            'too short Czech IBAN' => ['CZ65 0800 0000 1920 0014 539', null],
            'Czech number with a wrong checksum' => ['1234567898/0300', null],
            'text' => ['Revolut', null],
            'empty' => ['', null],
        ];
    }
}
