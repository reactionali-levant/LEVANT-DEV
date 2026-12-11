<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates POST /api/excel-lab/inspect.
 *
 * Single XLSX file, capped to the same size budget as inventory uploads.
 * No reference XLSX (the inspector reads only the supplied file).
 */
final class CreateInspectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $maxKb = (int) ceil(((int) config('excel_lab.quotas.max_input_size_bytes', 25 * 1024 * 1024)) / 1024);

        return [
            'input' => [
                'required', 'file',
                'max:' . $maxKb,
                'mimes:xlsx',
            ],
            'retain_input' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'input.required'     => __('platform.validation.required'),
            'input.file'         => __('platform.validation.invalid_file'),
            'input.max'          => __('platform.validation.file_too_large'),
            'input.mimes'        => __('platform.validation.invalid_file_type'),
        ];
    }

    public function shouldRetainInput(): bool
    {
        return (bool) $this->boolean('retain_input', false);
    }
}
