@props(['state'])

@if ($state->isRepeated())
    {{ __('paid :paid of :count', ['paid' => $state->paidCount, 'count' => $state->dueCount]) }} ·
@endif
@if ($state->status->isSettled())
    @unless ($state->isRepeated()) {{ __('paid :date', ['date' => $state->paidOn?->format('j. n.')]) }} · @endunless {{ \App\Money\Amount::format($state->paidAmount) }}
@elseif ($state->dueDate)
    {{ __('due :date', ['date' => $state->dueDate->format('j. n.')]) }}
@elseif ($state->status !== \App\Enums\RecurringStatus::NotDue)
    {{ __('any time this month') }}
@endif
