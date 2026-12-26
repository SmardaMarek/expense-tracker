<?php

declare(strict_types=1);

namespace App\Transactions;

use App\Models\Setting;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

final class PinGuard
{
    public const FORMAT = 'digits_between:4,8';

    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    private const THROTTLE_KEY = 'hidden-payments-pin';

    public function isSet(): bool
    {
        return $this->hash() !== null;
    }

    public function verify(string $pin, string $field): void
    {
        $hash = $this->hash();

        if ($hash === null) {
            return;
        }

        if (RateLimiter::tooManyAttempts(self::THROTTLE_KEY, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([$field => __('Too many wrong PINs. Try again in :seconds s.', [
                'seconds' => RateLimiter::availableIn(self::THROTTLE_KEY),
            ])]);
        }

        if ($pin === '') {
            throw ValidationException::withMessages([$field => __('Enter the PIN.')]);
        }

        if (! Hash::check($pin, $hash)) {
            RateLimiter::hit(self::THROTTLE_KEY, self::DECAY_SECONDS);

            throw ValidationException::withMessages([$field => __('Wrong PIN.')]);
        }

        RateLimiter::clear(self::THROTTLE_KEY);
    }

    public function change(?string $pin): void
    {
        $setting = Setting::query()->where('key', Setting::HIDDEN_PAYMENTS_PIN);

        $pin === null
            ? $setting->delete()
            : Setting::query()->updateOrCreate(['key' => Setting::HIDDEN_PAYMENTS_PIN], ['value' => Hash::make($pin)]);

        RateLimiter::clear(self::THROTTLE_KEY);
    }

    private function hash(): ?string
    {
        return Setting::query()->find(Setting::HIDDEN_PAYMENTS_PIN)?->value;
    }
}
