<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Enums\DeviceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shape validation only. Whether the actor may create, whether the hierarchy is
 * internally consistent, and whether it is inside their scope are all decided
 * by UnifiedAccountService and HierarchyValidator — never here.
 */
final class StoreStarlinkAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Arabic-Indic (٠-٩) and Persian (۰-۹) digits are the same number.
     *
     * The form is typed on Arabic keyboards, whose digit row produces them, and
     * `AccountNumber` matches ASCII digits only — so «١٢٣٤» was refused as an
     * invalid number. Only digits are folded: an Arabic letter is not a
     * Latin one, and «م» is never read as the Mini prefix.
     */
    protected function prepareForValidation(): void
    {
        $number = $this->input('account_number');
        if (is_string($number)) {
            $this->merge(['account_number' => strtr($number, self::DIGITS)]);
        }
    }

    private const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'account_number' => ['required', 'string', 'max:32'],
            'device_type' => ['required', Rule::in(array_column(DeviceType::cases(), 'value'))],
            'account_name' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'kit_number' => ['nullable', 'string', 'max:255'],
            'ut_number' => ['nullable', 'string', 'max:255'],
            'acc_number' => ['nullable', 'string', 'max:255'],

            'classification_id' => ['required', 'integer', 'min:1'],
            'entity_id' => ['required', 'integer', 'min:1'],
            // Optional: an account may belong to its Entity as a whole. Whether
            // THIS actor may leave it empty is HierarchyValidator's question.
            'distribution_place_id' => ['nullable', 'integer', 'min:1'],

            'service_status' => ['nullable', 'string', 'max:120'],
            'ownership_type' => ['nullable', 'string', 'max:120'],
            'payment_due_date' => ['nullable', 'date'],
            'payment_date' => ['nullable', 'string', 'max:64'],

            'financial_status' => ['nullable', 'string', 'max:120'],
            'billing_account' => ['nullable', 'string', 'max:255'],
            'ameen_code' => ['nullable', 'string', 'max:255'],
        ];
    }
}
