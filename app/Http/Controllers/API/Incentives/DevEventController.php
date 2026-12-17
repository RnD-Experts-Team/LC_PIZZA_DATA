<?php

namespace App\Http\Controllers\API\Incentives;

use App\Http\Controllers\Controller;
use App\Services\EventConsume\Handlers\IncentiveCoverageDeletedHandler;
use App\Services\EventConsume\Handlers\IncentiveCoverageRecordedHandler;
use App\Services\EventConsume\Handlers\IncentiveDisputeSubmittedHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * LOCAL TESTING ONLY (INCENTIVES_DEV_TOOLS=true, never in production): runs a
 * Toolbox event through the same handler NATS would, so the test page can
 * pass a coverage or dispute from the Toolbox to Data without NATS.
 */
class DevEventController extends Controller
{
    private const HANDLERS = [
        'coverage.recorded' => IncentiveCoverageRecordedHandler::class,
        'coverage.deleted' => IncentiveCoverageDeletedHandler::class,
        'dispute.submitted' => IncentiveDisputeSubmittedHandler::class,
        'dispute.attachment_added' => \App\Services\EventConsume\Handlers\IncentiveDisputeAttachmentAddedHandler::class,
    ];

    public function __invoke(Request $request): JsonResponse
    {
        abort_if(app()->environment('production'), 404);
        $data = $request->validate([
            'event' => ['required', 'in:' . implode(',', array_keys(self::HANDLERS))],
            'data' => ['required', 'array'],
        ]);

        app(self::HANDLERS[$data['event']])->handle(['data' => $data['data']]);

        return response()->json(['handled' => $data['event']]);
    }
}
