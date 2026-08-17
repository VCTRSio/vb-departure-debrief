<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Services;

use Illuminate\Support\Str;
use Vctrs\Plugins\VbDepartureDebrief\Models\Debrief;
use Vctrs\Plugins\VbDepartureDebrief\Models\DebriefResponse;

/**
 * Renders a finished debrief to bytes. Pure: no HTTP, no storage, no Vault.
 *
 * Everything comes from the plugin's own tables — in particular the employee
 * identity SNAPSHOT, because by export time the employee is usually
 * terminated and StaffDirectory can no longer resolve them.
 */
class DebriefExporter
{
    public function toMarkdown(Debrief $debrief): string
    {
        $lines = [];
        $lines[] = "# Departure Debrief — {$debrief->employee_name}";
        $lines[] = '';
        $lines[] = '| Field | Value |';
        $lines[] = '| --- | --- |';
        $lines[] = '| Employee | '.$this->cell($debrief->employee_name).' |';
        $lines[] = '| Employee number | '.$this->cell($debrief->employee_number).' |';
        $lines[] = '| Title | '.$this->cell($debrief->employee_title).' |';
        $lines[] = '| Department | '.$this->cell($debrief->employee_department_name).' |';
        $lines[] = '| Tenure (years) | '.$this->cell($debrief->tenure_years).' |';
        $lines[] = '| Last day | '.$this->cell($debrief->last_day?->toDateString()).' |';
        $lines[] = '| Departure reason | '.$this->cell($debrief->departure_reason).' |';
        $lines[] = '| Status | '.$this->cell($debrief->status).' |';
        $lines[] = '| Completed | '.$this->cell($debrief->completed_at?->toDateTimeString()).' |';
        $lines[] = '';

        if (is_string($debrief->summary_markdown) && trim($debrief->summary_markdown) !== '') {
            $lines[] = '## Summary';
            $lines[] = '';
            $lines[] = $debrief->summary_markdown;
            $lines[] = '';
        }

        $currentCategory = null;
        foreach ($this->responses($debrief) as $response) {
            if ($response->category !== $currentCategory) {
                $currentCategory = $response->category;
                $lines[] = "## {$currentCategory}";
                $lines[] = '';
            }

            $lines[] = "### {$response->question_text}";
            $lines[] = '';
            $answer = is_string($response->answer_text) ? trim($response->answer_text) : '';
            $lines[] = $answer === '' ? '_Not answered_' : $answer;
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    public function toArray(Debrief $debrief): array
    {
        return [
            'employee' => [
                'name' => $debrief->employee_name,
                'number' => $debrief->employee_number,
                'title' => $debrief->employee_title,
                'department' => $debrief->employee_department_name,
                'tenureYears' => $debrief->tenure_years,
            ],
            'debrief' => [
                'id' => $debrief->id,
                'lastDay' => $debrief->last_day?->toDateString(),
                'departureReason' => $debrief->departure_reason,
                'status' => $debrief->status,
                'urgency' => $debrief->urgency,
                'completedAt' => $debrief->completed_at?->toIso8601String(),
                'summaryMarkdown' => $debrief->summary_markdown,
                'summarySource' => $debrief->summary_source,
            ],
            'responses' => $this->responses($debrief)->map(fn (DebriefResponse $r): array => [
                'category' => $r->category,
                'question' => $r->question_text,
                'answer' => $r->answer_text,
                'source' => $r->question_source,
            ])->all(),
        ];
    }

    public function filename(Debrief $debrief, string $ext): string
    {
        $slug = Str::slug($debrief->employee_name) ?: 'employee';
        $short = substr(str_replace('-', '', (string) $debrief->id), 0, 8);

        return "departure-debrief-{$slug}-{$short}.{$ext}";
    }

    /** @return \Illuminate\Support\Collection<int, DebriefResponse> */
    private function responses(Debrief $debrief)
    {
        return DebriefResponse::query()
            ->where('debrief_id', $debrief->id)
            ->orderBy('sort_order')
            ->get();
    }

    /** Escape pipes so a free-text value cannot break the markdown table. */
    private function cell(mixed $value): string
    {
        $s = $value === null ? '—' : (string) $value;

        return str_replace(['|', "\n"], ['\\|', ' '], $s);
    }
}
