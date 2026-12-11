<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\AvailabilityStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountIdentifier;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Writes to the unified account table.
 *
 * Each mutation is gated by its own permission rather than one broad "update",
 * so a user who may flip availability does not thereby gain the right to edit
 * billing. Every write is scoped, transactional and audited.
 *
 * This service only ever writes the OPERATIONAL, FINANCIAL, MANUAL and
 * IDENTITY categories. Inventory and reservation columns belong to the
 * activation workflow and are never touched here.
 */
final class UnifiedAccountService
{
    /** Columns a manual create/update may set, by permission. */
    private const IDENTITY_FIELDS = [
        'account_name', 'type', 'serial_number', 'kit_number', 'ut_number', 'acc_number',
    ];

    private const OPERATIONAL_FIELDS = ['ownership_type', 'payment_due_date', 'payment_date'];

    /**
     * Writing any of these additionally requires the sensitive-field permission.
     *
     * `financial_value_amount` is deliberately NOT here, and the omission is
     * easy to mistake for one. It IS a financial column — `CATEGORY_FINANCIAL`
     * lists it, and the sensitive-field gate hides it from a reader without the
     * permission — but the web form does not AUTHOR it. The workbook column is
     * the record of what an account costs (`AccountRowDiff::CLEARED_BY_BLANK`
     * says why an emptied cell there means the cost is now nothing), so the
     * price arrives through Smart Import and the Excel sync and nowhere else.
     *
     * Adding it here would create a second authoring surface for one number,
     * and the two would disagree the first time somebody edited the account
     * between syncs. `AccountWritePayload` on the SPA side omits it for the
     * same reason; the two sides are consistent on purpose, and
     * `AccountEditWorkflowTest::test_fields_owned_by_other_workflows_cannot_be_forged_into_the_edit`
     * sends the field at this endpoint and asserts the column stays null.
     */
    private const FINANCIAL_FIELDS = ['financial_status', 'billing_account', 'ameen_code'];

    /** The three hierarchy ids, which an edit submits together or not at all. */
    private const HIERARCHY_KEYS = ['classification_id', 'entity_id', 'distribution_place_id'];

    /** A planned location of "detach this account", as distinct from "no change". */
    private const LOCATION_CLEARED = 'cleared';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PlatformPermissionService $permissions,
        private readonly AccountScopeResolver $resolver,
        private readonly HierarchyValidator $hierarchy,
        private readonly ServiceStatusTransitionService $transitions,
    ) {}

    /**
     * @param  array<string,mixed>  $data
     */
    public function create(User $actor, array $data): StarlinkAccount
    {
        $this->authorize($actor, PlatformPermissionService::ACCOUNTS_CREATE);

        $deviceType = DeviceType::tryFrom((string) ($data['device_type'] ?? ''));
        if ($deviceType === null) {
            throw new InvalidArgumentException('invalid_device_type');
        }
        $number = AccountNumber::from((string) ($data['account_number'] ?? ''), $deviceType);

        // A manually created record names its Classification and Entity; the
        // Place is optional (an account may serve the Entity as a whole). Only
        // an import may leave the hierarchy unresolved.
        $hierarchy = $this->hierarchy->validateAssignment($actor, [
            'classification_id' => $data['classification_id'] ?? null,
            'entity_id' => $data['entity_id'] ?? null,
            'distribution_place_id' => $data['distribution_place_id'] ?? null,
        ], requireEntity: true);

        try {
            return $this->createLocked($actor, $data, $number, $deviceType, $hierarchy);
        } catch (UniqueConstraintViolationException) {
            throw new InvalidArgumentException('account_identifier_conflict');
        }
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  array{classification_id:?int,entity_id:?int,distribution_place_id:?int}  $hierarchy
     */
    private function createLocked(User $actor, array $data, AccountNumber $number, DeviceType $deviceType, array $hierarchy): StarlinkAccount
    {
        return DB::transaction(function () use ($actor, $data, $number, $deviceType, $hierarchy): StarlinkAccount {
            if (StarlinkAccount::query()->where('account_number', $number->value)->exists()) {
                throw new InvalidArgumentException('account_number_taken');
            }

            $fields = $this->pick($data, self::IDENTITY_FIELDS)
                + $this->pick($data, self::OPERATIONAL_FIELDS)
                + $hierarchy
                + [
                    'account_number' => $number->value,
                    'device_type' => $deviceType->value,
                    'allocation_status' => AllocationStatus::Disabled->value,
                    'availability_status' => AvailabilityStatus::Available->value,
                    'is_active' => true,
                    'origin' => 'manual',
                    'created_by_user_id' => $actor->id,
                    'updated_by_user_id' => $actor->id,
                ];

            /*
             * Held back from the insert and applied as a transition afterwards.
             *
             * A brand-new row has no stored value to tolerate, so the vocabulary
             * is enforced strictly here — and creating an account as `محجوز` has
             * to reach the queue the same way every other route into `محجوز`
             * does, rather than writing the word and leaving allocation unaware
             * of it.
             */
            $requestedStatus = null;
            if (array_key_exists('service_status', $data)) {
                $this->authorize($actor, PlatformPermissionService::ACCOUNTS_SERVICE_STATUS_UPDATE);
                $requestedStatus = $data['service_status'];
                if ($requestedStatus !== null && ! ServiceStatus::isApproved((string) $requestedStatus)) {
                    throw new InvalidArgumentException(ServiceStatusTransitionService::ERR_NOT_APPROVED);
                }
            }
            if ($this->wants($data, self::FINANCIAL_FIELDS)) {
                $this->authorize($actor, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);
                $fields += $this->pick($data, self::FINANCIAL_FIELDS);
            }

            $fields = $this->normalizeSerial($fields);
            $this->assertIdentifiersFree($fields, null);

            $account = new StarlinkAccount;
            $account->forceFill($fields)->save();

            if ($requestedStatus !== null) {
                $this->transitions->applyLocked($actor, $account, (string) $requestedStatus);
            }

            $this->audit->success('accounts', 'account.created', $actor, [
                'account_id' => $account->id,
                'account_number' => $account->account_number,
                'classification_id' => $hierarchy['classification_id'],
                'entity_id' => $hierarchy['entity_id'],
                'distribution_place_id' => $hierarchy['distribution_place_id'],
            ]);

            return $account;
        }, 3);
    }

    /**
     * ONE account edit, from the web form: all of it commits, or none of it does.
     *
     * An edit can touch three domains at once — where the account is filed, what
     * its service status is, and its ordinary columns — and each of those is a
     * separate act with its own permission, its own validation and its own audit
     * action. They used to run as three separate transactions, orchestrated by
     * the controller, so a request that moved an account and then failed on a
     * duplicate serial committed the move and refused the rest. The account was
     * left in a state the operator never asked for and was never told about.
     *
     * This is the whole edit, in one transaction. The three writers below are
     * unchanged and still enforce everything they enforced: each takes its own
     * row lock, checks its own permission, validates its own domain and writes
     * its own audit row. Nested inside this one they become savepoints, so a
     * refusal at any step unwinds every step before it — including the audit
     * rows, which is the point. An `account.location_changed` for a move that
     * did not survive the request is a lie the log would keep telling.
     *
     * ## Authorization happens BEFORE the transaction opens
     *
     * Every permission and scope decision this edit needs is taken up front, so
     * a DENIAL is audited outside the transaction and survives the rollback. It
     * is the same reason `ExcelAccountSyncService` audits its scope denial
     * outside its own transaction: a refusal that rolls itself away is a refusal
     * nobody can investigate. The writers still re-check inside — they are
     * public and have other callers — and that second check is their guarantee,
     * not this one's.
     *
     * @param  array<string,mixed>  $data  the validated PATCH body
     */
    public function applyEdit(User $actor, StarlinkAccount $account, array $data): StarlinkAccount
    {
        $location = $this->plannedLocation($account, $data);
        $status = $this->plannedServiceStatus($account, $data);
        $columns = array_diff_key($data, array_flip([...self::HIERARCHY_KEYS, 'service_status']));

        if ($location === null && $status === null && $columns === []) {
            return $account;
        }

        $this->assertInScope($actor, $account);
        if ($columns !== []) {
            $this->authorize($actor, PlatformPermissionService::ACCOUNTS_UPDATE);
            if ($this->wants($columns, self::FINANCIAL_FIELDS)) {
                $this->authorize($actor, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);
            }
        }
        if ($location !== null) {
            $this->authorize($actor, PlatformPermissionService::ACCOUNTS_UPDATE_LOCATION);
        }
        if ($location === self::LOCATION_CLEARED) {
            // Before the transaction, so the denial's audit survives the rollback.
            $this->assertMayDetach($actor, $account);
        }
        if ($status !== null) {
            $this->authorize($actor, PlatformPermissionService::ACCOUNTS_SERVICE_STATUS_UPDATE);
        }

        return DB::transaction(function () use ($actor, $account, $location, $status, $columns): StarlinkAccount {
            $current = $account;

            if ($location === self::LOCATION_CLEARED) {
                $current = $this->clearLocation($actor, $current);
            } elseif ($location !== null) {
                $current = $this->changeLocation(
                    $actor, $current,
                    $location['classification_id'],
                    $location['entity_id'],
                    $location['distribution_place_id'],
                );
            }

            // The status guard must see the identifiers this edit will leave,
            // not those the drawer originally loaded. Checking the status
            // first both refused a valid serial-clear + ready transition and
            // let a new serial be added after a ready-pool check had passed.
            // These writes are still inside this transaction: a refused
            // transition rolls back the columns, the move and their audits.
            if ($columns !== []) {
                $current = $this->update($actor, $current, $columns);

                // An omitted/unchanged status is not a transition, but adding
                // a new serial must not create a serial-bearing ready row.
                // Judge the normalized change on the locked saved model: an
                // echoed legacy serial, its removal, and unrelated corrections
                // remain editable without a service-status permission.
                if ($status === null
                    && $current->wasChanged('serial_number')
                    && $current->serial_number !== null
                    && ServiceStatus::match($current->service_status) === ServiceStatus::ReadyForActivation) {
                    $blockers = $this->transitions->blockersFor($current, $current->service_status);
                    if ($blockers !== []) {
                        throw new InvalidArgumentException($blockers[0]);
                    }
                }
            }

            if ($status !== null) {
                $current = $this->setServiceStatus($actor, $current, $status['value']);
            }

            return $current;
        }, 3);
    }

    /**
     * The hierarchy half of an edit: a location change, a detach, or nothing.
     *
     * Three states, kept apart deliberately, because collapsing any two of them
     * is how this endpoint used to refuse ordinary work:
     *
     *  - **Absent.** The request says nothing about where the account is filed,
     *    so the row keeps what it has. Absent is NOT null. Much of the estate
     *    predates the hierarchy and carries none, or only a classification;
     *    requiring a complete one to change a serial would make those rows
     *    permanently uneditable, and repairing master data is not the price of
     *    fixing a typo.
     *  - **Present and identical to the stored trio.** Also nothing. A form that
     *    posts what it loaded has not asked for a move, and treating it as one
     *    demanded the location permission for an unrelated edit, wrote a
     *    spurious `account.location_changed`, and cleared the `pending_*` names
     *    an import left for a human to map.
     *  - **Present and different.** A real move, or — as three nulls — a real
     *    detach.
     *
     * A trio that names only some of its levels is refused rather than filled in
     * with nulls the caller never sent: the request has not said what it wants
     * the row to become. `HierarchyValidator` remains the authority on whether a
     * complete trio is internally consistent; it reads
     * `entity_distribution_place_assignments`, never the Place's legacy
     * `entity_id` column.
     *
     * @param  array<string,mixed>  $data
     * @return array{classification_id:?int,entity_id:?int,distribution_place_id:?int}|self::LOCATION_CLEARED|null
     */
    private function plannedLocation(StarlinkAccount $account, array $data): array|string|null
    {
        $submitted = array_intersect_key($data, array_flip(self::HIERARCHY_KEYS));
        if ($submitted === []) {
            return null;
        }
        if (count($submitted) !== count(self::HIERARCHY_KEYS)) {
            throw new InvalidArgumentException('hierarchy_incomplete');
        }

        $requested = [];
        $current = [];
        foreach (self::HIERARCHY_KEYS as $key) {
            $requested[$key] = $submitted[$key] === null ? null : (int) $submitted[$key];
            $current[$key] = $account->getAttribute($key) === null ? null : (int) $account->getAttribute($key);
        }

        if ($requested === $current) {
            return null;
        }

        return $requested === array_fill_keys(self::HIERARCHY_KEYS, null)
            ? self::LOCATION_CLEARED
            : $requested;
    }

    /**
     * The status half of an edit: a domain transition, or nothing.
     *
     * A value identical to the stored one is not a transition and is skipped
     * outright. That is not politeness: re-sending it would demand the
     * service-status permission from somebody editing a note, and on a row whose
     * stored status is already inconsistent with its own columns — a legacy
     * `جاهز للتفعيل` on a serial-bearing account — the pool check would refuse
     * the edit over a state the operator never touched and cannot fix here.
     * Adding or replacing the serial is checked separately in applyEdit(): a
     * status no-op must not create a new inconsistent ready row.
     *
     * @param  array<string,mixed>  $data
     * @return array{value:?string}|null
     */
    private function plannedServiceStatus(StarlinkAccount $account, array $data): ?array
    {
        if (! array_key_exists('service_status', $data)) {
            return null;
        }

        $requested = $data['service_status'] === null ? null : (string) $data['service_status'];
        $stored = $account->service_status === null ? null : (string) $account->service_status;

        return $requested === $stored ? null : ['value' => $requested];
    }

    /**
     * @param  array<string,mixed>  $data
     */
    public function update(User $actor, StarlinkAccount $account, array $data): StarlinkAccount
    {
        $this->authorize($actor, PlatformPermissionService::ACCOUNTS_UPDATE);
        $this->assertInScope($actor, $account);

        try {
            return $this->updateLocked($actor, $account, $data);
        } catch (UniqueConstraintViolationException) {
            throw new InvalidArgumentException('account_identifier_conflict');
        }
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function updateLocked(User $actor, StarlinkAccount $account, array $data): StarlinkAccount
    {
        return DB::transaction(function () use ($actor, $account, $data): StarlinkAccount {
            $locked = StarlinkAccount::query()->lockForUpdate()->findOrFail($account->id);

            $fields = $this->pick($data, self::IDENTITY_FIELDS) + $this->pick($data, self::OPERATIONAL_FIELDS);
            if ($this->wants($data, self::FINANCIAL_FIELDS)) {
                $this->authorize($actor, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);
                $fields += $this->pick($data, self::FINANCIAL_FIELDS);
            }
            $fields['updated_by_user_id'] = $actor->id;

            $before = $this->snapshot($locked, array_keys($fields));
            $fields = $this->normalizeSerial($fields);
            $this->assertIdentifiersFree($fields, (int) $locked->getKey());
            $locked->forceFill($fields)->save();

            $this->audit->success('accounts', 'account.updated', $actor, [
                'account_id' => $locked->id,
                'account_number' => $locked->account_number,
                'changed' => array_keys(array_diff_key($fields, ['updated_by_user_id' => null])),
                'before' => $before,
            ]);

            return $locked;
        }, 3);
    }

    public function changeLocation(User $actor, StarlinkAccount $account, ?int $classificationId, ?int $entityId, ?int $placeId): StarlinkAccount
    {
        $this->authorize($actor, PlatformPermissionService::ACCOUNTS_UPDATE_LOCATION);
        $this->assertInScope($actor, $account);

        $hierarchy = $this->hierarchy->validateAssignment($actor, [
            'classification_id' => $classificationId,
            'entity_id' => $entityId,
            'distribution_place_id' => $placeId,
        ], requireEntity: true);

        return DB::transaction(function () use ($actor, $account, $hierarchy): StarlinkAccount {
            $locked = StarlinkAccount::query()->lockForUpdate()->findOrFail($account->id);
            $before = [
                'classification_id' => $locked->classification_id,
                'entity_id' => $locked->entity_id,
                'distribution_place_id' => $locked->distribution_place_id,
            ];

            // Resolving the hierarchy also clears any unresolved import values
            // for the levels now decided.
            $locked->forceFill($hierarchy + [
                'pending_classification_name' => null,
                'pending_classification_hash' => null,
                'pending_entity_name' => null,
                'pending_entity_hash' => null,
                'pending_distribution_place_name' => null,
                'pending_distribution_place_hash' => null,
                'updated_by_user_id' => $actor->id,
            ])->save();

            $this->audit->success('accounts', 'account.location_changed', $actor, [
                'account_id' => $locked->id,
                'account_number' => $locked->account_number,
                'before' => $before,
                'after' => $hierarchy,
            ]);

            return $locked;
        }, 3);
    }

    /**
     * Detach an account from the hierarchy without moving it anywhere.
     *
     * Separate from changeLocation() because that one validates a destination,
     * and there is no destination here. Passing three nulls through it is
     * refused by design — `requireEntity: true` demands a Classification and an
     * Entity, so a partial hierarchy cannot be written by accident — so "clear" needed to be said
     * out loud rather than expressed as an incomplete move.
     *
     * The same permission as a move, because this changes where an account is
     * filed, and losing a destination is not a smaller act than changing one.
     *
     * Workflow safety is the CALLER's, exactly as it is for changeLocation:
     * AccountRelocationPolicy refuses a row that is queued, reserved or held by
     * an activation job. It is not enforced here because an administrator
     * repairing a mis-filed account is supposed to be able to detach one, and
     * that is often the repair being made. The database agrees about the worst
     * case regardless — `starlink_accounts_available_ready_chk` refuses an
     * available row with no classification.
     */
    public function clearLocation(User $actor, StarlinkAccount $account): StarlinkAccount
    {
        $this->authorize($actor, PlatformPermissionService::ACCOUNTS_UPDATE_LOCATION);
        $this->assertInScope($actor, $account);

        $this->assertMayDetach($actor, $account);

        return DB::transaction(function () use ($actor, $account): StarlinkAccount {
            $locked = StarlinkAccount::query()->lockForUpdate()->findOrFail($account->id);
            $before = [
                'classification_id' => $locked->classification_id,
                'entity_id' => $locked->entity_id,
                'distribution_place_id' => $locked->distribution_place_id,
            ];

            // The unresolved import names go with the ids. Leaving them would
            // make a detached account look like one waiting to be mapped, and
            // the pending-mapping screen would offer to file it somewhere.
            $locked->forceFill([
                'classification_id' => null,
                'entity_id' => null,
                'distribution_place_id' => null,
                'pending_classification_name' => null,
                'pending_classification_hash' => null,
                'pending_entity_name' => null,
                'pending_entity_hash' => null,
                'pending_distribution_place_name' => null,
                'pending_distribution_place_hash' => null,
                'updated_by_user_id' => $actor->id,
            ])->save();

            $this->audit->success('accounts', 'account.location_cleared', $actor, [
                'account_id' => $locked->id,
                'account_number' => $locked->account_number,
                'before' => $before,
            ]);

            return $locked;
        }, 3);
    }

    public function setAvailability(User $actor, StarlinkAccount $account, AvailabilityStatus $status): StarlinkAccount
    {
        return $this->quickChange(
            $actor, $account,
            PlatformPermissionService::ACCOUNTS_AVAILABILITY_UPDATE,
            ['availability_status' => $status->value],
            'account.availability_changed',
        );
    }

    /**
     * The one service-status write the platform offers, and a domain transition
     * rather than a field edit.
     *
     * Not `quickChange`: since `محجوز` means "in the activation inventory", the
     * status and the queue have to move together or not at all, and that is what
     * ServiceStatusTransitionService owns. The permission, the scope check and
     * the row lock stay here, where every other account write has them.
     */
    public function setServiceStatus(User $actor, StarlinkAccount $account, ?string $status): StarlinkAccount
    {
        $this->authorize($actor, PlatformPermissionService::ACCOUNTS_SERVICE_STATUS_UPDATE);
        $this->assertInScope($actor, $account);

        return DB::transaction(function () use ($actor, $account, $status): StarlinkAccount {
            $locked = StarlinkAccount::query()->lockForUpdate()->findOrFail($account->id);
            $locked->updated_by_user_id = $actor->id;
            $this->transitions->applyLocked($actor, $locked, $status);

            return $locked;
        }, 3);
    }

    public function setNotes(User $actor, StarlinkAccount $account, ?string $notes): StarlinkAccount
    {
        return $this->quickChange(
            $actor, $account,
            PlatformPermissionService::ACCOUNTS_NOTES_UPDATE,
            ['notes' => $notes],
            'account.notes_changed',
        );
    }

    public function delete(User $actor, StarlinkAccount $account): void
    {
        $this->authorize($actor, PlatformPermissionService::ACCOUNTS_DELETE);
        $this->assertInScope($actor, $account);

        DB::transaction(function () use ($actor, $account): void {
            $locked = StarlinkAccount::query()->lockForUpdate()->findOrFail($account->id);

            // An account carrying activation history is archived, never removed:
            // the intake job rows reference it with restrictOnDelete and the
            // history is evidence.
            if ($locked->activationJobs()->exists()) {
                $locked->forceFill(['is_active' => false, 'updated_by_user_id' => $actor->id])->save();
                $this->audit->success('accounts', 'account.archived', $actor, [
                    'account_id' => $locked->id,
                    'account_number' => $locked->account_number,
                    'reason' => 'has_activation_history',
                ]);

                return;
            }

            $number = $locked->account_number;
            $id = $locked->id;
            $locked->delete();

            $this->audit->success('accounts', 'account.deleted', $actor, [
                'account_id' => $id,
                'account_number' => $number,
            ]);
        }, 3);
    }

    /**
     * @param  array<string,mixed>  $fields
     */
    private function quickChange(User $actor, StarlinkAccount $account, string $permission, array $fields, string $action): StarlinkAccount
    {
        $this->authorize($actor, $permission);
        $this->assertInScope($actor, $account);

        return DB::transaction(function () use ($actor, $account, $fields, $action): StarlinkAccount {
            $locked = StarlinkAccount::query()->lockForUpdate()->findOrFail($account->id);
            $before = $this->snapshot($locked, array_keys($fields));

            $locked->forceFill($fields + ['updated_by_user_id' => $actor->id])->save();

            $this->audit->success('accounts', $action, $actor, [
                'account_id' => $locked->id,
                'account_number' => $locked->account_number,
                'before' => $before,
                'after' => $fields,
            ]);

            return $locked;
        }, 3);
    }

    private function authorize(User $actor, string $permission): void
    {
        $canonical = User::query()->find($actor->id);
        if ($canonical === null || $canonical->isDisabled() || ! $this->permissions->allows($canonical, $permission)) {
            $this->audit->denied('accounts', 'account.change_denied', $canonical, ['permission' => $permission]);
            throw new InvalidArgumentException('permission_denied');
        }
    }

    /**
     * A detached account sits outside every grant, so only somebody who sees
     * the whole estate still sees it afterwards. A scoped user detaching one
     * made it vanish from them — the same "filed where its author cannot see
     * it" defect HierarchyValidator refuses for a move, one level further up
     * (found in review, 2026-11-13; it predates the optional Place).
     */
    private function assertMayDetach(User $actor, StarlinkAccount $account): void
    {
        if ($this->resolver->wouldSee($actor, null, null, null)) {
            return;
        }
        $this->audit->denied('accounts', 'account.change_denied', $actor, [
            'account_id' => $account->id,
            'reason' => 'detach_outside_scope',
        ]);
        throw new InvalidArgumentException('hierarchy_outside_scope');
    }

    private function assertInScope(User $actor, StarlinkAccount $account): void
    {
        $visible = $this->resolver
            ->apply(StarlinkAccount::query()->whereKey($account->id), $actor)
            ->exists();
        if (! $visible) {
            $this->audit->denied('accounts', 'account.change_denied', $actor, [
                'account_id' => $account->id,
                'reason' => 'outside_scope',
            ]);
            throw new InvalidArgumentException('account_outside_scope');
        }
    }

    /**
     * @param  list<string>  $keys
     * @return array<string,mixed>
     */
    private function snapshot(StarlinkAccount $account, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            if ($key === 'updated_by_user_id') {
                continue;
            }
            $value = $account->getAttribute($key);
            $out[$key] = $value instanceof \BackedEnum ? $value->value : $value;
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  list<string>  $keys
     * @return array<string,mixed>
     */
    private function pick(array $data, array $keys): array
    {
        return array_intersect_key($data, array_flip($keys));
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  list<string>  $keys
     */
    private function wants(array $data, array $keys): bool
    {
        return array_intersect_key($data, array_flip($keys)) !== [];
    }

    /**
     * Refuse a secondary identifier another account already holds.
     *
     * Serial, KIT, UT and ACC each carry a UNIQUE index, so without this the
     * manual form answered a duplicate with a 500 — while Smart Import and the
     * Excel sync, writing the same four columns, both answer
     * `account_identifier_conflict`. Three writers, one rule, and the operator
     * who typed the value is the one who should be told.
     *
     * Values are compared AFTER normalisation and only when actually present,
     * so an account re-sending its own unchanged identifier is not a conflict
     * with itself — a create-versus-update difference that a shared check has
     * to make explicit. A cleared identifier releases the value and cannot
     * collide.
     *
     * The indexes remain the final boundary: this check reads the other rows
     * without locking them, so two writers claiming one identifier for two
     * different accounts can both find it free. `UniqueConstraintViolation` is
     * mapped to the same code, because the outcome is the same — somebody else
     * has it.
     *
     * @param  array<string,mixed>  $fields  already normalised
     */
    private function assertIdentifiersFree(array $fields, ?int $ownAccountId): void
    {
        foreach (['serial_number', ...AccountIdentifier::COLUMNS] as $column) {
            $value = $fields[$column] ?? null;
            if ($value === null || $value === '') {
                continue;
            }

            $taken = StarlinkAccount::query()
                ->where($column, $value)
                ->when($ownAccountId !== null, fn ($q) => $q->whereKeyNot($ownAccountId))
                ->exists();

            if ($taken) {
                throw new InvalidArgumentException('account_identifier_conflict');
            }
        }
    }

    /**
     * Serials are stored in the lookup form the unique index compares on, and
     * an emptied field stores NULL — '' is a value to a unique index and two
     * of them would collide. Same rule as the import, the provider writer and
     * the activation success write.
     *
     * @param  array<string,mixed>  $fields
     * @return array<string,mixed>
     */
    private function normalizeSerial(array $fields): array
    {
        if (array_key_exists('serial_number', $fields) && is_string($fields['serial_number'])) {
            $normalized = SerialNumber::normalize($fields['serial_number']);
            $fields['serial_number'] = $normalized === '' ? null : $normalized;
        }

        // KIT, UT and ACC through the same canonical shape. They carry UNIQUE
        // indexes too, and '' is a value to an index — two accounts with an
        // empty KIT would collide where two accounts with no KIT do not.
        return AccountIdentifier::normalizeFields($fields);
    }
}
