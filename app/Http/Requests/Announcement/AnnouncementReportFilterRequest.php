<?php

namespace App\Http\Requests\Announcement;

use Illuminate\Foundation\Http\FormRequest;

/** Filters shared by every admin report endpoint. All optional. */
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
            // viewers: seen | unseen — poll voters: not_voted
            'status' => ['nullable', 'in:seen,unseen,not_voted'],
            'option_id' => ['nullable', 'integer'],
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

    public function wantsCsv(): bool
    {
        return $this->validated('format') === 'csv';
    }
}
