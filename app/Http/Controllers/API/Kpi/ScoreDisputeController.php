<?php

namespace App\Http\Controllers\API\Kpi;

use App\Http\Controllers\API\ReportsController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kpi\DecideScoreDisputeRequest;
use App\Http\Requests\Kpi\StoreScoreDisputeRequest;
use App\Models\Kpi\ScoreDispute;
use App\Services\Kpi\KpiService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Disputes of one line of a store's weekly score. */
class ScoreDisputeController extends Controller
{
    /** GET /score-disputes[?pending=1]: every store's, newest first */
    public function index(Request $request): JsonResponse
    {
        $disputes = ScoreDispute::query()
            ->when($request->boolean('pending'), fn ($q) => $q->whereNull('approved_percent'))
            ->with(['files', 'submittedBy', 'decidedBy'])
            ->latest()
            ->orderByDesc('id')
            ->paginate((int) $request->integer('per_page', 50));

        return response()->json($disputes->through(fn (ScoreDispute $d): array => $d->present()));
    }

    /** POST /stores/{store_id}/score-disputes (multipart): one line of one week */
    public function store(StoreScoreDisputeRequest $request, ReportsController $reports, KpiService $kpi, string $store_id): JsonResponse
    {
        $v = $request->validated();
        $week = $reports->weekStoreScores(CarbonImmutable::parse($v['week_start']), $store_id)[$store_id] ?? null;

        if ($week === null) {
            throw ValidationException::withMessages(['week_start' => 'This store has no score for that week.']);
        }

        $score = $kpi->finalWeek($week, collect());
        $lost = $v['line'] === ScoreDispute::NON_NEGOTIABLE
            ? $score['non_negotiable']['penalty']
            : (collect($score['lines'])->firstWhere('key', $v['line'])['lost'] ?? null);

        if ($lost === null || $lost <= 0) {
            throw ValidationException::withMessages(['line' => 'That week lost no points on this line.']);
        }

        $dispute = DB::transaction(function () use ($request, $v, $store_id): ScoreDispute {
            $dispute = ScoreDispute::query()->create([
                'store_id' => $store_id,
                'week_start' => $v['week_start'],
                'line' => $v['line'],
                'category' => $v['category'],
                'reason' => $v['reason'],
                'submitted_by_user_id' => auth()->id(),
            ]);

            foreach ($request->file('files', []) as $file) {
                $dispute->files()->create([
                    'file_path' => $file->store("score-disputes/{$dispute->id}", 'public'),
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType() ?: $file->getClientMimeType(),
                ]);
            }

            return $dispute;
        });

        return response()->json($dispute->present(), 201);
    }

    /** PUT /score-disputes/{dispute}/decision {approved_percent, category?, note?}: 0 rejects; can be decided again */
    public function decide(DecideScoreDisputeRequest $request, int $dispute): JsonResponse
    {
        $row = ScoreDispute::query()->findOrFail($dispute);
        $category = $request->validated('category') ?? $row->category;
        $cap = ScoreDispute::CATEGORY_CAPS[$category];

        if ($request->validated('approved_percent') > $cap) {
            throw ValidationException::withMessages(['approved_percent' => "This reason gives back {$cap}% at most."]);
        }

        $row->update([
            'category' => $category,
            'approved_percent' => $request->validated('approved_percent'),
            'decision_note' => $request->validated('note'),
            'decided_by_user_id' => auth()->id(),
            'decided_at' => now(),
        ]);

        return response()->json($row->present());
    }
}
