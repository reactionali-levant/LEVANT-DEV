<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The account edit form's plan change.
 *
 * The caller names the target plan and confirms the price it was shown, and
 * sends back the plan fields the warning was drawn from (compare-and-set). The
 * moment the change takes effect is the server's: a client that sends one is
 * refused by name, so no plan is ever backdated from the form.
 */
final class ChangeAccountCommercialPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Decided by AccountCommercialPlanChange::mayChange() on every write.
        return true;
    }

    /** @return array<string,array<int,string>> */
    public function rules(): array
    {
        return [
            'commercial_plan_id' => ['required', 'integer', 'min:1'],
            'commercial_plan_price_id' => ['required', 'integer', 'min:1'],
            'expected_commercial_plan_id' => ['present', 'nullable', 'integer', 'min:1'],
            'expected_commercial_plan_price_id' => ['present', 'nullable', 'integer', 'min:1'],
            'expected_commercial_price_quote_id' => ['present', 'nullable', 'integer', 'min:1'],
            'effective_from' => ['prohibited'],
            'effective_at' => ['prohibited'],
        ];
    }
}
