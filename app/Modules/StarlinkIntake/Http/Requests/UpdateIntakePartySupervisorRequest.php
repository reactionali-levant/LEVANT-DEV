<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Requests;

use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateIntakePartySupervisorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $id = (int) $this->route('id');
        $current = $id > 0 ? IntakePartySupervisor::find($id) : null;
        $partyId = $this->input('party_id', $current?->intake_party_id);

        return [
            'party_id' => ['sometimes', 'integer', 'exists:intake_parties,id'],
            'name' => ['sometimes', 'string', 'max:120'],
            'telegram_id' => [
                'sometimes', 'string', 'regex:/^-?\d{1,32}$/',
                Rule::unique('intake_party_supervisors', 'telegram_id')
                    ->where('intake_party_id', $partyId)
                    ->ignore($id),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
