<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Finance's half of the invoice-evidence upload.
 *
 * Deliberately a separate request class from the supplier's
 * `UploadInvoiceEvidenceRequest` rather than a shared one with an optional
 * field. The two callers differ in exactly the thing that authorises them: the
 * supplier names a mailbox and is bound to its billing family, while Finance
 * names only a date and is bound by a permission over the whole estate. One
 * class with a nullable `provider_billing_email` would have made the mailbox
 * gate look optional, and an optional authorization gate is one somebody
 * eventually skips.
 *
 * The `mimes` rule is a cheap first pass, not the decision. Laravel's allow-list
 * is written in extensions, and an extension allow-list is what accepts
 * `invoice.png` containing HTML. `ProviderInvoiceImageValidator` reads the bytes
 * twice — `finfo` and `getimagesize()` — and that is the gate that matters.
 */
final class UploadFinanceInvoiceEvidenceRequest extends FormRequest
{
    /** Coarse only. `provider-billing.evidence.manage` is checked in the controller. */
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
            // The billing DATE the images belong to. The same key the supplier's
            // upload and the ledger's `due_date` use, so both sources land in
            // one daily set.
            'evidence_date' => ['required', 'date_format:Y-m-d'],

            'images' => [
                'required',
                'array',
                'min:1',
                'max:'.(int) config('accounts.provider_billing.evidence.max_files_per_upload', 20),
            ],
            'images.*' => ['required', 'file', 'mimes:jpeg,jpg,png,webp', 'max:'.$maxKilobytes],
        ];
    }

    protected function prepareForValidation(): void
    {
        /*
         * Refused rather than ignored.
         *
         * `billing_day` is derived from the date server-side; a client that
         * could name it could file an image under a family the date does not
         * belong to. `provider_billing_email` is refused too — a Finance upload
         * is authorised by permission, and accepting a mailbox here would
         * invite somebody to later "check" it and turn a permission gate into a
         * claim gate. The rest are facts about bytes with no client-supplied
         * form at all.
         */
        foreach ([
            'billing_day', 'provider_billing_email', 'disk_path', 'path',
            'sha256', 'public_id', 'uploaded_by', 'uploaded_by_user_id',
        ] as $forbidden) {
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
