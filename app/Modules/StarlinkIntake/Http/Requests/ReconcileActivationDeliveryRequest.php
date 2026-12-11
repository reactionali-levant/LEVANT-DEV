<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ReconcileActivationDeliveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['confirmed_delivered', 'confirmed_not_delivered'])],
            'evidence_note' => ['required', 'string', 'max:500'],
            'telegram_chat_id' => ['required', 'string', 'regex:/^-?\d{1,32}$/'],
            'telegram_topic_id' => ['nullable', 'integer', 'min:1'],
            'telegram_message_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
