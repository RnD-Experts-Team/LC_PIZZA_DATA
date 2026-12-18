<?php

namespace Tests\Feature\PerfectDay;

use App\Models\Employee;
use App\Services\EventConsume\Handlers\EmployeeCreatedHandler;
use App\Services\EventConsume\Handlers\EmployeeUpdatedHandler;
use Illuminate\Foundation\Testing\TestCase;
use Tests\Concerns\MigratesPerfectDay;

class EmployeeBirthDateTest extends TestCase
{
    use MigratesPerfectDay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migratePerfectDay();
    }

    private function created(array $employee = []): array
    {
        return ['data' => ['employee' => array_merge([
            'id' => 41,
            'first_name' => 'Sam',
            'last_name' => 'Rivera',
            'stores' => [['store' => ['store_number' => '03795-00012'], 'effective_date' => '2026-01-01']],
            'status_histories' => [['status' => 'hired', 'effective_date' => '2026-01-01']],
            'obsession' => ['birth_date' => '1995-04-02T00:00:00.000000Z'],
        ], $employee)]];
    }

    private function updated(array $changed): array
    {
        return ['data' => [
            'employee_id' => 41,
            'changed_fields' => $changed,
            'employee' => ['status_histories' => [['status' => 'hired', 'effective_date' => '2026-01-01']]],
        ]];
    }

    public function test_created_stores_the_date_part_of_the_birth_date(): void
    {
        (new EmployeeCreatedHandler())->handle($this->created());

        $this->assertSame('1995-04-02', Employee::query()->find(41)->birth_date->toDateString());
    }

    public function test_created_without_obsession_leaves_it_null(): void
    {
        (new EmployeeCreatedHandler())->handle($this->created(['obsession' => null]));

        $this->assertNull(Employee::query()->find(41)->birth_date);
    }

    public function test_updated_applies_a_birth_date_delta_and_clears_it(): void
    {
        (new EmployeeCreatedHandler())->handle($this->created());

        (new EmployeeUpdatedHandler())->handle($this->updated(['obsession' => [
            'from' => ['birth_date' => '1995-04-02T00:00:00.000000Z'],
            'to' => ['birth_date' => '1996-05-03T00:00:00.000000Z'],
        ]]));

        $this->assertSame('1996-05-03', Employee::query()->find(41)->birth_date->toDateString());

        (new EmployeeUpdatedHandler())->handle($this->updated(['obsession' => ['from' => ['birth_date' => '1996-05-03'], 'to' => null]]));

        $this->assertNull(Employee::query()->find(41)->birth_date);
    }

    public function test_an_update_that_does_not_touch_obsession_keeps_the_birth_date(): void
    {
        (new EmployeeCreatedHandler())->handle($this->created());

        (new EmployeeUpdatedHandler())->handle($this->updated(['first_name' => ['from' => 'Sam', 'to' => 'Samuel']]));

        $employee = Employee::query()->find(41);
        $this->assertSame('Samuel', $employee->first_name);
        $this->assertSame('1995-04-02', $employee->birth_date->toDateString());
    }
}
