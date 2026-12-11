<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreIntakePartySupervisorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'party_id' => ['required', 'integer', 'exists:intake_parties,id'],
            'name' => ['required', 'string', 'max:120'],
            'telegram_id' => [
                'required', 'string', 'regex:/^-?\d{1,32}$/',
                Rule::unique('intake_party_supervisors', 'telegram_id')->where('intake_party_id', $this->input('party_id')),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
