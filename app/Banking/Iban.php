<?php

declare(strict_types=1);

namespace App\Banking;

final readonly class Iban
{
    private const PATTERN = '/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/';

    private const CZECH_PATTERN = '/^CZ\d{2}(\d{4})(\d{6})(\d{10})$/';

    private const CHECKSUM_MODULUS = 97;

    private const FIRST_LETTER_VALUE = 10;

    private function __construct(public string $value) {}

    public static function parse(string $input): ?self
    {
        $compact = strtoupper(preg_replace('/\s+/u', '', $input) ?? '');

        if (preg_match(self::PATTERN, $compact) !== 1 || ! self::hasValidChecksum($compact)) {
            return null;
        }

        $iban = new self($compact);

        return $iban->isCzech() && $iban->toCzechAccountNumber() === null ? null : $iban;
    }

    public function toCzechAccountNumber(): ?CzechAccountNumber
    {
        if (preg_match(self::CZECH_PATTERN, $this->value, $parts) !== 1) {
            return null;
        }

        return CzechAccountNumber::parse("{$parts[2]}-{$parts[3]}/{$parts[1]}");
    }

    private function isCzech(): bool
    {
        return str_starts_with($this->value, 'CZ');
    }

    private static function hasValidChecksum(string $iban): bool
    {
        $remainder = 0;

        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $character) {
            $value = ctype_digit($character) ? $character : (string) (ord($character) - ord('A') + self::FIRST_LETTER_VALUE);
            $remainder = (int) ($remainder.$value) % self::CHECKSUM_MODULUS;
        }

        return $remainder === 1;
    }
}
