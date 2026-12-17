<?php

namespace Tests\Feature\Incentives;

use App\Models\Incentives\IncAssignment;
use App\Models\Incentives\IncMonth;
use App\Models\Incentives\IncPendingPerson;
use App\Models\Incentives\IncPerson;
use App\Models\User;
use App\Services\Incentives\MonthService;
use Tests\Concerns\IncentivesTestSetup;
use Tests\IncentivesTestCase as TestCase;

/** People without an account, the email column, linking, and the ready-made weekly file. */
class PendingPeopleTest extends TestCase
{
    use IncentivesTestSetup;

    private const W = '2026-12-01';
    private const W2 = '2026-12-08';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIncentives(['S1', 'S2', 'S3']);
        User::query()->create(['id' => 101, 'name' => 'Rebecca Moore', 'email' => 'rebecca@example.test']);
        User::query()->create(['id' => 102, 'name' => 'Nadia Hassan', 'email' => 'nadia@example.test']);
    }

    private function row(array $over = []): array
    {
        return array_merge(['week_start' => self::W, 'user_id' => '', 'email' => '', 'name' => '', 'position' => 'Store Manager', 'shift' => 3, 'store_id' => 'S1', 'days' => 7], $over);
    }

    private function import(array $rows, bool $dry = false): array
    {
        return $this->postJson('/api/incentives/assignments/import' . ($dry ? '?dry_run=1' : ''), ['rows' => $rows], $this->headers())->assertOk()->json();
    }

    public function test_someone_without_an_account_is_kept_pending_and_their_store_is_not_missing(): void
    {
        $res = $this->import([
            $this->row(['user_id' => 101, 'name' => 'Rebecca Moore']),
            $this->row(['name' => 'Omar Haddad', 'email' => 'omar@example.test', 'store_id' => 'S2', 'shift' => 2]),
            $this->row(['name' => 'Leila Old', 'store_id' => 'S3', 'position' => 'Doubler', 'days' => 4]),
        ]);

        $this->assertTrue($res['saved']);
        $this->assertCount(2, $res['pending']);
        $this->assertSame([], collect($res['missing'])->where('week_start', self::W)->pluck('store_id')->all());
        $this->assertSame(1, IncAssignment::query()->count());
        $this->assertSame(['email:omar@example.test', 'name:leila old'], IncPendingPerson::query()->orderBy('name')->pluck('match_key')->sort()->values()->all());
        $this->assertSame([['week_start' => self::W, 'store_id' => 'S2', 'days' => 7]], IncPendingPerson::query()->where('name', 'Omar Haddad')->value('assignments'));

        $list = $this->getJson('/api/incentives/pending-people', $this->headers())->assertOk()->json('pending');
        $this->assertSame(['Leila Old', 'Omar Haddad'], collect($list)->pluck('name')->all());
    }

    public function test_the_email_finds_the_account_when_there_is_no_id(): void
    {
        $res = $this->import([$this->row(['email' => 'NADIA@example.test', 'name' => 'Nadia Hassan'])]);

        $this->assertSame([], $res['pending']);
        $this->assertSame(102, (int) IncAssignment::query()->value('user_id'));
        $this->assertTrue(IncPerson::query()->where('user_id', 102)->exists());
    }

    public function test_an_unknown_id_with_a_known_email_uses_the_email_and_warns(): void
    {
        $res = $this->import([$this->row(['user_id' => 9999, 'email' => 'nadia@example.test', 'name' => 'Nadia Hassan'])]);

        $this->assertSame(102, (int) IncAssignment::query()->value('user_id'));
        $this->assertStringContainsString('by email', collect($res['warnings'])->pluck('message')->implode(' | '));
    }

    public function test_a_pending_name_that_matches_an_account_gets_a_hint_and_bad_rows_are_errors(): void
    {
        $res = $this->import([$this->row(['user_id' => 1187, 'name' => 'Rebecca Moore'])], true);
        $this->assertStringContainsString('id 101', $res['pending'][0]['message']);

        $errors = $this->postJson('/api/incentives/assignments/import?dry_run=1', ['rows' => [
            $this->row(),                                         // no id, email or name
            $this->row(['name' => 'X', 'email' => 'not-an-email']),
            $this->row(['user_id' => 'abc', 'name' => 'Y']),
            $this->row(['user_id' => 101, 'shift' => 1]),
        ]], $this->headers())->assertStatus(422)->json('errors');
        $this->assertSame(['user_id', 'email', 'user_id', 'shift'], collect($errors)->pluck('column')->all());
    }

    public function test_reuploading_a_week_replaces_the_pending_weeks_too(): void
    {
        $this->import([
            $this->row(['name' => 'Omar Haddad']),
            $this->row(['name' => 'Omar Haddad', 'week_start' => self::W2]),
        ]);
        // Week 1 again without Omar: only his week 2 stays.
        $this->import([$this->row(['user_id' => 101, 'name' => 'Rebecca Moore'])]);
        $this->assertSame([self::W2], collect(IncPendingPerson::query()->value('assignments'))->pluck('week_start')->all());

        // Week 2 without him: he is gone.
        $this->import([$this->row(['user_id' => 101, 'name' => 'Rebecca Moore', 'week_start' => self::W2])]);
        $this->assertSame(0, IncPendingPerson::query()->count());
    }

    public function test_linking_moves_the_weeks_to_the_account(): void
    {
        $this->import([
            $this->row(['name' => 'Omar Haddad', 'email' => 'omar@example.test', 'shift' => 2, 'store_id' => 'S2']),
            $this->row(['name' => 'Omar Haddad', 'email' => 'omar@example.test', 'shift' => 2, 'store_id' => 'S2', 'week_start' => self::W2]),
        ]);
        User::query()->create(['id' => 103, 'name' => 'Omar Haddad', 'email' => 'omar@example.test']);
        $pending = IncPendingPerson::query()->firstOrFail();

        $suggest = $this->getJson('/api/incentives/pending-people', $this->headers())->json('pending.0.suggestions');
        $this->assertSame(103, $suggest[0]['id']);

        $this->postJson("/api/incentives/pending-people/{$pending->id}/link", ['user_id' => 103], $this->headers())->assertStatus(422); // reason
        $this->postJson("/api/incentives/pending-people/{$pending->id}/link", ['user_id' => 4040, 'reason' => 'account made'], $this->headers())->assertStatus(422);
        $res = $this->postJson("/api/incentives/pending-people/{$pending->id}/link", ['user_id' => 103, 'reason' => 'account made'], $this->headers())->assertOk()->json();

        $this->assertCount(2, $res['moved']);
        $this->assertSame(2, IncAssignment::query()->where('user_id', 103)->count());
        $this->assertSame(2, (int) IncPerson::query()->where('user_id', 103)->value('shift'));
        $this->assertSame(0, IncPendingPerson::query()->count());
        $this->assertContains('data.v1.incentive.person.upserted', $this->outboxSubjects());
    }

    public function test_weeks_in_a_closed_month_stay_pending_after_linking(): void
    {
        $this->import([
            $this->row(['name' => 'Omar Haddad']),
            $this->row(['name' => 'Omar Haddad', 'week_start' => self::W2]),
        ]);
        IncMonth::create(['month' => '2026-11', 'status' => 'finalized', 'weeks' => [self::W]]);
        User::query()->create(['id' => 103, 'name' => 'Omar Haddad', 'email' => 'omar@example.test']);

        $res = $this->postJson('/api/incentives/pending-people/' . IncPendingPerson::query()->value('id') . '/link',
            ['user_id' => 103, 'reason' => 'account made'], $this->headers())->assertOk()->json();

        $this->assertSame([self::W2], collect($res['moved'])->pluck('week_start')->all());
        $this->assertSame([self::W], collect(IncPendingPerson::query()->value('assignments'))->pluck('week_start')->all());
    }

    public function test_pending_people_block_finalizing_until_linked_or_removed(): void
    {
        $this->import([$this->row(['name' => 'Omar Haddad'])]);
        IncMonth::create(['month' => '2026-12', 'status' => 'open', 'weeks' => [self::W]]);

        $this->assertStringContainsString('Omar Haddad', implode(' ', app(MonthService::class)->blockers('2026-12')));

        $id = IncPendingPerson::query()->value('id');
        $this->deleteJson("/api/incentives/pending-people/{$id}", [], $this->headers())->assertStatus(422);
        $this->deleteJson("/api/incentives/pending-people/{$id}", ['reason' => 'typo in file'], $this->headers())->assertOk();
        $this->assertStringNotContainsString('Omar Haddad', implode(' ', app(MonthService::class)->blockers('2026-12')));
    }

    public function test_the_weekly_file_is_last_week_plus_new_store_managers_and_pending_people(): void
    {
        $this->import([
            $this->row(['user_id' => 101, 'name' => 'Rebecca Moore', 'store_id' => 'S1', 'start_date' => '2024-03-01']),
            $this->row(['name' => 'Omar Haddad', 'email' => 'omar@example.test', 'store_id' => 'S2', 'shift' => 2]),
        ]);

        $csv = $this->get('/api/incentives/assignments/template.csv?week=' . self::W2, $this->headers())
            ->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $lines = array_map('str_getcsv', array_values(array_filter(explode("\n", trim(substr($csv, 3))))));

        $this->assertSame(['week_start', 'user_id', 'email', 'name', 'position', 'shift', 'store_id', 'days', 'start_date'], $lines[0]);
        $rows = collect(array_slice($lines, 1));
        $this->assertTrue($rows->every(fn ($r) => $r[0] === self::W2));
        $this->assertSame(['101', 'rebecca@example.test', 'Rebecca Moore', 'Store Manager', '3', 'S1', '7', '2024-03-01'], array_slice($rows->firstWhere(1, '101'), 1));
        $this->assertNotNull($rows->firstWhere(1, '500'));                                   // store manager by dashboard role
        $this->assertSame(['', 'omar@example.test', 'Omar Haddad'], array_slice($rows->firstWhere(3, 'Omar Haddad'), 1, 3));
        $this->assertSame('S2', $rows->firstWhere(3, 'Omar Haddad')[6]);

        // The file goes straight back in.
        $res = $this->postJson('/api/incentives/assignments/import?dry_run=1', ['rows' => $rows->map(fn ($r) => array_combine($lines[0], $r))->all()], $this->headers())->assertOk()->json();
        $this->assertSame([], $res['errors']);
    }
}
