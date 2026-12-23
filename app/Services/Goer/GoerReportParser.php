<?php

namespace App\Services\Goer;

use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\XPath;
use RuntimeException;

/**
 * Reads one GOER / Top Ops report. The review site exports them as ".xls", but
 * the content is an HTML page: header tables, a points summary per category, the
 * failed critical questions, then one five-column table per section.
 */
class GoerReportParser
{
    /** "24 Sep 2026 01:16 PM". H, not h: just after midnight the site prints "00:26 AM". */
    private const DATE_FORMAT = '!d M Y H:i A';

    private XPath $xpath;

    /**
     * @return array{review: array<string, mixed>, categories: list<array<string, mixed>>, answers: list<array<string, mixed>>}
     *
     * @throws RuntimeException when the file is not a complete report
     */
    public function parse(string $html): array
    {
        if (! str_contains($html, 'Restaurant ID:') || ! str_contains($html, 'Report Category Summary:')) {
            throw new RuntimeException('This is not a GOER report file.');
        }

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS, 'UTF-8');
        $this->xpath = new XPath($document);

        $labels = $this->labels();
        [$score, $rating] = $this->overall();
        $body = $this->body();

        $total = array_pop($body['categories']);
        if (($total['name'] ?? null) !== 'Total' || $body['answers'] === []) {
            throw new RuntimeException('The report is incomplete: its points summary or questions are missing.');
        }

        $started = $this->date($labels, 'Start Date');
        $review = [
            'store_number' => $this->storeNumber($labels['Restaurant ID'] ?? ''),
            'form_name' => $this->required($labels, 'Form Name'),
            'review_type' => $this->required($labels, 'Type'),
            'auditor' => $this->required($labels, 'Auditor'),
            'review_date' => $started->toDateString(),
            'started_at' => $started->toDateTimeString(),
            'ended_at' => $this->date($labels, 'End Date')->toDateTimeString(),
            'uploaded_at' => $this->date($labels, 'Upload Date')->toDateTimeString(),
            'score' => $score,
            'rating' => $rating,
            'points' => $total['points'],
            'total_points' => $total['total_points'],
            'points_score' => $total['score'],
            'notes' => $body['notes'],
        ];

        $answers = $this->markCritical($body['answers'], $body['critical']);
        $this->checkTotals($answers, $total);

        return ['review' => $review, 'categories' => $body['categories'], 'answers' => $answers];
    }

    /** @return array<string, string> the "Label: value" rows of the header */
    private function labels(): array
    {
        $labels = [];
        foreach ($this->xpath->query('//tr[count(td) = 2]') as $row) {
            [$label, $value] = array_map($this->text(...), $this->cells($row));
            if (str_ends_with($label, ':')) {
                $labels[rtrim($label, ':')] ??= $value;
            }
        }

        return $labels;
    }

    /** @return array{0: float, 1: string} the official score and rating, each in the row under its title */
    private function overall(): array
    {
        $rows = [];
        foreach ($this->xpath->query('//tr[not(.//table)]') as $row) {
            $rows[] = $this->text($row);
        }

        $score = $rows[(int) array_search('Overall Score', $rows, true) + 1] ?? '';
        $rating = $rows[(int) array_search('Overall Rating', $rows, true) + 1] ?? '';

        if (! preg_match('/^\d+(\.\d+)?%$/', $score) || $rating === '') {
            throw new RuntimeException('The report has no overall score or rating.');
        }

        return [(float) $score, $rating];
    }

    /** Walks the rows in order; each SectionTitle row says what the rows under it are. */
    private function body(): array
    {
        $body = ['categories' => [], 'critical' => [], 'answers' => [], 'notes' => null];
        $section = '';

        foreach ($this->xpath->query('//tr') as $row) {
            $cells = $this->cells($row);

            if (count($cells) === 1 && $cells[0]->getAttribute('class') === 'SectionTitle') {
                $section = $this->text($cells[0]);
                continue;
            }

            if (str_contains($row->getAttribute('class') ?? '', 'aftrCmmtsNtsSgn')) {
                $body['answers'][] = $this->answer($cells, $section, count($body['answers']) + 1);
            } elseif ($section === 'Report Category Summary:' && count($cells) === 4) {
                [$name, $points, $total, $score] = array_map($this->text(...), $cells);
                if (is_numeric($points)) {
                    $body['categories'][] = [
                        'position' => count($body['categories']) + 1,
                        'name' => $name,
                        'points' => (int) $points,
                        'total_points' => (int) $total,
                        'score' => is_numeric(rtrim($score, '%')) ? (float) $score : null,
                    ];
                }
            } elseif ($section === 'Critical Question Summary:' && count($cells) === 2) {
                $body['critical'][] = [$this->question($cells[0]), $this->text($cells[1])];
            } elseif ($section === 'Activity Notes:' && $this->text($row) !== '') {
                $body['notes'] = $this->text($row);
            }
        }

        return $body;
    }

    /** @param list<Element> $cells */
    private function answer(array $cells, string $section, int $position): array
    {
        if (count($cells) !== 5) {
            throw new RuntimeException("Question {$position} of the report does not have its five columns.");
        }

        [$category, , $answer, $points, $total] = array_map($this->text(...), $cells);

        return [
            'position' => $position,
            'section' => $section,
            'category' => $category === 'N/A' ? null : $category,
            'question' => $this->question($cells[1]),
            'answer' => $answer,
            'points' => is_numeric($points) ? (int) $points : null,
            'total_points' => is_numeric($total) ? (int) $total : null,
            'is_critical' => false,
            // The report prints an answer that fails the whole review in red.
            'is_auto_fail' => $cells[2]->getAttribute('class') === 'Red',
            'comments' => $this->comments($cells[1]),
        ];
    }

    /** The question's own text: what comes before its comments. */
    private function question(Element $cell): string
    {
        $text = '';
        foreach ($cell->childNodes as $node) {
            if ($node instanceof Element && in_array(strtolower($node->tagName), ['table', 'b'], true)) {
                break;
            }
            $text .= $node instanceof Element && strtolower($node->tagName) === 'br' ? ' ' : $node->textContent;
        }

        return $this->clean($text);
    }

    /** @return list<array{position: int, kind: string, comment: string}> */
    private function comments(Element $cell): array
    {
        $comments = [];
        foreach ($this->xpath->query('.//table//table//tr', $cell) as $row) {
            $cells = $this->cells($row);
            $comment = $this->text(end($cells));
            if ($comment !== '') {
                $comments[] = [
                    'position' => count($comments) + 1,
                    'kind' => str_contains($row->getAttribute('class') ?? '', 'dqc_strcmmts_r') ? 'finding' : 'note',
                    'comment' => $comment,
                ];
            }
        }

        return $comments;
    }

    /** The critical summary repeats question and answer, so each entry marks the answer it matches. */
    private function markCritical(array $answers, array $critical): array
    {
        foreach ($critical as [$question, $choice]) {
            if ($question === '' || $question === 'Question') {
                continue;
            }
            foreach ($answers as $i => $answer) {
                if (! $answer['is_critical'] && $answer['question'] === $question && $answer['answer'] === $choice) {
                    $answers[$i]['is_critical'] = true;
                    continue 2;
                }
            }
            throw new RuntimeException("The critical question \"{$question}\" is not among the report's answers.");
        }

        return $answers;
    }

    /** The questions must add up to the report's own total, or part of the file was not read. */
    private function checkTotals(array $answers, array $total): void
    {
        $points = array_sum(array_column($answers, 'points'));
        $possible = array_sum(array_column($answers, 'total_points'));

        if ($points !== $total['points'] || $possible !== $total['total_points']) {
            throw new RuntimeException(
                "The report's questions add up to {$points} of {$possible} points, but its total says {$total['points']} of {$total['total_points']}."
            );
        }
    }

    /** "3795-0001" in the report is our store "03795-00001". */
    private function storeNumber(string $restaurantId): string
    {
        if (! preg_match('/^(\d{1,5})-(\d{1,5})$/', $restaurantId, $m)) {
            throw new RuntimeException("The report's restaurant ID \"{$restaurantId}\" is not a store number.");
        }

        return str_pad($m[1], 5, '0', STR_PAD_LEFT).'-'.str_pad($m[2], 5, '0', STR_PAD_LEFT);
    }

    private function required(array $labels, string $label): string
    {
        if (($labels[$label] ?? '') === '') {
            throw new RuntimeException("The report has no \"{$label}\".");
        }

        return $labels[$label];
    }

    private function date(array $labels, string $label): CarbonImmutable
    {
        $value = $this->required($labels, $label);

        if (! CarbonImmutable::canBeCreatedFromFormat($value, self::DATE_FORMAT)) {
            throw new RuntimeException("The report's \"{$label}\" is not a date: {$value}");
        }

        return CarbonImmutable::createFromFormat(self::DATE_FORMAT, $value);
    }

    /** @return list<Element> */
    private function cells(Element $row): array
    {
        return array_values(array_filter(
            iterator_to_array($row->childNodes),
            fn ($node) => $node instanceof Element && in_array(strtolower($node->tagName), ['td', 'th'], true),
        ));
    }

    /** The visible text, with a space where a line breaks. */
    private function text(Element $element): string
    {
        $text = '';
        foreach ($this->xpath->query('.//text() | .//br', $element) as $node) {
            $text .= $node instanceof Element ? ' ' : $node->textContent;
        }

        return $this->clean($text);
    }

    private function clean(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }
}
