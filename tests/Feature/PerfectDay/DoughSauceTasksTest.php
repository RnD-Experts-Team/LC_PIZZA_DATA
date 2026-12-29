<?php

namespace Tests\Feature\PerfectDay;

use App\Services\DoughSauce\DoughSaucePlanService;
use Carbon\Carbon;
use Database\Seeders\PerfectDayCatalogSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MigratesPerfectDay;

/** Where the expected amounts come from, and the owner's edits on a database that already has the tasks. */
class DoughSauceTasksTest extends TestCase
{
    use MigratesPerfectDay;

    private const STORE = '03795-00001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->migratePerfectDay();
    }

    public function test_the_expected_amount_is_the_average_of_the_last_four_same_weekdays(): void
    {
        config(['database.connections.aggregation' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('aggregation');
        Schema::connection('aggregation')->create('daily_item_summary', function (Blueprint $table) {
            $table->string('franchise_store');
            $table->date('business_date');
            $table->string('item_id');
            $table->string('menu_item_name');
            $table->string('menu_item_account');
            $table->integer('quantity_sold')->default(0);
            $table->integer('refunded_quantity')->default(0);
        });
        foreach (['01_create_dough_sauce_ingredients', '02_create_dough_sauce_menu_items', '03_create_dough_sauce_recipes'] as $file) {
            $this->artisan('migrate', ['--path' => database_path("migrations/2026_10_01_0000{$file}_table.php"), '--realpath' => true, '--force' => true]);
        }
        foreach ([['dough_18oz', 1], ['dough_10oz', 12], ['sauce', 80]] as $i => [$key, $divisor]) {
            DB::table('dough_sauce_ingredients')->insert(['key' => $key, 'name' => $key, 'unit' => 'x', 'divisor' => $divisor, 'sort_order' => $i, 'active' => true]);
        }
        $recipe = function (string $item, array $quantities) {
            $id = DB::table('dough_sauce_menu_items')->insertGetId(['item_id' => $item, 'menu_item_name' => $item, 'menu_item_account' => 'Pizza']);
            foreach ($quantities as $key => $qty) {
                DB::table('dough_sauce_recipes')->insert(['dough_sauce_menu_item_id' => $id, 'dough_sauce_ingredient_id' => DB::table('dough_sauce_ingredients')->where('key', $key)->value('id'), 'qty' => $qty, 'effective_from' => '2026-01-01']);
            }
        };
        $recipe('pizza', ['dough_18oz' => 1, 'sauce' => 1]);
        $recipe('bread', ['dough_10oz' => 1]);

        $sold = fn (string $date, string $item, int $quantity, int $refunded = 0) => DB::connection('aggregation')->table('daily_item_summary')->insert(['franchise_store' => self::STORE, 'business_date' => $date, 'item_id' => $item, 'menu_item_name' => $item, 'menu_item_account' => 'Pizza', 'quantity_sold' => $quantity, 'refunded_quantity' => $refunded]);
        // Tuesday 2026-12-29: the four Tuesdays before it, one of them without sales.
        $sold('2026-12-22', 'pizza', 210, 10);
        $sold('2026-12-15', 'pizza', 300);
        $sold('2026-12-01', 'pizza', 401);
        $sold('2026-12-22', 'bread', 90);
        // Not read: the day itself, another weekday, five weeks back.
        $sold('2026-12-29', 'pizza', 9999);
        $sold('2026-12-28', 'pizza', 9999);
        $sold('2026-11-24', 'pizza', 9999);

        $service = new DoughSaucePlanService();

        // 901 / 3 = 300.3 balls; the 10 oz in single balls; 300.3 / 80 = 3.75 containers, to the nearest half.
        $this->assertEquals(['dough_18oz' => 300.0, 'dough_10oz' => 90.0, 'sauce' => 4.0], $service->projectedUsage(self::STORE, Carbon::parse('2026-12-29')));
        // No sales at all: missing, not 0.
        $this->assertSame(['dough_18oz' => null, 'dough_10oz' => null, 'sauce' => null], $service->projectedUsage('03795-00002', Carbon::parse('2026-12-29')));
    }

    private function templateId(string $slug): int
    {
        return (int) DB::table('task_templates')->where('slug', $slug)->value('id');
    }

    private function savedResult(string $template, int $step, ?string $note = null): int
    {
        $instance = DB::table('task_instances')->where('template_id', $this->templateId($template))->value('id') ?? DB::table('task_instances')->insertGetId([
            'template_id' => $this->templateId($template), 'store_id' => self::STORE, 'occurrence_key' => 'x', 'assignee_key' => 0, 'business_date' => '2026-12-28',
            'source_type' => 'calendar', 'appears_at' => '2026-12-28 10:00:00', 'due_at' => '2026-12-28 20:00:00', 'status' => 'done', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('task_step_results')->insertGetId(['instance_id' => $instance, 'step_id' => $step, 'user_id' => 1, 'note' => $note, 'is_mistaken' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_migration_gives_the_existing_tasks_the_same_steps_as_the_seeder_and_keeps_old_answers(): void
    {
        $this->seed(PerfectDayCatalogSeeder::class);
        $columns = ['position', 'slug', 'title', 'tip', 'answer_type', 'proof_type', 'proof_required', 'item_value_label', 'item_second_label'];
        $slugs = ['ds-daily-checklist', 'dough-and-sauce-counts', 'ds-pressed-dough-noon'];
        $state = fn () => [
            DB::table('task_templates')->whereIn('slug', $slugs)->orderBy('slug')->get(['name', 'description', 'tip'])->toArray(),
            DB::table('task_steps')->whereIn('template_id', array_map($this->templateId(...), $slugs))->orderBy('template_id')->orderBy('position')->get($columns)->toArray(),
        ];
        $wanted = $state();

        // As testing has them.
        $list = $this->templateId('ds-daily-checklist');
        $counts = $this->templateId('dough-and-sauce-counts');
        DB::table('task_templates')->where('id', $list)->update(['name' => 'Dough and sauce checklist']);
        DB::table('task_templates')->where('slug', 'ds-pressed-dough-noon')->update(['description' => 'At least 85% of the projected pressed dough must be ready before 12:00.', 'tip' => 'old']);
        DB::table('task_steps')->where('template_id', $counts)->where('slug', 'picture')->delete();
        DB::table('task_steps')->where('template_id', $counts)->update(['proof_type' => 'photo', 'proof_required' => true]);
        DB::table('task_steps')->where('template_id', $list)->where('position', '>=', 3)->increment('position');
        $exceptions = DB::table('task_steps')->insertGetId(['template_id' => $list, 'position' => 3, 'slug' => 'sticker_exceptions', 'title' => 'Sticker exceptions', 'answer_type' => 'item_list', 'item_source' => 'free', 'proof_type' => 'none']);
        $onHand = DB::table('task_steps')->where('slug', 'dough_sauce_on_hand')->value('id');
        $stickers = DB::table('task_steps')->where('slug', 'stickers_correct')->value('id');
        DB::table('task_steps')->where('id', $onHand)->update(['tip' => 'old', 'item_value_label' => 'On hand (usable)', 'item_second_label' => 'Prep needed']);
        DB::table('task_steps')->where('id', $stickers)->update(['tip' => 'old']);

        $row = DB::table('task_result_items')->insertGetId(['result_id' => $this->savedResult('ds-daily-checklist', $onHand), 'ref_key' => 'sauce', 'label' => 'Sauce', 'value' => 2, 'second_value' => 1.5, 'note' => 'late', 'flagged' => true]);
        $answer = $this->savedResult('ds-daily-checklist', $stickers, 'one missing');
        DB::table('task_result_items')->insert(['result_id' => $this->savedResult('ds-daily-checklist', $exceptions), 'label' => 'Ham', 'note' => 'no date', 'flagged' => true]);

        $migration = require database_path('migrations/2026_12_03_100039_apply_dough_and_sauce_edits.php');
        $migration->up();
        $migration->up(); // a second run changes nothing

        $this->assertEquals($wanted, $state());
        $kept = DB::table('task_result_items')->find($row);
        $this->assertSame([null, 'late. Prep needed: 1.5'], [$kept->second_value, $kept->note]);
        $this->assertSame('one missing. Sticker exceptions: Ham (no date)', DB::table('task_step_results')->where('id', $answer)->value('note'));
    }
}
