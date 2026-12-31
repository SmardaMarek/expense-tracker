<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div class="flex flex-wrap items-center gap-4">
            <h1 class="text-2xl font-semibold">{{ __('Dashboard') }}</h1>
            <x-ui.segmented :label="__('Period')" :options="$periodOptions" :selected="$showsYear ? 'year' : 'month'" action="showPeriod" />
        </div>
        <x-ui.month-nav :label="$periodLabel" :years="$showsYear" />
    </div>

    @if (! $hasAccounts)
        <x-ui.card>
            <h2 class="text-lg font-semibold">{{ __('Start by adding your bank accounts') }}</h2>
            <p class="mt-1 text-sm text-slate-600">{{ __('Every transaction belongs to an account, so add them first.') }}</p>
            <x-ui.button :href="route('accounts')" class="mt-4">{{ __('Add bank accounts') }}</x-ui.button>
        </x-ui.card>
    @else
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-56">
                <x-ui.select name="owner" :label="__('Owner')" :options="$ownerFilterOptions" live />
            </div>
            <div class="w-full sm:w-56">
                <x-ui.select name="account" :label="__('Bank account')" :options="$accountFilterOptions" live />
            </div>
            @if ($filtersActive)
                <x-ui.button type="button" size="sm" variant="secondary" wire:click="resetFilters" class="mb-1">{{ __('Clear filters') }}</x-ui.button>
            @endif
            @unless ($showsYear)
                <x-ui.button :href="$exportUrl" variant="secondary" class="w-full sm:ml-auto sm:w-auto">{{ __('Download Excel') }}</x-ui.button>
            @endunless
        </div>

        @if ($showsYear)
            <div wire:key="year" class="space-y-6">
                @include('livewire.dashboard.year')
            </div>
        @else
            <div wire:key="month" class="space-y-6">
                @include('livewire.dashboard.month')
            </div>
        @endif
    @endif
</div>
