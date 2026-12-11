<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

use App\Modules\Accounts\Services\ProviderDetailsWriter;

/**
 * What an audit action says about the account it names, read from the code
 * that writes it.
 *
 * Three answers. A CHANGE may have written the account row (or, for the few
 * listed, the account's line). An OBSERVATION names the account and writes
 * nothing to it — each one was checked against its writer. Anything else is
 * treated as a change under its own action name: an action added tomorrow is
 * reported, never silently read as harmless.
 *
 * And a separate list: GLOBAL actions write accounts WITHOUT naming them —
 * counts only, or no row at all. They cannot be attributed to an account, so
 * the report lists them and marks every account scanned before them as not
 * known to be unchanged.
 */
final class InventoryChangePaths
{
    public const COMMERCIAL = ['commercial_plan_id', 'commercial_plan_price_id', 'commercial_price_quote_id'];

    public const LOCATION = [
        'classification_id', 'entity_id', 'distribution_place_id',
        'pending_classification_name', 'pending_classification_hash',
        'pending_entity_name', 'pending_entity_hash',
        'pending_distribution_place_name', 'pending_distribution_place_hash',
    ];

    /**
     * action → [path, fields]. `fields` null: the action may write any column.
     * A string: the metadata key that lists the columns it wrote.
     */
    private const CHANGES = [
        'account.created' => ['web_create', null],
        'account.updated' => ['web_edit', 'changed'],
        'account.location_changed' => ['web_location', self::LOCATION],
        'account.location_cleared' => ['web_location', self::LOCATION],
        'account.archived' => ['web_archive', ['is_active']],
        'account.deleted' => ['web_delete', null],
        'account.availability_changed' => ['web_availability', ['availability_status']],
        'account.notes_changed' => ['web_notes', ['notes']],
        'account.service_status_transitioned' => ['service_status', ['service_status']],
        'account.commercial_plan_set_from_edit' => ['plan_edit', self::COMMERCIAL],
        'account.commercial_plan_applied' => ['plan_change_execution', self::COMMERCIAL],
        'account.commercial_plan_set_manually' => ['plan_change_completion', self::COMMERCIAL],
        'account.legacy_package_set_manually' => ['plan_change_completion', [...self::COMMERCIAL, 'package', 'manual_package_confirmed_at']],
        'account.legacy_package_set_from_verified_execution' => ['plan_change_completion', [...self::COMMERCIAL, 'package', 'manual_package_confirmed_at']],
        'account.fixed_plan_bound_from_provider_read' => ['fixed_plan_binding', self::COMMERCIAL],
        'account.legacy_commercial_plan_linked' => ['legacy_plan_backfill', self::COMMERCIAL],
        // Provider Sync's own audit row beside its run; a sync that wrote no
        // column is an observation (see `changeFromList`).
        'provider_sync.synced' => ['provider_sync', 'changed_fields'],
        'billing_account.committed' => ['billing_allocator', ['billing_account']],
        // Through ProviderDetailsWriter, which refuses any other column.
        'activation.data_entry.completed' => ['data_entry', ProviderDetailsWriter::WRITABLE],
        'intake.activation.completed' => ['activation_completed', null],
        'intake.activation.account_activated' => ['activation_completed', null],
        'intake.activation.failed' => ['activation_failed', null],
        'intake.activation.account_released' => ['activation_failed', null],
        'intake.activation.email_used' => ['activation_rollover', ['service_status', 'notes']],
        'intake.request.completed' => ['request_completion', 'account_fields'],
    ];

    /**
     * Name an account, write nothing to its row or line. Each checked in its
     * writer: reading rows, reservation/job/task/execution rows, replays,
     * provider readings kept in their own tables.
     */
    private const OBSERVATIONS = [
        'account.bulk_edited',               // context only: its per-row audits are the changes (relabelled bulk_edit)
        'account.bulk_edit_already_applied', // a replay writes nothing
        'account.provider_plan_identity_read',
        'account.provider_data_pool_read',
        'account.fixed_plan_upgrade_reviewed', // records a review; the binding is its own audit
        'provider_sync.shadow_evaluated',
        'billing_account.reserved',
        'billing_account.released',
        'activation.data_entry.marked_complete',
        'activation.data_entry.replayed',
        'activation.data_entry.superseded',
        'intake.activation.approval_committed', // the job row is the hold; the account row is not written
        'intake.activation.attempt_created',
        'intake.activation.email_used_known_serial_held',
        'intake.activation.waiting_account_recovered',
        'intake.activation.inventory_invalid',
        'intake.activation.serial_ambiguous',
        'intake.activation.serial_foreign_hierarchy',
        'intake.plan_change.execution_claimed',
        'intake.supplier_task.created',
        'intake.reactivation_payment.completed',
        'intake.reactivation_payment.not_created',
        // The follow-up row a sync's proven reactivation opens; the account is only read.
        'intake.reactivation_payment.created',
    ];

    private const OBSERVATION_PREFIXES = ['lookup.'];

    /** The per-row audits a bulk edit writes through the one-row writers. */
    public const BULK_ROW_ACTIONS = [
        'account.updated', 'account.location_changed', 'account.notes_changed',
        'account.service_status_transitioned', 'account.commercial_plan_set_from_edit',
    ];

    /**
     * action → [path, fields, the metadata count that says whether any row moved].
     * Each writes accounts it does not name; confirmed in its writer.
     */
    private const GLOBAL = [
        // DB::table, no updated_at, no per-row audit (CurrentMonthDueDateRefresher).
        'account.payment_due_dates_refreshed' => ['due_date_rollover', ['payment_due_date'], 'changed'],
        // saveQuietly with timestamps off, counts only (BillingAccountBackfillService).
        'billing_account.backfill_applied' => ['billing_account_backfill', ['billing_account'], 'changed'],
        // saveQuietly per row, counts only (ExcelAccountSyncService).
        'excel_sync.batch_applied' => ['excel_sync', null, 'synced'],
        // One whereKey()->update() over the pending rows, the hash only (PendingClassificationService).
        'accounts.pending_classification_mapped' => ['pending_classification_mapping', self::LOCATION, 'result.mapped'],
        // DB::table delete of every account (PurgeOperationalDataCommand).
        'operational_data.purged' => ['operational_data_purge', null, null],
        // Journalled per account; listed, and resolved through the journal.
        'accounts.import.rolled_back' => ['import_rollback', null, null],
        'smart_import.apply_started' => ['smart_import', null, null],
        'smart_import.accounts_progress' => ['smart_import', null, null],
        'smart_import.completed' => ['smart_import', null, null],
        'smart_import.partially_completed' => ['smart_import', null, null],
        'smart_import.failed' => ['smart_import', null, null],
    ];

    /** One query()->where(hash)->update() per level, a count only (MasterDataService). */
    private const PENDING_RESOLVED = '/^master-data\.(classification|entity|distribution_place)\.pending_resolved$/';

    /**
     * @param  array<string,mixed>  $metadata
     * @return array{path:string,change:bool,fields:?list<string>,writes_row:bool}
     */
    public static function forAudit(string $action, array $metadata): array
    {
        if (in_array($action, self::OBSERVATIONS, true) || self::hasPrefix($action, self::OBSERVATION_PREFIXES)) {
            return ['path' => 'observation', 'change' => false, 'fields' => [], 'writes_row' => false];
        }

        if (! isset(self::CHANGES[$action])) {
            return ['path' => 'unclassified_audit_action', 'change' => true, 'fields' => null, 'writes_row' => true];
        }

        [$path, $fields] = self::CHANGES[$action];
        if (is_string($fields)) {
            return self::changeFromList($path, $metadata[$fields] ?? null);
        }

        return ['path' => $path, 'change' => true, 'fields' => $fields, 'writes_row' => true];
    }

    /** @return array{path:string,fields:?list<string>,count:?string}|null */
    public static function globalFor(string $action): ?array
    {
        if (isset(self::GLOBAL[$action])) {
            [$path, $fields, $count] = self::GLOBAL[$action];

            return ['path' => $path, 'fields' => $fields, 'count' => $count];
        }
        if (preg_match(self::PENDING_RESOLVED, $action, $level) === 1) {
            return [
                'path' => 'master_data_pending_resolution',
                'fields' => ["{$level[1]}_id", "pending_{$level[1]}_name", "pending_{$level[1]}_hash"],
                'count' => 'accounts_updated',
            ];
        }

        return null;
    }

    /** @return array{path:string,change:bool,fields:?list<string>,writes_row:bool} */
    private static function changeFromList(string $path, mixed $listed): array
    {
        if (! is_array($listed)) {
            return ['path' => $path, 'change' => true, 'fields' => null, 'writes_row' => true];
        }
        $fields = array_values(array_filter($listed, 'is_string'));

        // Named, and named nothing: the write found every column already right.
        return $fields === []
            ? ['path' => $path, 'change' => false, 'fields' => [], 'writes_row' => false]
            : ['path' => $path, 'change' => true, 'fields' => $fields, 'writes_row' => true];
    }

    /** @param list<string> $prefixes */
    private static function hasPrefix(string $action, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($action, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
