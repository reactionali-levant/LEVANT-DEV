<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The hierarchy names a workbook selection carries, and nothing else.
 *
 * Three names per row and an optional row number. No ids: the server resolves
 * and creates every record, so a client that could name one could ask for a
 * link into a branch it never saw. No `is_active`, no codes, no short names —
 * those are master-data decisions made on the master-data pages.
 *
 * `row` is accepted and is deliberately not authority for anything. It is
 * carried back in a refusal so the operator can find the line in their sheet;
 * the planner deduplicates and resolves on names alone.
 */
final class ReferenceDataRequest extends FormRequest
{
    /** How many rows one selection may carry, matching the sync's own ceiling. */
    public const MAX_ROWS = 200;

    /** Coarse only. The person's create permissions are checked in the planner. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'rows' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            'rows.*' => ['array'],
            // Nullable throughout: a selection legitimately mixes complete
            // triples with classification-only rows and with blank ones. Which
            // combinations are COHERENT is a domain question, answered by the
            // planner with a named per-row refusal rather than by a rule that
            // can only say "invalid".
            'rows.*.classification_name' => ['nullable', 'string', 'max:160'],
            'rows.*.entity_name' => ['nullable', 'string', 'max:160'],
            'rows.*.distribution_place_name' => ['nullable', 'string', 'max:160'],
            'rows.*.row' => ['nullable', 'integer', 'min:1'],
        ];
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
