@php
    $money = \App\Money\Amount::format(...);
    $percent = fn (float $share): string => round($share * 100).' %';
    $balance = $summary->totals->balance();
    $mostExpensive = $summary->mostExpensiveMonth();
    $best = $summary->bestMonth();
@endphp

@if ($summary->isEmpty)
    <x-ui.card>
        <p class="text-slate-600">{{ __('No transactions in this year.') }}</p>
    </x-ui.card>
@else
    <div class="grid grid-cols-2 gap-4 md:grid-cols-4">
        <x-year.figure :label="__('Incomes')" :value="$money($summary->totals->income)">
            @if ($summary->finishedMonths !== []) {{ __(':amount a month on average', ['amount' => $money($summary->monthlyAverage($summary->finishedTotals->income))]) }} @endif
        </x-year.figure>
        <x-year.figure :label="__('Expenses')" :value="$money($summary->totals->expenses)">
            @if ($summary->finishedMonths !== []) {{ __(':amount a month on average', ['amount' => $money($summary->monthlyAverage($summary->finishedTotals->expenses))]) }} @endif
        </x-year.figure>
        <x-year.figure :label="__('Balance')" :value="\App\Money\Amount::formatSigned($balance)" :tone="$balance === 0 ? 'neutral' : ($balance > 0 ? 'good' : 'bad')">
            {{ __('Incomes minus expenses') }}
        </x-year.figure>
        <x-year.figure :label="__('Put aside')" :value="$money($summary->putAside())">
            @if ($summary->putAsideShare() !== null) {{ __(':share of incomes, savings and investments', ['share' => $percent($summary->putAsideShare())]) }} @endif
        </x-year.figure>

        @if ($mostExpensive)
            <x-year.figure :label="__('Most expensive month')" :value="Str::ucfirst($mostExpensive->label)" :mono="false">
                <a href="{{ $monthUrl($mostExpensive) }}" class="text-indigo-700 hover:underline">{{ __('expenses :amount', ['amount' => $money($mostExpensive->totals->expenses)]) }}</a>
            </x-year.figure>
            <x-year.figure :label="__('Month with the most left')" :value="Str::ucfirst($best->label)" :mono="false">
                <a href="{{ $monthUrl($best) }}" class="text-indigo-700 hover:underline">{{ __('balance :amount', ['amount' => \App\Money\Amount::formatSigned($best->totals->balance())]) }}</a>
            </x-year.figure>
            <x-year.figure :label="__('An average day costs')" :value="$money($summary->dailyExpenses())">{{ __('All expenses, including rent') }}</x-year.figure>
        @endif
        @if ($summary->recurringShare() !== null)
            <x-year.figure :label="__('Recurring payments make up')" :value="$percent($summary->recurringShare())">{{ __('of all expenses') }}</x-year.figure>
        @endif
    </div>

    <p class="text-sm text-slate-500">
        @if ($summary->finishedMonths === [])
            {{ __('Averages will appear once the first month with transactions ends.') }}
        @else
            {{ __('Averages use only finished months with transactions: :count.', ['count' => count($summary->finishedMonths)]) }}
        @endif
    </p>

    <div class="grid gap-6 lg:grid-cols-2">
        <x-ui.card class="space-y-4">
            <h2 class="text-lg font-semibold">{{ __('Month by month') }}</h2>
            <div wire:key="trend-{{ md5(json_encode($trend)) }}" x-data="chart('trend', @js($trend))" class="h-80 w-full min-w-0"></div>
        </x-ui.card>
        <x-ui.card class="space-y-4">
            <h2 class="text-lg font-semibold">{{ __('Expenses by category') }}</h2>
            @if ($donut['items'] === [])
                <p class="text-sm text-slate-500">{{ __('No expenses in this year.') }}</p>
            @else
                <div wire:key="donut-{{ md5(json_encode($donut)) }}" x-data="chart('donut', @js($donut))" class="h-80 w-full min-w-0"></div>
            @endif
        </x-ui.card>
    </div>

    @if ($summary->categories !== [])
        <x-ui.card :padded="false">
            <h2 class="border-b border-slate-200 px-4 py-3 font-semibold">{{ __('What each category cost') }}</h2>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-left text-slate-600">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium">{{ __('Category') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('Whole year') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('Share') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('Monthly average') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('Highest month') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($summary->categories as $category)
                            <tr wire:key="category-{{ $category->total->categoryId ?? 'none' }}">
                                <td @class(['px-4 py-2', 'font-medium text-amber-700' => $category->total->categoryId === null, 'text-slate-800' => $category->total->categoryId !== null])>{{ $category->total->name }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right font-mono font-medium text-slate-900">{{ $money($category->total->amount) }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right text-slate-500">{{ $percent($category->total->share) }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right font-mono text-slate-700">{{ $category->monthlyAverage === null ? '—' : $money($category->monthlyAverage) }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                    <a href="{{ $categoryMonthUrl($category) }}" class="text-indigo-700 hover:underline">{{ $category->peakMonth->label }}</a>
                                    <span class="ml-1 font-mono text-slate-700">{{ $money($category->peakAmount) }}</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-ui.card>
    @endif

    @if ($summary->recurringCosts !== [])
        <x-ui.card :padded="false">
            <div class="border-b border-slate-200 px-4 py-3">
                <h2 class="font-semibold">{{ __('What recurring payments cost a year') }}</h2>
                <p class="text-xs text-slate-500">{{ __('The yearly cost is the current amount times the number of payments a year.') }}</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-left text-slate-600">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium">{{ __('Name') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ __('Frequency') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('Paid in the year') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('Yearly cost') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($summary->recurringCosts as $cost)
                            <tr wire:key="recurring-cost-{{ $loop->index }}">
                                <td class="px-4 py-2 text-slate-800">{{ $cost->name }}</td>
                                <td class="px-4 py-2 text-slate-500">{{ $cost->frequency }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right font-mono text-slate-700">{{ $money($cost->paid) }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right font-mono font-medium text-slate-900">{{ $money($cost->fullYear) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-ui.card>
    @endif

    <div class="grid gap-6 lg:grid-cols-2">
        <x-ui.card :padded="false">
            <h2 class="border-b border-slate-200 px-4 py-3 font-semibold">{{ __('Where you spent the most') }}</h2>
            <ol class="divide-y divide-slate-100 text-sm">
                @forelse ($summary->topMerchants->rows as $merchant)
                    <li wire:key="merchant-{{ $loop->index }}" class="flex items-center justify-between gap-3 px-4 py-2">
                        <div class="min-w-0">
                            <div class="truncate text-slate-800" title="{{ $merchant->name }}">{{ $merchant->name }}</div>
                            <div class="text-xs text-slate-500">{{ trans_choice(':count payment|:count payments', $merchant->payments) }}</div>
                        </div>
                        <span class="shrink-0 whitespace-nowrap font-mono text-slate-700">{{ $money($merchant->amount) }}</span>
                    </li>
                @empty
                    <li class="px-4 py-3 text-slate-500">{{ __('No expenses in this year.') }}</li>
                @endforelse
            </ol>
        </x-ui.card>

        <x-ui.card :padded="false">
            <h2 class="border-b border-slate-200 px-4 py-3 font-semibold">{{ __('Largest one-off expenses') }}</h2>
            <ol class="divide-y divide-slate-100 text-sm">
                @forelse ($summary->largestExpenses as $expense)
                    <li wire:key="expense-{{ $expense->id }}" class="flex items-center justify-between gap-3 px-4 py-2">
                        <div class="min-w-0">
                            <div class="truncate text-slate-800">{{ $expense->counterparty_name ?? $expense->message ?? __('No recipient') }}</div>
                            <div class="text-xs text-slate-500">{{ $expense->booked_on->format('j. n.') }} · {{ $expense->category->name ?? __('Uncategorized') }}</div>
                        </div>
                        <span class="shrink-0 whitespace-nowrap font-mono text-slate-700">{{ $money(abs($expense->amount)) }}</span>
                    </li>
                @empty
                    <li class="px-4 py-3 text-slate-500">{{ __('No expenses in this year.') }}</li>
                @endforelse
            </ol>
        </x-ui.card>
    </div>
    @if ($summary->topMerchants->hiddenLeftOut)
        <p class="text-xs text-slate-500">{{ __('Hidden payments count in the totals, but are not listed by name.') }}</p>
    @endif
@endif
