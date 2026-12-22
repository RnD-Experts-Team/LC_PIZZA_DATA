<?php

namespace App\Services\EventConsume;

use Exception;

class EventRouter
{
    private array $map;
    public function __construct()
    {
        $devMode = (bool) config('nats.dev_mode');

        $authPrefix = $devMode
            ? 'auth.testing.v1'
            : 'auth.v1';

        $hiringPrefix = $devMode
            ? 'hiring.testing.v1'
            : 'hiring.v1';

        $toolboxPrefix = $devMode
            ? 'toolbox.testing.v1'
            : 'toolbox.v1';

        $this->map = [
            // USERS
            "{$authPrefix}.user.created" => \App\Services\EventConsume\Handlers\UserCreatedHandler::class,
            "{$authPrefix}.user.updated" => \App\Services\EventConsume\Handlers\UserUpdatedHandler::class,
            "{$authPrefix}.user.deleted" => \App\Services\EventConsume\Handlers\UserDeletedHandler::class,

            // STORES => replica of pizzasys stores (hours, timezone)
            "{$authPrefix}.store.created" => \App\Services\EventConsume\Handlers\StoreCreatedHandler::class,
            "{$authPrefix}.store.updated" => \App\Services\EventConsume\Handlers\StoreUpdatedHandler::class,

            // ASSIGNMENTS => replicate qa_auditor into user_store_roles
            "{$authPrefix}.assignment.user_role_store.assigned" => \App\Services\EventConsume\Handlers\UserStoreRoleAssignedHandler::class,
            "{$authPrefix}.assignment.user_role_store.removed" => \App\Services\EventConsume\Handlers\UserStoreRoleRemovedHandler::class,
            "{$authPrefix}.assignment.user_role_store.toggled" => \App\Services\EventConsume\Handlers\UserStoreRoleToggledHandler::class,
            "{$authPrefix}.assignment.user_role_store.bulk_assigned" => \App\Services\EventConsume\Handlers\UserStoreRoleBulkAssignedHandler::class,

            // HIRING
            "{$hiringPrefix}.employee.created" => \App\Services\EventConsume\Handlers\EmployeeCreatedHandler::class,
            "{$hiringPrefix}.employee.updated" => \App\Services\EventConsume\Handlers\EmployeeUpdatedHandler::class,

            // INCENTIVES (from the Toolbox)
            "{$toolboxPrefix}.incentive.dispute.submitted" => \App\Services\EventConsume\Handlers\IncentiveDisputeSubmittedHandler::class,
            "{$toolboxPrefix}.incentive.dispute.attachment_added" => \App\Services\EventConsume\Handlers\IncentiveDisputeAttachmentAddedHandler::class,
            "{$toolboxPrefix}.incentive.coverage.recorded" => \App\Services\EventConsume\Handlers\IncentiveCoverageRecordedHandler::class,
            "{$toolboxPrefix}.incentive.coverage.deleted" => \App\Services\EventConsume\Handlers\IncentiveCoverageDeletedHandler::class,
        ];
    }

    public function resolve(string $subject): string
    {
        if (!isset($this->map[$subject])) {
            throw new Exception("No handler for subject '{$subject}'");
        }

        return $this->map[$subject];
    }
}
