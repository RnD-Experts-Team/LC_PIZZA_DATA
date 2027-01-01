<?php

namespace Tests\Feature\API;

use App\Models\GoerReview;
use App\Models\GoerReviewAnswer;
use App\Models\GoerReviewComment;
use App\Models\Aggregation\DailyStoreSummary;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesAuthServer;

class GoerReviewUploadTest extends TestCase
{
    use FakesAuthServer;

    private const FILENAME = 'GOER_3795-0012_2026-09-24_264179.xls';

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', [
            '--path' => [
                database_path('migrations/2026_12_23_000001_create_goer_reviews_tables.php'),
            ],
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
        // The stores we know are the ones with sales.
        config(['database.connections.aggregation' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('aggregation');
        Schema::connection('aggregation')->create('daily_store_summary', function (Blueprint $table) {
            $table->id();
            $table->string('franchise_store');
            $table->date('business_date');
            $table->timestamps();
        });
        $this->fakeAuthServer();
    }

    private function report(): string
    {
        return file_get_contents(base_path('tests/Fixtures/goer/report.xls'));
    }

    /** @param array<string, string> $files name => content */
    private function upload(array $files): TestResponse
    {
        $uploads = [];
        foreach ($files as $name => $content) {
            $uploads[] = UploadedFile::fake()->createWithContent($name, $content);
        }

        return $this->post('/api/goer-reviews/upload', ['files' => $uploads], $this->headers());
    }

    public function test_it_saves_the_whole_report_under_our_store_number(): void
    {
        DailyStoreSummary::create(['franchise_store' => '03795-00012', 'business_date' => '2026-09-23']);

        $this->upload([self::FILENAME => $this->report()])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'imported')
            ->assertJsonPath('results.0.store_number', '03795-00012')
            ->assertJsonPath('unknown_stores', []);

        $review = GoerReview::sole();
        $this->assertSame('03795-00012', $review->store_number);
        $this->assertSame(264179, (int) $review->report_number);
        $this->assertSame('2026-09-24', $review->review_date->toDateString());
        $this->assertSame('2026-09-24 23:16:00', $review->started_at->toDateTimeString());
        $this->assertSame('2026-09-25 00:26:00', $review->ended_at->toDateTimeString());
        $this->assertSame('2026-09-24 12:55:00', $review->uploaded_at->toDateTimeString());
        // An auto fail zeroes the score; the points earned stay visible.
        $this->assertSame([0.0, 'FAIL', 40.0], [$review->score, $review->rating, $review->points_score]);
        $this->assertSame(['HOT-N-READY', 'Image'], $review->categories->pluck('name')->all());

        $answers = $review->answers;
        $this->assertSame([1, null, 0, 5], $answers->pluck('points')->all());
        $this->assertSame([false, false, true, false], $answers->pluck('is_critical')->all());
        $this->assertSame([false, false, true, false], $answers->pluck('is_auto_fail')->all());
        $this->assertNull($answers[1]->category);
        $this->assertSame('Items are ready. Freezer <0ºF.', $answers[2]->question);
        $this->assertSame(
            [['note', 'Lunch combos not held'], ['finding', 'Not all menu items ready']],
            $answers[2]->comments->map(fn ($c) => [$c->kind, $c->comment])->all(),
        );
    }

    public function test_uploading_the_same_report_again_replaces_it(): void
    {
        $this->upload([self::FILENAME => $this->report()])->assertOk();

        // The browser numbers a second download; it is still the same report.
        $corrected = str_replace('Not all menu items ready', 'Corrected finding', $this->report());
        $this->upload(['GOER_3795-0012_2026-09-24_264179 (1).xls' => $corrected])->assertOk()->assertJsonPath('results.0.status', 'updated');

        $this->assertSame(264179, (int) GoerReview::sole()->report_number);
        $this->assertSame(4, GoerReviewAnswer::count());
        $this->assertSame(['Lunch combos not held', 'Corrected finding'], GoerReviewComment::orderBy('id')->pluck('comment')->all());
    }

    public function test_the_same_answers_under_another_number_are_another_review(): void
    {
        $this->upload([
            self::FILENAME => $this->report(),
            'GOER_3795-0012_2026-09-24_264180.xls' => $this->report(),
        ])->assertOk();

        $this->assertSame([264179, 264180], GoerReview::orderBy('id')->pluck('report_number')->map(intval(...))->all());
        $this->assertSame(8, GoerReviewAnswer::count());
    }

    public function test_a_file_without_its_report_number_is_refused(): void
    {
        $response = $this->upload(['renamed.xls' => $this->report()])->assertOk()->assertJsonPath('results.0.status', 'failed');

        $this->assertStringContainsString('report number', $response->json('results.0.error'));
        $this->assertSame(0, GoerReview::count());
    }

    public function test_a_file_that_cannot_be_read_does_not_stop_the_others(): void
    {
        $response = $this->upload([
            'other.xls' => '<html><table><tr><td>Sales</td></tr></table></html>',
            'GOER_3795-0012_2026-09-24_1.xls' => str_replace('<td>5</td><td>5</td>', '<td>4</td><td>5</td>', $this->report()),
            self::FILENAME => $this->report(),
        ])->assertOk();

        $this->assertSame(['failed', 'failed', 'imported'], array_column($response->json('results'), 'status'));
        $this->assertStringContainsString('not a GOER report', $response->json('results.0.error'));
        $this->assertStringContainsString('add up to 5 of 15', $response->json('results.1.error'));
        $this->assertSame(1, GoerReview::count());
    }

    public function test_a_store_we_do_not_have_is_saved_and_named(): void
    {
        $this->upload([self::FILENAME => $this->report()])->assertOk()->assertJsonPath('unknown_stores', ['03795-00012']);
        $this->assertSame(1, GoerReview::count());
    }

    public function test_it_refuses_a_caller_without_access_and_an_empty_upload(): void
    {
        $this->postJson('/api/goer-reviews/upload', [], $this->headers())->assertUnprocessable();

        $this->tokenAuthorized = false;
        $this->upload([self::FILENAME => $this->report()])->assertForbidden();
        $this->assertSame(0, GoerReview::count());
    }

    public function test_the_csv_export_needs_the_secret_and_keeps_to_the_range(): void
    {
        config(['services.x_secret_key' => 'test-secret']);
        $this->upload([self::FILENAME => $this->report()])->assertOk();
        $review = GoerReview::sole();
        $url = '/api/reports/goer-reviews?start_date=%s&end_date=%s';
        $key = ['X-Secret-Key' => 'test-secret'];

        $this->get(sprintf($url, '2026-09-24', '2026-09-24'))->assertUnauthorized();
        $this->get('/api/reports/goer-reviews?start_date=2026-09-24', $key)->assertUnprocessable();

        $lines = explode("\n", trim($this->get(sprintf($url, '2026-09-24', '2026-09-24'), $key)->assertOk()->streamedContent()));
        $this->assertCount(2, $lines);
        $row = array_combine(str_getcsv($lines[0], ',', '"', ''), str_getcsv($lines[1], ',', '"', ''));
        $this->assertSame('264179', $row['Report Number']);
        $this->assertSame('03795-00012', $row['Store']);
        $this->assertSame('2026-09-24', $row['Review Date']);
        $this->assertSame((string) $review->score, $row['Score']);
        $this->assertSame((string) $review->answers()->where('is_auto_fail', true)->count(), $row['Auto Fail Answers']);

        $this->assertCount(1, explode("\n", trim($this->get(sprintf($url, '2026-09-25', '2026-09-30'), $key)->streamedContent())));
    }
}
