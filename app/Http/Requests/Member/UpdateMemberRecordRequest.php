<?php

namespace App\Http\Requests\Member;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMemberRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'first_name' => ['sometimes', 'required', 'string', 'max:100'],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'last_name' => ['sometimes', 'required', 'string', 'max:100'],
            'date_of_birth' => ['sometimes', 'required', 'date', 'before:today'],
            'phone_number' => ['sometimes', 'required', 'string', 'max:30'],
            'gender' => ['sometimes', 'required', Rule::in(['Male', 'Female', 'Prefer not to say'])],
            'province' => ['sometimes', 'nullable', 'string', 'max:100'],
            'city_municipality' => ['sometimes', 'nullable', 'string', 'max:100'],
            'barangay' => ['sometimes', 'nullable', 'string', 'max:100'],
            'street_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'zip_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'membership_status' => ['sometimes', 'required', Rule::in(['unclassified', 'active'])],
        ];
    }
}
