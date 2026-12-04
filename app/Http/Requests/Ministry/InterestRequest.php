<?php

namespace App\Http\Requests\Ministry;

use App\Models\MinistryInterest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InterestRequest extends FormRequest
{
    public function rules(): array
    {
        if ($this->isMethod('PATCH')) {
            return ['status' => ['required', Rule::in(MinistryInterest::STATUSES)]];
        }
        return [
            'member_id' => ['required', 'integer', 'min:1'],
            'expressed_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }
}
