<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Categorization\TransactionCategorizer;
use App\Enums\CategoryType;
use App\Enums\TransactionKind;
use App\Enums\TransactionType;
use App\Livewire\Concerns\FiltersByAccount;
use App\Livewire\Concerns\NavigatesMonths;
use App\Livewire\Forms\TransactionForm;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Money\Amount;
use App\Transactions\PinGuard;
use App\Transactions\TransactionFilter;
use App\Transactions\TransactionList;
use App\Transactions\TransactionListResult;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Title('Transactions')]
class Transactions extends Component
{
    use FiltersByAccount;
    use NavigatesMonths;

    private const ASCENDING = 'asc';

    private const DESCENDING = 'desc';

    #[Url(except: '')]
    public string $type = '';

    #[Url(except: '')]
    public string $category = '';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: false)]
    public bool $all_months = false;

    #[Url(except: TransactionList::DEFAULT_SORT)]
    public string $sort = TransactionList::DEFAULT_SORT;

    #[Url(except: self::DESCENDING)]
    public string $direction = self::DESCENDING;

    public ?int $revealing_id = null;

    public string $pin = '';

    public bool $form_open = false;

    public TransactionForm $form;

    public function resetFilters(): void
    {
        $this->reset('account', 'owner', 'type', 'category', 'search', 'all_months', 'sort', 'direction');
    }

    public function sortBy(string $column): void
    {
        if (! in_array($column, TransactionList::SORTABLE, true)) {
            return;
        }

        $this->direction = $this->sort === $column
            ? ($this->direction === self::ASCENDING ? self::DESCENDING : self::ASCENDING)
            : ($column === TransactionList::DEFAULT_SORT ? self::DESCENDING : self::ASCENDING);
        $this->sort = $column;
    }

    public function updatedSearch(): void
    {
        if (trim($this->search) === '') {
            $this->all_months = false;
        }
    }

    public function updatedType(): void
    {
        if (! array_key_exists($this->category, $this->categoryFilterOptions())) {
            $this->category = '';
        }
    }

    public function categorize(TransactionCategorizer $categorizer): void
    {
        $result = $categorizer->categorize(Transaction::query()->whereKey($this->results()->transactions->pluck('id')->all()));

        session()->flash('status', $result->summary());
        session()->flash('categorization_failure', $result->failure);
    }

    public function create(): void
    {
        $this->closeForm();

        $month = $this->selectedMonth();
        $today = CarbonImmutable::today();

        $this->form->booked_on = ($today->isSameMonth($month) ? $today : $month)->toDateString();
        $this->form->bank_account_id = (string) (BankAccount::query()->active()->get(['id', 'name'])->sortByLocale('name')->first()?->id ?? '');
        $this->form_open = true;
    }

    public function edit(int $id): void
    {
        $this->closeForm();
        $this->form->fillFrom(Transaction::query()->findOrFail($id));
        $this->form_open = true;
    }

    public function updatedFormKind(): void
    {
        $this->form->category_id = '';
        $this->form->recurring_payment_id = '';
    }

    public function updatedFormRecurringPaymentId(string $value): void
    {
        $payment = ctype_digit($value) ? RecurringPayment::query()->find((int) $value) : null;

        if ($payment !== null) {
            $this->form->applyRecurringPayment($payment);
        }
    }

    public function save(PinGuard $guard): void
    {
        $this->form->save($guard);

        $this->closeForm();
        session()->flash('status', __('Transaction saved.'));
    }

    public function closeForm(): void
    {
        $this->form->reset();
        $this->form->resetValidation();
        $this->resetValidation();
        $this->form_open = false;
    }

    public function toggleHidden(int $id, PinGuard $guard): void
    {
        $transaction = Transaction::query()->findOrFail($id);
        $this->cancelReveal();

        if ($transaction->is_hidden && $guard->isSet()) {
            $this->revealing_id = $id;

            return;
        }

        $this->setHidden($transaction, ! $transaction->is_hidden);
    }

    public function reveal(PinGuard $guard): void
    {
        if ($this->revealing_id === null) {
            return;
        }

        $transaction = Transaction::query()->findOrFail($this->revealing_id);
        $guard->verify($this->pull('pin'), 'pin');

        $this->cancelReveal();
        $this->setHidden($transaction, false);
    }

    public function cancelReveal(): void
    {
        $this->reset('revealing_id', 'pin');
        $this->resetValidation('pin');
    }

    public function delete(int $id): void
    {
        Transaction::query()->findOrFail($id)->delete();

        if ($this->form->transaction_id === $id) {
            $this->closeForm();
        }
    }

    public function render(PinGuard $guard): View
    {
        $results = $this->results();
        $transactions = $results->transactions;
        $detailsLocked = $this->form->detailsAreLocked();

        return view('livewire.transactions', [
            'transactions' => $transactions,
            'capped' => $results->capped,
            'searching' => trim($this->search) !== '',
            'canCategorize' => $transactions->contains(fn (Transaction $transaction): bool => $transaction->category_id === null && ! $transaction->is_hidden),
            'monthLabel' => $this->monthLabel(),
            'hasAccounts' => BankAccount::query()->active()->exists(),
            'filtersActive' => $this->account !== '' || $this->owner !== '' || $this->type !== '' || $this->category !== '' || $this->search !== '',
            'accountFilterOptions' => $this->accountFilterOptions(),
            'ownerFilterOptions' => $this->ownerFilterOptions(),
            'typeFilterOptions' => ['' => __('All kinds')] + $this->typeOptions(),
            'categoryFilterOptions' => $this->categoryFilterOptions(),
            'formAccountOptions' => $this->formAccountOptions(),
            'kindOptions' => $this->kindOptions(),
            'formCategoryOptions' => $this->formCategoryOptions(),
            'formRecurringOptions' => $detailsLocked ? [] : $this->formRecurringOptions(),
            'detailsLocked' => $detailsLocked,
            'pinGuardsForm' => $detailsLocked && $guard->isSet(),
            'isTransfer' => TransactionKind::tryFrom($this->form->kind)?->isTransfer() ?? false,
        ]);
    }

    private function setHidden(Transaction $transaction, bool $hidden): void
    {
        $transaction->update(['is_hidden' => $hidden]);

        if ($this->form->transaction_id === $transaction->id) {
            $this->closeForm();
        }
    }

    private function results(): TransactionListResult
    {
        return app(TransactionList::class)->find(
            $this->filter(),
            $this->search,
            $this->all_months,
            $this->sort,
            $this->direction === self::DESCENDING,
        );
    }

    private function filter(): TransactionFilter
    {
        return TransactionFilter::fromInput($this->month, $this->account, $this->owner, $this->type, $this->category);
    }

    /**
     * @return array<string, string>
     */
    private function typeOptions(): array
    {
        return collect(TransactionType::cases())
            ->mapWithKeys(fn (TransactionType $type): array => [$type->value => $type->label()])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function kindOptions(): array
    {
        return collect(TransactionKind::cases())
            ->mapWithKeys(fn (TransactionKind $kind): array => [$kind->value => $kind->label()])
            ->all();
    }

    /**
     * @return array<int|string, string>
     */
    private function categoryFilterOptions(): array
    {
        $categoryType = TransactionType::tryFrom($this->type)?->categoryType();

        return ['' => __('All categories'), TransactionFilter::UNCATEGORIZED => __('Uncategorized')]
            + Category::query()
                ->when($categoryType !== null, fn ($query) => $query->ofType($categoryType))
                ->get()
                ->sortByLocale('name')
                ->sortBy(fn (Category $category): int => (int) array_search($category->type, CategoryType::cases(), true))
                ->mapWithKeys(fn (Category $category): array => [
                    $category->id => $categoryType === null
                        ? "{$category->name} ({$category->type->label()})"
                        : $category->name,
                ])
                ->all();
    }

    /**
     * @return array<int|string, string>
     */
    private function formAccountOptions(): array
    {
        $currentId = $this->form->transaction_id === null
            ? null
            : Transaction::query()->whereKey($this->form->transaction_id)->value('bank_account_id');

        return BankAccount::query()
            ->where(fn ($query) => $query->whereNull('archived_at')->orWhere('id', $currentId))
            ->get(['id', 'name'])
            ->sortByLocale('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int|string, string>
     */
    private function formRecurringOptions(): array
    {
        $currentId = $this->form->transaction_id === null
            ? null
            : Transaction::query()->whereKey($this->form->transaction_id)->value('recurring_payment_id');

        return ['' => __('— none —')] + RecurringPayment::query()
            ->where(fn ($query) => $query->whereNull('archived_at')->orWhere('id', $currentId))
            ->get()
            ->sortByLocale('name')
            ->mapWithKeys(fn (RecurringPayment $payment): array => [
                $payment->id => "{$payment->name} ({$payment->kind->label()}, ".Amount::format($payment->amount).')',
            ])
            ->all();
    }

    /**
     * @return array<int|string, string>
     */
    private function formCategoryOptions(): array
    {
        $categoryType = (TransactionKind::tryFrom($this->form->kind) ?? TransactionKind::Expense)->categoryType();

        $currentId = $this->form->transaction_id === null
            ? null
            : Transaction::query()->whereKey($this->form->transaction_id)->value('category_id');

        return ['' => __('— uncategorized —')] + Category::query()
            ->ofType($categoryType)
            ->where(fn ($query) => $query->whereNull('archived_at')->orWhere('id', $currentId))
            ->get(['id', 'name'])
            ->sortByLocale('name')
            ->pluck('name', 'id')
            ->all();
    }
}
