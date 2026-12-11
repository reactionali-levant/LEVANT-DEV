<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateIntakeGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:120'],
            'telegram_chat_id' => ['sometimes', 'string', 'regex:/^-?\d{1,32}$/'],
            'thread_new_activation' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'thread_fault' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'thread_password_change' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'thread_violations' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
