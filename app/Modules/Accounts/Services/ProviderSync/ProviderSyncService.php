<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Exceptions\ProviderWriteRefused;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\ActivationDataEntry\DataEntryTaskCompleter;
use App\Modules\Accounts\Services\ActivationDataEntry\DataEntryTaskSupersession;
use App\Modules\Accounts\Services\OperationEvents\ExternalChangeObserver;
use App\Modules\Accounts\Services\OperationEvents\ProviderStopReading;
use App\Modules\Accounts\Services\OperationEvents\ProviderSuspensionReading;
use App\Modules\Accounts\Services\Plans\ProviderDataPoolIdentity;
use App\Modules\Accounts\Services\Plans\ProviderFixedPlanComparison;
use App\Modules\Accounts\Services\Plans\ProviderPlanIdentity;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use App\Modules\Accounts\Services\ProviderServiceScheduleService;
use App\Modules\Accounts\Services\ProviderWritePlan;
use App\Modules\Accounts\Services\ServiceStatusTransitionService;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use App\Modules\StarlinkIntake\Services\Lifecycle\DataEntryNotifier;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeExecutionService;
use App\Modules\StarlinkIntake\Services\ReactivationPayment\ReactivationPaymentFollowUpService;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Direct Starlink -> LEVANT sync: one snapshot in, one safe outcome out.
 *
 *     claim the operation id           replay, refuse, or run
 *     derive from the raw evidence     ProviderEvidenceInterpreter
 *     lock every account involved      ascending id, BEFORE deciding
 *     decide, estate-wide              ProviderReconciler
 *     write or preview                 ProviderDetailsWriter — the one writer
 *     record what nobody explained     ExternalChangeObserver, live writes only
 *     a payment a reactivation left     ReactivationPaymentFollowUpService, live and clean only
 *     a plan change this read proves    PlanChangeExecutionService, live and clean only
 *     a follow-up this read contradicts DataEntryTaskSupersession, live and clean only
 *     close the activation's work item live and clean only
 *     keep what could not be written   ReconciliationCaseRecorder
 *     audit, record the run, answer
 *
 * ## One transaction, and what it starts with
 *
 * Everything from the locks to the run's completion commits together. A sync
 * that throws leaves no account change, no closed item, no case and no audit
 * row — only its run marked failed, so the same request may run again.
 *
 * The rows to lock are chosen BEFORE the transaction opens, and the
 * transaction's first statements are the locks. On MySQL's REPEATABLE READ a
 * transaction's read view is taken at its first plain read, so a plain read
 * before the locks would let the decision see the estate as it was before
 * somebody else's commit that the locks then waited for. Deciding after the
 * locks means a row another sync changed is either one we hold, or one the
 * verdict names that we did not lock — which is CONCURRENT_CHANGE, safe to
 * retry, never a decision on stale state.
 *
 * ## Shadow is the same decision
 *
 * In shadow mode the writer PLANS instead of applying, from the same locked
 * rows through the same code, so what shadow reports is what live would do.
 * No account column, no service status and no work item changes. Review cases
 * are kept in both modes: they are findings about the data, and finding them
 * before live is what shadow is for.
 *
 * ## What the person is told
 *
 * The decision is taken over the whole estate; what is SAID is limited to
 * what the person may know. Operating an account and being told about one are
 * separate questions (`ProviderSyncAccess`): a holder of
 * `starlink-operations.use` operates every account, but another account in a
 * conflict is named only if they could see it anyway, and the target's
 * PREVIOUS LEVANT values are shown only on the same condition — the new values
 * are what they just read from Starlink. An account they may not operate
 * reads as not found, the same answer as one that does not exist. The run,
 * the audit row and the review case keep the unredacted truth for an
 * administrator.
 */
final readonly class ProviderSyncService
{
    public const WARN_BILLING_MAILBOX_MISMATCH = 'billing_mailbox_mismatch';

    public const WARN_BILLING_MAILBOX_NOT_IN_LEVENT = 'billing_mailbox_not_in_levent';

    /** LEVANT allocated a mailbox, and Starlink's contacts — read, not failed — list none. */
    public const WARN_BILLING_MAILBOX_NOT_IN_STARLINK = 'billing_mailbox_not_in_starlink';

    /** Starlink lists company mailboxes and none of them belongs to the line's billing day. */
    public const WARN_BILLING_MAILBOX_WRONG_DAY = 'billing_mailbox_wrong_day';

    /** Fields whose VALUES are financial data, shown only to a sensitive-field reader. */
    private const SENSITIVE_VALUES = ['financial_value_amount'];

    public function __construct(
        private ProviderEvidenceInterpreter $interpreter,
        private ProviderReconciler $reconciler,
        private ProviderDetailsWriter $writer,
        private DataEntryTaskCompleter $tasks,
        private DataEntryTaskSupersession $supersession,
        private DataEntryNotifier $dataEntryNotices,
        private ReconciliationCaseRecorder $cases,
        private ProviderSyncRunStore $runs,
        private ProviderSyncAccess $access,
        private AccountCapabilities $capabilities,
        private ExternalChangeObserver $observer,
        private ProviderStopReading $stopReadings,
        private ProviderSuspensionReading $suspensions,
        private ReactivationPaymentFollowUpService $reactivationPayments,
        private PlanChangeExecutionService $planChanges,
        private ProviderPlanIdentity $providerPlanIdentity,
        private AuditLogger $audit,
        private ProviderDataPoolIdentity $providerDataPools,
        private ProviderFixedPlanBinding $fixedPlanBinding,
        private ProviderServiceScheduleService $serviceSchedules,
    ) {}

    /**
     * @throws ProviderSyncRejected when the sync is not permitted, disabled, or
     *                              the operation id cannot be honoured
     * @throws Throwable when the sync failed; nothing it did survived
     */
    public function sync(User $actor, ProviderSnapshot $snapshot, string $mode): ProviderSyncResult
    {
        if (! $this->access->mayOperate($actor)) {
            throw new ProviderSyncRejected(ProviderSyncRejected::FORBIDDEN);
        }

        $mode = ProviderSyncMode::from($mode);
        if ($mode === ProviderSyncMode::OFF) {
            throw new ProviderSyncRejected(ProviderSyncRejected::DISABLED);
        }

        $claim = $this->runs->claim(
            $snapshot->clientOperationId,
            $actor,
            $snapshot->digest(),
            $mode,
            $snapshot->extensionVersion,
            $snapshot->observedAt,
        );

        if ($claim->state === ProviderSyncClaim::REPLAY && $claim->run !== null) {
            $stored = (array) $claim->run->result;
            // A replay cannot re-expose a financial approval offer after access changes.
            unset($stored['fixed_plan_binding']['review_confirmation']);

            return ProviderSyncResult::fromStored($stored);
        }
        if ($claim->state !== ProviderSyncClaim::FRESH || $claim->run === null) {
            throw new ProviderSyncRejected($claim->state === ProviderSyncClaim::IN_PROGRESS
                ? ProviderSyncRejected::IN_PROGRESS
                : ProviderSyncRejected::OPERATION_REUSED);
        }

        $run = $claim->run;

        try {
            $facts = $this->interpreter->interpret($snapshot, CarbonImmutable::now());
            $candidates = $this->reconciler->candidateIds($facts);

            return DB::transaction(fn (): ProviderSyncResult => $this->run($actor, $snapshot, $facts, $candidates, $mode, $run));
        } catch (Throwable $e) {
            $this->runs->fail($run);

            throw $e;
        }
    }

    /** @param list<int> $candidates */
    private function run(
        User $actor,
        ProviderSnapshot $snapshot,
        ProviderSyncFacts $facts,
        array $candidates,
        string $mode,
        ProviderSyncRun $run,
    ): ProviderSyncResult {
        $this->lock($candidates, $facts->alias->accountNumber());

        $reconciliation = $this->reconciler->decide($facts);
        if (array_diff($reconciliation->accountIds(), $candidates) !== []) {
            // The verdict rests on a row that was not locked when it was taken:
            // the estate moved between choosing the rows and deciding.
            $reconciliation = new ProviderReconciliation(ProviderSyncOutcome::CONCURRENT_CHANGE, null);
        }

        $target = $reconciliation->target;
        $outsideAccess = $target !== null && ! $this->access->mayOperateAccount($actor, $target);

        $outcome = $reconciliation->outcome;
        $plan = null;
        $fixedBinding = null;
        $serviceEndSchedule = null;
        if ($outsideAccess) {
            $outcome = ProviderSyncOutcome::ACCOUNT_OUTSIDE_ACCESS;
        } elseif ($reconciliation->mayWrite()) {
            try {
                [$plan, $fixedBinding] = DB::transaction(function () use ($target, $snapshot, $actor, $mode, $facts): array {
                    $fields = $facts->fields;
                    $fixedEnabled = ProviderFixedPlanComparison::mode() !== 'off';
                    if (ProviderFixedPlanComparison::isLegacyAmountPreserved($target)) {
                        // The reviewed plan/price pair replaces no legacy money,
                        // and a price-linked account is billed from its price,
                        // not from a 65/130 this read derived.
                        unset($fields['financial_value_amount']);
                    }
                    $preview = $this->writer->preview($target, $fields);
                    // This must precede provider field writes: an inventory row
                    // must not become eligible merely because sync read it active.
                    //
                    // Armed, apply() runs for the line and owns every binding
                    // state. Off, it never evaluates — but a LINKED line (any
                    // commercial_plan_id, the overlay's own `applicable`) must
                    // still be told its binding is DISABLED, or the extension
                    // reads an unverified plan as a confirmed match ("up to date,
                    // no change") while the plan stays unchecked against the
                    // line (M2903). Keying off the plan KIND
                    // instead would make off disagree with armed on dynamic and
                    // dangling-plan lines; a line with no plan carries no state.
                    $binding = match (true) {
                        $fixedEnabled => $this->fixedPlanBinding->apply($target, $snapshot, $actor, $mode, $target->getAttributes()),
                        ProviderFixedPlanComparison::applicable($target) => $this->fixedPlanBinding->disabledState(),
                        default => null,
                    };
                    $providerPlan = $mode === ProviderSyncMode::LIVE
                        ? $this->writer->apply($target, $fields, $actor) : $preview;

                    return [$providerPlan, $binding];
                });
                $outcome = $plan->isEmpty() && ! ($fixedBinding['applied'] ?? false)
                    ? ProviderSyncOutcome::EXACT_MATCH : ProviderSyncOutcome::SAFE_PROVIDER_UPDATE;
            } catch (ProviderWriteRefused $refused) {
                $reconciliation = $this->refusal($refused, $reconciliation);
                $outcome = $reconciliation->outcome;
            }
        }

        // Absent while the line is in Standby: the interpreter writes no
        // status for a line on its way through it.
        $status = $facts->fields['service_status'] ?? null;
        // What a stopped line was read as, on whichever event keeps the stop —
        // an outside observation or a stop reading: a suspension is cleared
        // only by a stop somebody made (review of #146). The interpreter
        // decides it with the status, and only for a status it writes.
        $stopCause = $facts->stopCause;

        $observations = [];
        if ($mode === ProviderSyncMode::LIVE && $plan !== null && ! $plan->isEmpty()) {
            // Only a change LEVANT actually took: shadow changed nothing, so it
            // observed nothing either.
            $observations = $this->observer->observe(
                $target,
                $plan,
                $actor,
                $snapshot->correlationId,
                $run->client_operation_id,
                [
                    'service_line_id' => $snapshot->serviceLineId,
                    'serial_number' => $snapshot->terminal?->dishSerialNumber,
                    'acc_number' => $snapshot->serviceLineAccountReference ?? $snapshot->providerAccountReference,
                ],
                $snapshot->subscription['product_id'] ?? null,
                $snapshot->extensionVersion,
                $stopCause,
                $snapshot->observedAt,
            );
        }

        $transitional = in_array(ProviderEvidenceInterpreter::WARN_STANDBY_TRANSITIONAL, $facts->warnings, true);

        /*
         * A reactivation this sync proves landed may leave the supplier a
         * payment — the Extension's own operation it is correlated with, or a
         * return it just observed. Live and clean only: shadow proves nothing
         * it did not write, and a refused or conflicted sync names no account
         * it may speak for. Inside this transaction, under the account lock it
         * already holds, so the follow-up commits with the sync that proved it.
         */
        if ($mode === ProviderSyncMode::LIVE && $target !== null && ! $outsideAccess
            && in_array($outcome, [ProviderSyncOutcome::EXACT_MATCH, ProviderSyncOutcome::SAFE_PROVIDER_UPDATE], true)) {
            // Starlink READ the line stopped: kept as evidence whether or not
            // LEVANT's column moved — the explained stop of a scheduled pause
            // and a stop LEVANT already held leave no observation otherwise,
            // and a later return's payment needs proof the line really
            // stopped, not that it was scheduled to (#47).
            $identifiers = [
                'service_line_id' => $snapshot->serviceLineId,
                'serial_number' => $snapshot->terminal?->dishSerialNumber,
                'acc_number' => $snapshot->serviceLineAccountReference ?? $snapshot->providerAccountReference,
            ];
            if ($stopCause !== null) {
                $this->stopReadings->record(
                    $target,
                    $actor,
                    $run->client_operation_id,
                    $identifiers,
                    $snapshot->extensionVersion,
                    $snapshot->correlationId,
                    $stopCause,
                    $snapshot->observedAt,
                );
            }
            // A suspension — a billing hold or one LEVANT could not confirm —
            // wrote no status, and is not a stop LEVANT may later bill a
            // return against: it is kept as its own reading.
            if ($facts->suspension !== null) {
                $this->suspensions->record(
                    $target,
                    $actor,
                    $run->client_operation_id,
                    $facts->suspension,
                    $identifiers,
                    $snapshot->extensionVersion,
                    $snapshot->correlationId,
                );
            }

            $this->reactivationPayments->considerLiveSync(
                $target,
                $status === ServiceStatus::Active || $status === ServiceStatus::Active->value,
                $snapshot->correlationId,
                $actor,
                $run->client_operation_id,
                $observations,
            );

            // The «تغيير الباقة» this sync follows, if its answer was lost or
            // unconfirmed: the line read ACTIVE on the target, under the
            // execution's correlation, by its claimant, is the proof. Same
            // mapping a sync writes with; Standby and an unknown product prove
            // nothing — and nor does a product read only from its words
            // (0.10.8): the write went to an id LEVANT knows, and only such an
            // id read back proves where the line now is.
            $subscription = $snapshot->subscription ?? [];
            // A refused identity/clock conflict must retain the evidence that
            // refused it. Recording the conflicting read here would bless it
            // on a retry carrying a different operation id. The off-mode
            // `disabled` marker is not an evaluated binding — it never refuses a
            // reading, so it must not suppress the recording the off path always
            // did (M2903).
            $preserveReading = $fixedBinding !== null && ($fixedBinding['state'] ?? null) !== 'disabled'
                && $this->fixedPlanBinding->readingRefusal($target, $snapshot) !== null;
            if (! $preserveReading) {
                $this->providerPlanIdentity->record($target, $snapshot, $actor);
                $this->providerDataPools->record($target, $snapshot, $actor);
                if (! $transitional) {
                    $serviceEndSchedule = $this->serviceSchedules->observe($target, $snapshot, $actor, $stopCause);
                }
            }
            $live = ProviderPlanValue::classify($subscription['product_id'] ?? null, $subscription['product_description'] ?? null);
            $liveProductId = is_string($subscription['product_id'] ?? null) ? $subscription['product_id'] : null;
            $liveReference = is_string($subscription['subscription_reference_id'] ?? null) ? $subscription['subscription_reference_id'] : null;
            $settled = ($subscription['active'] ?? null) === true
                && ($subscription['is_paused'] ?? null) !== true
                && ($subscription['is_suspended'] ?? null) !== true
                && ($subscription['is_standby'] ?? null) !== true
                && ($subscription['is_standby_pending'] ?? null) !== true
                && ($subscription['delayed_product_id'] ?? null) === null;
            $this->planChanges->confirmFromLiveSync(
                $target,
                $actor,
                $snapshot->correlationId,
                $live->isTrustedForProviderWrite() ? $live->package() : null,
                $liveProductId,
                $snapshot->serviceLineId,
                $liveReference,
                $settled,
                $snapshot->observedAt,
                // The commercial «تغيير الباقة» proof keys off the provider's
                // THREE delayed-change answers, which must stay apart (the
                // extension's `optionalId` and
                // ProviderFixedPlanResolver::readingRefusal share this contract):
                //   present-null  — the provider positively reports NO pending
                //                   delayed change: with a clean active read
                //                   `$settled` is true and the change verifies;
                //   present-value — a pending delayed change: `$settled` is
                //                   already false, so it is never verified;
                //   key absent    — 0.20.0 OMITS the key for an undefined or
                //                   malformed provider value, i.e. the delayed
                //                   state is UNKNOWN. That is NOT "no pending
                //                   change", so the change must stay held
                //                   (fail-closed), exactly as the fixed-plan
                //                   binding refuses an omitted key.
                // `array_key_exists` is precisely the "delayed state was
                // reported" gate: false for the unknown case, so syncProofFresh
                // refuses a target-plan execution. Keying this off
                // `subscription !== null` would verify the UNKNOWN case —
                // applying the plan and price on an unread delayed state.
                array_key_exists('delayed_product_id', $subscription),
            );
            // A data-block execution (a switch to Priority, or new monthly
            // blocks) is proven by the pool this read saw, never the product.
            $this->planChanges->confirmDataBlocksFromLiveSync(
                $target,
                $actor,
                $snapshot->correlationId,
                $liveProductId,
                $snapshot->serviceLineId,
                $liveReference,
                $settled,
                $snapshot->dataPoolReadable() ? $snapshot->dataPool : null,
                $snapshot->observedAt,
            );

            // A workbook follow-up this reading contradicts — a stop's line
            // read active, a reactivation's read suspended — is stale, and
            // is marked superseded rather than left for somebody to enter.
            // Only on a status the sync could read: Standby and an
            // unreadable state carry none, and infer nothing.
            $superseded = $transitional ? [] : $this->supersession->supersedeContradicted(
                $target,
                $facts->fields['service_status'] ?? null,
                $run,
                $snapshot->correlationId,
                $actor,
            );
            if ($superseded !== []) {
                // Their «استكمال بيانات» notices say so — after commit, and
                // never undoing the sync if Telegram refuses.
                DB::afterCommit(fn () => $this->dataEntryNotices->retireSuperseded($superseded));
            }
        }
        $task = $outsideAccess ? ProviderSyncResult::TASK_NONE : $this->task($target, $outcome, $mode, $actor, $transitional);
        $case = $this->cases->record($reconciliation, $facts, $actor, $run);

        // Never a refusal and never a write — the mailbox is the allocator's —
        // but kept as a case, so a KEEP does not disappear with the toast.
        $billing = $target === null || $outsideAccess ? null : $this->billingMismatch($snapshot, $target);
        if ($billing !== null) {
            $this->cases->recordBillingMismatch($target, $billing['levent'], $billing['starlink'], $facts, $actor, $run, $billing['warning'], $billing['billing_day']);
        }

        $warnings = $outsideAccess ? [] : array_values(array_unique([
            ...$facts->warnings,
            ...$reconciliation->warnings,
            ...($billing === null ? [] : [$billing['warning']]),
        ]));

        // The legacy classifier knows only the old money-derived packages.
        // A verified commercial binding supersedes that one warning, not any
        // other finding. Previewed, held or unknown bindings prove nothing.
        $bindingVerified = (($fixedBinding['state'] ?? null) === 'applied' && ($fixedBinding['applied'] ?? false) === true)
            || ($fixedBinding['state'] ?? null) === 'unchanged';
        if ($bindingVerified) {
            $warnings = array_values(array_filter($warnings,
                static fn (string $warning): bool => $warning !== ProviderEvidenceInterpreter::WARN_PLAN_UNKNOWN));
        }

        if ($target !== null && ! $outsideAccess && $fixedBinding !== null) {
            $fixedBinding = $this->fixedPlanBinding->refreshReviewOffer($actor, $target, $snapshot, $fixedBinding);
        }
        $public = $outsideAccess ? ProviderSyncOutcome::ACCOUNT_NOT_FOUND : $outcome;
        $result = new ProviderSyncResult(
            outcome: $public,
            mode: $mode,
            applied: $mode === ProviderSyncMode::LIVE && (($plan !== null && ! $plan->isEmpty()) || ($fixedBinding['applied'] ?? false)),
            providerAccountNumber: $facts->alias->accountNumber(),
            account: $target === null || $outsideAccess ? null : ['account_number' => (string) $target->account_number],
            changes: [
                ...($plan === null ? [] : $this->changes($plan, $actor, (int) $target->getKey())),
                ...array_map(static fn (string $field): array => ['field' => $field], $fixedBinding['changes'] ?? []),
            ],
            warnings: $warnings,
            task: $task,
            conflict: $outsideAccess ? null : $this->conflict($reconciliation, $actor),
            nextAction: ProviderSyncResult::nextActionFor($public),
            reviewCaseOpened: $case !== null && (int) $case->occurrences === 1,
            recordedOutcome: $outcome,
            fixedPlanBinding: $fixedBinding === null ? null : array_intersect_key($fixedBinding, array_flip(['state', 'reason', 'applied', 'review_confirmation'])),
            serviceEndSchedule: $serviceEndSchedule,
        );

        $this->auditRun($actor, $run, $snapshot, $mode, $outcome, $target, $facts, $plan, $warnings, $task, $reconciliation);

        $this->runs->complete(
            $run,
            $outcome,
            $target === null ? null : (int) $target->getKey(),
            $facts->alias->accountNumber(),
            array_column($result->changes, 'field'),
            $warnings,
            $result->toArray(withValues: false),
        );

        return $result;
    }

    /**
     * Lock every account the verdict could rest on, ascending by id, and the
     * alias's number even when no account holds it — on MySQL a locking read
     * of an absent key takes the gap, so no row can be given that number while
     * this sync is deciding.
     *
     * @param  list<int>  $ids
     */
    private function lock(array $ids, ?string $number): void
    {
        if ($ids !== []) {
            StarlinkAccount::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        }
        if ($number !== null) {
            StarlinkAccount::query()->where('account_number', $number)->lockForUpdate()->first(['id']);
        }
    }

    /**
     * The writer saw what the reconciler could not: an identifier taken in a
     * race, or one held under a spelling only the writer's equivalence
     * recognises; or an activation that started between the two looks.
     */
    private function refusal(ProviderWriteRefused $refused, ProviderReconciliation $reconciliation): ProviderReconciliation
    {
        $activation = in_array($refused->code(), [
            ProviderWriteRefused::ACTIVATION_IN_PROGRESS,
            ServiceStatusTransitionService::ERR_ACTIVE_JOB,
        ], true);
        if (! $activation && $refused->code() !== ProviderWriteRefused::IDENTIFIER_CONFLICT) {
            // A status refusal the provider's two words cannot produce: an
            // invariant broken upstream, not an outcome to present.
            throw $refused;
        }

        return new ProviderReconciliation(
            $activation ? ProviderSyncOutcome::ACTIVATION_IN_PROGRESS : ProviderSyncOutcome::IDENTIFIER_CONFLICT,
            $reconciliation->target,
            $refused->conflictingAccountId === null ? [] : [$refused->conflictingAccountId],
            $activation ? [] : ['column' => $refused->column],
        );
    }

    /**
     * The account's data-entry work item, and whether this sync closes it.
     *
     * Only a NEW ACTIVATION's item: what it waits for is the provider's
     * details, and clean evidence verified against the account — including
     * evidence that changed nothing — is exactly that. A conflict leaves it
     * for a person; shadow says what live would have done. A line in Standby
     * is not finished: its status and plan were not written, so the item
     * waits for the sync after the reactivation.
     *
     * A stop's, temporary stop's or reactivation's item is the Excel
     * workbook's follow-up, and a sync never touches the workbook: a reading
     * that MATCHES it proves LEVANT is right and says nothing about the
     * workbook, so it stays pending for Data Entry (`left_pending`). Until
     * 2026-10-04 any clean sync closed the newest pending item whatever its
     * operation, so a workbook update was marked done by a sync that did not
     * do it. A reading that CONTRADICTS one supersedes it instead
     * (`DataEntryTaskSupersession`, run before this).
     */
    private function task(?StarlinkAccount $target, string $outcome, string $mode, User $actor, bool $transitional): string
    {
        if ($target === null) {
            return ProviderSyncResult::TASK_NONE;
        }

        $pending = $this->tasks->pendingFor($target, ActivationDataEntryTask::OPERATION_NEW_ACTIVATION);
        if ($pending === null) {
            if ($this->tasks->hasPending($target)) {
                // A workbook follow-up, still Data Entry's.
                return ProviderSyncResult::TASK_LEFT_PENDING;
            }

            // Nothing owed: never queued, done — or superseded, which is not
            // "already completed" and is said as no item at all.
            $latest = $this->tasks->latestFor($target);

            return $latest === null || $latest->isSuperseded()
                ? ProviderSyncResult::TASK_NONE
                : ProviderSyncResult::TASK_ALREADY_COMPLETED;
        }

        if (! ProviderSyncOutcome::isClean($outcome) || $transitional) {
            return ProviderSyncResult::TASK_LEFT_PENDING;
        }
        if ($mode !== ProviderSyncMode::LIVE) {
            return ProviderSyncResult::TASK_WOULD_COMPLETE;
        }

        $this->tasks->complete($pending, $actor);

        return ProviderSyncResult::TASK_COMPLETED;
    }

    /**
     * The changes, told as far as this person may know them.
     *
     * Financial values only for a sensitive-field reader. The PREVIOUS value
     * is LEVANT's own record of the account, so it is shown only to somebody
     * who could see the account on the website; an operator acting on an
     * account outside that scope — the Extension rule lets them — is told the
     * new value, which is what they just read from Starlink, and not what
     * LEVANT held before.
     *
     * @return list<array{field:string,from?:mixed,to?:mixed}>
     */
    private function changes(ProviderWritePlan $plan, User $actor, int $targetId): array
    {
        $sensitive = $this->capabilities->canViewSensitive($actor);
        $seesTarget = $this->access->mayIdentify($actor, $targetId);

        $out = [];
        foreach ($plan->changes as $field => $change) {
            if (in_array($field, self::SENSITIVE_VALUES, true) && ! $sensitive) {
                $out[] = ['field' => $field];
            } elseif (! $seesTarget) {
                $out[] = ['field' => $field, 'to' => $change['to']];
            } else {
                $out[] = ['field' => $field, 'from' => $change['from'], 'to' => $change['to']];
            }
        }

        return $out;
    }

    /**
     * The other side of a conflict, told only as far as the person may know.
     *
     * @return array<string,mixed>|null
     */
    private function conflict(ProviderReconciliation $reconciliation, User $actor): ?array
    {
        if (! ProviderSyncOutcome::isReviewable($reconciliation->outcome)) {
            return null;
        }

        $accounts = [];
        if ($reconciliation->relatedAccountIds !== []) {
            $numbers = StarlinkAccount::query()
                ->whereIn('id', $reconciliation->relatedAccountIds)
                ->pluck('account_number', 'id');
            foreach ($reconciliation->relatedAccountIds as $id) {
                // An account the person may not identify is still COUNTED —
                // the employee needs to know the device is registered
                // elsewhere — but never named.
                $accounts[] = ['account_number' => $this->access->mayIdentify($actor, $id) ? ($numbers[$id] ?? null) : null];
            }
        }

        return array_filter([
            'column' => $reconciliation->evidence['column'] ?? null,
            'accounts' => $accounts,
            'detected_device_type' => $reconciliation->evidence['detected_device_type'] ?? null,
            'stored_device_type' => $reconciliation->evidence['stored_device_type'] ?? null,
            'candidate_numbers' => $reconciliation->evidence['candidate_numbers'] ?? null,
        ], static fn (mixed $v): bool => $v !== null);
    }

    /**
     * Does Starlink's billing contact agree with the mailbox LEVANT allocated?
     * (`BillingMailboxComparison`, the definition the Extension's «متزامن»
     * reads too.)
     *
     * A warning and a review case, never a write: the billing mailbox belongs
     * to `BillingAccountAllocator`, and a contact the browser can see is not
     * an allocation.
     *
     * @return array{warning:string, levent:?string, starlink:list<string>, billing_day:?int}|null
     */
    private function billingMismatch(ProviderSnapshot $snapshot, StarlinkAccount $target): ?array
    {
        $comparison = BillingMailboxComparison::of($snapshot, $target);
        if (! $comparison->disagrees()) {
            return null;
        }

        return ['warning' => (string) $comparison->warning, 'levent' => $comparison->levent, 'starlink' => $comparison->starlink, 'billing_day' => $comparison->billingDay];
    }

    /** @param list<string> $warnings */
    private function auditRun(
        User $actor,
        ProviderSyncRun $run,
        ProviderSnapshot $snapshot,
        string $mode,
        string $outcome,
        ?StarlinkAccount $target,
        ProviderSyncFacts $facts,
        ?ProviderWritePlan $plan,
        array $warnings,
        string $task,
        ProviderReconciliation $reconciliation,
    ): void {
        // Codes and field NAMES, never values: no identifier, no customer
        // name, no email, no amount.
        $metadata = [
            'operation_id' => $run->client_operation_id,
            'mode' => $mode,
            'outcome' => $outcome,
            'account_id' => $target?->getKey(),
            'account_number' => $target?->account_number,
            'provider_account_number' => $facts->alias->accountNumber(),
            'changed_fields' => $plan === null ? [] : $plan->changedFields(),
            'warnings' => $warnings,
            'task' => $task,
        ];
        if ($snapshot->correlationId !== null) {
            $metadata['correlation_id'] = $snapshot->correlationId;
        }

        $refusal = [
            'reason' => $facts->blockingReason ?? $outcome,
            'related_account_ids' => $reconciliation->relatedAccountIds,
        ];

        if ($mode !== ProviderSyncMode::LIVE) {
            // Its own action, so nobody reading the trail mistakes an
            // evaluation for a write.
            $this->audit->success('accounts', 'provider_sync.shadow_evaluated', $actor, ProviderSyncOutcome::isClean($outcome) ? $metadata : $metadata + $refusal);

            return;
        }

        if (ProviderSyncOutcome::isClean($outcome)) {
            $this->audit->success('accounts', 'provider_sync.synced', $actor, $metadata);

            return;
        }

        $this->audit->denied('accounts', 'provider_sync.refused', $actor, $metadata + $refusal);
    }
}
