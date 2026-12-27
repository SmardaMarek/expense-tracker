<?php

declare(strict_types=1);

namespace App\Recurring;

use App\Enums\PaymentFrequency;
use App\Enums\TransactionSource;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use Carbon\CarbonImmutable;

final class RecordPayment
{
    public function handle(RecurringPayment $payment, CarbonImmutable $month): Transaction
    {
        return Transaction::query()->create([
            'bank_account_id' => $payment->bank_account_id,
            'booked_on' => $this->bookingDate($payment, $month)->toDateString(),
            'amount' => -$payment->amount,
            'type' => $payment->kind->type(),
            'category_id' => $payment->category_id,
            'recurring_payment_id' => $payment->id,
            'counterparty_name' => $payment->name,
            'counterparty_account' => $payment->counterparty_account,
            'source' => TransactionSource::Manual,
        ]);
    }

    private function bookingDate(RecurringPayment $payment, CarbonImmutable $month): CarbonImmutable
    {
        $today = CarbonImmutable::today();

        if ($payment->frequency === PaymentFrequency::Weekly) {
            return $this->weeklyBookingDate($payment, $month, $today);
        }

        if ($today->isSameMonth($month)) {
            return $today;
        }

        return $payment->schedule()->dueDate($month) ?? $month->startOfMonth();
    }

    private function weeklyBookingDate(RecurringPayment $payment, CarbonImmutable $month, CarbonImmutable $today): CarbonImmutable
    {
        $schedule = $payment->schedule();
        $paid = $payment->transactions()
            ->get(['id', 'booked_on'])
            ->map(fn (Transaction $transaction): ?string => $schedule->periodFor($transaction->booked_on->toImmutable())?->toDateString());
        $unpaid = collect($schedule->periodsIn($month))
            ->first(fn (CarbonImmutable $period): bool => ! $paid->contains($period->toDateString()));

        if ($unpaid === null || $schedule->periodFor($today)?->equalTo($unpaid)) {
            return $today;
        }

        return $unpaid;
    }
}
