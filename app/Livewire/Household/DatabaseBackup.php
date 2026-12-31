<?php

declare(strict_types=1);

namespace App\Livewire\Household;

use App\Backup\AutomaticBackup;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class DatabaseBackup extends Component
{
    public function backUp(AutomaticBackup $backup): void
    {
        $this->resetErrorBag();

        if ($backup->run()) {
            session()->flash('backup_status', __('Backup saved.'));
        } else {
            $this->addError('backup', __('The backup failed. Check that the disk is connected.'));
        }
    }

    public function render(AutomaticBackup $backup): View
    {
        return view('livewire.household.database-backup', [
            'folder' => $backup->folder(),
            'latest' => $backup->latest(),
        ]);
    }
}
