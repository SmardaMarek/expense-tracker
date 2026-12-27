<?php

declare(strict_types=1);

namespace App\Rules;

use App\Banking\AccountNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidAccountNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || AccountNumber::normalize($value) === null) {
            $fail('validation.bank_account_number')->translate();
        }
    }
}
