<?php

declare(strict_types=1);

namespace App\Livewire\Household;

use App\Transactions\PinGuard;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class HiddenPaymentsPin extends Component
{
    public string $current_pin = '';

    public string $pin = '';

    public string $pin_confirmation = '';

    public function save(PinGuard $guard): void
    {
        $this->validate(['pin' => ['required', 'string', PinGuard::FORMAT, 'confirmed']]);
        $this->verifyCurrentPin($guard);

        $guard->change($this->pin);

        $this->reset();
        session()->flash('pin_status', __('PIN saved.'));
    }

    public function remove(PinGuard $guard): void
    {
        $this->resetValidation();
        $this->verifyCurrentPin($guard);

        $guard->change(null);

        $this->reset();
        session()->flash('pin_status', __('PIN removed.'));
    }

    public function render(PinGuard $guard): View
    {
        return view('livewire.household.hidden-payments-pin', ['hasPin' => $guard->isSet()]);
    }

    private function verifyCurrentPin(PinGuard $guard): void
    {
        $guard->verify($this->pull('current_pin'), 'current_pin');
    }
}
