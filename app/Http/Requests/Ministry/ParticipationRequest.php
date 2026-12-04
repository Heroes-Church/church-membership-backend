<?php

namespace App\Http\Requests\Ministry;

use Illuminate\Foundation\Http\FormRequest;

class ParticipationRequest extends FormRequest
{
    public function rules(): array
    {
        $rules = [
            'role' => ['sometimes', 'nullable', 'string', 'max:100'],
            'joined_at' => [...($this->isMethod('POST') ? [] : ['sometimes']), 'required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
        if ($this->isMethod('POST')) {
            $rules['member_id'] = ['required', 'integer', 'min:1'];
        }
        return $rules;
    }
}
