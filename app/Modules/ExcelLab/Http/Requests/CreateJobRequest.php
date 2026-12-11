<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Requests;

use App\Modules\ExcelLab\Services\Formats\FormatRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates uploads for POST /api/excel-lab/jobs.
 *
 * Authorization is layered: middleware (`auth + 2fa.verified +
 * 2fa.fresh:15 + throttle`) plus a service-layer permission check
 * inside the controller.
 *
 * The format key drives the rest of the validation:
 *   - `accept()` defines the extension allow-list for the input file.
 *   - `needsReferenceWorkbook()` decides whether `reference` is required.
 *
 * Size caps come from config('excel_lab.quotas.*'); validation runs
 * before any temp file is moved out of PHP's request-scoped storage.
 */
final class CreateJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $registry = app(FormatRegistry::class);
        $formatKey = (string) $this->input('format_key', '');
        $maxKb = (int) ceil(((int) config('excel_lab.quotas.max_input_size_bytes', 25 * 1024 * 1024)) / 1024);

        $inputExtensions = ['txt', 'xlsx'];
        $needsReference = false;

        if ($formatKey !== '' && $registry->has($formatKey)) {
            $format = $registry->get($formatKey);
            $inputExtensions = $format->accept();
            $needsReference = $format->needsReferenceWorkbook();
        }

        $rules = [
            'format_key' => [
                'required', 'string', 'max:64',
                Rule::in($registry->keys()),
            ],
            'input' => [
                'required', 'file',
                'max:' . $maxKb,
                'mimes:' . implode(',', $inputExtensions),
            ],
            'retain_input' => ['nullable', 'boolean'],
        ];

        if ($needsReference) {
            $rules['reference'] = [
                'required', 'file',
                'max:' . $maxKb,
                'mimes:xlsx',
            ];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'format_key.required' => __('platform.validation.required'),
            'format_key.in'       => __('platform.validation.invalid_value'),
            'input.required'      => __('platform.validation.required'),
            'input.file'          => __('platform.validation.invalid_file'),
            'input.max'           => __('platform.validation.file_too_large'),
            'input.mimes'         => __('platform.validation.invalid_file_type'),
            'reference.required'  => __('platform.validation.required'),
            'reference.file'      => __('platform.validation.invalid_file'),
            'reference.max'       => __('platform.validation.file_too_large'),
            'reference.mimes'     => __('platform.validation.invalid_file_type'),
        ];
    }

    public function shouldRetainInput(): bool
    {
        return (bool) $this->boolean('retain_input', false);
    }
}
