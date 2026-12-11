<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Partial update. account_number and device_type are absent on purpose:
 * account_number is the immutable business key, and device_type is bound to the
 * account-number grammar, so changing either is a create-and-migrate operation
 * rather than an edit.
 */
final class UpdateStarlinkAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'account_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'type' => ['sometimes', 'nullable', 'string', 'max:120'],
            'serial_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'kit_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ut_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'acc_number' => ['sometimes', 'nullable', 'string', 'max:255'],

            'ownership_type' => ['sometimes', 'nullable', 'string', 'max:120'],
            'payment_due_date' => ['sometimes', 'nullable', 'date'],
            'payment_date' => ['sometimes', 'nullable', 'string', 'max:64'],

            'financial_status' => ['sometimes', 'nullable', 'string', 'max:120'],
            'billing_account' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ameen_code' => ['sometimes', 'nullable', 'string', 'max:255'],

            /*
             * A domain transition, not a column, so the controller hands it to
             * the service that owns it. It was missing from this list entirely
             * while the edit form rendered, hydrated and posted it — so the
             * field validated away silently, the endpoint answered 200, and the
             * status the operator picked was never stored.
             */
            'service_status' => ['sometimes', 'nullable', 'string', 'max:120'],

            /*
             * All three present together or none of them, and `null` is a value
             * here: three nulls is how a request says "detach this account",
             * which is a different act from staying silent. Silence preserves
             * whatever the row already carries — including the incomplete
             * hierarchies history left behind, which must never hold an
             * unrelated edit hostage.
             *
             * Consistency of a submitted trio is still checked in the service.
             */
            'classification_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'entity_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'distribution_place_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
