<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Requests;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateIntakeSubmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route middleware (admin + fresh 2FA) enforces access
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(IntakeSubmission::STATUSES)],
            'note'   => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
