<?php

namespace App\Http\Requests\Announcement;

use Illuminate\Foundation\Http\FormRequest;

/** The reader's written answer: 10–2000 characters, spaces at the ends not counted. */
class AnswerAnnouncementQuestionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('answer'))) {
            $this->merge(['answer' => trim($this->input('answer'))]);
        }
    }

    public function rules(): array
    {
        return [
            'answer' => ['required', 'string', 'min:10', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'answer.required' => 'Please write your answer.',
            'answer.min' => 'The answer must be at least 10 characters.',
        ];
    }
}
