<?php

declare(strict_types=1);

use App\Http\Controllers\DownloadBackupController;
use App\Http\Controllers\ExportMonthController;
use App\Livewire\BankAccounts;
use App\Livewire\Categories;
use App\Livewire\Dashboard;
use App\Livewire\RecurringPayments;
use App\Livewire\Settings;
use App\Livewire\StatementImports;
use App\Livewire\Transactions;
use Illuminate\Support\Facades\Route;

Route::get('/', Dashboard::class)->name('dashboard');
Route::get('/export', ExportMonthController::class)->name('export');
Route::get('/backup', DownloadBackupController::class)->name('backup');
Route::get('/transactions', Transactions::class)->name('transactions');
Route::get('/import', StatementImports::class)->name('import');
Route::get('/recurring', RecurringPayments::class)->name('recurring');
Route::get('/accounts', BankAccounts::class)->name('accounts');
Route::get('/categories', Categories::class)->name('categories');
Route::get('/settings', Settings::class)->name('settings');
