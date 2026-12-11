<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class MapPendingClassificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * `intake_party_id` is accepted as a deprecated alias for one release so a
     * client cached mid-deploy keeps working. It is normalised away in
     * prepareForValidation and removed with the contract release.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->has('classification_id') && $this->has('intake_party_id')) {
            $this->merge(['classification_id' => $this->input('intake_party_id')]);
        }
    }

    /** @return array<string,array<int,string>> */
    public function rules(): array
    {
        return [
            'pending_key' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'classification_id' => ['required', 'integer', 'min:1'],
            'intake_party_id' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
