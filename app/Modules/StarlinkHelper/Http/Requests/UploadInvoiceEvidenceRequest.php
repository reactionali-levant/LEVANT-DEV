<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * A day's invoice screenshots.
 *
 * The shape is three things: which day, which mailbox the supplier is signed in
 * as, and the files. Everything else about the stored record — the path, the
 * name, the billing day, the digest — is decided server-side from the bytes and
 * from the authorised mailbox key.
 *
 * The `mimes` rule here is a cheap first pass, not the decision. Laravel's
 * `mimes` guesses from content but its allow-list is written in extensions, and
 * an allow-list of extensions is what accepts `invoice.png` containing HTML.
 * `ProviderInvoiceImageValidator` reads the actual bytes twice — `finfo` and
 * `getimagesize()` — and that is the gate that matters. This rule exists to
 * reject the obvious cases before a file is opened at all.
 */
final class UploadInvoiceEvidenceRequest extends FormRequest
{
    /** Coarse only. The person, the mailbox and the date are authorised in the controller. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $maxKilobytes = (int) ceil(
            ((int) config('accounts.provider_billing.evidence.max_bytes', 10 * 1024 * 1024)) / 1024,
        );

        return [
            // The billing DATE the images belong to — `2026-09-18`, never a
            // bare day, because "day 18" repeats every month.
            'evidence_date' => ['required', 'date_format:Y-m-d'],

            // A CLAIM, resolved against the caller's assignments exactly as it
            // is on the capture route. It never grants anything by itself.
            'provider_billing_email' => ['required', 'string', 'max:190'],

            'images' => [
                'required',
                'array',
                'min:1',
                'max:'.(int) config('accounts.provider_billing.evidence.max_files_per_upload', 20),
            ],
            'images.*' => [
                'required',
                'file',
                'mimes:jpeg,jpg,png,webp',
                'max:'.$maxKilobytes,
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        /*
         * Refused rather than ignored, as everywhere else in this feature.
         *
         * `billing_day` is the one that matters: it is what an upload is
         * authorised against, and it is derived from the mailbox key the server
         * resolved. A client that could name it could write into another
         * family's evidence set. `disk_path`, `sha256` and the rest are server
         * facts about bytes and have no client-supplied form at all.
         */
        foreach (['billing_day', 'disk_path', 'path', 'sha256', 'public_id', 'uploaded_by'] as $forbidden) {
            if ($this->has($forbidden)) {
                throw new HttpResponseException(response()->json([
                    'code' => 'validation_error',
                    'message' => __('platform.validation_error'),
                    'errors' => [$forbidden => [__('platform.validation_error')]],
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
