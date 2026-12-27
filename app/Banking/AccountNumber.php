<?php

declare(strict_types=1);

namespace App\Banking;

final class AccountNumber
{
    public static function normalize(string $input): ?string
    {
        $iban = Iban::parse($input);
        $czech = $iban === null ? CzechAccountNumber::parse($input) : $iban->toCzechAccountNumber();

        return $czech?->toString() ?? $iban?->value;
    }
}
