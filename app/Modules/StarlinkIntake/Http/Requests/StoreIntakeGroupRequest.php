<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StoreIntakeGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'telegram_chat_id' => ['required', 'string', 'regex:/^-?\d{1,32}$/'],
            'thread_new_activation' => ['nullable', 'integer', 'min:1'],
            'thread_fault' => ['nullable', 'integer', 'min:1'],
            'thread_password_change' => ['nullable', 'integer', 'min:1'],
            'thread_violations' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
