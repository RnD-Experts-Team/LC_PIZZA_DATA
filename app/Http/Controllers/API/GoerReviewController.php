<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Aggregation\DailyStoreSummary;
use App\Models\GoerReview;
use App\Services\Goer\GoerReviewImporter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GoerReviewController extends Controller
{
    /** Each file stands alone: one that cannot be read is reported and the rest are still saved. */
    public function upload(Request $request, GoerReviewImporter $importer): JsonResponse
    {
        $request->validate([
            'files' => 'required|array|min:1',
            'files.*' => 'required|file',
        ]);

        $results = [];
        foreach ($request->file('files') as $file) {
            $name = $file->getClientOriginalName();

            try {
                $review = $importer->import($file->get(), $name);
            } catch (RuntimeException $e) {
                // A database error is a RuntimeException too, but it is ours, not the file's.
                if ($e instanceof \PDOException) {
                    throw $e;
                }
                $results[] = ['file' => $name, 'status' => 'failed', 'error' => $e->getMessage()];
                continue;
            }

            $results[] = [
                'file' => $name,
                'status' => $review->wasRecentlyCreated ? 'imported' : 'updated',
                'store_number' => $review->store_number,
                'review_date' => $review->review_date->toDateString(),
                'form_name' => $review->form_name,
                'score' => $review->score,
                'rating' => $review->rating,
            ];
        }

        // The review is kept either way; the caller shows which stores we do not have.
        $numbers = array_filter(array_column($results, 'store_number'));
        $known = DailyStoreSummary::whereIn('franchise_store', $numbers)->distinct()->pluck('franchise_store')->all();

        return response()->json([
            'success' => true,
            'results' => $results,
            'unknown_stores' => array_values(array_unique(array_diff($numbers, $known))),
        ]);
    }

    /**
     * GET /api/reports/goer-reviews?start_date=2026-12-01&end_date=2026-12-31
     *
     * One row per review in the range, for Excel. Score is the official result
     * (0 as soon as one answer auto-fails the review); Points Score is the share
     * of the points earned before that rule.
     */
    public function export(Request $request): StreamedResponse
    {
        $request->headers->set('Accept', 'application/json');

        $range = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
        ]);

        $reviews = GoerReview::query()
            ->whereDate('review_date', '>=', CarbonImmutable::parse($range['start_date'])->toDateString())
            ->whereDate('review_date', '<=', CarbonImmutable::parse($range['end_date'])->toDateString())
            ->withCount([
                'answers as auto_fail_count' => fn ($q) => $q->where('is_auto_fail', true),
                'answers as critical_count' => fn ($q) => $q->where('is_critical', true),
            ])
            ->orderBy('review_date')->orderBy('store_number')->orderBy('id')
            ->get();

        return response()->streamDownload(function () use ($reviews): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Report Number', 'Store', 'Review Date', 'Review Type', 'Form', 'Auditor', 'Score', 'Points Score', 'Rating', 'Auto Fail Answers', 'Critical Answers'], ',', '"', '');
            foreach ($reviews as $review) {
                fputcsv($out, [
                    $review->report_number, $review->store_number, $review->review_date->toDateString(),
                    $review->review_type, $review->form_name, $review->auditor,
                    $review->score, $review->points_score, $review->rating,
                    $review->auto_fail_count, $review->critical_count,
                ], ',', '"', '');
            }
            fclose($out);
        }, 'goer_reviews.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
