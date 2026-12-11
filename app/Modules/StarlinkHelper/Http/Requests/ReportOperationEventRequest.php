<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Requests;

use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * One Starlink operation, as the Extension saw it — identifiers and codes.
 *
 * Who did it is the token's person; which LEVANT account it was is derived
 * from the company login or the device; and `occurred_at` is decided by the
 * server. So every key that would ASSERT one of those is refused outright, and
 * so are the two operations only a sync may record.
 *
 * WHEN is two client stamps, both strict ISO-8601 and neither authoritative:
 * `client_occurred_at`, chosen once with the event id and part of its
 * fingerprint, and `client_sent_at`, this attempt's clock reading, which is
 * not. ClientOperationTime decides whether the first is believed; a stamp that
 * is well-formed but wrong is recorded as untrusted, never refused, so a bad
 * clock cannot lose an operation.
 *
 * Nested objects are closed (`array:` with their keys): an unknown key inside
 * `details` or `device` is a 422, not something quietly stored — this is the
 * wall between a provider response and the audit table.
 */
final class ReportOperationEventRequest extends FormRequest
{
    /**
     * Decided by the server, never received.
     *
     * @var list<string>
     */
    public const CLIENT_DERIVED = [
        'starlink_account_id',
        'account_number',
        'account_name',
        'performed_by',
        'performed_by_user_id',
        'observed_by',
        'observed_by_user_id',
        'user_id',
        'occurred_at',
    ];

    private const IDENTIFIER = 'regex:/^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/';

    private const CODE = 'regex:/^[A-Za-z0-9_:.-]{1,64}$/';

    /**
     * Strict ISO-8601 with seconds and a zone. A string of this shape naming a
     * day that does not exist (2026-02-31) is not refused here: it is read as
     * no client time at all (ClientOperationTime::parse), so the operation is
     * still recorded, at receipt time and untrusted.
     */
    private const INSTANT = 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';

    /** A short display value: no control characters, no markup brackets. */
    private const DISPLAY = 'regex:/^[^\x00-\x1F\x7F<>]{1,120}$/u';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'event_id' => ['required', 'uuid'],
            'correlation_id' => ['nullable', 'uuid'],
            'operation' => ['required', Rule::in(StarlinkOperationEvent::REPORTABLE_OPERATIONS)],
            'source' => ['required', Rule::in(StarlinkOperationEvent::REPORTABLE_SOURCES)],
            'result' => ['required', Rule::in(StarlinkOperationEvent::REPORTABLE_RESULTS)],
            'extension_version' => ['nullable', 'string', 'max:32'],
            'client_occurred_at' => ['nullable', 'string', self::INSTANT],
            'client_sent_at' => ['nullable', 'string', self::INSTANT],

            'alias_evidence' => ['nullable', 'array', 'max:10'],
            'alias_evidence.*' => ['array:source,email'],
            'alias_evidence.*.source' => ['required', 'string', 'regex:/^[a-z_]{1,32}$/'],
            'alias_evidence.*.email' => ['required', 'string', 'max:254'],

            'device' => ['nullable', 'array:dish_serial_number,kit_number,user_terminal_id'],
            'device.dish_serial_number' => ['nullable', 'string', self::IDENTIFIER],
            'device.kit_number' => ['nullable', 'string', self::IDENTIFIER],
            'device.user_terminal_id' => ['nullable', 'string', self::IDENTIFIER],

            'service_line_id' => ['nullable', 'string', self::IDENTIFIER],
            'provider_account_reference' => ['nullable', 'string', self::IDENTIFIER],
            'product_id' => ['nullable', 'string', 'regex:/^[a-z0-9][a-z0-9-]{0,127}$/'],
            'previous_value' => ['nullable', 'string', self::DISPLAY],
            'new_value' => ['nullable', 'string', self::DISPLAY],
            'error_code' => ['nullable', 'string', self::CODE],

            'details' => ['nullable', 'array:http_status,schedule,is_immediate,provider_error_codes,verification,effective_at,reactivation_path,change_path,apply_to_current_month,data_blocks,replacement_create_accepted,replacement_delete_accepted,replacement_readback_verified,replacement_recovered'],
            'details.replacement_create_accepted' => ['required_if:operation,billing_contact_replace', 'boolean'],
            'details.replacement_delete_accepted' => ['required_if:operation,billing_contact_replace', 'boolean'],
            'details.replacement_readback_verified' => ['required_if:operation,billing_contact_replace', 'boolean'],
            'details.replacement_recovered' => ['required_if:operation,billing_contact_replace', 'boolean'],
            'details.http_status' => ['nullable', 'integer', 'between:100,599'],
            'details.schedule' => ['nullable', 'boolean'],
            'details.is_immediate' => ['nullable', 'boolean'],
            'details.provider_error_codes' => ['nullable', 'array', 'max:5'],
            'details.provider_error_codes.*' => ['string', self::CODE],
            'details.verification' => ['nullable', Rule::in([
                StarlinkOperationEventRecorder::VERIFICATION_VERIFIED,
                StarlinkOperationEventRecorder::VERIFICATION_FAILED,
                StarlinkOperationEventRecorder::VERIFICATION_NOT_READ,
            ])],
            // A provider timestamp, exactly as Starlink wrote it: the date a
            // scheduled pause takes effect.
            'details.effective_at' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,7})?)?(Z|[+-]\d{2}:\d{2})$/', 'date'],
            'details.reactivation_path' => ['nullable', Rule::in([
                StarlinkOperationEvent::PATH_ENDED_LINE,
                StarlinkOperationEvent::PATH_STANDBY,
            ])],
            // A data-block change (2026-11-11): which of Starlink's two paths,
            // whether it applied to THIS cycle, and the target blocks as the
            // request named them — product ids and counts, nothing else.
            'details.change_path' => ['nullable', Rule::in([
                StarlinkOperationEvent::CHANGE_PATH_RECURRING_DATA,
                StarlinkOperationEvent::CHANGE_PATH_BULK_RESERVED,
            ])],
            'details.apply_to_current_month' => ['nullable', 'boolean'],
            'details.data_blocks' => ['nullable', 'array', 'max:8'],
            'details.data_blocks.*' => ['array:product_id,count'],
            'details.data_blocks.*.product_id' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9-]{0,127}$/'],
            'details.data_blocks.*.count' => ['required', 'integer', 'between:0,40'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('operation') !== StarlinkOperationEvent::OP_BILLING_CONTACT_REPLACE) {
                return;
            }
            if ($this->input('source') !== StarlinkOperationEvent::SOURCE_EXTENSION) {
                $validator->errors()->add('source', 'Replacement is an extension operation, not a page observation.');
            }
            if ($this->input('result') === StarlinkOperationEvent::RESULT_SUCCESS
                && ! ($this->input('details.replacement_create_accepted') === true
                    && $this->input('details.replacement_delete_accepted') === true
                    && $this->input('details.replacement_readback_verified') === true
                    && $this->input('details.replacement_recovered') === false)) {
                $validator->errors()->add('result', 'Readback alone does not prove this attempt performed the replacement.');
            }
        });
    }

    protected function prepareForValidation(): void
    {
        $refused = array_values(array_intersect(array_keys($this->all()), self::CLIENT_DERIVED));
        if ($refused !== []) {
            throw new HttpResponseException(response()->json([
                'code' => 'validation_error',
                'message' => __('platform.validation_error'),
                'errors' => array_fill_keys($refused, ['This value is decided by the server and may not be sent.']),
            ], 422));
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
