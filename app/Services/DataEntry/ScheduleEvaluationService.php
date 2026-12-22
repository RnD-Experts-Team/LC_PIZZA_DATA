<?php

namespace App\Services\DataEntry;

use App\Models\PerfectDay\TaskTrigger;
use Carbon\Carbon;

class ScheduleEvaluationService
{


    public function inWindow(TaskTrigger $rule, Carbon $date): bool
    {
        $d = $date->copy()->startOfDay();

        if ($d->lt($rule->starts_at->copy()->startOfDay())) return false;
        if ($rule->ends_at && $d->gt($rule->ends_at->copy()->startOfDay())) return false;

        return true;
    }

    public function isDueOnDate(TaskTrigger $rule, Carbon $date): bool
    {
        if (!$this->inWindow($rule, $date)) return false;

        return match ($rule->frequency_type) {
            'daily' => $this->dailyDue($rule, $date),
            'weekly' => $this->weeklyDue($rule, $date),
            'monthly' => $this->monthlyDueFixedOrNth($rule, $date), // due "today" only for fixed/nth
            'yearly' => $this->yearlyDue($rule, $date),
            default => false,
        };
    }

    private function dailyDue(TaskTrigger $rule, Carbon $date): bool
    {
        $diffDays = $rule->starts_at->copy()->startOfDay()->diffInDays($date->copy()->startOfDay());
        return ($diffDays % max(1, (int)$rule->interval)) === 0;
    }

    private function weeklyDue(TaskTrigger $rule, Carbon $date): bool
    {
        $weekDays = $rule->week_days ?? [];
        if (empty($weekDays)) return false;

        // Manually adjusting the start of the week to Tuesday (ISO Week starts on Monday, so 2 = Tuesday)
        $isoDow = (int)$date->dayOfWeekIso; // 1..7, starting from Monday
        if (!in_array($isoDow, $weekDays, true)) return false;

        // Custom start of week logic for Tuesday
        $startWeek = $rule->starts_at->copy()->startOfWeek(Carbon::TUESDAY);
        $curWeek = $date->copy()->startOfWeek(Carbon::TUESDAY);
        $weeks = $startWeek->diffInWeeks($curWeek);

        return ($weeks % max(1, (int)$rule->interval)) === 0;
    }

    private function monthlyDueFixedOrNth(TaskTrigger $rule, Carbon $date): bool
    {
        // interval months
        $startMonth = $rule->starts_at->copy()->startOfMonth();
        $curMonth = $date->copy()->startOfMonth();
        $months = $startMonth->diffInMonths($curMonth);
        if (($months % max(1, (int)$rule->interval)) !== 0) return false;

        // fixed day
        if (!is_null($rule->month_day)) {
            return (int)$date->day === (int)$rule->month_day;
        }

        // nth weekday
        if (!is_null($rule->week_of_month) && !is_null($rule->week_day)) {
            $targetWeekday = (int)$rule->week_day;       // 1..7
            $nth = (int)$rule->week_of_month;            // 1..4 or -1

            if ($nth === -1) {
                $last = $date->copy()->endOfMonth();
                while ((int)$last->dayOfWeekIso !== $targetWeekday) $last->subDay();
                return $date->isSameDay($last);
            }

            if ($nth < 1 || $nth > 4) return false;

            $first = $date->copy()->startOfMonth();
            while ((int)$first->dayOfWeekIso !== $targetWeekday) $first->addDay();

            $target = $first->copy()->addWeeks($nth - 1);
            return $date->isSameDay($target);
        }

        // monthly any-day doesn't have a specific "due today" day
        return false;
    }

    private function yearlyDue(TaskTrigger $rule, Carbon $date): bool
    {
        if (is_null($rule->year_month) || is_null($rule->month_day)) return false;

        $years = $rule->starts_at->copy()->startOfYear()->diffInYears($date->copy()->startOfYear());
        if (($years % max(1, (int)$rule->interval)) !== 0) return false;

        return ((int)$date->month === (int)$rule->year_month)
            && ((int)$date->day === (int)$rule->month_day);
    }
}
