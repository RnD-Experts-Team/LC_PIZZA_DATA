<?php

namespace App\Services\Goer;

use App\Models\GoerReview;
use App\Models\GoerReviewAnswer;
use App\Models\GoerReviewCategory;
use App\Models\GoerReviewComment;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Saves one report. A review already saved under the same report number is replaced. */
class GoerReviewImporter
{
    public function __construct(private GoerReportParser $parser) {}

    public function import(string $html, string $filename): GoerReview
    {
        ['review' => $fields, 'categories' => $categories, 'answers' => $answers] = $this->parser->parse($html);

        $reportNumber = $this->reportNumber($filename);

        return DB::transaction(function () use ($fields, $categories, $answers, $reportNumber) {
            $review = GoerReview::updateOrCreate(['report_number' => $reportNumber], $fields);

            if (! $review->wasRecentlyCreated) {
                GoerReviewComment::whereIn('goer_review_answer_id', $review->answers()->reorder()->select('id'))->delete();
                $review->answers()->reorder()->delete();
                $review->categories()->reorder()->delete();
            }

            $ofReview = fn (array $row) => ['goer_review_id' => $review->id] + $row;
            GoerReviewCategory::insert(array_map($ofReview, $categories));
            GoerReviewAnswer::insert(array_map(
                fn (array $answer) => $ofReview(array_diff_key($answer, ['comments' => true])),
                $answers,
            ));

            $answerIds = $review->answers()->pluck('id', 'position');
            $comments = [];
            foreach ($answers as $answer) {
                foreach ($answer['comments'] as $comment) {
                    $comments[] = ['goer_review_answer_id' => $answerIds[$answer['position']]] + $comment;
                }
            }
            GoerReviewComment::insert($comments);

            return $review;
        });
    }

    /** GOER_3795-0001_2026-09-24_264179.xls → 264179, also when the browser added " (1)". */
    private function reportNumber(string $filename): int
    {
        if (! preg_match('/_(\d+)(?:\s*\(\d+\))?\.xls$/i', $filename, $m)) {
            throw new RuntimeException('The file name does not end with the report number. Upload the file with the name it was downloaded with.');
        }

        return (int) $m[1];
    }
}
