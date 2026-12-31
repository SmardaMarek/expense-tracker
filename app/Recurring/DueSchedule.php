<?php

declare(strict_types=1);

namespace App\Recurring;

use App\Enums\PaymentFrequency;
use Carbon\CarbonImmutable;

final readonly class DueSchedule
{
    private const EARLY_PAYMENT_DAYS = 7;

    private const DAYS_IN_WEEK = 7;

    private const WEEKLY_LATE_PAYMENT_DAYS = 4;

    private const MAX_MONTHS_OFF_BEFORE_START = 1;

    private CarbonImmutable $startMonth;

    private ?CarbonImmutable $endMonth;

    public function __construct(
        CarbonImmutable $startMonth,
        ?CarbonImmutable $endMonth,
        private PaymentFrequency $frequency,
        private ?int $dueDay,
    ) {
        $this->startMonth = $startMonth->startOfMonth();
        $this->endMonth = $endMonth?->startOfMonth();
    }

    public function isDueIn(CarbonImmutable $month): bool
    {
        $month = $month->startOfMonth();

        if ($month->lt($this->startMonth) || ($this->endMonth !== null && $month->gt($this->endMonth))) {
            return false;
        }

        return $this->monthsFromStart($month) % $this->frequency->months() === 0;
    }

    /**
     * @return list<CarbonImmutable>
     */
    public function periodsIn(CarbonImmutable $month): array
    {
        $month = $month->startOfMonth();

        if (! $this->isDueIn($month)) {
            return [];
        }

        if ($this->frequency !== PaymentFrequency::Weekly) {
            return [$month];
        }

        $periods = [];
        $dueDate = $month->addDays(($this->weekday() - $month->dayOfWeekIso + self::DAYS_IN_WEEK) % self::DAYS_IN_WEEK);

        while ($dueDate->isSameMonth($month)) {
            $periods[] = $dueDate;
            $dueDate = $dueDate->addWeek();
        }

        return $periods;
    }

    public function dueDate(CarbonImmutable $period): ?CarbonImmutable
    {
        if ($this->frequency === PaymentFrequency::Weekly) {
            return $period->startOfDay();
        }

        if ($this->dueDay === null) {
            return null;
        }

        $month = $period->startOfMonth();

        return $month->setDay(min($this->dueDay, $month->daysInMonth));
    }

    public function periodFor(CarbonImmutable $date): ?CarbonImmutable
    {
        $date = $date->startOfDay();

        if ($this->frequency === PaymentFrequency::Weekly) {
            return $this->weeklyPeriodFor($date);
        }

        $month = $date->startOfMonth();
        $next = $month->addMonthNoOverflow();
        $previous = $month->subMonthNoOverflow();

        if ($this->isDueIn($next) && $this->opensOn($next)->lte($date)) {
            return $next;
        }

        $previousDueDate = $this->dueDate($previous);

        if ($previousDueDate !== null && $this->isDueIn($previous) && $previousDueDate->addDays(self::EARLY_PAYMENT_DAYS)->gte($date)) {
            return $previous;
        }

        for ($offset = 0; $offset >= -$this->frequency->months(); $offset--) {
            $candidate = $month->addMonthsNoOverflow($offset);

            if ($this->isDueIn($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function periodEvenBeforeStart(CarbonImmutable $date): ?CarbonImmutable
    {
        $interval = $this->frequency->months();
        $monthsBeforeStart = max(0, $this->monthsBetween($date, $this->startMonth));
        $earlierStart = $this->startMonth->subMonthsNoOverflow((intdiv($monthsBeforeStart, $interval) + 2) * $interval);
        $period = (new self($earlierStart, $this->endMonth, $this->frequency, $this->dueDay))->periodFor($date);

        if ($period === null || $period->gte($this->startMonth)) {
            return $period;
        }

        return abs($this->monthsBetween($period, $date)) <= self::MAX_MONTHS_OFF_BEFORE_START ? $period : null;
    }

    private function weeklyPeriodFor(CarbonImmutable $date): ?CarbonImmutable
    {
        $daysLate = ($date->dayOfWeekIso - $this->weekday() + self::DAYS_IN_WEEK) % self::DAYS_IN_WEEK;
        $dueDate = $date->subDays($daysLate);

        if ($daysLate > self::WEEKLY_LATE_PAYMENT_DAYS) {
            $dueDate = $dueDate->addWeek();
        }

        return $this->isDueIn($dueDate) ? $dueDate : null;
    }

    private function weekday(): int
    {
        return $this->dueDay ?? 1;
    }

    private function opensOn(CarbonImmutable $month): CarbonImmutable
    {
        return $this->dueDate($month)?->subDays(self::EARLY_PAYMENT_DAYS) ?? $month->startOfMonth();
    }

    private function monthsFromStart(CarbonImmutable $month): int
    {
        return $this->monthsBetween($this->startMonth, $month);
    }

    private function monthsBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return ($to->year - $from->year) * 12 + ($to->month - $from->month);
    }
}
