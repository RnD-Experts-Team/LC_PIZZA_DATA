<?php

namespace App\Services\Goer;

use App\Models\GoerReview;
use App\Models\GoerReviewAnswer;
use App\Models\GoerReviewComment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What a store's latest review says: what auto-failed it, what got worse or
 * better since the review before, what keeps failing, and which categories lose
 * the most points.
 *
 * A review is only compared with the one before it on the same form, because
 * another form asks other questions. The stores' own self assessments are left out.
 */
class GoerReviewInsights
{
    private const SELF_ASSESSMENT = 'Self Assessment';

    /**
     * The store's latest review up to $day in full, or the one with $reportNumber;
     * null when there is none. `history` is always every review of the store.
     */
    public function forStore(string $store, CarbonImmutable $day, ?int $reportNumber = null): ?array
    {
        $all = $this->reviews([$store])->get();
        $review = $all->first(fn (GoerReview $r): bool => $reportNumber === null
            ? $r->review_date->lte($day)
            : $r->report_number === $reportNumber);
        if (! $review) {
            return null;
        }
        $reviews = $all->slice($all->search($review))->values();

        $sameForm = $reviews->where('form_name', $review->form_name)->values();
        $previous = $sameForm->get(1);
        $answers = $this->answers(array_filter([$review->id, $previous?->id]));
        $changes = $this->changes($answers[$review->id], $answers[$previous?->id] ?? null);

        $streaks = $this->streaks($sameForm);
        $comments = $this->comments($answers[$review->id]);
        $items = fn (string $group): array => array_map(
            fn (array $item): array => array_diff_key($item, ['id' => true]) + [
                'failed_in_a_row' => $streaks[$this->key($item)] ?? 0,
                'comments' => $comments[$item['id']] ?? [],
            ],
            $changes[$group],
        );

        return [
            'review' => $this->head($review) + [
                'days_ago' => (int) $review->review_date->diffInDays($day),
                'form_name' => $review->form_name,
                'auditor' => $review->auditor,
                'points' => $review->points,
                'total_points' => $review->total_points,
                'notes' => $review->notes,
            ],
            'previous' => $previous ? $this->head($previous) : null,
            'categories' => $this->categories($review, $previous, $answers[$review->id]),
            'went_down' => $items('went_down'),
            'went_up' => $items('went_up'),
            'still_failing' => $items('still_failing'),
            'not_compared' => $items('not_compared'),
            'history' => $this->history($all),
        ];
    }

    /**
     * Many stores over a range: each store's latest review inside it, and what
     * the stores have in common on the form in use at the end of the range.
     * `history` is every review of these stores, whatever the range.
     *
     * @param list<string> $stores
     */
    public function forStores(array $stores, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $all = $this->reviews($stores)->get()->groupBy('store_number');
        $byStore = $all
            ->map(fn (Collection $reviews): Collection => $reviews->filter(fn (GoerReview $r): bool => $r->review_date->lte($end))->values())
            ->filter->isNotEmpty();
        $inRange = $byStore->flatten(1)->filter(fn (GoerReview $r): bool => $r->review_date->gte($start));

        $pairs = [];
        foreach ($byStore as $store => $reviews) {
            if ($reviews->first()->review_date->gte($start)) {
                $sameForm = $reviews->where('form_name', $reviews->first()->form_name)->values();
                $pairs[$store] = [$sameForm->get(0), $sameForm->get(1)];
            }
        }
        $answers = $this->answers(collect($pairs)->flatten(1)->filter()->pluck('id')->all());

        $form = $inRange->sortByDesc('started_at')->first()?->form_name;
        $rows = $categories = $questions = [];
        foreach ($stores as $store) {
            [$review, $previous] = $pairs[$store] ?? [null, null];
            if (! $review) {
                $rows[] = [
                    'store' => $store,
                    'review' => null,
                    'last_review_date' => $all->get($store)?->first()->review_date->toDateString(),
                ];

                continue;
            }

            $own = $answers[$review->id];
            $changes = $this->changes($own, $answers[$previous?->id] ?? null);
            $ownCategories = $this->categories($review, $previous, $own);
            $rows[] = [
                'store' => $store,
                'review' => $this->head($review),
                'last_review_date' => $review->review_date->toDateString(),
                'previous' => $previous ? $this->head($previous) : null,
                'went_down' => count($changes['went_down']),
                'went_up' => count($changes['went_up']),
                'still_failing' => count($changes['still_failing']),
                'auto_fails' => $own->where('is_auto_fail', true)->pluck('question')->all(),
                'focus' => array_map(
                    fn (array $c): array => array_intersect_key($c, array_flip(['name', 'score', 'change'])),
                    array_slice(array_filter($ownCategories, fn (array $c): bool => $c['points_lost'] > 0), 0, 3),
                ),
            ];

            if ($review->form_name === $form) {
                $this->addCategories($categories, $ownCategories);
                $this->addQuestions($questions, $own, $changes);
            }
        }

        return [
            'summary' => [
                'reviews' => $inRange->count(),
                'stores_reviewed' => count($pairs),
                'average_score' => $this->average($inRange->pluck('score')),
                'average_points_score' => $this->average($inRange->pluck('points_score')),
                'auto_failed' => $inRange->where('auto_fails', '>', 0)->count(),
            ],
            'stores' => $rows,
            'form' => $form,
            'form_stores' => collect($pairs)->filter(fn (array $pair): bool => $pair[0]->form_name === $form)->count(),
            'categories' => $this->sumCategories($categories),
            'questions' => array_values(array_filter(
                $questions,
                fn (array $q): bool => $q['failing'] + $q['went_down'] + $q['went_up'] > 0,
            )),
            'history' => $all->flatMap(fn (Collection $reviews, string $store): array => array_map(
                fn (array $review): array => ['store' => $store] + array_diff_key($review, ['categories' => true]),
                $this->history($reviews),
            ))->values()->all(),
        ];
    }

    /** Newest first. @param list<string> $stores */
    private function reviews(array $stores): Builder
    {
        return GoerReview::with('categories')
            ->withCount(['answers as auto_fails' => fn (Builder $q) => $q->where('is_auto_fail', true)])
            ->whereIn('store_number', $stores)
            ->where('review_type', '!=', self::SELF_ASSESSMENT)
            ->orderByDesc('started_at')
            ->orderByDesc('id');
    }

    /** @return array<int, Collection<int, GoerReviewAnswer>> review id => its answers */
    private function answers(array $reviewIds): array
    {
        return GoerReviewAnswer::whereIn('goer_review_id', $reviewIds)
            ->orderBy('position')
            ->get()
            ->groupBy('goer_review_id')
            ->all();
    }

    private function head(GoerReview $review): array
    {
        return [
            'report_number' => $review->report_number,
            'review_date' => $review->review_date->toDateString(),
            'score' => $review->score,
            // Printed as "FAIL 0.00%" on the older form; the score has its own field.
            'rating' => trim((string) preg_replace('/\s*[\d.]+%$/', '', $review->rating)),
            'points_score' => $review->points_score,
            'auto_fails' => $review->auto_fails,
        ];
    }

    /**
     * Each review with its change since the one before it on the same form.
     *
     * @param Collection<int, GoerReview> $reviews one store's, newest first
     */
    private function history(Collection $reviews): array
    {
        return $reviews->values()->map(function (GoerReview $review, int $i) use ($reviews): array {
            $previous = $reviews->slice($i + 1)->firstWhere('form_name', $review->form_name);

            return $this->head($review) + [
                'change' => $previous ? round($review->points_score - $previous->points_score, 2) : null,
                'form_name' => $review->form_name,
                'auditor' => $review->auditor,
                'categories' => $review->categories->map(fn ($c): array => [
                    'name' => $c->name,
                    'score' => $c->score === null ? null : (float) $c->score,
                ])->all(),
            ];
        })->all();
    }

    /** The categories, the ones losing the most points first. */
    private function categories(GoerReview $review, ?GoerReview $previous, Collection $answers): array
    {
        $before = $previous?->categories->keyBy('name');

        return $review->categories
            ->map(function ($category) use ($before, $answers): array {
                $old = $before?->get($category->name);
                $own = $answers->where('category', $category->name);
                $change = $old?->score === null || $category->score === null
                    ? null
                    : round($category->score - $old->score, 2);

                return [
                    'name' => $category->name,
                    'score' => $category->score === null ? null : (float) $category->score,
                    'previous_score' => $old?->score === null ? null : (float) $old->score,
                    'change' => $change,
                    'points' => $category->points,
                    'total_points' => $category->total_points,
                    'previous_points' => $old?->points,
                    'previous_total_points' => $old?->total_points,
                    'points_lost' => $category->total_points - $category->points,
                    'failing' => $own->filter($this->isFailing(...))->count(),
                    'auto_fails' => $own->where('is_auto_fail', true)->count(),
                ];
            })
            ->sortByDesc('points_lost')
            ->values()
            ->all();
    }

    /**
     * Every question that is failing now or changed since the previous review,
     * each in one group: went_down, went_up, still_failing (as badly as before) or
     * not_compared (failing, but not scored last time). Auto fails come first,
     * then the most points lost; went_up has the biggest gain first.
     *
     * @param Collection<int, GoerReviewAnswer>      $answers
     * @param Collection<int, GoerReviewAnswer>|null $previous
     */
    private function changes(Collection $answers, ?Collection $previous): array
    {
        $before = $previous?->keyBy($this->key(...));
        $groups = ['went_down' => [], 'went_up' => [], 'still_failing' => [], 'not_compared' => []];

        foreach ($answers as $answer) {
            $now = $this->result($answer);
            $old = $before?->get($this->key($answer));
            $was = $old ? $this->result($old) : null;
            $change = $now === null || $was === null ? null : $now <=> $was;
            $group = match (true) {
                $now === null => null,
                $change === -1 => 'went_down',
                $change === 1 => 'went_up',
                ! $this->isFailing($answer) => null,
                $change === 0 => 'still_failing',
                default => 'not_compared',
            };
            if ($group === null) {
                continue;
            }

            $groups[$group][] = [
                'id' => $answer->id,
                'section' => $answer->section,
                'category' => $answer->category,
                'question' => $answer->question,
                'answer' => $answer->answer,
                'points' => $answer->points,
                'total_points' => $answer->total_points,
                'is_auto_fail' => $answer->is_auto_fail,
                'previous_answer' => $was === null ? null : $old->answer,
                'previous_points' => $was === null ? null : $old->points,
                'previous_total_points' => $was === null ? null : $old->total_points,
                'was_auto_fail' => $was !== null && $old->is_auto_fail,
            ];
        }

        $lost = fn (array $i): int => $i['total_points'] - $i['points'];
        $gained = fn (array $i): int => $i['points'] - $i['previous_points'];
        foreach ($groups as $group => $items) {
            usort($items, $group === 'went_up'
                ? fn (array $a, array $b): int => [$b['was_auto_fail'], $gained($b)] <=> [$a['was_auto_fail'], $gained($a)]
                : fn (array $a, array $b): int => [$b['is_auto_fail'], $lost($b)] <=> [$a['is_auto_fail'], $lost($a)]);
            $groups[$group] = $items;
        }

        return $groups;
    }

    /**
     * The share of its points an answer earned; null when it was not scored.
     * Health risk questions carry no points: they are fine unless they auto-fail.
     */
    private function result(GoerReviewAnswer $answer): ?float
    {
        return match (true) {
            $answer->is_auto_fail => 0.0,
            $answer->total_points > 0 => $answer->points / $answer->total_points,
            $answer->total_points === 0 && $answer->answer !== 'N/A' => 1.0,
            default => null,
        };
    }

    private function isFailing(GoerReviewAnswer $answer): bool
    {
        $result = $this->result($answer);

        return $result !== null && $result < 1.0;
    }

    /** The same question can be asked in two sections, so both identify it. */
    private function key(GoerReviewAnswer|array $answer): string
    {
        return $answer['section'].'|'.$answer['question'];
    }

    /**
     * How many reviews in a row, up to the latest, each question has been failing.
     *
     * @param Collection<int, GoerReview> $reviews newest first, all on one form
     * @return array<string, int>
     */
    private function streaks(Collection $reviews): array
    {
        $failing = GoerReviewAnswer::whereIn('goer_review_id', $reviews->pluck('id'))
            ->where(fn (Builder $q) => $q->whereColumn('points', '<', 'total_points')->orWhere('is_auto_fail', true))
            ->get(['goer_review_id', 'section', 'question'])
            ->groupBy('goer_review_id')
            ->map(fn (Collection $answers): array => $answers->mapWithKeys(fn ($a): array => [$this->key($a) => true])->all());

        $streaks = [];
        $running = null;
        foreach ($reviews as $review) {
            $failed = $failing->get($review->id, []);
            $running = $running === null ? $failed : array_intersect_key($running, $failed);
            foreach ($running as $key => $_) {
                $streaks[$key] = ($streaks[$key] ?? 0) + 1;
            }
        }

        return $streaks;
    }

    /** @return array<int, list<array{kind: string, comment: string}>> answer id => its comments */
    private function comments(Collection $answers): array
    {
        return GoerReviewComment::whereIn('goer_review_answer_id', $answers->pluck('id'))
            ->orderBy('position')
            ->get(['goer_review_answer_id', 'kind', 'comment'])
            ->groupBy('goer_review_answer_id')
            ->map(fn (Collection $c): array => $c->map->only(['kind', 'comment'])->values()->all())
            ->all();
    }

    private function addCategories(array &$sums, array $categories): void
    {
        foreach ($categories as $c) {
            $sum = &$sums[$c['name']];
            $sum ??= array_fill_keys(['points', 'total', 'now', 'now_total', 'before', 'before_total', 'auto_fails', 'stores_down', 'stores_up'], 0);
            $sum['points'] += $c['points'];
            $sum['total'] += $c['total_points'];
            $sum['auto_fails'] += $c['auto_fails'];
            // Only stores with both reviews say whether the category moved.
            if ($c['change'] !== null) {
                $sum['now'] += $c['points'];
                $sum['now_total'] += $c['total_points'];
                $sum['before'] += $c['previous_points'];
                $sum['before_total'] += $c['previous_total_points'];
                $sum['stores_down'] += (int) ($c['change'] < 0);
                $sum['stores_up'] += (int) ($c['change'] > 0);
            }
            unset($sum);
        }
    }

    private function sumCategories(array $sums): array
    {
        $share = fn (int $points, int $total): ?float => $total > 0 ? $points / $total * 100 : null;
        $rows = [];
        foreach ($sums as $name => $s) {
            $now = $share($s['now'], $s['now_total']);
            $before = $share($s['before'], $s['before_total']);
            $score = $share($s['points'], $s['total']);
            $rows[] = [
                'name' => $name,
                'score' => $score === null ? null : round($score, 2),
                'change' => $now === null || $before === null ? null : round($now - $before, 2),
                'points_lost' => $s['total'] - $s['points'],
                'auto_fails' => $s['auto_fails'],
                'stores_down' => $s['stores_down'],
                'stores_up' => $s['stores_up'],
            ];
        }
        usort($rows, fn (array $a, array $b): int => $b['points_lost'] <=> $a['points_lost']);

        return $rows;
    }

    private function addQuestions(array &$sums, Collection $answers, array $changes): void
    {
        foreach ($answers as $answer) {
            if ($this->result($answer) === null) {
                continue;
            }
            $key = $this->key($answer);
            $sums[$key] ??= [
                'section' => $answer->section,
                'category' => $answer->category,
                'question' => $answer->question,
                'stores' => 0, 'failing' => 0, 'auto_fails' => 0, 'went_down' => 0, 'went_up' => 0, 'still_failing' => 0,
            ];
            $sums[$key]['stores']++;
            $sums[$key]['failing'] += (int) $this->isFailing($answer);
            $sums[$key]['auto_fails'] += (int) $answer->is_auto_fail;
        }
        foreach (['went_down', 'went_up', 'still_failing'] as $group) {
            foreach ($changes[$group] as $item) {
                $sums[$this->key($item)][$group]++;
            }
        }
    }

    private function average(Collection $values): ?float
    {
        return $values->isEmpty() ? null : round((float) $values->avg(), 2);
    }
}
