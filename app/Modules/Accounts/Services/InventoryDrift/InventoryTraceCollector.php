<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Platform\Audit\AuditEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Every durable record, since a point in time, that names one of a set of
 * accounts — and the audit rows that changed accounts without naming any.
 *
 * Six sources, each read as written:
 *
 *  - `audit_events`, by every key an account is named under: the
 *    `starlink_account` target, `account_id`, `starlink_account_id`, the
 *    `account_ids` list, and — only when none of those is present —
 *    `account_number`. Metadata `target_id` is NOT one of them: its one
 *    writer (`MasterDataService`) puts a master-data record's id there;
 *  - `provider_sync_runs`, with the operation id the ledger is matched on;
 *  - `starlink_operation_events`, by performer, or by observer for a change
 *    nobody explained;
 *  - `billing_account_reservations` committed;
 *  - `account_commercial_plan_periods` recorded;
 *  - `account_import_journal`, for Smart Import's per-row writes and the
 *    rollbacks that undo them.
 *
 * Records that describe one act are linked into it by an id they themselves
 * carry — never by when they were written or who wrote them: a provider sync's
 * run, its own audit row, the plan it bound and the period it recorded all
 * name its operation id. The one record the sync writes without its id — the
 * status transition — is linked by the order the account's lock imposes
 * (`linkSyncStatusTransitions`). A plan period and the change it records are
 * one act too (`periods`).
 *
 * Reads only.
 */
final readonly class InventoryTraceCollector
{
    private const CHUNK = 500;

    /** A bulk edit's per-row audits commit with it; this is generous for one transaction. */
    private const BULK_WINDOW_SECONDS = 5;

    /** Observed operations that are a change nobody explained, not a reading of a state. */
    private const EXTERNAL_CHANGES = [
        StarlinkOperationEvent::OP_EXTERNAL_SERVICE_STATE,
        StarlinkOperationEvent::OP_EXTERNAL_PLAN_CHANGE,
    ];

    /**
     * Audit rows a provider sync writes inside its own transaction, each
     * naming the sync's operation id under `sync_operation_id`
     * (ProviderFixedPlanBinding, ProviderPlanIdentity, ProviderDataPoolIdentity).
     * `provider_sync.synced` names it as `operation_id` — a key the bulk edit
     * also uses, for its own id, so it is read for that one action only.
     */
    private const SYNC_SIDE_ACTIONS = [
        'account.fixed_plan_bound_from_provider_read',
        'account.fixed_plan_upgrade_reviewed',
        'account.provider_plan_identity_read',
        'account.provider_data_pool_read',
    ];

    private const SYNC_ACT = 'provider_sync:';

    /**
     * @param  array<int,string>  $accounts  account id → account number
     * @return array{traces:array<int,list<InventoryTrace>>,anomalies:array<int,list<array<string,mixed>>>,global:list<array<string,mixed>>}
     */
    public function collect(array $accounts, CarbonImmutable $since, HermesAttribution $hermes): array
    {
        $traces = array_fill_keys(array_keys($accounts), []);
        $anomalies = array_fill_keys(array_keys($accounts), []);
        $ids = array_keys($accounts);

        [$global, $bulk] = $this->audits($accounts, $since, $hermes, $traces, $anomalies);
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $this->runs($chunk, $accounts, $since, $hermes, $traces);
            $this->operationEvents($chunk, $since, $hermes, $traces);
            $this->reservations($chunk, $since, $hermes, $traces);
            $this->periods($chunk, $since, $hermes, $traces);
            $this->journal($chunk, $since, $hermes, $traces);
        }

        foreach ($traces as $id => $list) {
            $traces[$id] = self::linkSyncStatusTransitions($list);
        }
        // After the sync's own transitions are linked, so a bulk edit in the
        // same seconds cannot claim the transition the sync wrote.
        $this->relabelBulkRows($bulk, $traces);

        foreach ($traces as $id => $list) {
            $list = $hermes->userId === null ? self::inheritSyncAttribution($list) : $list;
            usort($list, static fn (InventoryTrace $a, InventoryTrace $b): int => [$a->at->getTimestamp(), $a->source, $a->sourceId] <=> [$b->at->getTimestamp(), $b->source, $b->sourceId]);
            $traces[$id] = $list;
        }

        return ['traces' => $traces, 'anomalies' => $anomalies, 'global' => $global];
    }

    /**
     * The status transition a sync wrote is the one record of it that does
     * not carry its operation id (ServiceStatusTransitionService writes it for
     * every caller). It is linked by the account's lock instead: the sync
     * holds the row from before its transition until after its own
     * `provider_sync.synced` row, both in one transaction, so no other
     * transition of this account can be written between the two — and audit
     * rows are never deleted. When that row lists `service_status` among the
     * fields the sync changed, the account's LAST transition audit before it
     * is the sync's. A transition anywhere else, however close in time and
     * whoever wrote it, stays its own act. (The actor and the claim time are
     * not checked again: under that lock they cannot disagree.)
     *
     * @param  list<InventoryTrace>  $list
     * @return list<InventoryTrace>
     */
    private static function linkSyncStatusTransitions(array $list): array
    {
        foreach ($list as $synced) {
            if ($synced->source !== 'audit_events' || $synced->action !== 'provider_sync.synced' || $synced->act === null
                || ! in_array('service_status', $synced->fields ?? [], true)) {
                continue;
            }
            $last = null;
            foreach ($list as $index => $trace) {
                if ($trace->source === 'audit_events' && $trace->action === 'account.service_status_transitioned'
                    && $trace->sourceId < $synced->sourceId && ($last === null || $trace->sourceId > $list[$last]->sourceId)) {
                    $last = $index;
                }
            }
            if ($last !== null) {
                $list[$last] = $list[$last]->with(act: $synced->act, extra: ['sync_operation_id' => substr($synced->act, strlen(self::SYNC_ACT))]);
            }
        }

        return $list;
    }

    /**
     * With no worker user known, a sync is the worker's by its operation id —
     * and so is what that sync itself wrote: the records linked into its act
     * by the id they carry (or, for its status transition, by the lock). The
     * same person's other writes in the same seconds — a web edit, a billing
     * commit, a bulk edit — are not the sync's and stay theirs, even when that
     * person is the account the worker is paired as. The run decides; a
     * linked record only inherits its verdict, and only when it was written by
     * the run's own actor.
     *
     * @param  list<InventoryTrace>  $list
     * @return list<InventoryTrace>
     */
    private static function inheritSyncAttribution(array $list): array
    {
        $runs = [];
        foreach ($list as $trace) {
            if ($trace->source === 'provider_sync_runs' && $trace->isHermes) {
                $runs[$trace->actKey()] = $trace;
            }
        }

        foreach ($list as $index => $trace) {
            $run = $runs[$trace->actKey()] ?? null;
            if ($run === null || $trace->isHermes || $trace->anomaly !== null || $trace->actorUserId !== $run->actorUserId) {
                continue;
            }
            $list[$index] = $trace->with(isHermes: true, extra: ['hermes_via_operation_id' => $run->extra['operation_id']]);
        }

        return $list;
    }

    /**
     * @param  array<int,string>  $accounts
     * @param  array<int,list<InventoryTrace>>  $traces
     * @param  array<int,list<array<string,mixed>>>  $anomalies
     * @return array{0:list<array<string,mixed>>,1:list<array{actor:?int,at:CarbonImmutable,ids:list<int>,id:int}>} the global events, and the bulk edits
     */
    private function audits(array $accounts, CarbonImmutable $since, HermesAttribution $hermes, array &$traces, array &$anomalies): array
    {
        $byNumber = array_flip($accounts);
        $global = [];
        $bulk = [];
        $journalled = [];

        DB::table('audit_events')
            ->where('occurred_at', '>=', StoredTime::toStored($since))
            ->orderBy('id')
            ->chunkById(1000, function ($rows) use ($accounts, $byNumber, $hermes, &$traces, &$anomalies, &$global, &$bulk, &$journalled): void {
                foreach ($rows as $row) {
                    $metadata = is_string($row->metadata) ? (json_decode($row->metadata, true, 64, JSON_BIGINT_AS_STRING) ?: []) : [];
                    $metadata = is_array($metadata) ? $metadata : [];
                    $at = StoredTime::parse((string) $row->occurred_at);
                    $actor = $row->actor_user_id === null ? null : (int) $row->actor_user_id;
                    $named = array_values(array_filter(
                        $this->namedAccounts($row, $metadata, $byNumber),
                        static fn (int $id): bool => isset($accounts[$id]),
                    ));

                    // An error row, not a change: it found the plan history had
                    // missed a change made some time before — a path that left
                    // no trace of its own.
                    if ($row->action === 'account.commercial_plan_history_gap') {
                        foreach ($named as $id) {
                            $anomalies[$id][] = ['anomaly' => 'commercial_plan_history_gap', 'at' => StoredTime::iso($at), 'audit_event_id' => (int) $row->id];
                        }
                    }

                    if ($named !== [] && $row->result === AuditEvent::RESULT_SUCCESS) {
                        $class = InventoryChangePaths::forAudit((string) $row->action, $metadata);
                        // By actor only. A sync's own audit rows inherit the
                        // run's verdict through the act they name (above).
                        [$isHermes, $anomaly] = $hermes->classify($actor, null);
                        if ($row->action === 'account.bulk_edited') {
                            $bulk[] = ['actor' => $actor, 'at' => $at, 'ids' => $named, 'id' => (int) $row->id];
                        }
                        $act = self::auditAct((string) $row->action, $metadata);
                        $written = $class['change'] ? InventoryWrittenValues::fromAudit((string) $row->action, $metadata) : [];
                        foreach ($named as $id) {
                            $traces[$id][] = new InventoryTrace(
                                'audit_events', (int) $row->id, $at,
                                $class['change'] ? $class['path'] : 'observation:'.$row->action,
                                (string) $row->action, $actor, $isHermes, $class['change'], $class['fields'], $class['writes_row'],
                                $act !== null && str_starts_with($act, self::SYNC_ACT) ? ['sync_operation_id' => substr($act, strlen(self::SYNC_ACT))] : [],
                                $anomaly, $act, $written,
                            );
                        }

                        continue;
                    }

                    $kind = $named === [] ? InventoryChangePaths::globalFor((string) $row->action) : null;
                    if ($kind !== null) {
                        $global[] = $this->globalEvent($row, $metadata, $at, $actor, $kind, $hermes, $journalled);
                    }
                }
            });

        return [$global, $bulk];
    }

    /**
     * The provider sync an audit row names by its operation id, as an act key, or null.
     *
     * @param  array<string,mixed>  $metadata
     */
    private static function auditAct(string $action, array $metadata): ?string
    {
        $operation = match (true) {
            $action === 'provider_sync.synced' => $metadata['operation_id'] ?? null,
            in_array($action, self::SYNC_SIDE_ACTIONS, true) => $metadata['sync_operation_id'] ?? null,
            default => null,
        };

        return is_string($operation) && $operation !== '' ? self::SYNC_ACT.strtolower($operation) : null;
    }

    /**
     * @param  array<string,mixed>  $metadata
     * @param  array<string,int>  $byNumber
     * @return list<int>
     */
    private function namedAccounts(object $row, array $metadata, array $byNumber): array
    {
        $ids = [];
        if ($row->target_type === 'starlink_account' && is_string($row->target_id) && ctype_digit($row->target_id)) {
            $ids[] = (int) $row->target_id;
        }
        foreach (['account_id', 'starlink_account_id'] as $key) {
            $id = self::intOrNull($metadata[$key] ?? null);
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        foreach (is_array($metadata['account_ids'] ?? null) ? $metadata['account_ids'] : [] as $value) {
            $id = self::intOrNull($value);
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        if ($ids === [] && is_string($metadata['account_number'] ?? null) && isset($byNumber[$metadata['account_number']])) {
            $ids[] = $byNumber[$metadata['account_number']];
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string,mixed>  $metadata
     * @param  array{path:string,fields:?list<string>,count:?string}  $kind
     * @param  array<string,bool>  $journalled
     * @return array<string,mixed>
     */
    private function globalEvent(object $row, array $metadata, CarbonImmutable $at, ?int $actor, array $kind, HermesAttribution $hermes, array &$journalled): array
    {
        $count = $kind['count'] === null ? null : data_get($metadata, $kind['count']);
        $mayAffect = $kind['count'] === null || ! is_numeric($count) || (int) $count > 0;

        // Smart Import and its rollback journal every account they write, so
        // the accounts are named after all — through the journal, read below.
        // A batch whose journal is gone (pruned past its retention) is not.
        $reference = is_string($metadata['batch_reference'] ?? null) ? $metadata['batch_reference'] : null;
        $resolved = false;
        if (in_array($kind['path'], ['smart_import', 'import_rollback'], true) && $reference !== null) {
            $journalled[$reference] ??= DB::table('account_import_journal as j')
                ->join('account_import_batches as b', 'b.id', '=', 'j.batch_id')
                ->where('b.reference', $reference)
                ->exists();
            $resolved = $journalled[$reference];
        }

        return [
            'audit_event_id' => (int) $row->id,
            'at' => StoredTime::iso($at),
            'action' => (string) $row->action,
            'result' => (string) $row->result,
            'path' => $kind['path'],
            'actor_user_id' => $actor,
            'is_hermes' => $hermes->userId !== null && $actor === $hermes->userId,
            'fields' => $kind['fields'],
            'count' => is_numeric($count) ? (int) $count : null,
            'may_affect_accounts' => $mayAffect,
            'resolved_per_account' => $resolved,
        ] + ($reference === null ? [] : ['batch_reference' => $reference]);
    }

    /**
     * A bulk edit is audited once for the act and once per changed row, by
     * the one-row writer. The act names every SELECTED account, changed or
     * not, so it is kept as context; the rows it changed are its row audits,
     * relabelled here so they read as the bulk edit they were.
     *
     * @param  list<array{actor:?int,at:CarbonImmutable,ids:list<int>,id:int}>  $bulk
     * @param  array<int,list<InventoryTrace>>  $traces
     */
    private function relabelBulkRows(array $bulk, array &$traces): void
    {
        foreach ($bulk as $act) {
            foreach ($act['ids'] as $id) {
                foreach ($traces[$id] ?? [] as $index => $trace) {
                    if ($trace->source === 'audit_events' && $trace->isChange && $trace->actorUserId === $act['actor']
                        && ! str_starts_with($trace->act ?? '', self::SYNC_ACT)
                        && in_array($trace->action, InventoryChangePaths::BULK_ROW_ACTIONS, true)
                        && abs($trace->at->getTimestamp() - $act['at']->getTimestamp()) <= self::BULK_WINDOW_SECONDS) {
                        $traces[$id][$index] = new InventoryTrace(
                            $trace->source, $trace->sourceId, $trace->at, 'bulk_edit', $trace->action,
                            $trace->actorUserId, $trace->isHermes, true, $trace->fields, true,
                            $trace->extra + ['bulk_audit_event_id' => $act['id']], $trace->anomaly, $trace->act, $trace->written,
                        );
                    }
                }
            }
        }
    }

    /**
     * @param  list<int>  $chunk
     * @param  array<int,string>  $accounts
     * @param  array<int,list<InventoryTrace>>  $traces
     */
    private function runs(array $chunk, array $accounts, CarbonImmutable $since, HermesAttribution $hermes, array &$traces): void
    {
        // Claimed shortly before it completed; the hour only keeps the index useful.
        $rows = DB::table('provider_sync_runs')->whereIn('starlink_account_id', $chunk)
            ->where('created_at', '>=', StoredTime::toStored($since->subHour()))
            ->orderBy('id')->get();
        foreach ($rows as $row) {
            $at = StoredTime::parse((string) ($row->completed_at ?? $row->started_at ?? $row->created_at));
            if ($at->lt($since)) {
                continue;
            }
            $id = (int) $row->starlink_account_id;
            $changed = is_string($row->changed_fields) ? json_decode($row->changed_fields, true) : null;
            $changed = is_array($changed) ? array_values(array_filter($changed, 'is_string')) : [];
            $isChange = $row->status === ProviderSyncRun::STATUS_COMPLETED && $row->mode === ProviderSyncMode::LIVE && $changed !== [];
            $actor = $row->actor_user_id === null ? null : (int) $row->actor_user_id;
            $operation = strtolower((string) $row->client_operation_id);
            [$isHermes, $anomaly] = $hermes->classify($actor, $operation);
            $listedUnder = $hermes->ledgerAccountFor($operation);
            if ($anomaly === null && $listedUnder !== null && $listedUnder !== $accounts[$id]) {
                // The ledger filed this sync under another account than the one it wrote.
                $anomaly = 'ledger_operation_id_on_another_account';
            }

            $traces[$id][] = new InventoryTrace(
                'provider_sync_runs', (int) $row->id, $at,
                $isChange ? 'provider_sync' : 'observation:provider_sync',
                'run.'.($row->outcome ?? $row->status), $actor, $isHermes, $isChange,
                $isChange ? $changed : [], $isChange,
                [
                    'operation_id' => $operation, 'mode' => (string) $row->mode, 'status' => (string) $row->status,
                    'started_at' => StoredTime::iso(StoredTime::parse((string) ($row->started_at ?? $row->created_at))),
                ],
                $anomaly, self::SYNC_ACT.$operation,
            );
        }
    }

    /**
     * Operations on the Starlink line itself. They write no LEVANT column, but
     * a line changed after its scan is a scan that no longer describes it.
     *
     * @param  list<int>  $chunk
     * @param  array<int,list<InventoryTrace>>  $traces
     */
    private function operationEvents(array $chunk, CarbonImmutable $since, HermesAttribution $hermes, array &$traces): void
    {
        $stored = StoredTime::toStored($since);
        $rows = DB::table('starlink_operation_events')->whereIn('starlink_account_id', $chunk)
            ->where(fn ($q) => $q->where('occurred_at', '>=', $stored)->orWhere('created_at', '>=', $stored))
            ->orderBy('id')->get();
        foreach ($rows as $row) {
            $at = StoredTime::parse((string) $row->occurred_at);
            if ($at->lt($since)) {
                continue;
            }
            $performer = $row->performed_by_user_id === null ? null : (int) $row->performed_by_user_id;
            $observer = $row->observed_by_user_id === null ? null : (int) $row->observed_by_user_id;
            $observed = $row->source === StarlinkOperationEvent::SOURCE_PROVIDER_SYNC;
            $isChange = $observed
                ? in_array($row->operation, self::EXTERNAL_CHANGES, true)
                : $row->result !== StarlinkOperationEvent::RESULT_FAILURE;
            // An observed change is nobody's: the observer only read it.
            [$isHermes, $anomaly] = $observed ? [false, null] : $hermes->classify($performer, null);

            $traces[(int) $row->starlink_account_id][] = new InventoryTrace(
                'starlink_operation_events', (int) $row->id, $at,
                $isChange ? 'starlink_operation' : 'observation:starlink_operation',
                (string) $row->operation, $performer, $isHermes, $isChange, [], false,
                [
                    'event_uuid' => (string) $row->event_uuid,
                    'event_source' => (string) $row->source,
                    'result' => (string) $row->result,
                    'observed_by_user_id' => $observer,
                    'recorded_at' => StoredTime::iso(StoredTime::parse((string) $row->created_at)),
                ],
                $anomaly,
            );
        }
    }

    /**
     * @param  list<int>  $chunk
     * @param  array<int,list<InventoryTrace>>  $traces
     */
    private function reservations(array $chunk, CarbonImmutable $since, HermesAttribution $hermes, array &$traces): void
    {
        $rows = DB::table('billing_account_reservations')->whereIn('starlink_account_id', $chunk)
            ->where('status', BillingAccountReservation::STATUS_COMMITTED)
            ->where('committed_at', '>=', StoredTime::toStored($since))
            ->orderBy('id')->get();
        foreach ($rows as $row) {
            $actor = $row->user_id === null ? null : (int) $row->user_id;
            [$isHermes, $anomaly] = $hermes->classify($actor, null);
            $traces[(int) $row->starlink_account_id][] = new InventoryTrace(
                'billing_account_reservations', (int) $row->id, StoredTime::parse((string) $row->committed_at),
                'billing_allocator', 'reservation.committed', $actor, $isHermes, true, ['billing_account'], true,
                ['reservation_id' => (string) $row->public_id], $anomaly, null,
                ['billing_account' => ['to' => $row->billing_account === null ? null : (string) $row->billing_account]],
            );
        }
    }

    /**
     * @param  list<int>  $chunk
     * @param  array<int,list<InventoryTrace>>  $traces
     */
    private function periods(array $chunk, CarbonImmutable $since, HermesAttribution $hermes, array &$traces): void
    {
        $rows = DB::table('account_commercial_plan_periods')->whereIn('starlink_account_id', $chunk)
            ->where('recorded_at', '>=', StoredTime::toStored($since))
            ->orderBy('id')->get();
        $byAccount = [];
        foreach ($rows as $row) {
            $byAccount[(int) $row->starlink_account_id][] = $row;
        }
        foreach ($byAccount as $accountId => $periods) {
            foreach ($periods as $index => $row) {
                $actor = $row->recorded_by_user_id === null ? null : (int) $row->recorded_by_user_id;
                [$isHermes, $anomaly] = $hermes->classify($actor, null);
                $isPrior = $row->source === AccountCommercialPlanHistory::SOURCE_PRIOR_STATE;
                // The history writes the state a change replaced as its own
                // row, then the change's row, back to back under the account's
                // lock: the replaced state is part of the act that follows it.
                // It records what was replaced, not what was written.
                $next = $periods[$index + 1] ?? null;
                $act = $isPrior
                    ? ($next !== null && $next->recorded_at === $row->recorded_at && $next->recorded_by_user_id === $row->recorded_by_user_id
                        ? (self::periodAct($next) ?? 'account_commercial_plan_periods:'.$next->id) : null)
                    : self::periodAct($row);
                $traces[$accountId][] = new InventoryTrace(
                    'account_commercial_plan_periods', (int) $row->id, StoredTime::parse((string) $row->recorded_at),
                    'plan_history', 'period.'.$row->source, $actor, $isHermes, true, InventoryChangePaths::COMMERCIAL, true,
                    ['source_reference' => $row->source_reference]
                        + ($act !== null && str_starts_with($act, self::SYNC_ACT) ? ['sync_operation_id' => substr($act, strlen(self::SYNC_ACT))] : []),
                    $anomaly, $act, $isPrior ? [] : InventoryWrittenValues::fromPeriod($row),
                );
            }
        }
    }

    /** The sync a period's reference names, or null for a period that is its own act. */
    private static function periodAct(object $row): ?string
    {
        return $row->source === AccountCommercialPlanHistory::SOURCE_PROVIDER_SYNC
            && is_string($row->source_reference) && $row->source_reference !== ''
            ? self::SYNC_ACT.strtolower($row->source_reference) : null;
    }

    /**
     * Smart Import's per-row writes, and the rollbacks that undid them — each
     * journal row names its account, and its batch names who ran it.
     *
     * @param  list<int>  $chunk
     * @param  array<int,list<InventoryTrace>>  $traces
     */
    private function journal(array $chunk, CarbonImmutable $since, HermesAttribution $hermes, array &$traces): void
    {
        $stored = StoredTime::toStored($since);
        $base = static fn () => DB::table('account_import_journal as j')
            ->join('account_import_batches as b', 'b.id', '=', 'j.batch_id')
            ->whereIn('j.starlink_account_id', $chunk)
            ->select(['j.id', 'j.starlink_account_id', 'j.operation', 'j.previous_state', 'j.created_at',
                'b.reference', 'b.actor_user_id', 'b.rolled_back_at', 'b.rolled_back_by_user_id'])
            ->orderBy('j.id');

        foreach ($base()->where('j.created_at', '>=', $stored)->get() as $row) {
            $actor = $row->actor_user_id === null ? null : (int) $row->actor_user_id;
            [$isHermes, $anomaly] = $hermes->classify($actor, null);
            $traces[(int) $row->starlink_account_id][] = new InventoryTrace(
                'account_import_journal', (int) $row->id, StoredTime::parse((string) $row->created_at),
                'smart_import', 'journal.'.$row->operation, $actor, $isHermes, true, self::journalFields($row, true), true,
                ['batch_reference' => (string) $row->reference], $anomaly,
            );
        }

        foreach ($base()->whereNotNull('b.rolled_back_at')->where('b.rolled_back_at', '>=', $stored)->get() as $row) {
            $actor = $row->rolled_back_by_user_id === null ? null : (int) $row->rolled_back_by_user_id;
            [$isHermes, $anomaly] = $hermes->classify($actor, null);
            $traces[(int) $row->starlink_account_id][] = new InventoryTrace(
                'account_import_journal', (int) $row->id, StoredTime::parse((string) $row->rolled_back_at),
                'import_rollback', 'batch.rolled_back', $actor, $isHermes, true, self::journalFields($row, false), true,
                ['batch_reference' => (string) $row->reference, 'journal_operation' => (string) $row->operation], $anomaly,
            );
        }
    }

    /**
     * An update journals the columns it changed, before their change; a
     * status-only update journals none and moved the status. Anything else
     * (an insert, or undoing one) is the whole row.
     *
     * @return list<string>|null
     */
    private static function journalFields(object $row, bool $forward): ?array
    {
        if ($row->operation !== 'updated') {
            return null;
        }
        $before = is_string($row->previous_state) ? json_decode($row->previous_state, true) : null;
        $fields = is_array($before) ? array_values(array_filter(array_keys($before), 'is_string')) : [];

        return $fields === [] ? ($forward ? ['service_status'] : null) : $fields;
    }

    private static function intOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/^[1-9]\d{0,18}$/', $value) === 1
            ? (filter_var($value, FILTER_VALIDATE_INT) ?: null)
            : null;
    }
}
