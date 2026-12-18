<?php

namespace App\Http\Controllers\API\PerfectDay;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerfectDay\StoreHelpRequest;
use App\Models\PerfectDay\TaskHelpItem;
use App\Models\PerfectDay\TaskTemplate;
use App\Services\PerfectDay\TaskInstanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

/**
 * Head side: help shown with a template or one of its steps.
 */
class TaskHelpController extends Controller
{
    public function __construct(private readonly TaskInstanceService $tasks)
    {
    }

    /** POST /engine/task-templates/{id}/help (multipart) */
    public function store(StoreHelpRequest $request, int $id): JsonResponse
    {
        $template = TaskTemplate::query()->findOrFail($id);
        $v = $request->validated();

        // Help for a step hangs off the step only; template help off the template.
        $owner = isset($v['step_id'])
            ? ['template_id' => null, 'step_id' => (int) $v['step_id']]
            : ['template_id' => $template->id, 'step_id' => null];

        $item = [
            ...$owner,
            'position' => ((int) TaskHelpItem::query()->where($owner)->max('position')) + 1,
            'kind' => $v['kind'],
            'label' => $v['label'],
            'url' => $v['url'] ?? null,
        ];

        if ($request->hasFile('file')) {
            $file = $request->file('file');

            $item['url'] = null;
            $item['disk'] = 'public';
            $item['mime_type'] = $file->getMimeType() ?: $file->getClientMimeType();
            $item['size'] = $file->getSize();
            $item['file_path'] = $file->store('perfect-day/help/'.$template->id, 'public');
        }

        return response()->json($this->tasks->help(TaskHelpItem::create($item)), 201);
    }

    /** DELETE /engine/task-help/{id} */
    public function destroy(int $id): JsonResponse
    {
        $help = TaskHelpItem::query()->findOrFail($id);

        if ($help->file_path) {
            Storage::disk($help->disk ?: 'public')->delete($help->file_path);
        }

        $help->delete();

        return response()->json(['message' => 'Help removed.']);
    }
}
