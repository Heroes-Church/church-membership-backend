<?php

namespace App\Http\Requests\Ministry;

use Illuminate\Foundation\Http\FormRequest;

class MinistryRequest extends FormRequest
{
    public function rules(): array
    {
        if ($this->routeIs('ministries.status')) {
            return ['is_active' => ['required', 'boolean']];
        }

        return [
            'name' => [...($this->isMethod('POST') ? [] : ['sometimes']), 'required', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
