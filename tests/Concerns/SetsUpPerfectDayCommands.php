<?php

namespace Tests\Concerns;

use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\PerfectDay\TaskTemplateRole;
use App\Models\PerfectDay\TaskTrigger;
use App\Models\Store;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the Perfect Day command tests need on top of MigratesPerfectDay: the three
 * tables the commands read that the Perfect Day migrations do not create
 * (user_store_roles, data_outbox_events, and daily_store_summary on the
 * `aggregation` connection, here a second in-memory sqlite), plus small builders.
 */
trait SetsUpPerfectDayCommands
{
    use MigratesPerfectDay;

    protected function setUpPerfectDayCommands(): void
    {
        $this->migratePerfectDay();

        Schema::create('user_store_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('store_id')->nullable();
            $table->string('role_name');
            $table->boolean('active')->default(true);
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('data_outbox_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('subject', 190);
            $table->string('type', 190);
            $table->json('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        config(['database.connections.aggregation' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::purge('aggregation');

        Schema::connection('aggregation')->create('daily_store_summary', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->autoIncrement();
            $table->string('franchise_store', 20);
            $table->date('business_date');
            $table->decimal('cash_sales', 12, 2)->default(0);
            $table->decimal('over_short', 12, 2)->default(0);
            $table->timestamps();
        });

        config([
            'nats.dev_mode' => false,
            'services.operations.base_url' => 'https://operations.test',
            'services.operations.secret_key' => 'test-secret',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function store(string $number = '03795-00001', string $zone = 'America/Chicago', array $extra = []): Store
    {
        static $id = 0;

        return Store::query()->create($extra + [
            'id' => ++$id, 'store_number' => $number, 'name' => "Store {$number}", 'timezone' => $zone, 'is_active' => true,
        ]);
    }

    /** @param array<int, string> $roles */
    protected function template(array $attributes = [], array $roles = []): TaskTemplate
    {
        $template = TaskTemplate::factory()->create($attributes);

        foreach ($roles as $role) {
            TaskTemplateRole::query()->create(['template_id' => $template->id, 'role_name' => $role]);
        }

        return $template;
    }

    protected function trigger(TaskTemplate $template, string $type, array $attributes = [], ?string $store = null): TaskTrigger
    {
        return TaskTrigger::factory()->create($attributes + [
            'template_id' => $template->id,
            'store_id' => $store ?? '03795-00001',
            'type' => $type,
            'frequency_type' => $type === 'calendar' ? 'daily' : null,
        ]);
    }

    protected function instances(): \Illuminate\Database\Eloquent\Collection
    {
        return TaskInstance::query()->orderBy('business_date')->orderBy('due_at')->orderBy('id')->get();
    }

    protected function at(string $utc): string
    {
        return Carbon::parse($utc, 'UTC')->format('Y-m-d H:i:s');
    }
}
