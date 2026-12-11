<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Requests;

use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeExecutionService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * What Starlink answered the one write an execution granted: verified (read
 * back), refused (a definite answer that changed nothing), or
 * verification_unknown. `details` is a closed object, as on the operation
 * events: a provider response or a header has no key to arrive under.
 */
final class ReportPlanChangeExecutionRequest extends FormRequest
{
    private const CODE = 'regex:/^[A-Za-z0-9_.:-]{1,64}$/';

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
            'outcome' => ['required', 'string', Rule::in(PlanChangeExecutionService::OUTCOMES)],
            'details' => ['nullable', 'array:http_status,provider_error_codes'],
            'details.http_status' => ['nullable', 'integer', 'between:100,599'],
            'details.provider_error_codes' => ['nullable', 'array', 'max:5'],
            'details.provider_error_codes.*' => ['string', self::CODE],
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
