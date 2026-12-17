<?php

namespace Tests\Feature\Incentives;

use App\Models\Incentives\IncAssignment;
use App\Models\Incentives\IncMonth;
use App\Models\Incentives\IncPerson;
use App\Models\User;
use Tests\Concerns\IncentivesTestSetup;
use Tests\IncentivesTestCase as TestCase;

/** "Who worked where": preview first, then save. Matching by account id, else email. */
class AssignmentImportTest extends TestCase
{
    use IncentivesTestSetup;

    private const W = '2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIncentives(['S1', 'S2', 'S3']);
        foreach ([101 => 'Rebecca Moore', 102 => 'Nadia Hassan', 103 => 'Jack Turner'] as $id => $name) {
            User::query()->create(['id' => $id, 'name' => $name, 'email' => "u{$id}@example.test"]);
        }
    }

    private function row(array $over = []): array
    {
        return array_merge(['week_start' => self::W, 'user_id' => 101, 'name' => 'Rebecca Moore', 'position' => 'Store Manager', 'shift' => 3, 'store_id' => 'S1', 'days' => 7], $over);
    }

    public function test_preview_sorts_rows_into_errors_pending_warnings_and_missing(): void
    {
        $res = $this->postJson('/api/incentives/assignments/import?dry_run=1', ['rows' => [
            $this->row(),
            $this->row(['user_id' => 102, 'name' => 'N. Hassan', 'store_id' => 'S2']),       // name differs → warning
            $this->row(['user_id' => 1187, 'name' => 'Omar Haddad', 'store_id' => 'S2']),   // no account → pending
            $this->row(['user_id' => 103, 'name' => 'Jack Turner', 'position' => 'Senior', 'store_id' => 'ALL']),
            $this->row(['user_id' => 102, 'store_id' => 'S99']),                              // unknown store → error
        ]], $this->headers())->assertStatus(422)->json();

        $this->assertFalse($res['saved']);
        $this->assertSame(6, $res['errors'][0]['row']);
        $this->assertSame(1187, $res['pending'][0]['user_id']);
        $this->assertStringContainsString('N. Hassan', collect($res['warnings'])->pluck('message')->implode(' | '));
        $this->assertSame(0, IncAssignment::query()->count());
    }

    public function test_a_clean_file_saves_assignments_and_people_and_reupload_replaces_the_week(): void
    {
        $rows = [
            $this->row(),
            $this->row(['user_id' => 102, 'name' => 'Nadia Hassan', 'position' => 'Doubler', 'shift' => 2, 'store_id' => 'S2', 'days' => 4]),
            $this->row(['user_id' => 102, 'name' => 'Nadia Hassan', 'position' => 'Doubler', 'shift' => 2, 'store_id' => 'S3', 'days' => 3]),
        ];
        $this->postJson('/api/incentives/assignments/import?dry_run=1', ['rows' => $rows], $this->headers())
            ->assertOk()->assertJsonPath('saved', false);
        $this->assertSame(0, IncAssignment::query()->count());

        $this->postJson('/api/incentives/assignments/import', ['rows' => $rows], $this->headers())->assertOk()->assertJsonPath('saved', true);
        $this->assertSame(3, IncAssignment::query()->count());
        $this->assertSame('Doubler', IncPerson::query()->where('user_id', 102)->value('position'));
        $this->assertContains('data.v1.incentive.person.upserted', $this->outboxSubjects());

        // Re-upload: Rebecca moves to S3.
        $res = $this->postJson('/api/incentives/assignments/import', ['rows' => [$this->row(['store_id' => 'S3'])]], $this->headers())->assertOk()->json();
        $this->assertSame(['S3'], IncAssignment::query()->where('week_start', self::W)->pluck('store_id')->all());
        $this->assertSame('S1:7', collect($res['changes'])->firstWhere('user_id', 101)['before']);
    }

    public function test_more_than_seven_days_duplicates_and_bad_positions_are_errors(): void
    {
        $res = $this->postJson('/api/incentives/assignments/import?dry_run=1', ['rows' => [
            $this->row(['days' => 5]),
            $this->row(['store_id' => 'S2', 'days' => 4]),
            $this->row(['days' => 1]),
            $this->row(['user_id' => 102, 'position' => 'Cashier']),
            $this->row(['user_id' => 102, 'store_id' => 'ALL']),
            $this->row(['week_start' => '2026-12-02']),
        ]], $this->headers())->assertStatus(422)->json('errors');

        $messages = collect($res)->pluck('message')->implode(' | ');
        $this->assertStringContainsString('more than 7 days', $messages);
        $this->assertStringContainsString('Same person, week and store', $messages);
        $this->assertStringContainsString('Position must be', $messages);
        $this->assertStringContainsString('Only a Senior', $messages);
        $this->assertStringContainsString('Tuesday', $messages);
    }

    public function test_a_locked_month_cannot_be_changed_and_group_managers_are_skipped(): void
    {
        IncMonth::create(['month' => '2026-12', 'status' => 'locked', 'weeks' => [self::W]]);

        $res = $this->postJson('/api/incentives/assignments/import?dry_run=1', ['rows' => [
            $this->row(),
            $this->row(['user_id' => 102, 'position' => 'Group Manager']),
        ]], $this->headers())->assertStatus(422)->json();

        $this->assertStringContainsString('locked', $res['errors'][0]['message']);
        $this->assertStringContainsString('Group Manager', $res['warnings'][0]['message']);
    }
}
