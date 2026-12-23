<?php

namespace App\Rules;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A Y-m-d date that is a Tuesday: business weeks run Tuesday to Monday. */
class BusinessWeekStart implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! CarbonImmutable::parse($value)->isTuesday()) {
            $fail('The :attribute must be a Tuesday (weeks run Tuesday to Monday).');
        }
    }
}
