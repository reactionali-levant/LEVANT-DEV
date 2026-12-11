<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * What a client may say about an operations report: the text, and optionally
 * which account it is about.
 *
 * The destination is not on that list and is refused rather than ignored. A
 * caller able to choose `chat_id` or `thread_id` could post company operations
 * into any chat this bot can reach, which is the exact authority moving the
 * token server-side was meant to take away.
 */
final class SendOpsReportRequest extends FormRequest
{
    /** @var list<string> */
    private const FORBIDDEN = ['chat_id', 'thread_id', 'message_thread_id', 'bot_token', 'destination'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string,mixed>
     */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'min:1', 'max:8000'],

            /*
             * What the provider says the TERMINAL is — evidence, not a decision.
             *
             * `account_number` used to be here, and the extension filled it with
             * the provider's `ACC-…`. A device can be transferred and its ACC
             * changes when it is, so that value identified a device only until
             * the first time it moved. The three below are the physical device,
             * and the server resolves them.
             *
             * All optional: a report may legitimately name no account. Supplying
             * evidence that resolves to nothing is still a refusal — see the
             * controller.
             */
            'dish_serial_number' => ['nullable', 'string', 'max:64'],
            'kit_number' => ['nullable', 'string', 'max:64'],
            'user_terminal_id' => ['nullable', 'string', 'max:64'],

            // Metadata. Recorded for provider context, never used to identify.
            'account_reference_id' => ['nullable', 'string', 'max:64'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (self::FORBIDDEN as $forbidden) {
            if ($this->has($forbidden)) {
                throw new HttpResponseException(response()->json([
                    'code' => 'destination_not_client_selectable',
                    'message' => 'The report destination is configured on the server.',
                ], 422));
            }
        }
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'code' => 'validation_error',
            'message' => __('platform.validation_error'),
            'errors' => $validator->errors()->toArray(),
        ], 422));
    }
}
