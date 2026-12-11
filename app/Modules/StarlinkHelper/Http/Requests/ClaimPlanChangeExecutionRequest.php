<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * The Extension asks LEVANT for the right to send ONE «تغيير الباقة» write.
 *
 * The page's evidence names the account, exactly as account-context and a
 * billing reservation take it (the login required, the device as
 * validation). The request is LOCATED by its reference, and the employee's
 * confirmation is described by the revision and the pair the dialog showed —
 * all three are expectations the server compares with the row under its lock,
 * never values it writes or trusts. Anything only the server may say — which
 * account, which request row, which execution — is refused by name.
 *
 * The two PRODUCTS the write names travel too (0.10.8): the line's own and the
 * target, each with Starlink's own words for it. The server classifies them
 * exactly as account-context does (`ProviderPlanValue::classify`) and grants
 * nothing unless both are ids it KNOWS as the confirmed pair — a product it
 * recognises only from the words is never written to, whatever the Extension
 * decided. The pinned service-line id and subscription reference bind the
 * grant and any later provider read to the same line. The words are evidence,
 * never authority: without them a product is classified by its id alone,
 * which only narrows.
 */
final class ClaimPlanChangeExecutionRequest extends FormRequest
{
    public const SERVER_DERIVED = [
        ...OperationsAccountContextRequest::SERVER_DERIVED,
        'submission_id', 'execution_id', 'correlation_id', 'state', 'executed_by_user_id', 'active_slot',
        // A data-block grant's own answer (2026-10-31): its kind, the blocks it
        // may write, the base, the pool and the configurations are LEVANT's,
        // decided from the request's frozen quote — never the client's word.
        'data_blocks', 'blocks', 'target_blocks', 'execution_kind', 'base_product_id', 'data_pool_id',
        'current_configuration_id', 'target_configuration_id', 'quote_id', 'commercial_price_quote_id',
    ];

    /** A Starlink product id as change-options names one; the worker sends nothing else. */
    public const PRODUCT_ID = '/^[a-z0-9][a-z0-9-]{0,127}$/';

    /** Coarse only. The person, the account and the request are decided in the controller and the service. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string,mixed>
     */
    public function rules(): array
    {
        $commercial = $this->has('current_plan_id') || $this->has('target_plan_id');

        return [
            'alias_evidence' => ['present', 'array', 'max:10'],
            'alias_evidence.*.source' => ['required', 'string', 'regex:/^[a-z_]{1,32}$/'],
            'alias_evidence.*.email' => ['required', 'string', 'max:254'],
            'dish_serial_number' => ['nullable', 'string', 'max:64'],
            'kit_number' => ['nullable', 'string', 'max:64'],
            'user_terminal_id' => ['nullable', 'string', 'max:64'],
            'account_reference_id' => ['nullable', 'string', 'max:64'],

            'request_reference' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{1,32}$/'],
            'command_revision' => ['required', 'integer', 'min:0', 'max:1000000'],
            'current_package' => [$commercial ? 'prohibited' : 'required', 'string', Rule::in(['100gb', 'unlimited'])],
            'target_package' => [$commercial ? 'prohibited' : 'required', 'string', Rule::in(['100gb', 'unlimited']), 'different:current_package'],
            'current_plan_id' => [$commercial ? 'required' : 'prohibited', 'integer', 'min:1'],
            // The same plan twice is a change of a data-block plan's monthly
            // blocks (2026-10-31); whether the request IS one, the service
            // decides under its lock — never this shape alone.
            'target_plan_id' => [$commercial ? 'required' : 'prohibited', 'integer', 'min:1'],
            'eligibility' => [$commercial ? 'required' : 'prohibited', 'array:observed_at,timing,effective_at,active,is_paused,is_suspended,pending_product_id,delayed_product_id,data_pool_id'],
            'eligibility.observed_at' => ['required_with:eligibility', 'date'],
            'eligibility.timing' => ['required_with:eligibility', Rule::in(['immediate', 'next_cycle'])],
            'eligibility.effective_at' => ['present_with:eligibility', 'nullable', 'date'],
            'eligibility.active' => ['required_with:eligibility', 'boolean'],
            'eligibility.is_paused' => ['required_with:eligibility', 'boolean'],
            'eligibility.is_suspended' => ['required_with:eligibility', 'boolean'],
            'eligibility.pending_product_id' => ['present_with:eligibility', 'nullable', 'string', 'regex:'.self::PRODUCT_ID],
            'eligibility.delayed_product_id' => ['present_with:eligibility', 'nullable', 'string', 'regex:'.self::PRODUCT_ID],
            // A data-block claim's pool, as the line read it: null for a line
            // without one. The Extension sends it only with a data-block
            // request; a fixed claim ignores it, and a switch REQUIRES the key.
            'eligibility.data_pool_id' => ['nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/'],
            'current_product_id' => ['required', 'string', 'regex:'.self::PRODUCT_ID],
            // A legacy pair is always two products. A commercial claim may name
            // one twice — a change of a Priority line's monthly blocks keeps
            // its base — and the service refuses the same product for any
            // other change, under its lock (2026-10-31).
            'target_product_id' => ['required', 'string', 'regex:'.self::PRODUCT_ID, ...($commercial ? [] : ['different:current_product_id'])],
            'current_product_description' => ['nullable', 'string', 'max:255'],
            'target_product_description' => ['nullable', 'string', 'max:255'],
            'service_line_id' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/'],
            'subscription_reference_id' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/'],
        ];
    }

    /** @return list<string> */
    public function aliasEmails(): array
    {
        $evidence = $this->validated('alias_evidence');

        return array_values(array_map(static fn (array $item): string => (string) $item['email'], (array) $evidence));
    }

    protected function prepareForValidation(): void
    {
        foreach (self::SERVER_DERIVED as $key) {
            if ($this->has($key)) {
                throw new HttpResponseException(response()->json([
                    'code' => 'validation_error',
                    'message' => __('platform.validation_error'),
                    'errors' => [$key => ['The server derives this; it may not be sent.']],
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
