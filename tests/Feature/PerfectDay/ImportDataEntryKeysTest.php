<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskProof;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskStepResult;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\Store;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MigratesPerfectDay;

class ImportDataEntryKeysTest extends TestCase
{
    use MigratesPerfectDay;

    private const A = '03795-00001';

    private const B = '03795-00002';

    protected function setUp(): void
    {
        parent::setUp();

        $this->migratePerfectDay();
        $this->createLegacyTables();

        Store::query()->create(['id' => 1, 'store_number' => self::A, 'name' => 'A', 'is_active' => true]);
        Store::query()->create(['id' => 2, 'store_number' => self::B, 'name' => 'B', 'timezone' => 'America/Chicago', 'is_active' => true]);

        $this->seed(PerfectDayCatalogSeeder::class);
    }

    /** The old key tables, as they are after all their migrations (minus foreign keys). */
    private function createLegacyTables(): void
    {
        Schema::create('key_store_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('key_id');
            $table->string('store_id');
            $table->string('fill_mode')->default('role_each');
            $table->text('role_names')->nullable();
            $table->string('frequency_type');
            $table->unsignedInteger('interval')->default(1);
            $table->text('week_days')->nullable();
            $table->unsignedTinyInteger('month_day')->nullable();
            $table->integer('week_of_month')->nullable();
            $table->unsignedTinyInteger('week_day')->nullable();
            $table->unsignedTinyInteger('year_month')->nullable();
            $table->time('due_time')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->date('starts_at');
            $table->date('ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('entered_key_values', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('key_id');
            $table->string('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->date('entry_date');
            $table->text('value_text')->nullable();
            $table->decimal('value_number', 15, 4)->nullable();
            $table->boolean('value_boolean')->nullable();
            $table->text('value_json')->nullable();
            $table->text('note')->nullable();
            $table->boolean('is_mistaken')->default(false);
            $table->timestamp('superseded_at')->nullable();
            $table->unsignedBigInteger('corrected_from_id')->nullable();
            $table->timestamps();
        });

        Schema::create('entered_key_value_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('entered_key_value_id');
            $table->string('file_path');
            $table->string('disk')->default('public');
            $table->string('original_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamps();
        });
    }

    private function rule(int $key, string $store, string $frequency, array $o = []): void
    {
        $weekDays = $o['week_days'] ?? null;

        DB::table('key_store_rules')->insert(array_merge([
            'key_id' => $key,
            'store_id' => $store,
            'fill_mode' => 'role_each',
            'role_names' => '["Store Manager"]',
            'frequency_type' => $frequency,
            'interval' => 1,
            'starts_at' => '2026-05-01',
            'created_at' => '2026-05-01 10:00:00',
            'updated_at' => '2026-05-01 10:00:00',
        ], $o, ['week_days' => $weekDays === null ? null : json_encode($weekDays)]));
    }

    private function value(int $key, string $store, string $date, ?int $user, array $o = []): int
    {
        return DB::table('entered_key_values')->insertGetId(array_merge([
            'key_id' => $key,
            'store_id' => $store,
            'user_id' => $user,
            'entry_date' => $date,
            'is_mistaken' => false,
            'created_at' => "{$date} 21:15:00",
            'updated_at' => "{$date} 21:15:00",
        ], $o));
    }

    private function attachment(int $valueId, string $path, string $mime): void
    {
        DB::table('entered_key_value_attachments')->insert([
            'entered_key_value_id' => $valueId,
            'file_path' => $path,
            'disk' => 'public',
            'original_name' => basename($path),
            'mime_type' => $mime,
            'size' => 2048,
            'created_at' => '2026-11-30 21:15:00',
            'updated_at' => '2026-11-30 21:15:00',
        ]);
    }

    private function runImport(): void
    {
        $this->assertSame(0, Artisan::call('tasks:import-keys'));
        $this->assertSame('', Artisan::output());
    }

    private function template(string $slug): TaskTemplate
    {
        return TaskTemplate::query()->where('slug', $slug)->firstOrFail();
    }

    private function step(string $template, string $slug): TaskStep
    {
        return TaskStep::query()->where('template_id', $this->template($template)->id)->where('slug', $slug)->firstOrFail();
    }

    /** @return \Illuminate\Support\Collection<int, TaskTrigger> */
    private function triggers(string $template, string $store, string $type = 'calendar')
    {
        return TaskTrigger::query()
            ->with('weekDays')
            ->where('template_id', $this->template($template)->id)
            ->where('store_id', $store)
            ->where('type', $type)
            ->get();
    }

    private function taskInstance(string $template, string $store, string $date, int $assignee): TaskInstance
    {
        return TaskInstance::query()
            ->where('template_id', $this->template($template)->id)
            ->where('store_id', $store)
            ->where('occurrence_key', "cal:{$date}")
            ->where('assignee_key', $assignee)
            ->firstOrFail();
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return [
            'triggers' => TaskTrigger::query()->count(),
            'instances' => TaskInstance::query()->count(),
            'results' => TaskStepResult::query()->count(),
            'files' => TaskProof::query()->count(),
        ];
    }

    public function test_it_copies_the_schedules_and_merges_identical_ones(): void
    {
        // Daily inventory (17) schedules the A14 "Inventory count"; waste (19) and transfers (20) belonged to the
        // retired "Daily inventory" task and are not copied.
        $this->rule(17, self::A, 'daily');
        $this->rule(19, self::A, 'daily', ['starts_at' => '2026-05-10']);
        $this->rule(20, self::A, 'daily');
        // Weekly inventory on Monday.
        $this->rule(18, self::A, 'weekly', ['week_days' => [1], 'week_day' => 1]);
        // Keys 13 and 14 were folded into the weekly scheduling tasks, which keep the catalog's schedule.
        $this->rule(13, self::A, 'weekly', ['week_days' => [3], 'week_day' => 3]);
        $this->rule(14, self::A, 'weekly', ['week_days' => [4, 5]]);
        // Labor: the deadline of key 28 survives the merge, the ended rule of key 23 is not copied.
        $this->rule(25, self::A, 'daily');
        $this->rule(26, self::A, 'daily');
        $this->rule(28, self::A, 'daily', ['due_time' => '13:30:00']);
        $this->rule(23, self::A, 'daily', ['ends_at' => '2026-07-07']);
        // Order days differ per store.
        $this->rule(21, self::A, 'weekly', ['week_days' => [2, 3]]);
        $this->rule(21, self::B, 'weekly', ['week_days' => [4], 'week_day' => 4]);
        // Dropped / not migrated keys.
        $this->rule(12, self::A, 'daily');
        $this->rule(24, self::A, 'daily', ['due_time' => '07:04:00']);

        $this->runImport();

        // The daily (17) and the weekly Monday (18) inventory both schedule "Inventory count".
        $counts = $this->triggers('pi-inventory-count', self::A);
        $this->assertCount(2, $counts);
        $daily = $counts->where('frequency_type', 'daily')->values();
        $this->assertSame(['daily', 1, '2026-05-01', null, 'store', 'any', 'calendar'], [
            $daily[0]->frequency_type, $daily[0]->interval, $daily[0]->starts_at->toDateString(), $daily[0]->ends_at,
            $daily[0]->due_zone, $daily[0]->busy_days, $daily[0]->type,
        ]);
        $weekly = $counts->firstWhere('frequency_type', 'weekly');
        $this->assertSame([1], $weekly->week_days);
        $this->assertSame(1, $weekly->week_day);

        // Retired templates get no schedule.
        // Blue Line keeps each store's own order days.
        $this->assertSame([[2, 3]], $this->triggers('blueline-order', self::A)->map->week_days->all());
        $this->assertSame([[4]], $this->triggers('blueline-order', self::B)->map->week_days->all());

        foreach (['inventory-daily', 'inventory-weekly'] as $retired) {
            $this->assertCount(0, $this->triggers($retired, self::A), $retired);
        }

        $this->assertCount(1, $this->triggers('schedule-wednesday-prepare', self::A));

        $this->assertSame([[4]], $this->triggers('schedule-thursday-first-draft', self::A)->map->week_days->all());

        $labor = $this->triggers('labor-and-hours', self::A)->sole();
        $this->assertSame('13:30:00', $labor->due_time);
        $this->assertSame(60, $labor->late_after_minutes);
        $this->assertNull($labor->ends_at);

        // No deadline on the old rule: due in the evening, late at the end of the day.
        $this->assertSame(['21:00:00', 179], [$daily[0]->due_time, $daily[0]->late_after_minutes]);

        // Nothing for the dropped keys, and nothing for stores without rules.
        $this->assertSame(0, $this->triggers('pi-inventory-count', self::B)->count());
        $this->assertSame(0, TaskTrigger::query()->where('due_time', '07:04:00')->count());
    }

    public function test_it_copies_values_of_every_type_with_attachments(): void
    {
        $bool = $this->value(9, self::A, '2026-11-30', 5, ['value_boolean' => true, 'note' => 'ok', 'updated_at' => '2026-11-30 22:00:00']);
        $this->attachment($bool, 'entered-key-values/03795-00001/2026-11-30/a.jpg', 'image/jpeg');
        $this->attachment($bool, 'entered-key-values/03795-00001/2026-11-30/b.pdf', 'application/pdf');
        // Same store, date and user, other key of the same template: same instance.
        $this->value(27, self::A, '2026-11-30', 5, ['value_number' => 3]);
        $this->value(28, self::A, '2026-11-30', 5, ['value_number' => 1234.5]);
        $this->value(29, self::A, '2026-11-30', 6, ['value_text' => 'Quiet shift']);
        // A manager of the same template but another user gets their own instance; Chicago store.
        $this->value(22, self::B, '2026-11-30', 7, ['value_boolean' => false]);
        // Dropped / not migrated.
        $this->value(12, self::A, '2026-11-30', 5, ['value_boolean' => true]);
        $this->value(24, self::A, '2026-11-30', 5, ['value_text' => 'test']);
        // No user on the old row.
        $this->value(32, self::A, '2026-11-29', null, ['value_boolean' => true]);

        $this->runImport();

        $this->assertSame(5, TaskInstance::query()->count());
        $this->assertSame(6, TaskStepResult::query()->count());
        $this->assertSame(2, TaskProof::query()->count());

        $owed = $this->taskInstance('money-owed-turned-off', self::A, '2026-11-30', 5);
        $this->assertSame('done', $owed->status);
        $this->assertSame('2026-11-30', $owed->business_date->toDateString());
        $this->assertSame('calendar', $owed->source_type);
        $this->assertNull($owed->trigger_id);
        $this->assertSame(5, $owed->completed_by_user_id);
        $this->assertSame('2026-11-30 22:00:00', $owed->completed_at->toDateTimeString());
        // End of the store-local day (New York) in UTC.
        $this->assertSame('2026-11-30 05:00:00', $owed->appears_at->toDateTimeString());
        $this->assertSame('2026-12-01 04:59:59', $owed->due_at->toDateTimeString());
        $this->assertSame(2, $owed->results()->count());

        $boolResult = $owed->results()->where('step_id', $this->step('money-owed-turned-off', 'money_owed_ticket_submitted')->id)->sole();
        $this->assertTrue($boolResult->value_boolean);
        $this->assertNull($boolResult->value_number);
        $this->assertSame('ok', $boolResult->note);
        $this->assertSame(5, $boolResult->user_id);
        $this->assertFalse($boolResult->is_mistaken);
        $this->assertSame('2026-11-30 21:15:00', $boolResult->created_at->toDateTimeString());

        $number = $owed->results()->where('step_id', $this->step('money-owed-turned-off', 'items_turned_off')->id)->sole();
        $this->assertSame('3.0000', $number->value_number);

        $labor = $this->taskInstance('labor-and-hours', self::A, '2026-11-30', 5)->results->sole();
        $this->assertSame('1234.5000', $labor->value_number);

        $text = $this->taskInstance('shift-notes', self::A, '2026-11-30', 6)->results->sole();
        $this->assertSame('Quiet shift', $text->value_text);

        // Old attachments are files on the note, not proof.
        $this->assertCount(0, $boolResult->proofs);
        $attachments = $boolResult->attachments->keyBy('mime_type');
        $this->assertCount(2, $attachments);
        $this->assertSame('attachment', $attachments['image/jpeg']->kind);
        $this->assertSame('attachment', $attachments['application/pdf']->kind);
        $this->assertSame('public', $attachments['image/jpeg']->disk);
        $this->assertSame('entered-key-values/03795-00001/2026-11-30/a.jpg', $attachments['image/jpeg']->file_path);
        $this->assertSame('a.jpg', $attachments['image/jpeg']->original_name);
        $this->assertSame(2048, $attachments['image/jpeg']->size);

        // Chicago store: end of the local day is 06:00 UTC the next day (CST).
        $pepsi = $this->taskInstance('pepsi-order', self::B, '2026-11-30', 7);
        $this->assertSame('2026-12-01 05:59:59', $pepsi->due_at->toDateTimeString());
        $this->assertFalse($pepsi->results->sole()->value_boolean);

        $noUser = $this->taskInstance('weather-check', self::A, '2026-11-29', 0);
        $this->assertSame(0, $noUser->results->sole()->user_id);

        // Attendance (12) and the test key (24) are not migrated.
        $this->assertSame(0, TaskInstance::query()->where('store_id', self::A)->where('business_date', '2026-11-30')
            ->whereNotIn('template_id', TaskTemplate::query()->whereIn('slug', ['money-owed-turned-off', 'labor-and-hours', 'shift-notes'])->pluck('id'))->count());
    }

    public function test_it_keeps_a_mistaken_chain_linked(): void
    {
        $first = $this->value(17, self::A, '2026-11-30', 5, [
            'value_boolean' => false,
            'is_mistaken' => true,
            'superseded_at' => '2026-11-30 22:30:00',
            'created_at' => '2026-11-30 21:00:00',
            'updated_at' => '2026-11-30 22:30:00',
        ]);
        $this->attachment($first, 'entered-key-values/03795-00001/2026-11-30/old.jpg', 'image/jpeg');

        $second = $this->value(17, self::A, '2026-11-30', 5, [
            'value_boolean' => false,
            'is_mistaken' => true,
            'superseded_at' => '2026-11-30 23:00:00',
            'corrected_from_id' => $first,
            'created_at' => '2026-11-30 22:30:00',
            'updated_at' => '2026-11-30 23:00:00',
        ]);

        $third = $this->value(17, self::A, '2026-11-30', 5, [
            'value_boolean' => true,
            'corrected_from_id' => $second,
            'created_at' => '2026-11-30 23:00:00',
            'updated_at' => '2026-11-30 23:00:00',
        ]);
        $this->attachment($third, 'entered-key-values/03795-00001/2026-11-30/old.jpg', 'image/jpeg');

        $this->runImport();

        $instance = $this->taskInstance('inventory-daily', self::A, '2026-11-30', 5);
        $this->assertSame('2026-11-30 23:00:00', $instance->completed_at->toDateTimeString());

        $step = $this->step('inventory-daily', 'inventory_posted');
        $results = TaskStepResult::query()->where('instance_id', $instance->id)->where('step_id', $step->id)->orderBy('id')->get();
        $this->assertCount(3, $results);

        [$r1, $r2, $r3] = $results;

        $this->assertTrue($r1->is_mistaken);
        $this->assertNull($r1->corrected_from_id);
        $this->assertSame('2026-11-30 22:30:00', $r1->superseded_at->toDateTimeString());

        $this->assertTrue($r2->is_mistaken);
        $this->assertSame($r1->id, $r2->corrected_from_id);

        $this->assertFalse($r3->is_mistaken);
        $this->assertTrue($r3->value_boolean);
        $this->assertSame($r2->id, $r3->corrected_from_id);

        $this->assertSame([$r3->id], TaskStepResult::query()->current()->where('instance_id', $instance->id)->pluck('id')->all());
        $this->assertSame([$r2->id, $r1->id], $r3->mistakenVersions()->pluck('id')->all());

        // The same file on two versions is one attachment per version, and never a proof.
        $this->assertSame(1, $r1->attachments()->count());
        $this->assertSame(0, $r2->attachments()->count());
        $this->assertSame(1, $r3->attachments()->count());
        $this->assertSame(0, $r1->proofs()->count() + $r3->proofs()->count());
    }

    public function test_a_second_run_creates_nothing_new(): void
    {
        $this->rule(17, self::A, 'daily');
        $this->rule(14, self::A, 'weekly', ['week_days' => [4, 5]]);
        $this->rule(28, self::B, 'daily', ['due_time' => '13:30:00']);

        $first = $this->value(17, self::A, '2026-11-30', 5, ['value_boolean' => false, 'is_mistaken' => true, 'superseded_at' => '2026-11-30 22:00:00', 'created_at' => '2026-11-30 21:00:00']);
        $second = $this->value(17, self::A, '2026-11-30', 5, ['value_boolean' => true, 'corrected_from_id' => $first, 'created_at' => '2026-11-30 22:00:00']);
        $this->attachment($second, 'entered-key-values/03795-00001/2026-11-30/x.png', 'image/png');
        $this->value(9, self::A, '2026-11-30', 5, ['value_boolean' => true]);
        $this->value(28, self::B, '2026-11-30', 7, ['value_number' => 10.5]);

        $this->runImport();
        $once = $this->counts();

        $this->assertSame(3, $once['instances']);
        $this->assertSame(4, $once['results']);
        $this->assertSame(1, $once['files']);

        $this->runImport();

        $this->assertSame($once, $this->counts());

        $results = TaskStepResult::query()->orderBy('id')->get();
        $this->assertSame(1, $results->whereNotNull('corrected_from_id')->count());
    }

    public function test_a_value_for_an_existing_open_instance_leaves_it_open(): void
    {
        $this->value(9, self::A, '2026-11-30', 5, ['value_boolean' => true]);

        $open = TaskInstance::factory()->create([
            'template_id' => $this->template('money-owed-turned-off')->id,
            'store_id' => self::A,
            'business_date' => '2026-11-30',
            'occurrence_key' => 'cal:2026-11-30',
            'assignee_key' => 5,
        ]);

        $this->runImport();

        $this->assertSame(1, TaskInstance::query()->count());
        $this->assertSame('open', $open->fresh()->status);
        $this->assertSame(1, $open->results()->count());
    }

    public function test_it_fails_loudly_when_the_catalog_is_missing(): void
    {
        TaskStep::query()->delete();
        TaskTemplate::query()->forceDelete();

        $this->expectException(\RuntimeException::class);

        Artisan::call('tasks:import-keys');
    }
}
