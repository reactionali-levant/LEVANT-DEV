<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\AvailabilityStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\StarlinkAccount;
use Illuminate\Validation\Rule;

/**
 * The account table's filters, and which of them a person may supply.
 *
 * One list for the table and its export, so neither can drop a filter the
 * other applies: the export kept a shorter list, `validate()` returns only
 * the keys it has rules for, and a table narrowed by ownership or a date
 * downloaded every row in scope (found 2026-11-14).
 *
 * A filter is a question about the fields its predicate reads, and a result
 * that changes with the answer discloses it, row by row. So each filter names
 * those fields (`READS`), and a person may supply it only when their account
 * projection carries every one of them — the payload `StarlinkAccountResource`
 * builds for them, not merely the columns their table draws. A sender or a
 * classification supervisor reads the restricted projection whatever
 * permission rows they hold, so `origin`, the inventory predicates and
 * `financial_status` are closed to them even with a sensitive-fields grant;
 * on the full projection only the sensitive fields wait on that grant.
 *
 * Refused by name (`prohibited`, so `validation_error` with the key in
 * `errors`) — never dropped. A dropped filter answers with every row in scope,
 * which reads as "the filter matched them all" (review of #144, 2026-11-14).
 */
final readonly class AccountListFilters
{
    /**
     * Each filter, and the account payload fields its predicate reads.
     * Composite predicates name every field they test.
     *
     * @var array<string,list<string>>
     */
    public const READS = [
        'classification_id' => ['classification_name'],
        'entity_id' => ['entity_name'],
        'distribution_place_id' => ['distribution_place_name'],
        'commercial_plan_id' => ['commercial_plan'],
        'allocation_status' => ['allocation_status'],
        'availability_status' => ['availability_status'],
        'device_type' => ['device_type'],
        'service_status' => ['service_status'],
        'type' => ['type'],
        'financial_status' => ['financial_status'],
        'origin' => ['origin'],
        'is_active' => ['is_active'],
        'has_unresolved_hierarchy' => ['pending_classification_name', 'pending_entity_name', 'pending_distribution_place_name'],
        'has_notes' => ['notes'],
        'has_row_color' => ['row_color'],
        'has_active_job' => ['active_activation'],
        'missing_inventory_data' => ['device_type', 'classification_name', 'allocation_order'],
        'missing_classification' => ['classification_name'],
        'missing_allocation_order' => ['allocation_order'],
        'missing_device_type' => ['device_type'],
        'pending_classification_key' => ['pending_classification_hash'],
        'ownership_type' => ['ownership_type'],
        'payment_due_date' => ['payment_due_date'],
        'payment_date' => ['payment_date'],
    ];

    public function __construct(private AccountCapabilities $capabilities) {}

    /**
     * The validation rules for this person: every filter, with the ones their
     * projection cannot read made `prohibited`.
     *
     * @return array<string,list<mixed>>
     */
    public function rulesFor(User $actor): array
    {
        $rules = self::rules();
        foreach (self::READS as $key => $fields) {
            if (! $this->readable($actor, $fields)) {
                // prohibited accepts empty arrays. Keep the type rules too:
                // [] must not survive validation and become a false predicate
                // on hidden fields; nullable still permits a harmless null.
                $rules[$key][] = 'prohibited';
            }
        }

        return $rules;
    }

    /**
     * The filter keys this person may supply — the page's hint for which
     * controls to draw. `search` is everyone's; what it matches is not
     * (`searchesPendingNames`).
     *
     * @return list<string>
     */
    public function allowedFor(User $actor): array
    {
        return ['search', ...array_keys(array_filter(
            self::READS,
            fn (array $fields): bool => $this->readable($actor, $fields),
        ))];
    }

    /**
     * Whether the free-text search may match the pending (unresolved) import
     * names, which only the full projection carries.
     */
    public function searchesPendingNames(User $actor): bool
    {
        return ! $this->capabilities->isRestricted($actor);
    }

    /** @param  list<string>  $fields */
    private function readable(User $actor, array $fields): bool
    {
        if ($this->capabilities->isRestricted($actor)) {
            return array_diff($fields, $this->capabilities->restrictedFields()) === [];
        }

        return $this->capabilities->canViewSensitive($actor)
            || array_intersect($fields, StarlinkAccount::SENSITIVE_FIELDS) === [];
    }

    /** @return array<string,list<mixed>> */
    private static function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:120'],
            'classification_id' => ['nullable', 'integer', 'min:1'],
            'commercial_plan_id' => ['nullable', 'integer', 'min:1'],
            'entity_id' => ['nullable', 'integer', 'min:1'],
            'distribution_place_id' => ['nullable', 'integer', 'min:1'],
            'allocation_status' => ['nullable', Rule::in(array_column(AllocationStatus::cases(), 'value'))],
            'availability_status' => ['nullable', Rule::in(array_column(AvailabilityStatus::cases(), 'value'))],
            'device_type' => ['nullable', Rule::in(array_column(DeviceType::cases(), 'value'))],
            'service_status' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', 'string', 'max:120'],
            'financial_status' => ['nullable', 'string', 'max:120'],
            'origin' => ['nullable', 'string', 'max:24'],
            'is_active' => ['nullable', 'boolean'],
            'has_unresolved_hierarchy' => ['nullable', 'boolean'],
            'has_notes' => ['nullable', 'boolean'],
            'has_row_color' => ['nullable', 'boolean'],
            // Pre-existing inventory filters — still consumed by the pending
            // classification workflow and the inventory readiness views.
            'has_active_job' => ['nullable', 'boolean'],
            'missing_inventory_data' => ['nullable', 'boolean'],
            'missing_classification' => ['nullable', 'boolean'],
            'missing_allocation_order' => ['nullable', 'boolean'],
            'missing_device_type' => ['nullable', 'boolean'],
            'pending_classification_key' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'ownership_type' => ['nullable', 'string', 'max:120'],
            'payment_due_date' => ['nullable', 'date_format:Y-m-d'],
            'payment_date' => ['nullable', 'string', 'max:32'],
        ];
    }
}
