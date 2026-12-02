<?php

namespace App\Http\Requests\Member;

use App\Support\CurrentChurch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMemberRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $churchId = app(CurrentChurch::class)->id();

        return [
            'user_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('users', 'id')
                    ->where('church_id', $churchId),
            ],
            'email' => [
                'sometimes',
                'nullable',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')
                    ->where('church_id', $churchId),
                Rule::unique('members', 'email')
                    ->where('church_id', $churchId),
            ],
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'date_of_birth' => ['required', 'date', 'before:today'],
            'phone_number' => ['required', 'string', 'max:30'],
            'gender' => ['required', Rule::in(['Male', 'Female', 'Prefer not to say'])],
            'province' => ['nullable', 'string', 'max:100'],
            'city_municipality' => ['nullable', 'string', 'max:100'],
            'barangay' => ['nullable', 'string', 'max:100'],
            'street_address' => ['nullable', 'string', 'max:255'],
            'zip_code' => ['nullable', 'string', 'max:20'],
            'family_group_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('family_groups', 'id')
                    ->where('church_id', $churchId),
            ],
        ];
    }
}
