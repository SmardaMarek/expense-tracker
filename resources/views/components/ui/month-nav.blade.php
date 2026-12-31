@props(['label', 'years' => false])

<div {{ $attributes->class('flex items-center gap-3') }}>
    <x-ui.button type="button" size="sm" variant="secondary" wire:click="{{ $years ? 'previousYear' : 'previousMonth' }}" aria-label="{{ $years ? __('Previous year') : __('Previous month') }}">&larr;</x-ui.button>
    <h2 class="min-w-40 text-center text-lg font-semibold capitalize">{{ $label }}</h2>
    <x-ui.button type="button" size="sm" variant="secondary" wire:click="{{ $years ? 'nextYear' : 'nextMonth' }}" aria-label="{{ $years ? __('Next year') : __('Next month') }}">&rarr;</x-ui.button>
</div>
