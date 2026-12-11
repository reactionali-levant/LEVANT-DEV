<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateActivationDestinationsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'activation_group_chat_id' => ['required', 'string', 'regex:/^-?\d{1,32}$/'],
            'activation_group_topic_id' => ['nullable', 'integer', 'min:1'],
            // The Data Entry thread, in the same group. Optional until an
            // estate creates the topic; unset means no notice is sent, never
            // a notice sent somewhere else.
            'data_entry_group_topic_id' => ['nullable', 'integer', 'min:1'],
            'billing_group_chat_id' => ['required', 'string', 'regex:/^-?\d{1,32}$/'],
            'billing_group_topic_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
