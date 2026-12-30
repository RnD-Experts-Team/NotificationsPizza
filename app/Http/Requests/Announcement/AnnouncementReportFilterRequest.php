<?php

namespace App\Http\Requests\Announcement;

use App\Services\Announcement\AnnouncementReportService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Filters shared by the admin report endpoints. All optional. */
class AnnouncementReportFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'store_id' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'format' => ['nullable', 'in:json,csv'],
            // One list only (its own page), instead of the whole report. A CSV
            // is always one list.
            'list' => ['nullable', 'required_if:format,csv', Rule::in(AnnouncementReportService::LISTS)],
            'page' => ['nullable', 'integer', 'min:1'],
            // With list=voters: only the voters of this option.
            'option_id' => ['nullable', 'integer'],
            // Which poll (voters, not_voted) or question (answers, not_answered); default: the post's first one.
            'poll_id' => ['nullable', 'integer'],
            'question_id' => ['nullable', 'integer'],
        ];
    }

    public function filters(): array
    {
        return $this->safe()->only(['from', 'to', 'store_id']);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? config('services.announcements.reports.per_page', 25));
    }

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function wantsCsv(): bool
    {
        return $this->validated('format') === 'csv';
    }
}
