<?php

declare(strict_types=1);

namespace App\Livewire\Household;

use Illuminate\Contracts\View\View;
use Livewire\Component;

class DatabaseBackup extends Component
{
    public function render(): View
    {
        return view('livewire.household.database-backup');
    }
}
