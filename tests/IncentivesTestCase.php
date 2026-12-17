<?php

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

/**
 * Base for the incentives tests. Tests\TestCase's RefreshDatabase also runs
 * the migrations of the MySQL `operational` / `analytics` connections; this
 * one never touches MySQL: every connection is SQLite in memory and only the
 * tables the incentives module uses are migrated.
 */
abstract class IncentivesTestCase extends BaseTestCase
{
    private const MIGRATIONS = [
        '0001_01_01_000000_create_users_table.php',
        '2026_02_05_161729_alter_users_table.php',
        '2026_05_28_155637_add_image_path_to_users_table.php',
        '2026_02_18_200254_create_entered_keys_table.php',
        '2026_03_11_134718_create_user_store_roles_table.php',
        '2026_05_14_134816_create_data_outbox_events_table.php',
        '2026_05_21_000001_create_goal_metrics_table.php',
        '2026_05_21_000002_create_goals_table.php',
        '2026_12_14_000001_create_incentives_tables.php',
        '2026_12_17_000001_create_inc_pending_people_table.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => $sqlite,
            'database.connections.operational' => $sqlite,
            'database.connections.analytics' => $sqlite,
            'incentives.only_stores' => [],
            'incentives.score_source' => 'reports',
        ]);

        foreach (self::MIGRATIONS as $file) {
            $this->artisan('migrate', ['--path' => 'database/migrations/' . $file, '--database' => 'sqlite'])->assertSuccessful();
        }

        // entered_key_values in its final shape: its later ALTER migrations do not run on SQLite.
        Schema::create('entered_key_values', function (Blueprint $t) {
            $t->id();
            $t->foreignId('key_id')->constrained('entered_keys')->cascadeOnDelete();
            $t->string('store_id');
            $t->date('entry_date');
            $t->text('value_text')->nullable();
            $t->decimal('value_number', 15, 4)->nullable();
            $t->boolean('value_boolean')->nullable();
            $t->json('value_json')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->text('note')->nullable();
            $t->boolean('is_mistaken')->default(false);
            $t->timestamp('superseded_at')->nullable();
            $t->unsignedBigInteger('corrected_from_id')->nullable();
            $t->timestamps();
        });
        Schema::create('entered_key_value_attachments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('entered_key_value_id');
            $t->string('file_path');
            $t->string('disk')->default('public');
            $t->string('original_name')->nullable();
            $t->string('mime_type')->nullable();
            $t->unsignedBigInteger('size')->nullable();
            $t->timestamps();
        });
    }
}
