<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Transactions\PinGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\password;

class ResetPin extends Command
{
    protected $signature = 'app:reset-pin';

    protected $description = 'Set or remove the PIN for hidden payments (use when the PIN is forgotten)';

    public function handle(PinGuard $guard): int
    {
        $pin = (string) password(
            label: 'New PIN (4 to 8 digits, leave empty to remove the PIN)',
            validate: fn (?string $value): ?string => Validator::make(
                ['pin' => $value],
                ['pin' => ['nullable', 'string', PinGuard::FORMAT]],
            )->errors()->first('pin') ?: null,
        );

        $guard->change($pin === '' ? null : $pin);

        $this->components->info($pin === '' ? 'PIN removed.' : 'PIN changed.');

        return self::SUCCESS;
    }
}
