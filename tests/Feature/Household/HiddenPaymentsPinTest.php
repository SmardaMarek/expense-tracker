<?php

declare(strict_types=1);

namespace Tests\Feature\Household;

use App\Livewire\Household\HiddenPaymentsPin;
use App\Models\Setting;
use App\Transactions\PinGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HiddenPaymentsPinTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_sets_a_pin_stored_as_a_hash(): void
    {
        Livewire::test(HiddenPaymentsPin::class)
            ->assertDontSee('Současný PIN')
            ->set('pin', '0258')
            ->set('pin_confirmation', '0258')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('pin', '')
            ->assertSee('PIN byl uložen.')
            ->assertSee('Současný PIN');

        $this->assertNotSame('0258', $this->storedPin());
        $this->assertTrue(Hash::check('0258', $this->storedPin()));
    }

    #[DataProvider('invalidPins')]
    public function test_it_rejects_an_invalid_pin(string $pin, string $confirmation): void
    {
        Livewire::test(HiddenPaymentsPin::class)
            ->set('pin', $pin)
            ->set('pin_confirmation', $confirmation)
            ->call('save')
            ->assertHasErrors('pin');

        $this->assertNull($this->storedPin());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidPins(): array
    {
        return [
            'empty' => ['', ''],
            'too short' => ['123', '123'],
            'too long' => ['123456789', '123456789'],
            'letters' => ['12ab', '12ab'],
            'different confirmation' => ['1234', '4321'],
        ];
    }

    public function test_changing_the_pin_needs_the_current_one(): void
    {
        app(PinGuard::class)->change('2580');

        $component = Livewire::test(HiddenPaymentsPin::class)
            ->set('pin', '1379')
            ->set('pin_confirmation', '1379')
            ->call('save')
            ->assertHasErrors('current_pin')
            ->set('current_pin', '1111')
            ->call('save')
            ->assertHasErrors('current_pin');
        $this->assertTrue(Hash::check('2580', $this->storedPin()));

        $component->set('current_pin', '2580')->call('save')->assertHasNoErrors();
        $this->assertTrue(Hash::check('1379', $this->storedPin()));
    }

    public function test_removing_the_pin_needs_the_current_one(): void
    {
        app(PinGuard::class)->change('2580');

        $component = Livewire::test(HiddenPaymentsPin::class)
            ->set('current_pin', '1111')
            ->call('remove')
            ->assertHasErrors('current_pin');
        $this->assertNotNull($this->storedPin());

        $component->set('current_pin', '2580')
            ->call('remove')
            ->assertHasNoErrors()
            ->assertSee('PIN byl zrušen.');
        $this->assertNull($this->storedPin());
    }

    public function test_wrong_attempts_are_limited(): void
    {
        app(PinGuard::class)->change('2580');
        $component = Livewire::test(HiddenPaymentsPin::class);
        foreach (range(1, 5) as $ignored) {
            $component->set('current_pin', '1111')->call('remove');
        }

        $component->set('current_pin', '2580')->call('remove')->assertHasErrors('current_pin');

        $this->assertNotNull($this->storedPin());
    }

    public function test_the_command_sets_a_new_pin(): void
    {
        app(PinGuard::class)->change('2580');

        $this->artisan('app:reset-pin')
            ->expectsQuestion('New PIN (4 to 8 digits, leave empty to remove the PIN)', '1379')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('1379', $this->storedPin()));
    }

    public function test_the_command_removes_the_pin_when_left_empty(): void
    {
        app(PinGuard::class)->change('2580');

        $this->artisan('app:reset-pin')
            ->expectsQuestion('New PIN (4 to 8 digits, leave empty to remove the PIN)', '')
            ->assertSuccessful();

        $this->assertNull($this->storedPin());
    }

    private function storedPin(): ?string
    {
        return Setting::query()->find(Setting::HIDDEN_PAYMENTS_PIN)?->value;
    }
}
