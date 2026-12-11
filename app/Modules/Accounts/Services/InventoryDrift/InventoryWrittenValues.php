<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

/**
 * The column values a record kept of the write it describes, read from the
 * code that writes it.
 *
 * Most records say only WHICH columns a write touched — a provider sync's run
 * and its audit row list field names and never values. A few keep the values,
 * and only those can prove that a value standing in the end export is the one
 * this write left. Each entry below was checked against its writer and is
 * driven through that writer by a test; a column the writer always clears is
 * a recorded null, never a guess. An action not listed proves nothing, and
 * its columns read as unproven — the safe side — so an entry is added only
 * with a test that drives its writer.
 */
final class InventoryWrittenValues
{
    private const LOCATION_IDS = ['classification_id', 'entity_id', 'distribution_place_id'];

    private const PENDING_NAMES = ['pending_classification_name', 'pending_entity_name', 'pending_distribution_place_name'];

    /**
     * @param  array<string,mixed>  $metadata
     * @return array<string,array{from?:scalar|null,to?:scalar|null}>
     */
    public static function fromAudit(string $action, array $metadata): array
    {
        $values = match ($action) {
            // ServiceStatusTransitionService::applyLocked().
            'account.service_status_transitioned' => [
                'service_status' => self::pair($metadata, 'from', 'to'),
            ],
            // ProviderFixedPlanBinding::apply(): `previous` and `binding` are the triple.
            'account.fixed_plan_bound_from_provider_read' => self::columns(InventoryChangePaths::COMMERCIAL,
                is_array($metadata['previous'] ?? null) ? $metadata['previous'] : null,
                is_array($metadata['binding'] ?? null) ? $metadata['binding'] : null),
            // AccountCommercialPlanChange: a fixed plan and its price.
            'account.commercial_plan_set_from_edit' => [
                'commercial_plan_id' => self::pair($metadata, 'previous_plan_id', 'plan_id'),
                'commercial_plan_price_id' => self::pair($metadata, 'previous_price_id', 'price_id'),
            ],
            // BillingAccountAllocator::commit().
            'billing_account.committed' => ['billing_account' => self::pair($metadata, null, 'billing_account')],
            // UnifiedAccountService::changeLocation(): the pending names are cleared with it.
            'account.location_changed' => self::columns(self::LOCATION_IDS,
                is_array($metadata['before'] ?? null) ? $metadata['before'] : null,
                is_array($metadata['after'] ?? null) ? $metadata['after'] : null,
            ) + array_fill_keys(self::PENDING_NAMES, ['to' => null]),
            // UnifiedAccountService::clearLocation(): every level and its pending name, null.
            'account.location_cleared' => self::cleared([...self::LOCATION_IDS, ...self::PENDING_NAMES],
                is_array($metadata['before'] ?? null) ? $metadata['before'] : []),
            // UnifiedAccountService::quickChange(): `before` and `after` keyed by column.
            'account.availability_changed', 'account.notes_changed' => self::columns(
                ['availability_status', 'notes'],
                is_array($metadata['before'] ?? null) ? $metadata['before'] : null,
                is_array($metadata['after'] ?? null) ? $metadata['after'] : null,
            ),
            default => [],
        };

        return array_filter($values, static fn (array $pair): bool => $pair !== []);
    }

    /**
     * A plan-history period: the state it starts (AccountCommercialPlanHistory
     * reads it off the account it has just written).
     *
     * @return array<string,array{to:int|null}>
     */
    public static function fromPeriod(object $row): array
    {
        $out = [];
        foreach (InventoryChangePaths::COMMERCIAL as $column) {
            $value = $row->{$column} ?? null;
            $out[$column] = ['to' => $value === null ? null : (int) $value];
        }

        return $out;
    }

    /**
     * A key the record lacks is no evidence of anything.
     *
     * @param  array<string,mixed>  $metadata
     * @return array{from?:scalar|null,to?:scalar|null}
     */
    private static function pair(array $metadata, ?string $fromKey, string $toKey): array
    {
        $out = [];
        if ($fromKey !== null && array_key_exists($fromKey, $metadata) && self::isValue($metadata[$fromKey])) {
            $out['from'] = $metadata[$fromKey];
        }
        if (array_key_exists($toKey, $metadata) && self::isValue($metadata[$toKey])) {
            $out['to'] = $metadata[$toKey];
        }

        return $out;
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string,mixed>|null  $before
     * @param  array<string,mixed>|null  $after
     * @return array<string,array{from?:scalar|null,to?:scalar|null}>
     */
    private static function columns(array $columns, ?array $before, ?array $after): array
    {
        $out = [];
        foreach ($columns as $column) {
            $pair = [];
            if ($before !== null && array_key_exists($column, $before) && self::isValue($before[$column])) {
                $pair['from'] = $before[$column];
            }
            if ($after !== null && array_key_exists($column, $after) && self::isValue($after[$column])) {
                $pair['to'] = $after[$column];
            }
            if ($pair !== []) {
                $out[$column] = $pair;
            }
        }

        return $out;
    }

    /**
     * Columns the writer sets to null, and what each held before when the record kept it.
     *
     * @param  list<string>  $columns
     * @param  array<string,mixed>  $before
     * @return array<string,array{from?:scalar|null,to:null}>
     */
    private static function cleared(array $columns, array $before): array
    {
        $out = [];
        foreach ($columns as $column) {
            $out[$column] = (array_key_exists($column, $before) && self::isValue($before[$column]) ? ['from' => $before[$column]] : []) + ['to' => null];
        }

        return $out;
    }

    private static function isValue(mixed $value): bool
    {
        return $value === null || is_scalar($value);
    }
}
