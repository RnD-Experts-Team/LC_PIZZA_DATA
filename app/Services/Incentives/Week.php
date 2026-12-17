<?php

namespace App\Services\Incentives;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * A business week, Tuesday..Monday, identified by its Tuesday ('Y-m-d').
 */
final class Week
{
    private function __construct(public readonly CarbonImmutable $start)
    {
    }

    /** @throws ValidationException when the date is not a Tuesday. */
    public static function parse(string $date, string $field = 'week'): self
    {
        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        } catch (\Throwable) {
            $day = false;
        }

        if (!$day || $day->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([$field => "Week must be a date like 2026-11-10 (got '{$date}')."]);
        }

        if ($day->dayOfWeek !== CarbonInterface::TUESDAY) {
            throw ValidationException::withMessages([$field => "A week starts on Tuesday; {$date} is a {$day->format('l')}."]);
        }

        return new self($day);
    }

    public static function containing(CarbonImmutable $day): self
    {
        $day = $day->startOfDay();

        return new self($day->dayOfWeek === CarbonInterface::TUESDAY ? $day : $day->previous(CarbonInterface::TUESDAY));
    }

    public function end(): CarbonImmutable
    {
        return $this->start->addDays(6);
    }

    public function contains(CarbonImmutable $day): bool
    {
        return $day->betweenIncluded($this->start, $this->end()->endOfDay());
    }

    public function key(): string
    {
        return $this->start->toDateString();
    }

    public function __toString(): string
    {
        return $this->key();
    }
}
