<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Resources;

use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\ProviderServiceScheduleService;
use App\Modules\Accounts\ValueObjects\AccountPlanPresentation;
use App\Modules\Accounts\ValueObjects\AccountPlanSellPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The unified account as the SPA sees it.
 *
 * Sensitive fields are OMITTED — not nulled — when the viewer lacks
 * starlink-accounts.sensitive-fields.view, so their absence carries no
 * information and the client cannot infer them from a null.
 */
final class StarlinkAccountResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        $capabilities = app(AccountCapabilities::class);

        // A classification supervisor and a sender get a different payload, not
        // a filtered one. It is BUILT from the allow-list rather than built in
        // full and trimmed, so a field added below tomorrow cannot leak into it
        // by being forgotten in a removal step.
        if ($capabilities->isRestricted($request->user())) {
            return $this->restricted();
        }

        $payload = [
            'id' => $this->id,

            // Identity
            'account_number' => $this->account_number,
            'account_name' => $this->account_name,
            'type' => $this->type,
            'device_type' => $this->device_type?->value,
            'serial_number' => $this->serial_number,
            'kit_number' => $this->kit_number,
            'ut_number' => $this->ut_number,
            'acc_number' => $this->acc_number,

            // Operational hierarchy — canonical names, never bare ids alone.
            'classification_id' => $this->classification_id,
            'classification_name' => $this->classificationRecord?->name,
            'classification_is_active' => $this->classificationRecord?->is_active,
            'entity_id' => $this->entity_id,
            'entity_name' => $this->entityRecord?->name,
            'entity_is_active' => $this->entityRecord?->is_active,
            'distribution_place_id' => $this->distribution_place_id,
            'distribution_place_name' => $this->distributionPlaceRecord?->name,
            'distribution_place_is_active' => $this->distributionPlaceRecord?->is_active,

            // Unresolved imported values awaiting a human mapping.
            'pending_classification_name' => $this->pending_classification_name,
            'pending_classification_hash' => $this->pending_classification_hash,
            'pending_entity_name' => $this->pending_entity_name,
            'pending_entity_hash' => $this->pending_entity_hash,
            'pending_distribution_place_name' => $this->pending_distribution_place_name,
            'pending_distribution_place_hash' => $this->pending_distribution_place_hash,
            'has_unresolved_hierarchy' => $this->hasUnresolvedHierarchy(),

            // Inventory / activation
            'intake_party_id' => $this->intake_party_id,
            'intake_party_name' => $this->classification?->name,
            'allocation_status' => $this->allocation_status->value,
            'allocation_order' => $this->allocation_order,
            /*
             * Why the queue action is offered or refused, decided on the
             * server.
             *
             * The client renders the reason it is given; it does not work out
             * eligibility from the columns above. Two implementations of
             * "may this row join the queue" is one more than the number of
             * answers there can be.
             */
            'inventory_service_status' => $this->inventory_service_status,
            'reserved_at' => $this->reserved_at?->toISOString(),
            'activated_at' => $this->activated_at?->toISOString(),
            'active_activation' => $this->activeActivationJob === null ? null : [
                'job_id' => $this->activeActivationJob->id,
                'reference' => $this->activeActivationJob->submission?->reference,
                'status' => $this->activeActivationJob->status->value,
            ],

            // Operational state
            'availability_status' => $this->availability_status?->value,
            'service_status' => $this->service_status,
            'service_end_schedule' => app(ProviderServiceScheduleService::class)->forAccount($this->resource),
            // Keep the legacy key for compatibility; the linked catalog owns the displayed name.
            'package' => $this->package,
            'package_label' => AccountPlanPresentation::label($this->resource),
            'commercial_plan' => AccountPlanPresentation::plan($this->resource),
            'ownership_type' => $this->ownership_type,
            'is_active' => (bool) $this->is_active,
            'origin' => $this->origin,

            // Manual operator data
            'notes' => $this->notes,
            'has_notes' => $this->notes !== null && trim((string) $this->notes) !== '',
            'row_color' => $this->row_color,

            // Payment dates are not sensitive — the Levant Link bot surfaced
            // them to every authorised user. Only the three fields below are.
            'payment_due_date' => $this->payment_due_date?->toDateString(),
            'payment_date' => $this->payment_date,

            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];

        if ($capabilities->canViewSensitive($request->user())) {
            $payload['financial_status'] = $this->financial_status;
            // A plain number. It used to be sent as an amount/currency pair;
            // currency was removed from this field entirely, and the key is
            // gone rather than nulled so no client can keep reading it.
            $payload['financial_value_amount'] = $this->financial_value_amount;
            $payload['plan_sell_price'] = AccountPlanSellPrice::of($this->resource);
            $payload['billing_account'] = $this->billing_account;
            $payload['ameen_code'] = $this->ameen_code;
        }

        return $payload;
    }

    /**
     * The fields a scoped role may see, plus the record's own id.
     *
     * Every key here appears in AccountCapabilities::RESTRICTED_FIELDS, and a
     * test asserts the two lists match exactly — so the allow-list and the
     * payload cannot drift apart. (No count is named on purpose: the test, not
     * a number in this sentence, is what keeps the two in step.)
     *
     * @return array<string,mixed>
     */
    private function restricted(): array
    {
        return [
            'id' => $this->id,
            'account_number' => $this->account_number,
            'type' => $this->type,
            'account_name' => $this->account_name,
            'serial_number' => $this->serial_number,
            'kit_number' => $this->kit_number,
            'ut_number' => $this->ut_number,
            'acc_number' => $this->acc_number,
            // Names only. An id would let a client address a hierarchy record
            // it has no business reading, and the name is what the row is for.
            'classification_name' => $this->classificationRecord?->name,
            'entity_name' => $this->entityRecord?->name,
            'distribution_place_name' => $this->distributionPlaceRecord?->name,
            'payment_due_date' => $this->payment_due_date?->toDateString(),
            'payment_date' => $this->payment_date,
            'ownership_type' => $this->ownership_type,
            'notes' => $this->notes,
            /*
             * Three operational fields the owner added for scoped viewers.
             *
             * A sender or a supervisor answering "is this dish running, on what
             * plan, since when" had to ask somebody. None of the three is a
             * permission to CHANGE anything — the edit routes keep their own
             * checks — and none of them is financial: `financial_status`,
             * `financial_value_amount`, `billing_account` and `ameen_code` stay
             * exactly where they were, behind their existing permissions.
             */
            'service_status' => $this->service_status,
            'package' => $this->package,
            'package_label' => AccountPlanPresentation::label($this->resource),
            'commercial_plan' => AccountPlanPresentation::plan($this->resource),
            'activated_at' => $this->activated_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
