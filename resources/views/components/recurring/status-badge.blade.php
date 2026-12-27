@props(['state'])

@if ($state->isPaid())
    <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">{{ __('Paid') }}</span>
@elseif (! $state->isDue())
    <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-500">{{ __('Not due this month') }}</span>
@endif
