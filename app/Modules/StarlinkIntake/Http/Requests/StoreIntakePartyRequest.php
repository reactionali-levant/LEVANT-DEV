<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StoreIntakePartyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route middleware (admin + fresh 2FA) enforces access
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'group_id' => ['nullable', 'integer', 'exists:intake_groups,id'],
            // Optional: narrows which classification this party's senders may
            // file under. Absent means any active one.
            'classification_id' => ['nullable', 'integer', 'exists:classifications,id'],
            'operator_id' => ['nullable', 'integer', 'exists:intake_operators,id'],
            'operator_ids' => ['sometimes', 'array'],
            'operator_ids.*' => ['integer', 'distinct', 'exists:intake_operators,id'],
        ];
    }
}
