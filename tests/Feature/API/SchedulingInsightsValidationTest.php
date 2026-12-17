<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The `weeks` parameter of GET /api/reports/scheduling-insights/{store}: bad
 * input is rejected before any data is read, so it needs no database (it does
 * not use Tests\TestCase, which refreshes one). The maths is in
 * Tests\Unit\Reports\SchedulingInsightsMathTest.
 */
class SchedulingInsightsValidationTest extends TestCase
{
    public static function badWeeks(): array
    {
        return [
            'words' => ['abc'],
            'trailing comma' => ['2026-09-01,'],
            'short month' => ['2026-9-1'],
            'not a real date' => ['2026-13-45'],
            'wrong separator' => ['2026-09-01;2026-09-08'],
        ];
    }

    #[DataProvider('badWeeks')]
    public function test_invalid_weeks_are_rejected(string $weeks): void
    {
        $this->withoutMiddleware()
            ->getJson('/api/reports/scheduling-insights/03795-00001?weeks=' . urlencode($weeks))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['weeks']);
    }
}
