<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskProof;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTemplateOverseerRole;

/** Task review: the counts, the tasks behind them, who sees what, and the head's `/all` twins. */
class ApiOversightTest extends ApiTestCase
{
    private TaskTemplate $opening;

    private TaskTemplate $closing;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->otherUser();
        $this->opening = $this->template(['name' => 'Opening cash', 'category' => 'cash']);
        $this->closing = $this->template(['name' => 'Closing', 'category' => 'store']);
        TaskTemplateOverseerRole::create(['template_id' => $this->opening->id, 'role_name' => 'Area Coach']);
    }

    /** One instance of a template at a store, on a date, in a state. */
    private function task(TaskTemplate $t, string $state, string $date = '2026-12-02', string $store = self::STORE, array $extra = []): TaskInstance
    {
        $due = now()->setDate(...array_map('intval', explode('-', $date)))->setTime(15, 0);

        $state = match ($state) {
            'on_time' => ['status' => 'done', 'late_at' => $due->copy()->addMinutes(30), 'completed_at' => $due->copy()->addMinutes(10), 'completed_by_user_id' => 9],
            'on_time_no_late' => ['status' => 'done', 'late_at' => null, 'completed_at' => $due->copy()->addHours(5), 'completed_by_user_id' => 9],
            'late' => ['status' => 'done', 'late_at' => $due->copy()->addMinutes(30), 'completed_at' => $due->copy()->addMinutes(45), 'completed_by_user_id' => 9],
            'missed' => ['status' => 'missed'],
            'skipped' => ['status' => 'skipped', 'skip_reason' => 'closed'],
            'rejected' => ['status' => 'rejected', 'completed_by_user_id' => 10, 'completed_at' => $due],
            'waiting' => ['status' => 'waiting_approval', 'completed_by_user_id' => 10, 'completed_at' => $due],
            default => ['status' => $state],
        };

        return $this->makeInstance($t, $extra + $state + [
            'store_id' => $store,
            'business_date' => $date,
            'due_at' => $due,
            'appears_at' => $due->copy()->subHour(),
            'occurrence_key' => 'k'.++$this->n,
        ]);
    }

    private function period(array $query = []): string
    {
        return http_build_query($query + ['from' => '2026-12-01', 'to' => '2026-12-03']);
    }

    /** A week of mixed results for the opening template at the main store. */
    private function week(): void
    {
        $this->task($this->opening, 'on_time', '2026-12-01');
        $this->task($this->opening, 'on_time_no_late', '2026-12-01');
        $this->task($this->opening, 'late', '2026-12-01');
        $this->task($this->opening, 'missed', '2026-12-02');
        $this->task($this->opening, 'skipped', '2026-12-02');
        $this->task($this->opening, 'rejected', '2026-12-03');
        $this->task($this->opening, 'waiting', '2026-12-03');
        $this->task($this->opening, 'open', '2026-12-03');
        $this->task($this->opening, 'cancelled', '2026-12-03');
        $this->task($this->closing, 'on_time', '2026-12-01');
        $this->task($this->opening, 'on_time', '2026-12-01', self::OTHER_STORE);
    }

    // ─── who sees what ────────────────────────────────────────────────

    public function test_an_overseer_sees_only_the_templates_their_role_oversees_at_stores_where_they_hold_it(): void
    {
        $this->week();
        $this->giveRole('Area Coach');                    // at the main store only

        $both = $this->getApi('oversight?'.$this->period(['stores' => [self::STORE, self::OTHER_STORE]]))->assertOk()->json();

        // Opening cash at the main store: 9 rows (cancelled left out). Closing is not theirs, the other store has no role.
        $this->assertSame(8, array_sum(array_column($both['by_store_day'], 'total')));
        $this->assertSame([self::STORE], array_unique(array_column($both['by_store_day'], 'store_id')));
        $this->assertSame([$this->opening->id], array_unique(array_column($both['by_store_template'], 'template_id')));

        $tasks = $this->getApi('oversight/tasks?'.$this->period(['stores' => [self::STORE, self::OTHER_STORE]]))->assertOk()->json('data');
        $this->assertSame([$this->opening->id], array_unique(array_column(array_column($tasks, 'template'), 'id')));
    }

    public function test_someone_who_oversees_nothing_gets_empty_counts_and_the_stores_are_required(): void
    {
        $this->week();

        $empty = $this->getApi('oversight?'.$this->period(['stores' => [self::STORE]]))->assertOk()->json();
        $this->assertSame([], $empty['by_store_day']);
        $this->assertSame([], $empty['by_user']);
        $this->assertSame(0, $this->getApi('oversight/tasks?'.$this->period(['stores' => [self::STORE]]))->json('meta.total'));

        $this->getApi('oversight?'.$this->period())->assertStatus(422)->assertJsonValidationErrors('stores');
        $this->getApi('oversight?from=2026-12-03&to=2026-12-01&stores[]='.self::STORE)->assertStatus(422)->assertJsonValidationErrors('to');
    }

    public function test_an_overseer_role_held_globally_counts_at_every_store(): void
    {
        $this->week();
        $this->giveRole('Area Coach', null);

        $json = $this->getApi('oversight?'.$this->period(['stores' => [self::STORE, self::OTHER_STORE]]))->assertOk()->json();

        // Opening cash at both stores: 8 at the main store (cancelled left out) and 1 at the other. Closing is not theirs.
        $this->assertSame(9, array_sum(array_column($json['by_store_day'], 'total')));
        $this->assertEqualsCanonicalizing([self::STORE, self::OTHER_STORE], array_unique(array_column($json['by_store_day'], 'store_id')));
        $this->assertSame([$this->opening->id], array_unique(array_column($json['by_store_template'], 'template_id')));

        $tasks = $this->getApi('oversight/tasks?'.$this->period(['stores' => [self::OTHER_STORE], 'outcome' => ['on_time']]))->assertOk()->json('data');
        $this->assertCount(1, $tasks);
        $this->assertSame([$this->opening->id], array_column(array_column($tasks, 'template'), 'id'));

        // And one of its tasks can be opened at the other store.
        $this->getApi('stores/'.self::OTHER_STORE.'/tasks/'.$tasks[0]['id'])->assertOk();
    }

    public function test_an_overseer_role_held_at_one_store_sees_only_that_store(): void
    {
        $this->week();
        $this->giveRole('Area Coach', self::OTHER_STORE);

        $json = $this->getApi('oversight?'.$this->period(['stores' => [self::STORE, self::OTHER_STORE]]))->assertOk()->json();

        $this->assertSame([self::OTHER_STORE], array_unique(array_column($json['by_store_day'], 'store_id')));
        $this->assertSame(1, array_sum(array_column($json['by_store_day'], 'total')));
    }

    public function test_a_template_with_several_overseer_roles_is_seen_by_the_holder_of_any_of_them(): void
    {
        $this->week();
        TaskTemplateOverseerRole::create(['template_id' => $this->opening->id, 'role_name' => 'Upper MGMT']);
        $this->giveRole('Upper MGMT');

        $json = $this->getApi('oversight?'.$this->period(['stores' => [self::STORE]]))->assertOk()->json();

        $this->assertSame(8, array_sum(array_column($json['by_store_day'], 'total')));
    }

    // ─── counts ───────────────────────────────────────────────────────

    public function test_counts_group_by_store_day_template_day_store_template_and_user(): void
    {
        $this->week();
        $this->tokenPermissions = ['review all tasks'];

        $json = $this->getApi('oversight/all?'.$this->period(['stores' => [self::STORE]]))->assertOk()->json();
        $this->assertSame(['as_of', 'by_store_day', 'by_template_day', 'by_store_template', 'by_user'], array_keys($json));
        $this->assertSame('Downtown', $json['by_store_day'][0]['store_name']);
        $this->assertSame(['store_id', 'store_name', 'template_id', 'template_name', 'category'], array_slice(array_keys($json['by_store_template'][0]), 0, 5));

        $row = fn (array $rows, array $keys) => collect($rows)->first(fn ($r) => array_intersect_key($r, $keys) == $keys);

        // Dec 1 at the main store: opening on time x2, late x1, plus the closing one.
        $this->assertSame(
            ['on_time' => 3, 'late_done' => 1, 'missed' => 0, 'skipped' => 0, 'rejected' => 0, 'waiting' => 0, 'total' => 4],
            array_intersect_key($row($json['by_store_day'], ['store_id' => self::STORE, 'date' => '2026-12-01']), array_flip(['on_time', 'late_done', 'missed', 'skipped', 'rejected', 'waiting', 'total'])),
        );
        $dec3 = $row($json['by_store_day'], ['store_id' => self::STORE, 'date' => '2026-12-03']);
        $this->assertSame([0, 0, 0, 0, 1, 1, 3], [$dec3['on_time'], $dec3['late_done'], $dec3['missed'], $dec3['skipped'], $dec3['rejected'], $dec3['waiting'], $dec3['total']]);
        $this->assertCount(3, $json['by_store_day']);

        $openingDay1 = $row($json['by_template_day'], ['template_id' => $this->opening->id, 'date' => '2026-12-01']);
        $this->assertSame(['Opening cash', 'cash', 2, 1, 3], [$openingDay1['template_name'], $openingDay1['category'], $openingDay1['on_time'], $openingDay1['late_done'], $openingDay1['total']]);
        $this->assertCount(4, $json['by_template_day']);

        $closing = $row($json['by_store_template'], ['store_id' => self::STORE, 'template_id' => $this->closing->id]);
        $this->assertSame(['Closing', 1, 1], [$closing['template_name'], $closing['on_time'], $closing['total']]);
        $opening = $row($json['by_store_template'], ['store_id' => self::STORE, 'template_id' => $this->opening->id]);
        $this->assertSame([2, 1, 1, 1, 1, 1, 9 - 1], [$opening['on_time'], $opening['late_done'], $opening['missed'], $opening['skipped'], $opening['rejected'], $opening['waiting'], $opening['total'] - 0]);
    }

    public function test_by_user_counts_who_finished_or_was_assigned_and_leaves_store_wide_misses_to_the_store(): void
    {
        $each = $this->template(['fill_mode' => 'each_manager', 'name' => 'Scorecard']);
        $this->task($this->opening, 'on_time');
        $this->task($this->opening, 'late');
        $this->task($this->opening, 'missed');                                                    // store-wide: nobody's
        $this->task($each, 'missed', extra: ['assignee_key' => 10, 'assigned_user_id' => 10]);     // Sam's
        $this->task($each, 'missed', extra: ['assignee_key' => 9, 'assigned_user_id' => 9]);       // Dana's
        $this->task($this->opening, 'waiting');                                                   // sent by Sam
        $this->task($this->opening, 'rejected');                                                  // sent by Sam
        $this->task($this->opening, 'on_time', '2026-12-02', self::OTHER_STORE);
        $this->tokenPermissions = ['review all tasks'];

        $users = collect($this->getApi('oversight/all?'.$this->period())->assertOk()->json('by_user'))->keyBy('user_id');

        $this->assertSame(['Dana Whitfield', [self::STORE, self::OTHER_STORE], 2, 1, 1, 0, 0, 0, 4], [
            $users[9]['name'], $users[9]['stores'], $users[9]['on_time'], $users[9]['late_done'], $users[9]['missed'],
            $users[9]['skipped'], $users[9]['rejected'], $users[9]['waiting'], $users[9]['total'],
        ]);
        $this->assertSame(['Sam Rowe', 1, 1, 1, 3], [$users[10]['name'], $users[10]['missed'], $users[10]['rejected'], $users[10]['waiting'], $users[10]['total']]);
        $this->assertCount(2, $users);
    }

    public function test_a_range_of_any_length_is_answered(): void
    {
        $this->tokenPermissions = ['review all tasks'];
        $this->task($this->opening, 'on_time', '2026-12-01');
        $this->task($this->opening, 'missed', '2020-01-05');

        $json = $this->getApi('oversight/all?from=2019-01-01&to=2026-12-31')->assertOk()->json('by_store_day');

        $this->assertSame(2, array_sum(array_column($json, 'total')));
    }

    public function test_counts_can_be_narrowed_to_templates(): void
    {
        $this->week();
        $this->tokenPermissions = ['review all tasks'];

        $json = $this->getApi('oversight/all?'.$this->period(['templates' => [$this->closing->id]]))->assertOk()->json();

        $this->assertSame(1, array_sum(array_column($json['by_store_day'], 'total')));
        $this->assertSame([$this->closing->id], array_column($json['by_store_template'], 'template_id'));
    }

    // ─── tasks ────────────────────────────────────────────────────────

    public function test_tasks_default_to_everything_that_needs_a_look(): void
    {
        $this->week();
        $this->giveRole('Area Coach');

        $json = $this->getApi('oversight/tasks?'.$this->period(['stores' => [self::STORE]]))->assertOk()->json();

        $statuses = array_column($json['data'], 'status');
        sort($statuses);
        $this->assertSame(['done', 'missed', 'rejected', 'skipped', 'waiting_approval'], $statuses);
        $this->assertSame(['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => 5], $json['meta']);
        $this->assertArrayNotHasKey('steps', $json['data'][0]);
        $this->assertSame(0, $json['data'][0]['proofs_count']);
        $this->assertSame('Downtown', $json['data'][0]['store_name']);
        // The one done task here is the late one.
        $this->assertTrue(collect($json['data'])->firstWhere('status', 'done')['was_late']);
    }

    public function test_each_outcome_lists_its_tasks(): void
    {
        $this->week();
        $this->giveRole('Area Coach');
        $ask = fn (string $outcome) => collect($this->getApi('oversight/tasks?'.$this->period(['stores' => [self::STORE], 'outcome' => [$outcome]]))->assertOk()->json('data'));

        $this->assertSame(['done'], $ask('late')->pluck('status')->unique()->all());
        $this->assertSame(1, $ask('late')->count());
        $this->assertTrue($ask('late')->every('was_late'));
        $this->assertSame(2, $ask('on_time')->count());
        $this->assertFalse($ask('on_time')->contains('was_late', true));
        $this->assertSame(['missed'], $ask('missed')->pluck('status')->all());
        $this->assertSame(['skipped'], $ask('skipped')->pluck('status')->all());
        $this->assertSame(['rejected'], $ask('rejected')->pluck('status')->all());
        $this->assertSame(['waiting_approval'], $ask('waiting')->pluck('status')->all());

        // Several at once, and the one-value spelling.
        $this->assertSame(3, collect($this->getApi('oversight/tasks?'.$this->period(['stores' => [self::STORE], 'outcome' => ['missed', 'skipped', 'rejected']]))->json('data'))->count());
        $this->assertSame(1, collect($this->getApi('oversight/tasks?'.$this->period(['stores' => self::STORE, 'outcome' => 'missed']))->json('data'))->count());

        $this->getApi('oversight/tasks?'.$this->period(['stores' => [self::STORE], 'outcome' => ['open']]))->assertStatus(422)->assertJsonValidationErrors('outcome.0');
    }

    public function test_tasks_filter_by_person_template_and_period_and_carry_proof_counts(): void
    {
        $each = $this->template(['fill_mode' => 'each_manager']);
        TaskTemplateOverseerRole::create(['template_id' => $each->id, 'role_name' => 'Area Coach']);
        $this->giveRole('Area Coach');
        $lateByDana = $this->task($this->opening, 'late', '2026-12-02');
        $this->task($this->opening, 'rejected', '2026-12-02');                                       // Sam's
        $this->task($each, 'missed', '2026-12-02', extra: ['assignee_key' => 10, 'assigned_user_id' => 10]); // Sam's
        $this->task($this->opening, 'late', '2026-11-20');

        $step = $this->step($this->opening);
        $result = TaskStepResult::create(['instance_id' => $lateByDana->id, 'step_id' => $step->id, 'user_id' => 9, 'is_mistaken' => false]);
        foreach (['camera' => 'a.png', 'photo' => 'b.png', 'attachment' => 'c.pdf'] as $kind => $name) {
            TaskProof::create(['result_id' => $result->id, 'kind' => $kind, 'disk' => 'public', 'file_path' => $name, 'original_name' => $name, 'mime_type' => 'image/png', 'size' => 1]);
        }
        $old = TaskStepResult::create(['instance_id' => $lateByDana->id, 'step_id' => $step->id, 'user_id' => 9, 'is_mistaken' => true]);
        TaskProof::create(['result_id' => $old->id, 'kind' => 'camera', 'disk' => 'public', 'file_path' => 'd.png', 'original_name' => 'd', 'mime_type' => 'image/png', 'size' => 1]);

        $base = ['stores' => [self::STORE], 'from' => '2026-12-01', 'to' => '2026-12-03'];
        $data = fn (array $q) => collect($this->getApi('oversight/tasks?'.http_build_query($q + $base))->assertOk()->json('data'));

        $sam = $data(['user_id' => 10]);
        $this->assertEqualsCanonicalizing(['rejected', 'missed'], $sam->pluck('status')->all());
        $this->assertSame([$lateByDana->id], $data(['user_id' => 9])->pluck('id')->all());
        $this->assertSame(2, $data(['templates' => [$this->opening->id]])->count());
        $this->assertSame(2, $data(['from' => '2026-11-01', 'to' => '2026-12-31', 'templates' => [$this->opening->id], 'outcome' => ['late']])->count());

        // Two real proofs on the current answer; the attachment and the replaced version's proof do not count.
        $this->assertSame(2, $data(['user_id' => 9])->first()['proofs_count']);
    }

    public function test_tasks_come_in_pages_of_fifty_newest_day_first(): void
    {
        $this->tokenPermissions = ['review all tasks'];

        foreach (range(1, 51) as $i) {
            $this->task($this->opening, 'missed', $i <= 20 ? '2026-12-01' : '2026-12-02');
        }

        $first = $this->getApi('oversight/all/tasks?'.$this->period())->assertOk()->json();
        $second = $this->getApi('oversight/all/tasks?'.$this->period(['page' => 2]))->assertOk()->json();

        $this->assertCount(50, $first['data']);
        $this->assertCount(1, $second['data']);
        $this->assertSame(['current_page' => 1, 'last_page' => 2, 'per_page' => 50, 'total' => 51], $first['meta']);
        $this->assertSame(2, $second['meta']['current_page']);
        $this->assertSame('2026-12-02', $first['data'][0]['business_date']);
        $this->assertSame('2026-12-01', $second['data'][0]['business_date']);
        $this->assertCount(51, array_unique(array_merge(array_column($first['data'], 'id'), array_column($second['data'], 'id'))));
    }

    // ─── the head's twins ─────────────────────────────────────────────

    public function test_the_all_twins_see_every_template_and_every_store_when_none_are_named(): void
    {
        $this->week();
        $this->tokenPermissions = ['review all tasks'];

        $everything = $this->getApi('oversight/all?'.$this->period())->assertOk()->json();
        $this->assertSame(10, array_sum(array_column($everything['by_store_day'], 'total')));
        $this->assertEqualsCanonicalizing([self::STORE, self::OTHER_STORE], array_unique(array_column($everything['by_store_day'], 'store_id')));

        $one = $this->getApi('oversight/all?'.$this->period(['stores' => [self::OTHER_STORE]]))->assertOk()->json();
        $this->assertSame(1, array_sum(array_column($one['by_store_day'], 'total')));

        $tasks = $this->getApi('oversight/all/tasks?'.$this->period(['outcome' => ['on_time']]))->assertOk()->json();
        $this->assertSame(4, $tasks['meta']['total']);
        $this->assertEqualsCanonicalizing([$this->opening->id, $this->closing->id], array_unique(array_column(array_column($tasks['data'], 'template'), 'id')));
    }

    // ─── open tasks: overdue, due now, upcoming ───────────────────────

    /** Open tasks at the frozen now (2026-12-04 03:00 UTC): two overdue (one assigned), one due now, one never late, one upcoming. */
    private function openWorld(): void
    {
        $each = $this->template(['fill_mode' => 'each_manager', 'name' => 'Scorecard']);
        TaskTemplateOverseerRole::create(['template_id' => $each->id, 'role_name' => 'Area Coach']);

        // Overdue since 2026-12-02 15:30 and since 2026-12-03 15:30; the older one is Sam's.
        $this->task($each, 'open', '2026-12-02', extra: ['late_at' => '2026-12-02 15:30:00', 'assignee_key' => 10, 'assigned_user_id' => 10]);
        $this->task($this->opening, 'open', '2026-12-03', extra: ['late_at' => '2026-12-03 15:30:00']);
        // Late exactly now counts as overdue.
        $this->task($this->opening, 'open', '2026-12-03', extra: ['late_at' => '2026-12-04 03:00:00']);
        // Due, not late yet; and due with no late time at all.
        $this->task($this->opening, 'open', '2026-12-03', extra: ['late_at' => '2026-12-04 03:00:01']);
        $this->task($this->opening, 'open', '2026-12-03');
        // Not due yet.
        $this->task($this->opening, 'open', '2026-12-03', extra: ['due_at' => '2026-12-04 05:00:00', 'late_at' => '2026-12-04 06:00:00']);
        // Not open: never in these three.
        $this->task($this->opening, 'late', '2026-12-03');
        $this->task($this->opening, 'missed', '2026-12-03');
    }

    public function test_counts_split_open_tasks_into_overdue_due_open_and_upcoming_and_stamp_the_instant(): void
    {
        $this->openWorld();
        $this->tokenPermissions = ['review all tasks'];

        $json = $this->getApi('oversight/all?'.$this->period(['stores' => [self::STORE]]))->assertOk()->json();
        $this->assertSame('2026-12-04T03:00:00Z', $json['as_of']);

        $day = fn (string $date) => collect($json['by_store_day'])->firstWhere('date', $date);
        $dec2 = $day('2026-12-02');
        $dec3 = $day('2026-12-03');

        $this->assertSame([1, 0, 0, 1], [$dec2['overdue'], $dec2['due_open'], $dec2['upcoming'], $dec2['total']]);
        $this->assertSame([2, 2, 1, 7], [$dec3['overdue'], $dec3['due_open'], $dec3['upcoming'], $dec3['total']]);
        // Counts that were there before are untouched.
        $this->assertSame([0, 1, 1], [$dec3['on_time'], $dec3['late_done'], $dec3['missed']]);

        // The oldest late time among the overdue ones, null when nothing is overdue.
        $this->assertSame('2026-12-02T15:30:00Z', $dec2['oldest_overdue_at']);
        $this->assertSame('2026-12-03T15:30:00Z', $dec3['oldest_overdue_at']);
        $opening = collect($json['by_store_template'])->firstWhere('template_id', $this->opening->id);
        $this->assertSame([2, 2, 1, '2026-12-03T15:30:00Z'], [$opening['overdue'], $opening['due_open'], $opening['upcoming'], $opening['oldest_overdue_at']]);
        $scorecard = collect($json['by_store_template'])->firstWhere('template_name', 'Scorecard');
        $this->assertSame([1, '2026-12-02T15:30:00Z'], [$scorecard['overdue'], $scorecard['oldest_overdue_at']]);

        // by_template_day and by_user carry the three counts, but not the oldest time.
        foreach ([...$json['by_template_day'], ...$json['by_user']] as $row) {
            $this->assertArrayHasKey('overdue', $row);
            $this->assertArrayHasKey('due_open', $row);
            $this->assertArrayHasKey('upcoming', $row);
            $this->assertArrayNotHasKey('oldest_overdue_at', $row);
        }
        $this->assertSame([3, 2, 1], [
            array_sum(array_column($json['by_template_day'], 'overdue')),
            array_sum(array_column($json['by_template_day'], 'due_open')),
            array_sum(array_column($json['by_template_day'], 'upcoming')),
        ]);
    }

    public function test_a_day_with_nothing_overdue_has_a_null_oldest_overdue_at_and_the_overseer_route_has_the_same_shape(): void
    {
        $this->task($this->opening, 'open', '2026-12-03', extra: ['late_at' => '2026-12-04 04:00:00']);
        $this->task($this->opening, 'open', '2026-12-03', extra: ['late_at' => '2026-12-04 05:00:00']);
        $this->giveRole('Area Coach');

        $json = $this->getApi('oversight?'.$this->period(['stores' => [self::STORE]]))->assertOk()->json();

        $this->assertSame('2026-12-04T03:00:00Z', $json['as_of']);
        $this->assertSame([0, 2, 0, null], [$json['by_store_day'][0]['overdue'], $json['by_store_day'][0]['due_open'], $json['by_store_day'][0]['upcoming'], $json['by_store_day'][0]['oldest_overdue_at']]);
        $this->assertNull($json['by_store_template'][0]['oldest_overdue_at']);
    }

    public function test_by_user_overdue_counts_only_tasks_with_an_assignee(): void
    {
        $this->openWorld();
        $this->tokenPermissions = ['review all tasks'];

        $users = $this->getApi('oversight/all?'.$this->period(['stores' => [self::STORE]]))->assertOk()->json('by_user');

        // The two store-wide overdue tasks count against nobody; Sam's assigned one counts against Sam.
        $users = collect($users)->keyBy('user_id');
        $this->assertSame([1, 0, 0, 1], [$users[10]['overdue'], $users[10]['due_open'], $users[10]['upcoming'], $users[10]['total']]);
        $this->assertSame([0, 0, 0], [$users[9]['overdue'], $users[9]['due_open'], $users[9]['upcoming']]);
        $this->assertSame(1, array_sum(array_column($users->all(), 'overdue')));
    }

    public function test_the_overdue_and_due_open_outcomes_list_open_tasks(): void
    {
        $this->openWorld();
        $this->tokenPermissions = ['review all tasks'];
        $ask = fn (string $outcome) => collect($this->getApi('oversight/all/tasks?'.$this->period(['stores' => [self::STORE], 'outcome' => [$outcome]]))->assertOk()->json('data'));

        $overdue = $ask('overdue');
        $this->assertSame(3, $overdue->count());
        $this->assertSame(['open'], $overdue->pluck('status')->unique()->all());
        $this->assertEqualsCanonicalizing(['2026-12-02T15:30:00Z', '2026-12-03T15:30:00Z', '2026-12-04T03:00:00Z'], $overdue->pluck('late_at')->all());

        $dueOpen = $ask('due_open');
        $this->assertSame(2, $dueOpen->count());
        $this->assertEqualsCanonicalizing([null, '2026-12-04T03:00:01Z'], $dueOpen->pluck('late_at')->all());

        // Both together, and the open and upcoming ones are in neither.
        $both = collect($this->getApi('oversight/all/tasks?'.$this->period(['stores' => [self::STORE], 'outcome' => ['overdue', 'due_open']]))->json('data'));
        $this->assertSame(5, $both->count());
    }

    public function test_the_default_list_includes_overdue_tasks_but_not_due_or_upcoming_ones(): void
    {
        $this->openWorld();
        $this->tokenPermissions = ['review all tasks'];

        $data = collect($this->getApi('oversight/all/tasks?'.$this->period(['stores' => [self::STORE]]))->assertOk()->json('data'));

        // 3 overdue + the late one + the missed one; the due-now and upcoming open tasks are not there.
        $this->assertSame(5, $data->count());
        $this->assertSame(3, $data->where('status', 'open')->count());
        $this->assertTrue($data->where('status', 'open')->every(fn ($t) => $t['late_at'] !== null && $t['late_at'] <= '2026-12-04T03:00:00Z'));
    }

    public function test_the_default_order_is_overdue_oldest_first_then_late_missed_skipped_rejected_waiting_newest_day_first(): void
    {
        $this->tokenPermissions = ['review all tasks'];

        $this->task($this->opening, 'waiting', '2026-12-03');
        $this->task($this->opening, 'rejected', '2026-12-03');
        $this->task($this->opening, 'skipped', '2026-12-03');
        $this->task($this->opening, 'missed', '2026-12-02');
        $this->task($this->opening, 'missed', '2026-12-03');
        $this->task($this->opening, 'late', '2026-12-03');
        $this->task($this->opening, 'open', '2026-12-03', extra: ['late_at' => '2026-12-03 18:00:00'])->update(['note' => 'newer overdue']);
        $this->task($this->opening, 'open', '2026-12-01', extra: ['late_at' => '2026-12-01 18:00:00'])->update(['note' => 'oldest overdue']);
        $this->task($this->opening, 'open', '2026-12-02', extra: ['late_at' => '2026-12-02 18:00:00'])->update(['note' => 'middle overdue']);

        $data = $this->getApi('oversight/all/tasks?'.$this->period(['stores' => [self::STORE]]))->assertOk()->json('data');

        $this->assertSame(['oldest overdue', 'middle overdue', 'newer overdue'], array_column(array_slice($data, 0, 3), 'note'));
        $this->assertSame(
            ['done', 'missed', 'missed', 'skipped', 'rejected', 'waiting_approval'],
            array_column(array_slice($data, 3), 'status'),
        );
        // Inside missed: the newest day first.
        $this->assertSame(['2026-12-03', '2026-12-02'], array_column(array_slice($data, 4, 2), 'business_date'));
    }

    public function test_the_person_filter_finds_that_persons_overdue_tasks(): void
    {
        $this->openWorld();
        $this->tokenPermissions = ['review all tasks'];

        $data = $this->getApi('oversight/all/tasks?'.$this->period(['stores' => [self::STORE], 'user_id' => 10]))->assertOk()->json('data');

        $this->assertCount(1, $data);
        $this->assertSame(10, $data[0]['assigned_user_id']);
    }
}
