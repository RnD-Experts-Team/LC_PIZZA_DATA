<?php

namespace Tests\Feature\API;

use App\Models\GoerReview;
use App\Services\Goer\GoerReviewInsights;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\FakesAuthServer;

class GoerReviewInsightsTest extends TestCase
{
    use FakesAuthServer;

    private const STORE = '03795-00012';

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', [
            '--path' => [database_path('migrations/2026_12_23_000001_create_goer_reviews_tables.php')],
            '--realpath' => true,
            '--force' => true,
        ])->assertExitCode(0);
        Schema::create('users', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->rememberToken();
            $table->timestamps();
        });
        Cache::flush();
        $this->fakeAuthServer();
    }

    /** @param array<string, array{0: string, 1: ?int, 2: ?int, 3?: bool}> $answers question => answer, points, total, auto fail */
    private function review(int $number, string $date, array $answers, array $fields = []): GoerReview
    {
        $points = array_sum(array_column($answers, 1));
        $total = array_sum(array_column($answers, 2));
        $autoFail = in_array(true, array_column($answers, 3), true);
        $review = GoerReview::create($fields + [
            'report_number' => $number, 'store_number' => self::STORE, 'form_name' => 'v1.6',
            'review_type' => 'Franchise Business Consultant', 'auditor' => 'Sam Example', 'review_date' => $date,
            'started_at' => "{$date} 10:00:00", 'score' => $autoFail ? 0 : $points / $total * 100,
            'rating' => $autoFail ? 'FAIL 0.00%' : 'B', 'points' => $points, 'total_points' => $total,
            'points_score' => $points / $total * 100,
        ]);
        $review->categories()->create([
            'position' => 1, 'name' => 'Image', 'points' => $points, 'total_points' => $total, 'score' => $points / $total * 100,
        ]);
        $position = 0;
        foreach ($answers as $question => $a) {
            $review->answers()->create([
                'position' => ++$position, 'section' => 'Lobby', 'category' => 'Image', 'question' => $question,
                'answer' => $a[0], 'points' => $a[1], 'total_points' => $a[2], 'is_auto_fail' => $a[3] ?? false,
            ]);
        }

        return $review;
    }

    private function seedThreeReviews(): void
    {
        $this->review(1, '2026-03-01', ['Sign' => ['No', 0, 5], 'Oven' => ['No', 0, 5], 'Floor' => ['Yes', 5, 5], 'Sink' => ['Yes', 0, 0], 'Wings' => ['N/A', 0, 0]]);
        $this->review(2, '2026-05-01', ['Sign' => ['No', 0, 5], 'Oven' => ['No', 0, 5], 'Floor' => ['Yes', 5, 5], 'Sink' => ['Yes', 0, 0], 'Wings' => ['N/A', 0, 0]]);
        $latest = $this->review(3, '2026-07-01', ['Sign' => ['No', 0, 5], 'Oven' => ['Yes', 5, 5], 'Floor' => ['3', 3, 5], 'Sink' => ['No', 0, 0, true], 'Wings' => ['No', 0, 2]]);
        $latest->answers[2]->comments()->create(['position' => 1, 'kind' => 'finding', 'comment' => 'Dirty floor']);
    }

    public function test_it_says_what_went_down_up_and_keeps_failing(): void
    {
        $this->seedThreeReviews();
        // Neither a self assessment nor another form is the "previous review".
        $this->review(4, '2026-06-01', ['Sign' => ['Yes', 5, 5]], ['review_type' => 'Self Assessment']);
        $this->review(5, '2026-06-02', ['Sign' => ['Yes', 5, 5]], ['form_name' => 'v3']);

        $insights = app(GoerReviewInsights::class)->forStore(self::STORE, CarbonImmutable::parse('2026-07-11'));

        $questions = fn (string $group): array => array_column($insights[$group], 'question');
        $this->assertSame([3, 10, 'FAIL'], [$insights['review']['report_number'], $insights['review']['days_ago'], $insights['review']['rating']]);
        $this->assertSame(2, $insights['previous']['report_number']);
        $this->assertSame(['Sink', 'Floor'], $questions('went_down'));
        $this->assertSame(['Oven'], $questions('went_up'));
        $this->assertSame(['Sign'], $questions('still_failing'));
        $this->assertSame(['Wings'], $questions('not_compared'));
        $this->assertSame(3, $insights['still_failing'][0]['failed_in_a_row']);
        $this->assertSame([['kind' => 'finding', 'comment' => 'Dirty floor']], $insights['went_down'][1]['comments']);

        $category = $insights['categories'][0];
        $this->assertSame([9, 4, 1], [$category['points_lost'], $category['failing'], $category['auto_fails']]);
        $this->assertSame(13.73, $category['change']);
    }

    public function test_a_date_before_the_latest_review_shows_the_one_before(): void
    {
        $this->seedThreeReviews();
        $insights = app(GoerReviewInsights::class);

        $this->assertSame(2, $insights->forStore(self::STORE, CarbonImmutable::parse('2026-06-30'))['review']['report_number']);
        $this->assertNull($insights->forStore(self::STORE, CarbonImmutable::parse('2026-03-01'))['previous']);
        $this->assertNull($insights->forStore(self::STORE, CarbonImmutable::parse('2026-01-01')));
    }

    public function test_the_history_is_always_whole_and_opens_any_review(): void
    {
        $this->seedThreeReviews();
        $insights = app(GoerReviewInsights::class);

        $march = $insights->forStore(self::STORE, CarbonImmutable::parse('2026-03-01'));
        $this->assertSame([3, 2, 1], array_column($march['history'], 'report_number'));
        $this->assertSame([1, 0, 0], array_column($march['history'], 'auto_fails'));
        $this->assertSame([13.73, 0.0, null], array_column($march['history'], 'change'));
        $this->assertSame('Image', $march['history'][2]['categories'][0]['name']);
        $this->assertEqualsWithDelta(33.33, $march['history'][2]['categories'][0]['score'], 0.01);

        $may = $insights->forStore(self::STORE, CarbonImmutable::parse('2026-07-31'), 2);
        $this->assertSame([2, 1], [$may['review']['report_number'], $may['previous']['report_number']]);
        $this->assertSame(2, $may['still_failing'][0]['failed_in_a_row']);
        $this->assertNull($insights->forStore('03795-00013', CarbonImmutable::parse('2026-07-31'), 2));

        // None of them in the range, and all of them after it.
        $data = $insights->forStores([self::STORE], CarbonImmutable::parse('2025-01-01'), CarbonImmutable::parse('2025-12-31'));
        $this->assertSame([0, '2026-07-01'], [$data['summary']['reviews'], $data['stores'][0]['last_review_date']]);
        $this->assertSame([3, 2, 1], array_column($data['history'], 'report_number'));
        $this->assertSame(self::STORE, $data['history'][0]['store']);
    }

    public function test_many_stores_show_their_latest_review_in_the_range(): void
    {
        $this->seedThreeReviews();
        $this->review(6, '2026-07-02', ['Sign' => ['No', 0, 5], 'Oven' => ['Yes', 5, 5]], ['store_number' => '03795-00013']);
        $this->review(7, '2026-01-02', ['Sign' => ['Yes', 5, 5]], ['store_number' => '03795-00014']);

        $data = app(GoerReviewInsights::class)->forStores(
            [self::STORE, '03795-00013', '03795-00014', '03795-00015'],
            CarbonImmutable::parse('2026-05-01'),
            CarbonImmutable::parse('2026-07-31'),
        );

        $this->assertSame([3, 2, 1], [$data['summary']['reviews'], $data['summary']['stores_reviewed'], $data['summary']['auto_failed']]);
        [$first, $second, $third, $fourth] = $data['stores'];
        $this->assertSame([2, 1, 1, ['Sink']], [$first['went_down'], $first['went_up'], $first['still_failing'], $first['auto_fails']]);
        $this->assertNull($second['previous']);
        $this->assertSame([null, '2026-01-02'], [$third['review'], $third['last_review_date']]);
        $this->assertSame([null, null], [$fourth['review'], $fourth['last_review_date']]);

        $sign = collect($data['questions'])->firstWhere('question', 'Sign');
        $this->assertSame([2, 2, 1], [$sign['stores'], $sign['failing'], $sign['still_failing']]);
        $this->assertSame([1, 0], [$data['categories'][0]['stores_up'], $data['categories'][0]['stores_down']]);
    }

    public function test_no_reviews_at_all(): void
    {
        $data = app(GoerReviewInsights::class)->forStores([self::STORE], CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-07-31'));

        $this->assertSame([0, null, 0], [$data['summary']['reviews'], $data['summary']['average_score'], $data['summary']['auto_failed']]);
        $this->assertSame([null, [], []], [$data['form'], $data['categories'], $data['questions']]);
    }

    public function test_both_endpoints_answer_and_refuse_a_caller_without_access(): void
    {
        $this->seedThreeReviews();
        $range = ['start_date' => '2026-05-01', 'end_date' => '2026-07-31', 'stores' => [self::STORE]];

        $this->getJson('/api/reports/goer-review/'.self::STORE.'/2026-07-11', $this->headers())
            ->assertOk()
            ->assertJsonPath('goer_review.review.report_number', 3)
            ->assertJsonPath('goer_review.went_down.0.question', 'Sink');
        $this->getJson('/api/reports/goer-review/'.self::STORE.'/2026-07-11?report_number=1', $this->headers())
            ->assertOk()
            ->assertJsonPath('goer_review.review.report_number', 1);
        $this->getJson('/api/reports/goer-review/03795-00015/2026-07-11', $this->headers())
            ->assertOk()
            ->assertExactJson(['goer_review' => null]);
        $this->postJson('/api/reports/business/goer-reviews', $range, $this->headers())
            ->assertOk()
            ->assertJsonPath('summary.reviews', 2)
            ->assertJsonPath('stores.0.store', self::STORE)
            ->assertJsonPath('stores.0.auto_fails', ['Sink']);

        $this->tokenAuthorized = false;
        $this->getJson('/api/reports/goer-review/'.self::STORE.'/2026-07-11', $this->headers())->assertForbidden();
        $this->postJson('/api/reports/business/goer-reviews', $range, $this->headers())->assertForbidden();
    }
}
