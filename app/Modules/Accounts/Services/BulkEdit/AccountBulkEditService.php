<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\BulkEdit;

use App\Models\User;
use App\Modules\Accounts\Models\AccountBulkApplication;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountRelocationPolicy;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\HierarchyValidator;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanChange;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePopulation;
use App\Modules\Accounts\Services\ServiceStatusTransitionService;
use App\Modules\Accounts\Services\UnifiedAccountService;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * One change to up to 100 selected accounts, all of it or none of it.
 *
 * Not a second writer. Every row is written by the same `UnifiedAccountService`
 * method a one-row edit uses — which asks its own permission, re-checks scope,
 * takes its own row lock and writes its own audit row — inside one
 * transaction, so a refusal on any row unwinds every row before it, audits
 * included. On top of that the bulk act is audited once, success or refusal.
 *
 * ## Preview and apply are separate moments
 *
 * The preview reads the rows as they are now and says what would happen. It
 * authorises nothing: apply resolves the actor again, asks the permission
 * again, re-reads the rows under a lock (in ascending id order, so two bulk
 * edits over overlapping selections queue rather than deadlock), and decides
 * every row again. A row another employee changed in between is judged as it
 * is now; a target value is applied to its current state if that is still
 * valid, and refused with the rest otherwise.
 *
 * ## What is refused, and how
 *
 * - The actor disabled, deleted, or without `starlink-accounts.view` and the
 *   operation's own permission: `permission_denied`. So is a reader on the
 *   restricted projection (a Sender, a Classification Supervisor), whatever
 *   they hold: a preview's counts and its refusal reasons would describe
 *   columns — a row colour, a reservation, a running job — that their table
 *   does not show, one bisected selection at a time.
 * - Any selected id missing or outside the actor's scope: `account_not_found`
 *   for the whole request, the same answer for both, so it cannot probe which
 *   ids exist.
 * - A row that cannot take the change — a status the transition rules refuse
 *   (`ServiceStatusTransitionService`), a move `AccountRelocationPolicy`
 *   refuses (an active activation job or a reservation), or an appended note
 *   that would pass the notes ceiling (`notes_too_long`): `bulk_rows_refused`,
 *   naming each such row and its reason. The one-row admin move deliberately
 *   does not opt into the relocation policy, because repairing a single
 *   mis-filed account under a workflow is sometimes the point; a mass move is
 *   not that repair, so it opts in, as the Excel sync does.
 * - The destination itself, for a move: the codes `HierarchyValidator` gives a
 *   one-row edit, scope included.
 * - A notes append whose preview token is not this actor's live preview of
 *   this selection and this text: `bulk_preview_invalid`. Its operation
 *   already applied (a retry after a lost answer): nothing is written, and
 *   the answer says so — whatever the notes hold by then. A first apply on
 *   rows that are no longer what the preview read: `bulk_rows_refused` by row
 *   (`AccountBulkNotesBasis`).
 */
final readonly class AccountBulkEditService
{
    public const AUDIT_APPLIED = 'account.bulk_edited';

    public const AUDIT_REFUSED = 'account.bulk_edit_refused';

    /** A notes append retried after it had landed: nothing written, and said. */
    public const AUDIT_ALREADY_APPLIED = 'account.bulk_edit_already_applied';

    /** How many distinct current values the preview lists before folding the rest into one count. */
    private const BEFORE_GROUPS = 8;

    public function __construct(
        private PlatformPermissionService $permissions,
        private AccountScopeResolver $resolver,
        private AccountCapabilities $capabilities,
        private HierarchyValidator $hierarchy,
        private ServiceStatusTransitionService $transitions,
        private AccountRelocationPolicy $relocation,
        private UnifiedAccountService $accounts,
        private AccountBulkNotesBasis $notesBasis,
        private AccountBulkPlanBasis $planBasis,
        private AccountCommercialPlanChange $planChange,
        private AccountBulkEffects $effects,
        private AuditLogger $audit,
    ) {}

    /**
     * What applying would do now. Writes nothing and audits nothing.
     *
     * @param  list<int>  $ids
     * @return array<string,mixed>
     */
    public function preview(User $actor, array $ids, AccountBulkOperation $operation): array
    {
        $actor = $this->authorize($actor, $operation);
        $this->checkDestination($actor, $operation);
        $rows = $this->rowsInScope($actor, $ids, lock: false);
        $plan = $this->plan($rows, $operation);

        $preview = [
            'operation' => $operation->kind,
            'selected' => count($ids),
            'changes' => count($plan['changes']),
            'unchanged' => $plan['unchanged'],
            'target' => $this->describeTarget($operation),
            'before' => $this->beforeSummary($plan['rows'], $operation),
            'blocked' => $plan['blocked'],
            'can_apply' => $plan['blocked'] === [] && $plan['changes'] !== [],
        ];
        if ($operation->kind === AccountBulkOperation::FINANCIAL_STATUS) {
            $preview['billing'] = $this->billingEffect($plan['changes'], $operation);
        }
        if ($operation->isAppend()) {
            // Apply needs it back: what each row's notes were when this was read.
            $preview['preview_token'] = $this->notesBasis->issue($actor, $rows, $operation);
        }
        $now = CarbonImmutable::now();
        if ($operation->kind === AccountBulkOperation::DUE_DATE) {
            $preview['due_date'] = $this->effects->dueDate($actor, $plan['changes'], $operation, $now);
        }
        if ($operation->kind === AccountBulkOperation::BILLING_ACCOUNT) {
            $preview['billing_account'] = $this->effects->billingAccount($actor, $plan['changes'], $operation);
        }
        if ($operation->kind === AccountBulkOperation::PLAN) {
            $target = $this->planChange->plan((int) $operation->planId);
            $preview['plan'] = $this->effects->plan($actor, $plan['changes'], $target, $now);
            // Apply needs it back: each row's plan fields as read, and the price shown.
            $preview['preview_token'] = $this->planBasis->issue($actor, $rows, (int) $operation->planId, (int) $target['price']->id);
        }

        return $preview;
    }

    /**
     * Apply the change to every selected row, or to none.
     *
     * A notes append and a plan also take their preview's token: applied
     * once per operation, and only on the rows as that preview read them
     * (AccountBulkNotesBasis, AccountBulkPlanBasis). A retry of an operation
     * already applied writes nothing and says it had landed.
     *
     * @param  list<int>  $ids
     * @return array{operation:string,selected:int,changed:int,unchanged:int,already_applied?:int}
     *
     * @throws InvalidArgumentException a refusal code; AccountBulkRefused carries rows
     */
    public function apply(User $actor, array $ids, AccountBulkOperation $operation, ?string $previewToken = null): array
    {
        try {
            $actor = $this->authorize($actor, $operation);
            $this->checkDestination($actor, $operation);
            $basis = match (true) {
                $operation->isAppend() => $this->notesBasis->verify($previewToken, $actor, $ids, $operation),
                $operation->kind === AccountBulkOperation::PLAN => $this->planBasis->verify($previewToken, $actor, $ids, (int) $operation->planId),
                default => null,
            };

            try {
                return $this->transaction($actor, $ids, $operation, $basis);
            } catch (UniqueConstraintViolationException) {
                // The same operation recorded by a request that committed
                // while this one ran: it is applied, and this is its retry.
                return $this->transaction($actor, $ids, $operation, $basis);
            }
        } catch (InvalidArgumentException $refused) {
            // Outside the transaction, so the refusal survives its rollback.
            $this->audit->denied('accounts', self::AUDIT_REFUSED, User::query()->find($actor->id), [
                'operation' => $operation->kind,
                'reason' => $refused->getMessage(),
                'selected' => count($ids),
                'target' => $this->auditTarget($operation),
                'account_ids' => $this->sorted($ids),
                // `reason`, not `code`: the audit logger redacts any key named
                // `code` (it is the OTP deny-list), and the reason would vanish.
                'refused_rows' => $refused instanceof AccountBulkRefused
                    ? array_map(static fn (array $row): array => ['account_id' => $row['account_id'], 'reason' => $row['code']], $refused->rows)
                    : [],
            ]);

            throw $refused;
        }
    }

    /**
     * Which selected ids a bulk edit would take now, named as the table names
     * them, and which are no longer available — deleted, or outside the
     * actor's scope since they were selected, said the same way.
     *
     * A selection is kept across searches, filters and pages, so a row can
     * leave the actor's view between being selected and being edited. The
     * preview and apply still refuse such a selection whole
     * (`account_not_found`, without saying which); this lets the page say
     * which, so the employee removes them by hand and nothing is dropped
     * silently. It shows nothing the table does not: the stored person, the
     * full projection, the same scope query the preview reads through, and
     * only for somebody offered a bulk edit at all.
     *
     * @param  list<int>  $ids
     * @return array{accounts:list<array{id:int,account_number:string,account_name:?string}>,unavailable:list<int>}
     *
     * @throws InvalidArgumentException permission_denied
     */
    public function selection(User $actor, array $ids): array
    {
        $canonical = User::query()->find($actor->id);
        if ($canonical === null || $this->capabilities->bulkOperationsFor($canonical) === []) {
            throw new InvalidArgumentException('permission_denied');
        }
        $this->resolver->forget($canonical);

        $rows = $this->resolver->apply(StarlinkAccount::query()->whereIn('id', $ids), $canonical)
            ->orderBy('id')
            ->get(['id', 'account_number', 'account_name']);
        $found = $rows->map(static fn (StarlinkAccount $row): int => (int) $row->id)->all();

        return [
            'accounts' => $rows->map(static fn (StarlinkAccount $row): array => [
                'id' => (int) $row->id,
                'account_number' => (string) $row->account_number,
                'account_name' => $row->account_name === null ? null : (string) $row->account_name,
            ])->values()->all(),
            'unavailable' => array_values(array_diff($this->sorted($ids), $found)),
        ];
    }

    /**
     * The apply itself, in one transaction: rows locked, an append's
     * operation looked up and its rows checked, every row written, the
     * operation recorded, the act audited.
     *
     * @param  list<int>  $ids
     * @param  array{operation_id:string,rows:array<int,mixed>,price_id?:int}|null  $basis  a token's, for an append or a plan
     * @return array{operation:string,selected:int,changed:int,unchanged:int,already_applied?:int}
     */
    private function transaction(User $actor, array $ids, AccountBulkOperation $operation, ?array $basis): array
    {
        return DB::transaction(function () use ($actor, $ids, $operation, $basis): array {
            // The rows first, in id order: a retry of the same token names
            // the same rows, so it waits here for the first to finish.
            $rows = $this->rowsInScope($actor, $ids, lock: true);
            if ($basis !== null) {
                // A locking read: a record committed while this request
                // waited is seen, whatever snapshot the transaction holds.
                $applied = AccountBulkApplication::query()->where('operation_id', $basis['operation_id'])->lockForUpdate()->first();
                if ($applied !== null) {
                    $result = [
                        'operation' => $operation->kind,
                        'selected' => count($ids),
                        'changed' => 0,
                        'unchanged' => 0,
                        'already_applied' => count($ids),
                    ];
                    $this->audit->success('accounts', self::AUDIT_ALREADY_APPLIED, $actor, $result + [
                        'target' => $this->auditTarget($operation),
                        'account_ids' => $this->sorted($ids),
                        'operation_id' => $basis['operation_id'],
                    ]);

                    return $result;
                }
                $operation->kind === AccountBulkOperation::PLAN
                    ? $this->assertPlansAsPreviewed($rows, $basis['rows'])
                    : $this->assertAsPreviewed($rows, $basis['rows']);
            }
            $plan = $this->plan($rows, $operation);
            if ($plan['blocked'] !== []) {
                throw AccountBulkRefused::rows($plan['blocked']);
            }

            foreach ($plan['changes'] as $row) {
                $this->write($actor, $row, $operation, $basis);
            }

            $result = [
                'operation' => $operation->kind,
                'selected' => count($ids),
                'changed' => count($plan['changes']),
                'unchanged' => $plan['unchanged'],
            ];
            if ($basis !== null) {
                // In the same transaction as the rows: recorded exactly
                // when they are written, and gone with them on a rollback.
                AccountBulkApplication::query()->forceCreate([
                    'operation_id' => $basis['operation_id'],
                    'operation' => $operation->kind,
                    'user_id' => $actor->id,
                    'selected' => count($ids),
                    'changed' => count($plan['changes']),
                    'applied_at' => now(),
                ]);
            }
            // Inside: an audit of a bulk edit that did not survive would
            // be a lie the log keeps telling.
            $this->audit->success('accounts', self::AUDIT_APPLIED, $actor, $result + [
                'target' => $this->auditTarget($operation),
                'account_ids' => $this->sorted($ids),
            ] + ($basis === null ? [] : ['operation_id' => $basis['operation_id']]));

            return $result;
        }, 3);
    }

    /**
     * The actor as stored now, on the full projection, holding view and the
     * operation's own permission. Never the session's copy: a person disabled
     * since the page loaded holds nothing — `allows()` refuses every key to a
     * disabled person, so that is the one place it is asked.
     */
    private function authorize(User $actor, AccountBulkOperation $operation): User
    {
        $canonical = User::query()->find($actor->id);
        if ($canonical === null
            || $this->capabilities->isRestricted($canonical)
            || ! $this->permissions->allows($canonical, PlatformPermissionService::ACCOUNTS_VIEW)) {
            throw new InvalidArgumentException('permission_denied');
        }
        foreach ($operation->permissions() as $permission) {
            if (! $this->permissions->allows($canonical, $permission)) {
                throw new InvalidArgumentException('permission_denied');
            }
        }
        // A scope decided earlier in this process is not the scope now.
        $this->resolver->forget($canonical);

        return $canonical;
    }

    /**
     * A first apply of an append, only on the notes its preview read: any row
     * written since is named and the whole request refused, to be previewed
     * again. Under the row lock.
     *
     * @param  Collection<int,StarlinkAccount>  $rows
     * @param  array<int,string>  $basis
     *
     * @throws AccountBulkRefused
     */
    private function assertAsPreviewed(Collection $rows, array $basis): void
    {
        $refused = [];
        foreach ($rows as $row) {
            if ($this->notesBasis->stateOf($row, $basis[(int) $row->id]) !== AccountBulkNotesBasis::AS_PREVIEWED) {
                $refused[] = [
                    'account_id' => (int) $row->id,
                    'account_number' => (string) $row->account_number,
                    'code' => 'notes_changed_since_preview',
                ];
            }
        }
        if ($refused !== []) {
            throw AccountBulkRefused::rows($refused);
        }
    }

    /**
     * A first apply of a plan, only on the plan fields its preview read: the
     * one-row writer refuses a row that moved, and this names every such row
     * first, so the refusal says which. Under the row lock.
     *
     * @param  Collection<int,StarlinkAccount>  $rows
     * @param  array<int,array{commercial_plan_id:?int,commercial_plan_price_id:?int,commercial_price_quote_id:?int}>  $expected
     *
     * @throws AccountBulkRefused
     */
    private function assertPlansAsPreviewed(Collection $rows, array $expected): void
    {
        $refused = [];
        foreach ($rows as $row) {
            if (AccountCommercialPlanHistory::stateOf($row) !== $expected[(int) $row->id]) {
                $refused[] = ['account_id' => (int) $row->id, 'account_number' => (string) $row->account_number, 'code' => 'account_plan_change_stale'];
            }
        }
        if ($refused !== []) {
            throw AccountBulkRefused::rows($refused);
        }
    }

    /** A move's destination, or a plan's, by the rules the one-row change answers with. */
    private function checkDestination(User $actor, AccountBulkOperation $operation): void
    {
        if ($operation->location !== null) {
            $this->hierarchy->validateAssignment($actor, $operation->location, requireEntity: true);
        }
        if ($operation->kind === AccountBulkOperation::PLAN) {
            $this->planChange->plan((int) $operation->planId);
        }
    }

    /**
     * Every selected row the actor may see, in ascending id order — locked
     * when applying. Fewer rows than ids means one is missing or out of
     * scope, and which is not said.
     *
     * The lock is taken by primary key alone, before the scope is asked. A
     * scope is an OR over the hierarchy columns, which the engine may answer
     * through a secondary index — locking in that index's order, not by id —
     * and two edits locking one overlap in two orders deadlock. Locking a
     * selected row outside the scope reveals nothing: the request is refused
     * as if the id did not exist, and the lock goes with the transaction.
     *
     * @param  list<int>  $ids
     * @return Collection<int,StarlinkAccount>
     */
    private function rowsInScope(User $actor, array $ids, bool $lock): Collection
    {
        if ($lock) {
            StarlinkAccount::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
        }
        $query = $this->resolver->apply(StarlinkAccount::query()->whereIn('id', $ids), $actor)
            ->with(['classificationRecord:id,name', 'entityRecord:id,name', 'distributionPlaceRecord:id,name'])
            ->orderBy('id');
        // Locking again reads the rows as committed now, whatever snapshot an
        // enclosing transaction might hold; every row is already ours.
        $rows = ($lock ? $query->lockForUpdate() : $query)->get();

        if ($rows->count() !== count($ids)) {
            throw AccountBulkRefused::notFound();
        }

        return $rows;
    }

    /**
     * Each row decided as it is now: unchanged (left alone), refused (with
     * the reason its own one-row edit would give), or a change.
     *
     * @param  Collection<int,StarlinkAccount>  $rows
     * @return array{rows:Collection<int,StarlinkAccount>,changes:list<StarlinkAccount>,unchanged:int,blocked:list<array{account_id:int,account_number:string,code:string}>}
     */
    private function plan(Collection $rows, AccountBulkOperation $operation): array
    {
        $changes = [];
        $blocked = [];
        $unchanged = 0;

        foreach ($rows as $row) {
            if (! $this->changes($row, $operation)) {
                $unchanged++;

                continue;
            }
            $codes = match ($operation->kind) {
                AccountBulkOperation::SERVICE_STATUS => $this->transitions->blockersFor($row, $operation->value),
                AccountBulkOperation::LOCATION => $this->relocation->blockersForTarget($row, $operation->location),
                // The one-row notes endpoint refuses more than this; an
                // append must not build, row by row, what it would refuse.
                AccountBulkOperation::NOTES => mb_strlen((string) $operation->notesAfter($row->notes)) > AccountBulkOperation::NOTES_MAX
                    ? ['notes_too_long'] : [],
                // The extension is giving this account a mailbox right now;
                // a bulk write would race its commit.
                AccountBulkOperation::BILLING_ACCOUNT => BillingAccountReservation::query()->where('starlink_account_id', $row->id)->holding()->exists()
                    ? ['billing_account_reservation_holding'] : [],
                AccountBulkOperation::PLAN => $this->planBlockers($row, (int) $operation->planId),
                default => [],
            };
            if ($codes !== []) {
                $blocked[] = ['account_id' => (int) $row->id, 'account_number' => (string) $row->account_number, 'code' => $codes[0]];

                continue;
            }
            $changes[] = $row;
        }

        return ['rows' => $rows, 'changes' => $changes, 'unchanged' => $unchanged, 'blocked' => $blocked];
    }

    /** Would this row actually change? A row already holding the target is left untouched. */
    private function changes(StarlinkAccount $row, AccountBulkOperation $operation): bool
    {
        return match ($operation->kind) {
            AccountBulkOperation::SERVICE_STATUS => (string) $row->service_status !== $operation->value,
            AccountBulkOperation::LOCATION => array_map(
                static fn ($id): ?int => $id === null ? null : (int) $id,
                [$row->classification_id, $row->entity_id, $row->distribution_place_id],
            ) !== array_values($operation->location),
            AccountBulkOperation::OWNERSHIP_TYPE => self::blankToNull($row->ownership_type) !== $operation->value,
            AccountBulkOperation::ACCOUNT_TYPE => self::blankToNull($row->type) !== $operation->value,
            AccountBulkOperation::FINANCIAL_STATUS => self::blankToNull($row->financial_status) !== $operation->value,
            // An append always adds a line; replace and clear compare.
            AccountBulkOperation::NOTES => $operation->notesMode === AccountBulkOperation::NOTES_APPEND
                || self::blankToNull($row->notes) !== $operation->notesAfter($row->notes),
            // The two must agree: a row with the date but another day changes.
            AccountBulkOperation::DUE_DATE => $row->payment_due_date?->toDateString() !== $operation->value
                || trim((string) $row->payment_date) !== (string) $operation->paymentDay(),
            // One mailbox, whichever separator it was stored with.
            AccountBulkOperation::BILLING_ACCOUNT => (BillingAccountKey::tryParse($row->billing_account)?->value ?? self::blankToNull($row->billing_account)) !== $operation->value,
            AccountBulkOperation::PLAN => (int) $row->commercial_plan_id !== $operation->planId,
        };
    }

    /**
     * Why the one-row plan change would refuse this row — a quote or a
     * non-fixed plan owns it, or a request, an execution, a job or a
     * reservation holds it. Never because of what Starlink last read.
     *
     * @return list<string>
     */
    private function planBlockers(StarlinkAccount $row, int $planId): array
    {
        try {
            $this->planChange->target($row, $planId);
        } catch (InvalidArgumentException $refused) {
            return [$refused->getMessage()];
        }

        return [];
    }

    /**
     * Through the one-row writer the same change uses, inside this transaction.
     *
     * @param  array{operation_id:string,rows:array<int,mixed>,price_id?:int}|null  $basis
     */
    private function write(User $actor, StarlinkAccount $row, AccountBulkOperation $operation, ?array $basis): void
    {
        match ($operation->kind) {
            AccountBulkOperation::SERVICE_STATUS => $this->accounts->setServiceStatus($actor, $row, $operation->value),
            AccountBulkOperation::LOCATION => $this->accounts->changeLocation(
                $actor, $row,
                $operation->location['classification_id'],
                $operation->location['entity_id'],
                $operation->location['distribution_place_id'],
            ),
            AccountBulkOperation::OWNERSHIP_TYPE => $this->accounts->update($actor, $row, ['ownership_type' => $operation->value]),
            AccountBulkOperation::ACCOUNT_TYPE => $this->accounts->update($actor, $row, ['type' => $operation->value]),
            AccountBulkOperation::FINANCIAL_STATUS => $this->accounts->update($actor, $row, ['financial_status' => $operation->value]),
            AccountBulkOperation::NOTES => $this->accounts->setNotes($actor, $row, $operation->notesAfter($row->notes)),
            AccountBulkOperation::DUE_DATE => $this->accounts->update($actor, $row, [
                'payment_due_date' => $operation->value,
                'payment_date' => (string) $operation->paymentDay(),
            ]),
            AccountBulkOperation::BILLING_ACCOUNT => $this->accounts->update($actor, $row, ['billing_account' => $operation->value]),
            // The one-row change, on the fields and the price the preview
            // showed: price, history and audit as the edit form's own.
            AccountBulkOperation::PLAN => $this->planChange->apply(
                $actor, (int) $row->id, (int) $operation->planId, (int) ($basis['price_id'] ?? 0),
                $basis['rows'][(int) $row->id],
                AccountCommercialPlanHistory::SOURCE_ACCOUNT_BULK_EDIT,
            ),
        };
    }

    /**
     * The target as a person reads it: a move names the three levels.
     *
     * @return array<string,mixed>
     */
    private function describeTarget(AccountBulkOperation $operation): array
    {
        if ($operation->kind === AccountBulkOperation::NOTES) {
            return ['notes' => ['mode' => $operation->notesMode, 'text' => $operation->value]];
        }
        if ($operation->kind === AccountBulkOperation::FINANCIAL_STATUS) {
            return ['financial_status' => $operation->value, 'free' => InvoicePopulation::isFree($operation->value)];
        }
        if ($operation->kind === AccountBulkOperation::DUE_DATE) {
            return ['due_date' => $operation->value, 'payment_day' => $operation->paymentDay()];
        }
        if ($operation->kind === AccountBulkOperation::PLAN) {
            ['plan' => $plan, 'price' => $price] = $this->planChange->plan((int) $operation->planId);

            return ['plan' => AccountCommercialPlanChange::describe($plan, $price)];
        }
        if ($operation->location === null) {
            return [$operation->kind => $operation->value];
        }

        return [
            'classification' => $this->named(Classification::query()->find($operation->location['classification_id'])),
            'entity' => $this->named(Entity::query()->find($operation->location['entity_id'])),
            'distribution_place' => $this->named(DistributionPlace::query()->find($operation->location['distribution_place_id'])),
        ];
    }

    /**
     * What the selected rows hold now, grouped and counted — never the rows
     * themselves. Every one is a column the full projection shows, and only
     * the full projection reaches here (`authorize()`); the financial status
     * only for a person who also holds the sensitive-field key. Notes are
     * counted as written or empty, never quoted: a note is a paragraph, not a
     * value to group by.
     *
     * @param  Collection<int,StarlinkAccount>  $rows
     * @return list<array<string,mixed>>
     */
    private function beforeSummary(Collection $rows, AccountBulkOperation $operation): array
    {
        $plans = $operation->kind === AccountBulkOperation::PLAN
            ? CommercialPlan::query()->whereIn('id', $rows->pluck('commercial_plan_id')->filter())->pluck('name_ar', 'id')
            : collect();
        $groups = [];
        foreach ($rows as $row) {
            $value = match ($operation->kind) {
                AccountBulkOperation::LOCATION => [
                    'classification' => $row->classificationRecord?->name,
                    'entity' => $row->entityRecord?->name,
                    'distribution_place' => $row->distributionPlaceRecord?->name,
                ],
                AccountBulkOperation::OWNERSHIP_TYPE => ['value' => self::blankToNull($row->ownership_type)],
                AccountBulkOperation::ACCOUNT_TYPE => ['value' => self::blankToNull($row->type)],
                AccountBulkOperation::FINANCIAL_STATUS => ['value' => self::blankToNull($row->financial_status)],
                AccountBulkOperation::NOTES => ['notes' => self::blankToNull($row->notes) === null ? 'empty' : 'written'],
                AccountBulkOperation::DUE_DATE => ['value' => $row->payment_due_date?->toDateString(), 'payment_day' => self::blankToNull($row->payment_date)],
                AccountBulkOperation::BILLING_ACCOUNT => ['value' => self::blankToNull($row->billing_account)],
                AccountBulkOperation::PLAN => ['value' => $row->commercial_plan_id === null ? null : ($plans[$row->commercial_plan_id] ?? null)],
                default => ['value' => self::blankToNull($row->service_status)],
            };
            $key = json_encode($value, JSON_UNESCAPED_UNICODE);
            $groups[$key] ??= $value + ['count' => 0];
            $groups[$key]['count']++;
        }

        $sorted = array_values($groups);
        usort($sorted, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        if (count($sorted) <= self::BEFORE_GROUPS) {
            return $sorted;
        }
        $shown = array_slice($sorted, 0, self::BEFORE_GROUPS - 1);
        $rest = array_sum(array_column(array_slice($sorted, self::BEFORE_GROUPS - 1), 'count'));

        return [...$shown, ['other' => true, 'count' => $rest]];
    }

    /**
     * What a financial status change does to billing, counted over the rows it
     * changes. «مجاني» is the one value the invoice reads (`InvoicePopulation`):
     * a row that becomes free is priced 0.00 and filed in مجاني.xlsx for every
     * payment no issued invoice holds yet, and a row that stops being free is
     * priced on its plan again for the same payments. An issued invoice keeps
     * its amounts and its bucket either way (owner, 2026-10-31). Any other
     * status changes no amount.
     *
     * @param  list<StarlinkAccount>  $changes
     * @return array{becomes_free:int,stops_free:int}
     */
    private function billingEffect(array $changes, AccountBulkOperation $operation): array
    {
        $free = InvoicePopulation::isFree($operation->value);
        $effect = ['becomes_free' => 0, 'stops_free' => 0];
        foreach ($changes as $row) {
            $wasFree = InvoicePopulation::isFree($row->financial_status);
            if ($free && ! $wasFree) {
                $effect['becomes_free']++;
            } elseif (! $free && $wasFree) {
                $effect['stops_free']++;
            }
        }

        return $effect;
    }

    /** @return array<string,mixed> */
    private function auditTarget(AccountBulkOperation $operation): array
    {
        if ($operation->kind === AccountBulkOperation::NOTES) {
            return ['notes_mode' => $operation->notesMode, 'notes' => $operation->value];
        }
        if ($operation->kind === AccountBulkOperation::DUE_DATE) {
            return ['payment_due_date' => $operation->value, 'payment_date' => (string) $operation->paymentDay()];
        }
        if ($operation->kind === AccountBulkOperation::PLAN) {
            return ['commercial_plan_id' => $operation->planId];
        }

        return $operation->location ?? [$operation->kind => $operation->value];
    }

    /** @return array{id:int,name:string}|null */
    private function named(Classification|Entity|DistributionPlace|null $record): ?array
    {
        return $record === null ? null : ['id' => (int) $record->getKey(), 'name' => (string) $record->name];
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    private static function blankToNull(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }
}
