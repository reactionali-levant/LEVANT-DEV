<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ExcelSync;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\ServiceStatusTransitionService;
use App\Modules\Accounts\Services\SmartImport\AccountRowDiff;
use App\Modules\Accounts\Services\SmartImport\ActivationOwnedAccountFields;
use App\Modules\Accounts\Services\SmartImport\HierarchyResolution;
use App\Modules\Accounts\Services\SmartImport\HierarchyResolutionService;
use App\Modules\Accounts\Services\SmartImport\SmartImportScope;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\Accounts\ValueObjects\AccountCellDate;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The workbook's one write into the estate: replace the rows an operator selected.
 *
 * ## The contract: the selected row is authoritative
 *
 * For the Data Entry workflow the workbook IS the record. A selected row
 * replaces the account for every mapped workbook column — the same nineteen
 * columns, under the same field names and the same canonicalisation, that
 * `WorkbookContract` + `AccountRowDiff` define for Smart Import, because they
 * are the same file. The first version of this endpoint assumed a restricted
 * twelve-field patch client instead; that assumption was wrong about the
 * product and is gone.
 *
 * Blank semantics are the full-replacement pair:
 *
 *  - a mapped field PRESENT and blank clears the stored value;
 *  - a field ABSENT from the payload is outside this sync and never touched.
 *
 * ## What still never comes from a file
 *
 * `account_number` is the selector, matched as a string so `000123` stays
 * distinct from `123`, and is never written. The retired allocation columns
 * (`allocation_status`, `allocation_order`, `inventory_service_status`,
 * `availability_status`) and the operator-authored `row_color` are refused by
 * omission — exactly as Smart Import refuses them. `device_type` is derived
 * from the account-number grammar and the number cannot change here.
 *
 * ## Canonical services, not private copies
 *
 *  - hierarchy — `HierarchyResolutionService`, the exact resolver Smart Import
 *    uses: exact match, parent-first, blank-cell-clears with a warning,
 *    contradictions refused, the shared-place many-to-many honoured. The one
 *    narrowing: this boundary NEVER creates master data. A workbook token is
 *    the weakest credential that reaches account data, and a cell typo must not
 *    mint an access-control boundary — an unknown name fails the row.
 *  - service status — `ServiceStatusTransitionService`. A pool-crossing change
 *    goes through `applyLocked()` under the row lock, so `جاهز للتفعيل` from
 *    the cell either becomes real claimable inventory immediately or refuses
 *    the whole row by name. A blank cell routes to the domain's own defined
 *    clear, `applyLocked(null)`.
 *  - identifiers — `AccountRowDiff::fieldsFor()` normalises the serial and the
 *    KIT/UT/ACC trio into the one shape every writer stores, and the guarded
 *    UNIQUE indexes stay the final boundary.
 *  - in-flight protection — `ActivationOwnedAccountFields::inFlight()`: a row
 *    that would race an activation that is open RIGHT NOW is refused whole,
 *    `activation_in_progress`, rather than half-written. A finished activation
 *    is history and holds nothing; retrying once the job is terminal syncs
 *    everything.
 *
 * ## Update-only, per-row atomic
 *
 * A row whose account the estate does not have is reported, never created — a
 * create needs authority and a hierarchy decision this boundary deliberately
 * cannot express. Each row runs in its own transaction; every refusal is
 * thrown, so a refusal discovered after the ordinary columns were written takes
 * the whole row back with it and a failed row never half-overwrites an account.
 */
final readonly class ExcelAccountSyncService
{
    /** The ability a token must carry to reach this at all. */
    public const ABILITY = 'module.accounts.excel.sync';

    /** How many rows one call may carry. */
    public const MAX_ROWS = 200;

    /**
     * Payload field => account column, for the directly-written columns.
     *
     * The workbook side of `AccountRowDiff::IMPORTABLE`: every mapped data
     * column of the nineteen-column contract. The three hierarchy names travel
     * separately (`HIERARCHY_FIELDS`) because they resolve to ids rather than
     * being columns, and `service_status` is listed here but may be lifted out
     * of the plain write and handed to the transition service.
     *
     * @var array<string,string>
     */
    public const WRITABLE = [
        'type' => 'type',
        'account_name' => 'account_name',
        'serial_number' => 'serial_number',
        'kit_number' => 'kit_number',
        'ut_number' => 'ut_number',
        'acc_number' => 'acc_number',
        'notes' => 'notes',
        'payment_due_date' => 'payment_due_date',
        'financial_status' => 'financial_status',
        'payment_date' => 'payment_date',
        'ownership_type' => 'ownership_type',
        'billing_account' => 'billing_account',
        // رمز الأمين. Finance metadata, free-form text, no grammar and no
        // uniqueness — the workbook column is where Finance authors it.
        'ameen_code' => 'ameen_code',
        'financial_value_amount' => 'financial_value_amount',
        'service_status' => 'service_status',
    ];

    /**
     * The three hierarchy name fields, resolved — never written as text.
     *
     * @var array<string,string> payload field => resolver level
     */
    public const HIERARCHY_FIELDS = [
        'source_classification' => 'classification',
        'source_entity' => 'entity',
        'source_distribution_place' => 'distribution_place',
    ];

    /** The row failure for a hierarchy name this boundary will not create. */
    public const REASON_HIERARCHY_NOT_FOUND = 'hierarchy_not_found';

    public function __construct(
        private AccountScopeResolver $scopes,
        private PlatformPermissionService $permissions,
        private UserAssignmentService $assignments,
        private HierarchyResolutionService $hierarchy,
        private ServiceStatusTransitionService $serviceStatus,
        private AuditLogger $audit,
    ) {}

    /**
     * Apply one batch. Every row is decided on its own.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return array{results:list<array<string,mixed>>,synced:int,failed:int}
     */
    public function sync(User $actor, array $rows): array
    {
        if ($rows === []) {
            throw new InvalidArgumentException('excel_sync_no_rows');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new InvalidArgumentException('excel_sync_row_limit_exceeded');
        }

        // The same scope object Smart Import derives, so the two surfaces can
        // never disagree about what this actor's file may do to the hierarchy.
        $scope = SmartImportScope::for($actor, $this->permissions, $this->assignments);

        $shaped = [];
        foreach ($rows as $row) {
            $shaped[] = $this->shape(is_array($row) ? $row : []);
        }

        // One bulk prime for the whole batch — names and the matched accounts —
        // exactly how the Smart Import chunk loop feeds the resolver.
        $numbers = array_values(array_filter(array_column($shaped, 'account_number'),
            static fn ($number): bool => is_string($number) && $number !== ''));
        $matched = $numbers === []
            ? collect()
            : StarlinkAccount::query()->whereIn('account_number', $numbers)->get();
        $this->hierarchy->prime($shaped, $matched);

        $results = [];
        $synced = 0;
        $failed = 0;

        foreach ($shaped as $shape) {
            $result = $this->syncRow($actor, $scope, $shape);
            $results[] = $result;
            if ($result['status'] === 'synced' || $result['status'] === 'unchanged') {
                $synced++;
            } else {
                $failed++;
            }
        }

        // Counts and account numbers only. Never the cell values — they are
        // imported business data, and the audit trail is not a copy of it.
        $this->audit->success('accounts', 'excel_sync.batch_applied', $actor, [
            'rows' => count($rows),
            'synced' => $synced,
            'failed' => $failed,
        ]);

        return ['results' => $results, 'synced' => $synced, 'failed' => $failed];
    }

    /**
     * @param  array<string,mixed>  $shape
     * @return array<string,mixed>
     */
    private function syncRow(User $actor, SmartImportScope $scope, array $shape): array
    {
        $line = $shape['row'];
        $rawNumber = $shape['account_number'];

        if (! is_string($rawNumber) || $rawNumber === '') {
            return $this->failure($line, null, 'missing_account_number');
        }
        $number = $rawNumber;

        // Grammar only. The device type is inferred the same way the workbook
        // reader infers it, and a malformed identity is refused before any
        // lookup so a typo cannot match a different account.
        try {
            AccountNumber::from($number, $this->deviceTypeFor($number));
        } catch (InvalidArgumentException) {
            return $this->failure($line, $number, 'invalid_account_number');
        }

        if ($shape['invalid_due_date']) {
            // The 1970-01-01 defence: an Excel date serial or any other
            // non-calendar spelling never reaches the `date` cast, which would
            // read a number as a Unix timestamp and file the epoch as a fact.
            return $this->failure($line, $number, 'invalid_payment_due_date');
        }

        if (! $shape['carries_fields']) {
            return $this->failure($line, $number, 'no_writable_fields');
        }

        try {
            return $this->writeRow($actor, $scope, $shape, $line, $number);
        } catch (ExcelSyncRowRefused $refused) {
            /*
             * Thrown, not returned, so DB::transaction rolls the row back —
             * a refusal discovered after the ordinary columns were written
             * (a pool rule, an identifier the index caught) must not leave a
             * half-replaced account behind. The scope denial is audited HERE,
             * outside the transaction, or the rollback would take the audit
             * row with it.
             */
            if ($refused->auditAccountId !== null) {
                /*
                 * Every authorization refusal, not only the scope one.
                 *
                 * A workbook that syncs three hundred rows and refuses four
                 * used to leave no trace of which four or why, so the only
                 * account of the incident was the operator's description of a
                 * dialog. Actor, account, reason and operation are enough to
                 * answer it from the audit trail; none of them is row data.
                 *
                 * The scope case keeps its original `outside_scope` value so
                 * existing rows and this one read the same.
                 */
                $this->audit->denied('accounts', 'excel_sync.row_denied', $actor, [
                    'account_id' => $refused->auditAccountId,
                    'reason' => $refused->reason === 'account_outside_scope'
                        ? 'outside_scope'
                        : $refused->reason,
                    'operation' => 'update',
                ]);
            }

            return $this->failure($line, $number, $refused->reason);
        } catch (UniqueConstraintViolationException) {
            /*
             * The index caught what the check could not: two writers claiming
             * one identifier for two DIFFERENT accounts can both find it free,
             * because the conflict check reads the other accounts without
             * locking them. The UNIQUE indexes are the final boundary; this is
             * the same answer the check gives, because the outcome is
             * identical — somebody else has it.
             */
            return $this->failure($line, $number, 'account_identifier_conflict');
        }
    }

    /**
     * @param  array<string,mixed>  $shape
     * @return array<string,mixed>
     */
    private function writeRow(
        User $actor,
        SmartImportScope $scope,
        array $shape,
        ?int $line,
        string $number,
    ): array {
        return DB::transaction(function () use ($actor, $scope, $shape, $line, $number): array {
            // Exact match on the stored string, so leading zeros decide
            // identity exactly as they do everywhere else in the estate.
            $account = StarlinkAccount::query()
                ->where('account_number', $number)
                ->lockForUpdate()
                ->first();

            if ($account === null) {
                throw new ExcelSyncRowRefused('account_not_found');
            }

            /*
             * The same authority the web list and the lookup bot read: re-run
             * the scope query against this one id. A token never reaches a row
             * the person it was issued to cannot see.
             */
            $visible = $this->scopes
                ->apply(StarlinkAccount::query()->whereKey($account->id), $actor)
                ->exists();
            if (! $visible) {
                throw new ExcelSyncRowRefused('account_outside_scope', auditAccountId: (int) $account->id);
            }

            $resolution = $this->hierarchy->resolve($shape, $scope, $account);
            if ($resolution->isBlocked()) {
                throw new ExcelSyncRowRefused((string) $resolution->blockedReason);
            }
            if ($resolution->proposedClassification !== null
                || $resolution->proposedEntity !== null
                || $resolution->proposedPlace !== null) {
                // The name resolves to nothing that exists. Smart Import would
                // plan a creation; this boundary refuses instead — see the
                // class comment.
                throw new ExcelSyncRowRefused(self::REASON_HIERARCHY_NOT_FOUND);
            }
            if ($resolution->needsPlaceAssignment && ! $scope->canCreatePlaces) {
                // Linking a shared place to a new branch is the same authority
                // Smart Import demands for it.
                throw new ExcelSyncRowRefused(HierarchyResolution::REQUIRES_ADMIN, auditAccountId: (int) $account->id);
            }

            $moved = [
                $resolution->classificationId,
                $resolution->entityId,
                $resolution->placeId,
            ] !== [
                $account->classification_id === null ? null : (int) $account->classification_id,
                $account->entity_id === null ? null : (int) $account->entity_id,
                $account->distribution_place_id === null ? null : (int) $account->distribution_place_id,
            ];
            if ($moved && ! ($scope->canApply && $scope->canUpsert)) {
                /*
                 * Moving an account between branches is Smart Import's
                 * authority — the EXPLICIT_ONLY import keys — and the token
                 * ability must not become a cheaper way around them. A row
                 * that merely restates where the account already is carries no
                 * move and passes.
                 */
                throw new ExcelSyncRowRefused('permission_denied', auditAccountId: (int) $account->id);
            }

            // Not stripped here: this surface refuses a row whole rather than
            // apply part of it, so the notes gate is the refusal below. The
            // financial columns are not gated on this surface at all yet —
            // `ExcelSyncForbiddenDiagnosisTest` records that asymmetry with
            // the account editor and Smart Import.
            $fields = AccountRowDiff::fieldsFor($shape, $resolution, mayWriteNotes: true, mayWriteSensitive: true);
            // Grammar-derived from the immutable number; a row cannot restate it.
            unset($fields['device_type']);

            // Import authority is not notes authority — the same permission the
            // account page demands, refused visibly when the row would actually
            // change the note and simply not consulted when it would not.
            if (array_key_exists('notes', $fields)
                && AccountRowDiff::changes(['notes' => $fields['notes']], $account) !== []
                && ! $this->permissions->allows($actor, PlatformPermissionService::ACCOUNTS_NOTES_UPDATE)) {
                throw new ExcelSyncRowRefused('permission_denied', auditAccountId: (int) $account->id);
            }

            /*
             * An activation that is genuinely open right now, and this row
             * carries a column it would be racing: refuse the row whole.
             *
             * This used to strip those columns, write the rest and report the
             * row as `synced` with a note. Under the authoritative-row contract
             * that is the dangerous answer — the operator declared the whole
             * row true and got an account that is half the workbook and half
             * something else, counted as a success. Either the row lands
             * complete or it does not land.
             *
             * `inFlight()`: a finished activation is history, and history owns
             * nothing. Smart Import once used a broader rule that treated
             * `activated_at` as a permanent claim, which meant every account
             * the estate ever activated silently stopped accepting a corrected
             * serial, status, name or hierarchy for the rest of its life. Both
             * surfaces now ask this same question and differ only in what they
             * do with the answer — Smart Import strips and reports, this one
             * refuses the row whole.
             */
            $collides = ActivationOwnedAccountFields::ownedIn(
                // What the row would CHANGE, not what it mentions. Every sync
                // carries the full mapped set including the hierarchy ids, so
                // testing presence would refuse every row on a held account —
                // including one that only restates what the account already
                // says. Re-sending a value races nothing.
                AccountRowDiff::changes($fields, $account),
            );
            if ($collides !== [] && ActivationOwnedAccountFields::inFlight($account)) {
                throw new ExcelSyncRowRefused('activation_in_progress');
            }

            /*
             * The status leaves the plain column write in two cases: a blank
             * cell, which routes to the domain's own defined clear, and a
             * pool-crossing change, which `transitionTargetFor()` — the single
             * shared definition of "this change is the pool's business" —
             * hands to `applyLocked()` under this row's lock.
             */
            $clearsStatus = false;
            $transition = null;
            if (array_key_exists('service_status', $fields) && $fields['service_status'] === null) {
                unset($fields['service_status']);
                $clearsStatus = $account->service_status !== null;
            } else {
                $transition = $this->serviceStatus->transitionTargetFor($account, $fields);
                if ($transition !== null) {
                    unset($fields['service_status']);
                }
            }

            $before = AccountRowDiff::changes($fields, $account);

            /*
             * A secondary identifier already held by a DIFFERENT account —
             * serial included, now that the workbook writes it. Checked inside
             * the transaction against the locked row; only the changed ones,
             * because re-sending an account's own identifier is not a
             * conflict. The UNIQUE indexes remain the final boundary.
             */
            if ($this->identifierConflictIn(array_intersect_key($fields, $before), (int) $account->getKey()) !== null) {
                throw new ExcelSyncRowRefused('account_identifier_conflict');
            }

            $link = $resolution->needsPlaceAssignment
                && $resolution->entityId !== null
                && $resolution->placeId !== null;

            if ($before === [] && $transition === null && ! $clearsStatus && ! $link) {
                return $this->outcome($line, $number, 'unchanged', [], $resolution->warnings);
            }

            if ($before !== []) {
                // Quiet: the workbook is not an activation event, and the
                // model's observers exist for domain transitions this cannot
                // make on its own.
                $account->forceFill($fields + ['updated_by_user_id' => $actor->getKey()])->saveQuietly();
            }

            if ($link) {
                $this->linkPlace((int) $resolution->entityId, (int) $resolution->placeId, $actor);
            }

            if ($transition !== null || $clearsStatus) {
                /*
                 * After the ordinary columns, deliberately: the pool rules must
                 * judge the values the row is establishing — a serial cleared
                 * in the same breath as `جاهز للتفعيل` is a claimable account.
                 * A refusal here throws, and the transaction takes every write
                 * above back with it.
                 */
                try {
                    $this->serviceStatus->applyLocked($actor, $account, $transition);
                } catch (InvalidArgumentException $e) {
                    throw new ExcelSyncRowRefused($e->getMessage());
                }
                $before['service_status'] = true;
            }

            return $this->outcome($line, $number, 'synced', array_keys($before), $resolution->warnings);
        }, 3);
    }

    /**
     * One payload row, normalised into the shape the resolver and the diff read.
     *
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function shape(array $row): array
    {
        $shape = [
            'row' => isset($row['row']) && is_numeric($row['row']) ? (int) $row['row'] : null,
            'account_number' => is_string($row['account_number'] ?? null) ? trim((string) $row['account_number']) : null,
            'invalid_due_date' => false,
            'carries_fields' => false,
        ];

        foreach (array_keys(self::WRITABLE) as $field) {
            if (! array_key_exists($field, $row)) {
                continue;
            }
            $value = $row[$field];
            if (is_array($value) || is_object($value) || is_bool($value)) {
                continue;
            }
            $shape['carries_fields'] = true;

            if ($field === 'financial_value_amount') {
                // The one numeric column; a blank cell clears the pair.
                $shape[$field] = is_string($value) && trim($value) === '' ? null : $value;

                continue;
            }

            // Every other mapped column stores text. A JSON number — the
            // evaluated =DAY() result, say — becomes the text the estate has
            // always stored for it; a present-but-blank cell clears.
            $text = trim((string) $value);
            $shape[$field] = $text === '' ? null : $text;
        }

        if (array_key_exists('payment_due_date', $shape) && $shape['payment_due_date'] !== null) {
            $normalized = AccountCellDate::parse((string) $shape['payment_due_date']);
            if ($normalized === null) {
                $shape['invalid_due_date'] = true;
            } else {
                $shape['payment_due_date'] = $normalized;
            }
        }

        /*
         * The hierarchy names, plus the presence record `instructs()` reads.
         * Presence is what turns a blank cell into an instruction: the workbook
         * always sends all three, so its blanks clear — and a payload that
         * omits a level (an older client, a test) says nothing about it, which
         * preserves. The exact two-state rule Smart Import's readers report.
         */
        $present = [];
        foreach (self::HIERARCHY_FIELDS as $field => $level) {
            if (! array_key_exists($field, $row)) {
                continue;
            }
            $value = $row[$field];
            if (is_array($value) || is_object($value)) {
                continue;
            }
            $present[] = $level;
            $shape['carries_fields'] = true;
            $text = $value === null ? '' : trim((string) $value);
            $shape[$field] = $text === '' ? null : $text;
        }
        $shape['hierarchy_present'] = $present;

        return $shape;
    }

    /**
     * The first identifier in this patch that another account already holds.
     *
     * @param  array<string,mixed>  $changed  column => new value
     */
    private function identifierConflictIn(array $changed, int $accountId): ?string
    {
        foreach (['serial_number', 'kit_number', 'ut_number', 'acc_number'] as $identifier) {
            $value = $changed[$identifier] ?? null;
            if ($value === null || $value === '') {
                // Clearing an identifier releases it; it cannot collide.
                continue;
            }

            $taken = StarlinkAccount::query()
                ->where($identifier, $value)
                ->whereKeyNot($accountId)
                ->exists();

            if ($taken) {
                return $identifier;
            }
        }

        return null;
    }

    /**
     * The same link Smart Import's apply creates: one shared place, one
     * assignment per branch, reactivated rather than duplicated when a
     * deactivated row already exists.
     */
    private function linkPlace(int $entityId, int $placeId, User $actor): void
    {
        $existing = EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $entityId)
            ->where('distribution_place_id', $placeId)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            if (! $existing->is_active) {
                $existing->forceFill(['is_active' => true])->save();
            }

            return;
        }

        $assignment = new EntityDistributionPlaceAssignment;
        $assignment->forceFill([
            'entity_id' => $entityId,
            'distribution_place_id' => $placeId,
            'is_active' => true,
            'created_by_user_id' => $actor->getKey(),
        ])->save();
    }

    private function deviceTypeFor(string $number): DeviceType
    {
        return str_starts_with(mb_strtoupper($number), 'M')
            ? DeviceType::Mini
            : DeviceType::Standard;
    }

    /**
     * A row that succeeded, whole.
     *
     * There is no `withheld` key any more, and its absence is the contract
     * rather than an omission: this surface no longer has a partial outcome to
     * report. A row either applied completely or was refused by name.
     *
     * @param  list<string>  $changed
     * @param  list<string>  $warnings
     * @return array<string,mixed>
     */
    private function outcome(
        ?int $line,
        string $number,
        string $status,
        array $changed,
        array $warnings,
    ): array {
        $result = ['row' => $line, 'account_number' => $number, 'status' => $status];
        if ($changed !== []) {
            $result['changed'] = $changed;
        }
        if ($warnings !== []) {
            $result['warnings'] = $warnings;
        }

        return $result;
    }

    /** @return array<string,mixed> */
    private function failure(?int $line, ?string $number, string $reason): array
    {
        return [
            'row' => $line,
            'account_number' => $number,
            'status' => 'failed',
            'reason' => $reason,
        ];
    }
}
