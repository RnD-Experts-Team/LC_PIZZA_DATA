<?php

namespace Tests\Feature\PerfectDay;

use App\Models\PerfectDay\TaskReportType;

/** Overseer roles and report types on the template admin routes. */
class ApiTemplateOversightAdminTest extends ApiTestCase
{
    private function body(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Money owed',
            'category' => 'cash',
            'fill_mode' => 'store_once',
            'roles' => ['Store Manager'],
            'overseer_roles' => ['Area Coach', 'Upper MGMT', 'Area Coach'],
            'report_types' => [
                ['label' => 'By a customer', 'approval_roles' => []],
                ['label' => 'By an employee', 'approval_roles' => ['Store Manager', 'Upper MGMT'], 'is_active' => true],
            ],
        ];
    }

    public function test_overseer_roles_and_types_round_trip_with_the_array_order_as_the_position(): void
    {
        $created = $this->sendApi('POST', 'task-templates', $this->body())->assertCreated()->json();

        $this->assertSame(['Area Coach', 'Upper MGMT'], $created['overseer_roles']);
        $this->assertSame(['By a customer', 'By an employee'], array_column($created['report_types'], 'label'));
        $this->assertSame([1, 2], array_column($created['report_types'], 'position'));
        $this->assertSame([[], ['Store Manager', 'Upper MGMT']], array_column($created['report_types'], 'approval_roles'));
        $this->assertSame([true, true], array_column($created['report_types'], 'is_active'));
        $this->assertSame([0, 0], array_column($created['report_types'], 'used_count'));
        $this->assertSame(['id', 'label', 'approval_roles', 'is_active', 'position', 'used_count'], array_keys($created['report_types'][0]));

        $shown = $this->getApi('task-templates/'.$created['id'])->assertOk()->json();
        $this->assertSame($created['report_types'], $shown['report_types']);

        // Reorder, relabel, turn one off, add one, and change who oversees.
        [$customer, $employee] = $created['report_types'];
        $updated = $this->sendApi('PUT', 'task-templates/'.$created['id'], $this->body([
            'overseer_roles' => ['Area Coach'],
            'report_types' => [
                ['id' => $employee['id'], 'label' => 'By staff', 'approval_roles' => ['Area Coach', 'Store Manager'], 'is_active' => false],
                ['id' => $customer['id'], 'label' => 'By a customer', 'approval_roles' => [], 'is_active' => true],
                ['label' => 'Other'],
            ],
        ]))->assertOk()->json();

        $this->assertSame(['Area Coach'], $updated['overseer_roles']);
        $this->assertSame(['By staff', 'By a customer', 'Other'], array_column($updated['report_types'], 'label'));
        $this->assertSame([$employee['id'], $customer['id']], array_slice(array_column($updated['report_types'], 'id'), 0, 2));
        $this->assertSame([['Area Coach', 'Store Manager'], [], []], array_column($updated['report_types'], 'approval_roles'));
        $this->assertSame([false, true, true], array_column($updated['report_types'], 'is_active'));
        $this->assertSame([1, 2, 3], array_column($updated['report_types'], 'position'));
    }

    public function test_leaving_the_keys_out_changes_neither_and_empty_lists_clear_them(): void
    {
        $created = $this->sendApi('POST', 'task-templates', $this->body())->assertCreated()->json();

        $kept = $this->sendApi('PUT', 'task-templates/'.$created['id'], ['name' => 'Renamed', 'category' => 'cash', 'fill_mode' => 'store_once'])->assertOk()->json();
        $this->assertSame($created['overseer_roles'], $kept['overseer_roles']);
        $this->assertSame($created['report_types'], $kept['report_types']);

        $cleared = $this->sendApi('PUT', 'task-templates/'.$created['id'], ['name' => 'Renamed', 'category' => 'cash', 'fill_mode' => 'store_once', 'overseer_roles' => [], 'report_types' => []])->assertOk()->json();
        $this->assertSame([], $cleared['overseer_roles']);
        $this->assertSame([], $cleared['report_types']);
        $this->assertSame(0, TaskReportType::count());
    }

    public function test_a_type_needs_a_label_and_labels_are_not_repeated(): void
    {
        $this->sendApi('POST', 'task-templates', $this->body(['report_types' => [['label' => '']]]))->assertStatus(422)->assertJsonValidationErrors('report_types.0.label');
        $this->sendApi('POST', 'task-templates', $this->body(['report_types' => [['label' => 'Same'], ['label' => 'same']]]))->assertStatus(422);
    }

    public function test_a_type_of_another_template_cannot_be_edited_through_this_one(): void
    {
        $a = $this->sendApi('POST', 'task-templates', $this->body())->json();
        $b = $this->sendApi('POST', 'task-templates', $this->body(['name' => 'Other']))->json();

        $this->sendApi('PUT', 'task-templates/'.$a['id'], $this->body(['report_types' => [['id' => $b['report_types'][0]['id'], 'label' => 'Stolen']]]))
            ->assertStatus(422)->assertJsonValidationErrors('report_types.0.id');
    }

    public function test_used_count_is_read_only_and_a_used_type_cannot_be_removed(): void
    {
        $created = $this->sendApi('POST', 'task-templates', $this->body())->json();
        [$customer, $employee] = $created['report_types'];
        $template = \App\Models\PerfectDay\TaskTemplate::findOrFail($created['id']);
        $this->makeInstance($template, ['report_type_id' => $employee['id'], 'occurrence_key' => 'a']);
        $this->makeInstance($template, ['report_type_id' => $employee['id'], 'occurrence_key' => 'b']);

        $shown = $this->getApi('task-templates/'.$created['id'])->json('report_types');
        $this->assertSame([0, 2], array_column($shown, 'used_count'));

        // Sending a used_count changes nothing.
        $this->sendApi('PUT', 'task-templates/'.$created['id'], $this->body(['report_types' => [
            ['id' => $customer['id'], 'label' => 'By a customer', 'used_count' => 99],
            ['id' => $employee['id'], 'label' => 'By an employee', 'used_count' => 0],
        ]]))->assertOk();

        // The unused one can go; the used one cannot, and nothing is saved.
        $this->sendApi('PUT', 'task-templates/'.$created['id'], $this->body(['report_types' => [
            ['id' => $customer['id'], 'label' => 'Renamed'],
        ]]))->assertStatus(422)->assertJsonValidationErrors('report_types')->assertJsonPath('errors.report_types.0', 'Used by 2 reports. Turn it off instead.');
        $this->assertSame('By an employee', TaskReportType::findOrFail($employee['id'])->label);
        $this->assertSame('By a customer', TaskReportType::findOrFail($customer['id'])->label);

        $this->sendApi('PUT', 'task-templates/'.$created['id'], $this->body(['report_types' => [
            ['id' => $employee['id'], 'label' => 'By an employee', 'is_active' => false],
        ]]))->assertOk()->assertJsonPath('report_types.0.is_active', false)->assertJsonCount(1, 'report_types');
    }
}
