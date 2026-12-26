<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="text-2xl font-semibold">{{ __('Transactions') }}</h1>
        @if ($hasAccounts && ! $form_open)
            <div class="flex flex-wrap items-center gap-3">
                @if ($canCategorize)
                    <p wire:loading wire:target="categorize" class="text-sm text-slate-500" role="status">{{ __('Categorizing…') }}</p>
                    <x-ui.button type="button" variant="secondary" wire:click="categorize">{{ __('Categorize automatically') }}</x-ui.button>
                @endif
                <x-ui.button type="button" wire:click="create">{{ __('Add transaction') }}</x-ui.button>
            </div>
        @endif
    </div>

    @if (session('status'))
        <x-ui.alert>{{ session('status') }}</x-ui.alert>
    @endif

    @if (session('categorization_failure'))
        <x-ui.alert variant="warning">{{ session('categorization_failure') }}</x-ui.alert>
    @endif

    @unless ($hasAccounts)
        <x-ui.alert variant="warning">
            {{ __('Add a bank account before entering transactions:') }}
            <a href="{{ route('accounts') }}" class="font-semibold underline">{{ __('Bank accounts') }}</a>
        </x-ui.alert>
    @endunless

    @if ($form_open)
        <x-ui.card class="max-w-3xl">
            <h2 class="text-lg font-semibold">{{ $form->transaction_id ? __('Edit transaction') : __('New transaction') }}</h2>

            <form wire:submit="save" class="mt-6 grid gap-4 sm:grid-cols-2">
                <div>
                    <x-ui.select name="form.kind" :label="__('Kind')" :options="$kindOptions" live />
                    @if ($isTransfer)
                        <p class="mt-1 text-xs text-slate-500">{{ __('transfers.explanation') }}</p>
                    @endif
                </div>
                <x-ui.field name="form.amount" :label="__('Amount (CZK)')" autocomplete="off" inputmode="decimal" placeholder="1 234,50" />
                <x-ui.field name="form.booked_on" type="date" :label="__('Date')" />
                <x-ui.select name="form.bank_account_id" :label="__('Bank account')" :options="$formAccountOptions" />
                <x-ui.select name="form.category_id" :label="__('Category')" :options="$formCategoryOptions" />
                @unless ($detailsLocked)
                    <div>
                        <x-ui.select name="form.recurring_payment_id" :label="__('Recurring payment')" :options="$formRecurringOptions" live />
                        <p class="mt-1 text-xs text-slate-500">{{ __('Choosing one fills in its amount, account and category.') }}</p>
                    </div>
                @endunless
                @if ($detailsLocked)
                    <div class="sm:col-span-2">
                        <x-ui.alert variant="warning">{{ __('The recipient, message and note of this payment are hidden. Save it without hiding to see and edit them again.') }}</x-ui.alert>
                    </div>
                @else
                    <x-ui.field name="form.counterparty_name" :label="__('Counterparty')" autocomplete="off" />
                    <x-ui.field name="form.counterparty_account" :label="__('Counterparty account')" autocomplete="off" />
                    <x-ui.field name="form.variable_symbol" :label="__('Variable symbol')" autocomplete="off" inputmode="numeric" />
                    <div class="sm:col-span-2">
                        <x-ui.field name="form.message" :label="__('Message')" autocomplete="off" />
                    </div>
                    <x-ui.field name="form.note" :label="__('Note')" autocomplete="off" />
                @endif
                <div class="sm:col-span-2">
                    <x-ui.checkbox name="form.is_hidden" :label="__('Hide the recipient and message (amount and category stay visible)')" :live="$pinGuardsForm" />
                </div>

                @if ($pinGuardsForm && ! $form->is_hidden)
                    <x-ui.field name="form.pin" type="password" :label="__('PIN for hidden payments')" autocomplete="off" inputmode="numeric" maxlength="8" />
                @endif

                <div class="flex gap-3 sm:col-span-2">
                    <x-ui.button>{{ __('Save') }}</x-ui.button>
                    <x-ui.button type="button" variant="secondary" wire:click="closeForm">{{ __('Cancel') }}</x-ui.button>
                </div>
            </form>
        </x-ui.card>
    @endif

    <x-ui.card class="space-y-4">
        <x-ui.month-nav :label="$monthLabel" class="flex-wrap" />

        <div class="space-y-2">
            <x-ui.field name="search" type="search" :label="__('Search')" :placeholder="__('Name, account, message, category or amount…')" autocomplete="off" live />
            @if ($searching)
                <x-ui.checkbox name="all_months" :label="__('Search in all months')" live />
            @endif
        </div>

        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <x-ui.select name="account" :label="__('Bank account')" :options="$accountFilterOptions" live />
            <x-ui.select name="owner" :label="__('Owner')" :options="$ownerFilterOptions" live />
            <x-ui.select name="type" :label="__('Kind')" :options="$typeFilterOptions" live />
            <x-ui.select name="category" :label="__('Category')" :options="$categoryFilterOptions" live />
        </div>

        @if ($filtersActive)
            <x-ui.button type="button" size="sm" variant="secondary" wire:click="resetFilters">{{ __('Clear filters') }}</x-ui.button>
        @endif
    </x-ui.card>

    <x-ui.card :padded="false">
        @if ($transactions->isEmpty())
            <p class="p-6 text-slate-600">{{ $searching ? __('No transaction matches the search.') : __('No transactions in this month.') }}</p>
        @else
            @if ($capped)
                <p class="border-b border-slate-200 px-4 py-3 text-sm text-slate-600" role="status">{{ __('Showing only the :count newest matches.', ['count' => $transactions->count()]) }}</p>
            @endif
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-slate-600">
                        <tr>
                            <x-ui.sortable-header column="date" :label="__('Date')" :sort="$sort" :direction="$direction" />
                            <x-ui.sortable-header column="description" :label="__('Description')" :sort="$sort" :direction="$direction" />
                            <x-ui.sortable-header column="category" :label="__('Category')" :sort="$sort" :direction="$direction" />
                            <x-ui.sortable-header column="account" :label="__('Bank account')" :sort="$sort" :direction="$direction" />
                            <x-ui.sortable-header column="amount" :label="__('Amount')" :sort="$sort" :direction="$direction" align="right" />
                            <th scope="col" class="px-4 py-3"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($transactions as $transaction)
                            <tr wire:key="transaction-{{ $transaction->id }}">
                                <td class="whitespace-nowrap px-4 py-3 text-slate-700">
                                    {{ $transaction->booked_on->format('j. n. Y') }}
                                    @if ($transaction->posted_on && ! $transaction->posted_on->equalTo($transaction->booked_on))
                                        <div class="text-xs text-slate-500">{{ __('posted :date', ['date' => $transaction->posted_on->format('j. n.')]) }}</div>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    @if ($transaction->is_hidden)
                                        <div class="flex items-center gap-1.5 font-medium italic text-slate-500">
                                            <x-ui.icon name="eye-slash" class="h-4 w-4" />
                                            {{ __('Hidden payment') }}
                                        </div>
                                    @else
                                    <div class="flex items-center gap-1.5 font-medium text-slate-900">
                                        {{ $transaction->counterparty_name ?? $transaction->message ?? '—' }}
                                        @if ($transaction->recurringPayment)
                                            <span title="{{ __('Recurring payment: :name', ['name' => $transaction->recurringPayment->name]) }}" aria-label="{{ __('Recurring payment: :name', ['name' => $transaction->recurringPayment->name]) }}" role="img" class="text-indigo-500">
                                                <x-ui.icon name="recurring" class="h-4 w-4" />
                                            </span>
                                        @endif
                                    </div>
                                    @if ($transaction->counterparty_name && $transaction->message)
                                        <div class="text-xs text-slate-500">{{ $transaction->message }}</div>
                                    @endif
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-slate-700">
                                    @if ($transaction->type === \App\Enums\TransactionType::Transfer)
                                        <span class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ __('Transfer') }}</span>
                                        @if ($transaction->category)
                                            <span class="block">{{ $transaction->category->name }}</span>
                                        @endif
                                    @else
                                        {{ $transaction->category?->name ?? '—' }}
                                    @endif
                                    @if ($transaction->category && $transaction->is_ai_categorized)
                                        <span title="{{ __('Chosen by AI. Saving the transaction confirms it.') }}" class="ml-1 rounded bg-indigo-50 px-1.5 py-0.5 text-xs font-medium text-indigo-700">AI</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-slate-700">{{ $transaction->bankAccount->name }}</td>
                                <td @class([
                                    'whitespace-nowrap px-4 py-3 text-right font-mono font-medium',
                                    'text-slate-500' => $transaction->type === \App\Enums\TransactionType::Transfer,
                                    'text-red-700' => $transaction->type === \App\Enums\TransactionType::Expense,
                                    'text-emerald-700' => $transaction->type === \App\Enums\TransactionType::Income,
                                ])>{{ $transaction->formatted_amount }}</td>
                                <td class="px-4 py-3">
                                    <div class="flex justify-end gap-1.5">
                                        <x-ui.icon-button
                                            :icon="$transaction->is_hidden ? 'eye' : 'eye-slash'"
                                            :label="$transaction->is_hidden ? __('Show recipient') : __('Hide recipient')"
                                            wire:click="toggleHidden({{ $transaction->id }})"
                                            :class="$transaction->is_hidden ? 'border-indigo-300 bg-indigo-50 text-indigo-700' : ''"
                                        />
                                        <x-ui.icon-button icon="edit" :label="__('Edit')" wire:click="edit({{ $transaction->id }})" />
                                        <x-ui.icon-button icon="delete" :label="__('Delete')" variant="danger" wire:click="delete({{ $transaction->id }})" wire:confirm="{{ __('Delete this transaction?') }}" />
                                    </div>
                                </td>
                            </tr>
                            @if ($revealing_id === $transaction->id)
                                <tr wire:key="reveal-{{ $transaction->id }}">
                                    <td colspan="6" class="bg-slate-50 px-4 py-3">
                                        <form wire:submit="reveal" x-init="$el.querySelector('input').focus()" class="flex flex-wrap items-end justify-end gap-3">
                                            <x-ui.field name="pin" type="password" :label="__('PIN for hidden payments')" autocomplete="off" inputmode="numeric" maxlength="8" />
                                            <x-ui.button>{{ __('Show recipient') }}</x-ui.button>
                                            <x-ui.button type="button" variant="secondary" wire:click="cancelReveal">{{ __('Cancel') }}</x-ui.button>
                                        </form>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.card>
</div>
