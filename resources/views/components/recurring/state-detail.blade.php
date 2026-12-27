@props(['state'])

@if ($state->isRepeated())
    {{ __('paid :paid of :count', ['paid' => $state->paidCount, 'count' => $state->dueCount]) }}
    @if ($state->paidCount > 0) · {{ \App\Money\Amount::format($state->paidAmount) }} @endif
@elseif ($state->isPaid())
    {{ __('paid :date', ['date' => $state->paidOn?->format('j. n.')]) }} · {{ \App\Money\Amount::format($state->paidAmount) }}
@endif
