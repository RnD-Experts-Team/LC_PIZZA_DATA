<?php

namespace App\Http\Requests\Goals;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** GET /goals?stores=a,b&from=Y-m-d&to=Y-m-d */
class ListManyGoalsRequest extends FormRequest
{
    public const MAX_STORES = 50;

    /** A period (4 weeks) plus a week on each side, with room to spare. */
    public const MAX_DAYS = 49;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stores' => ['required'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if (! $v->errors()->has('stores')) {
                $count = count($this->stores());
                if ($count === 0) {
                    $v->errors()->add('stores', 'Send at least one store number.');
                } elseif ($count > self::MAX_STORES) {
                    $v->errors()->add('stores', 'Ask for '.self::MAX_STORES.' stores at most.');
                }
            }

            if (! $v->errors()->has('from') && ! $v->errors()->has('to')) {
                $days = CarbonImmutable::parse($this->input('from'))->diffInDays(CarbonImmutable::parse($this->input('to')));
                if ($days > self::MAX_DAYS) {
                    $v->errors()->add('to', 'Ask for '.(self::MAX_DAYS + 1).' days at most.');
                }
            }
        }];
    }

    /** @return array<int, string> the store numbers, from "a,b" or stores[]=a&stores[]=b */
    public function stores(): array
    {
        $raw = $this->input('stores');
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_unique(array_filter(
            array_map(fn ($s): string => is_scalar($s) ? trim((string) $s) : '', $parts),
            fn (string $s): bool => $s !== '',
        )));
    }
}
