<?php

namespace Tests\Feature\PerfectDay;

use App\Models\DataOutboxEvent;
use App\Models\PerfectDay\TaskApproval;
use App\Models\PerfectDay\TaskInstance;
use App\Models\PerfectDay\TaskReportType;
use App\Models\PerfectDay\TaskStep;
use App\Models\PerfectDay\TaskTemplate;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MigratesPerfectDay;

/**
 * Base of the Perfect Day API tests. The suite runs on in-memory sqlite, so this
 * builds the few tables outside the Perfect Day migrations that the API touches
 * (users, and daily_store_summary on the aggregation connection) and fakes
 * pizzasys through the real auth middleware.
 *
 * Time is frozen at 2026-12-04 03:00 UTC, which is 2026-12-03 21:00 in Chicago:
 * the store-local date and the UTC date differ on purpose.
 */
abstract class ApiTestCase extends TestCase
{
    use FakesAuthServer, MigratesPerfectDay;

    protected const STORE = '03795-00012';

    protected const OTHER_STORE = '03795-00099';

    protected const TODAY = '2026-12-03';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-04 03:00:00');
        Storage::fake('public');
        Queue::fake();

        Schema::create('users', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('image_path')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        // Data's replicas the approvals and Task review read roles from, and where notifications are recorded.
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

        // The aggregation connection is MySQL in production; here it is a second in-memory sqlite.
        config(['database.connections.aggregation' => config('database.connections.sqlite')]);
        DB::purge('aggregation');
        Schema::connection('aggregation')->create('daily_store_summary', function (Blueprint $table) {
            $table->id();
            $table->string('franchise_store');
            $table->date('business_date');
            $table->decimal('cash_sales', 12, 2)->nullable();
            $table->decimal('over_short', 12, 2)->nullable();
        });

        $this->migratePerfectDay();
        $this->fakeAuthServer();

        Store::create(['id' => 1, 'store_number' => self::STORE, 'name' => 'Downtown', 'timezone' => 'America/Chicago', 'is_active' => true]);
    }

    protected function otherUser(): User
    {
        return User::query()->find(10) ?? User::query()->create(['id' => 10, 'name' => 'Sam Rowe', 'email' => 'sam@example.com']);
    }

    /** The user the next requests are made as. */
    protected function actAs(User $user): void
    {
        $this->authUser = $user;
    }

    /** A role held at a store, as the user_store_roles replica has it. Default: the caller, at the main store. */
    protected function giveRole(string $role, ?string $store = self::STORE, ?int $userId = null): void
    {
        static $id = 0;

        DB::table('user_store_roles')->insert([
            'id' => ++$id, 'user_id' => $userId ?? $this->authUser->id, 'store_id' => $store,
            'role_name' => $role, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param string|array<int, string>|null $approvalRoles who may OK a report of this type (any one of them) */
    protected function reportType(TaskTemplate $template, string $label, string|array|null $approvalRoles = null, bool $active = true): TaskReportType
    {
        $type = TaskReportType::query()->create([
            'template_id' => $template->id,
            'position' => TaskReportType::query()->where('template_id', $template->id)->count() + 1,
            'label' => $label,
            'is_active' => $active,
        ]);

        foreach (array_filter((array) $approvalRoles) as $role) {
            $type->approvalRoles()->create(['role_name' => $role]);
        }

        return $type;
    }

    /** An approval of the task (pending now unless the attributes say otherwise), waiting on any one of the roles. @param string|array<int, string> $roles */
    protected function approval(TaskInstance $task, string|array $roles, array $attributes = []): TaskApproval
    {
        $approval = TaskApproval::query()->create($attributes + ['instance_id' => $task->id, 'status' => TaskApproval::PENDING, 'requested_at' => now()]);

        foreach ((array) $roles as $role) {
            $approval->roles()->create(['role_name' => $role]);
        }

        return $approval;
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, DataOutboxEvent> */
    protected function outbox(): \Illuminate\Database\Eloquent\Collection
    {
        return DataOutboxEvent::query()->orderBy('id')->get();
    }

    protected function template(array $attributes = []): TaskTemplate
    {
        return TaskTemplate::factory()->create($attributes);
    }

    protected function step(TaskTemplate $template, array $attributes = []): TaskStep
    {
        return TaskStep::factory()->create(['template_id' => $template->id] + $attributes);
    }

    /** An open instance of the template, due 10 minutes from the frozen now, in the store's today. */
    protected function makeInstance(TaskTemplate $template, array $attributes = []): TaskInstance
    {
        return TaskInstance::factory()->create($attributes + [
            'template_id' => $template->id,
            'store_id' => self::STORE,
            'business_date' => self::TODAY,
            'appears_at' => now()->subHour(),
            'due_at' => now()->addMinutes(10),
        ]);
    }

    /**
     * A real (1x1 PNG) upload. UploadedFile::fake() carries a stream resource that
     * cannot be JSON-encoded into the body the auth middleware forwards to pizzasys.
     */
    protected function proofFile(string $name = 'proof.png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'proof');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    protected function getApi(string $uri): TestResponse
    {
        return $this->getJson('/api/engine/'.$uri, $this->headers());
    }

    /** A JSON request. */
    protected function sendApi(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->json($method, '/api/engine/'.$uri, $data, $this->headers());
    }

    /** A multipart request, the way the step and help uploads are sent. */
    protected function uploadApi(string $uri, array $data): TestResponse
    {
        return $this->post('/api/engine/'.$uri, $data, $this->headers());
    }
}
