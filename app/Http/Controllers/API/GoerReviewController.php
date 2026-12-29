<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Aggregation\DailyStoreSummary;
use App\Services\Goer\GoerReviewImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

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
}
