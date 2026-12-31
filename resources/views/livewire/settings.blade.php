<div class="space-y-6">
    <h1 class="text-2xl font-semibold">{{ __('Settings') }}</h1>

    <div class="grid gap-6 md:grid-cols-2 xl:grid-cols-3">
        <livewire:household.members />
        <livewire:household.hidden-payments-pin />
        <livewire:household.database-backup />
    </div>
</div>
