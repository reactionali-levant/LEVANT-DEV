<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeModeResolver;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use App\Platform\Auth\Services\PlatformPermissionService;

/**
 * What one actor may do in a Smart Import, decided once and then carried.
 *
 * Resolved from permissions and the canonical assignment, never from anything
 * the client sent. The resolver and the apply service both read this object, so
 * the preview cannot promise something the apply would refuse — which is the
 * failure mode a separate check in each would eventually produce.
 *
 * ## Why Employee is the interesting case
 *
 * Employee holds account-import authority and global account visibility, but
 * holds neither `master-data.entities.manage` nor
 * `master-data.distribution-places.manage`. Reading "can import accounts" as
 * "can therefore create the hierarchy those accounts need" would hand an
 * employee the power to invent access-control boundaries as a side effect of
 * uploading a spreadsheet. So it previews, it applies rows whose hierarchy
 * already exists, and rows that would require creation come back marked
 * `requires_admin_hierarchy_creation`.
 */
final readonly class SmartImportScope
{
    private function __construct(
        public User $actor,
        public bool $canPreview,
        public bool $canApply,
        public bool $canCreateClassifications,
        public bool $canCreateEntities,
        public bool $canCreatePlaces,
        /** Non-null for a scoped supervisor: the one classification it is confined to. */
        public ?int $fixedClassificationId,
        /**
         * The branches this actor may write in at all, or null for "any".
         *
         * `fixedClassificationId` answers "which branch does a blank cell
         * mean"; this answers "which branches may a row name". An Intake
         * Operator serving three classifications has no single branch to fill a
         * blank with, so it carries a set and no fixed id — and the set is also
         * checked against the branch an existing account already sits in, which
         * is the row that would otherwise re-home somebody else's estate while
         * naming nothing but an account number.
         *
         * @var list<int>|null
         */
        public ?array $allowedClassificationIds,
        public bool $seesAllAccounts,
        /** Modes this actor may run, by the per-mode import keys. */
        public bool $canInsert,
        public bool $canUpsert,
        /**
         * May this actor write the ملاحظات column?
         *
         * The same key the account page's own notes control requires. Import
         * authority is not notes authority: a file is a bulk edit, and the
         * column it would rewrite is free text somebody typed.
         */
        public bool $canWriteNotes = false,
        /**
         * May this actor write the financial columns
         * (`StarlinkAccount::sensitiveColumns()`)?
         *
         * The key that lets a person read them, and the one the account page
         * demands to write them. It was missing, so an importer the account
         * page refuses a billing mailbox could rewrite thousands of them by
         * uploading a workbook. The Excel row sync reads this same object.
         */
        public bool $canWriteSensitive = false,
    ) {}

    public static function for(
        User $actor,
        PlatformPermissionService $permissions,
        UserAssignmentService $assignments,
    ): self {
        $denied = new self($actor, false, false, false, false, false, null, null, false, false, false, false);

        if ($actor->isDisabled()) {
            return $denied;
        }

        $can = static fn (string $permission): bool => $permissions->allows($actor, $permission);

        // Import authority is the entry ticket. Billing and Sender hold none of
        // these keys, so they land on `$denied` and never reach a file.
        $mayImport = $can(PlatformPermissionService::ACCOUNTS_IMPORT)
            || $can(PlatformPermissionService::ACCOUNTS_IMPORT_INSERT)
            || $can(PlatformPermissionService::ACCOUNTS_IMPORT_UPSERT);

        // A classification supervisor imports inside its own branch. Its
        // authority to create entities and places comes from the
        // own-classification permissions, and its branch is re-resolved from
        // its own assignment — never from the file and never from the request.
        $ownEntities = $can(PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN);
        $ownPlaces = $can(PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN);
        $scopedManager = $ownEntities || $ownPlaces;

        /*
         * An Intake Operator imports the branches it was assigned.
         *
         * Same shape as the supervisor above — authority from an assignment
         * rather than from a key — but read from a different place, because an
         * operator holds no `user_scope_grants` and no `starlink-accounts.view`
         * at all. `intake_operators.assignedClassifications` is the canonical
         * operator authority everywhere else in Intake, so it is the authority
         * here too rather than a second answer to the same question.
         */
        $operatorClassificationIds = self::operatorClassificationIds($actor);
        $isOperator = $operatorClassificationIds !== [];

        if (! $mayImport && ! $scopedManager && ! $isOperator) {
            return $denied;
        }

        $fixedClassificationId = null;
        $allowedClassificationIds = null;
        if ($scopedManager
            && ! $can(PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE)
            && ! $can(PlatformPermissionService::MASTER_DATA_PLACES_MANAGE)) {
            // Fails closed: a missing, duplicated, wrong-level or deactivated
            // assignment resolves to null, and null here means "no branch",
            // which denies rather than widens.
            $fixedClassificationId = $assignments->classificationIdFor($actor);
            if ($fixedClassificationId === null) {
                return $denied;
            }
        } elseif (! $mayImport && $isOperator) {
            /*
             * Confined, because this is where the authority came from.
             *
             * Deliberately only when the actor holds no import key. An explicit
             * `starlink-accounts.import` grant is issued to a named person by an
             * administrator and has always meant the whole estate; an operator
             * who also holds it keeps exactly that. This arm adds authority to
             * somebody who had none — it is not a demotion applied to somebody
             * who did.
             */
            $allowedClassificationIds = $operatorClassificationIds;
            if (count($operatorClassificationIds) === 1) {
                // One branch is the supervisor case exactly, so it reuses the
                // supervisor field and every rule already written for it —
                // including "a blank classification cell means my branch".
                $fixedClassificationId = $operatorClassificationIds[0];
            }
        }

        return new self(
            actor: $actor,
            canPreview: true,
            canApply: true,
            // Creating a classification is never delegated. A supervisor
            // administering the classification it is assigned to could reshape
            // its own authorisation boundary; an employee has no hierarchy
            // authority at all.
            canCreateClassifications: $can(PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE),
            canCreateEntities: $can(PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE) || $ownEntities,
            canCreatePlaces: $can(PlatformPermissionService::MASTER_DATA_PLACES_MANAGE) || $ownPlaces,
            fixedClassificationId: $fixedClassificationId,
            allowedClassificationIds: $allowedClassificationIds,
            // The person's effective scope mode, which is what
            // AccountScopeResolver itself uses — never the role-default key.
            seesAllAccounts: (new AccountScopeModeResolver($permissions, $assignments))->isUnrestricted($actor),

            // The per-mode boundary. `starlink-accounts.import` is the broad key
            // and carries both; the narrow keys carry exactly their own mode.
            //
            // This lived in the classic importer, whose `permissionFor()` mapped
            // each mode to its own key, and Smart Import never had it — it took
            // any of the three keys as a ticket and then ran whatever mode the
            // request named. Survivable while both importers existed; not once
            // the other was retired, because an operator granted only
            // `import.insert` could then have overwritten the estate through the
            // only panel left. Permission to add rows is not permission to
            // change the ones already there.
            //
            // A scoped supervisor reaches this point on its hierarchy authority
            // and may hold no import key at all. `! $mayImport` keeps both modes
            // open for it, so this change narrows only actors whose authority is
            // actually expressed in these keys and moves nobody else. Without
            // that clause a supervisor was refused its own branch, which is what
            // the preview scope test caught.
            canInsert: ! $mayImport
                || $can(PlatformPermissionService::ACCOUNTS_IMPORT)
                || $can(PlatformPermissionService::ACCOUNTS_IMPORT_INSERT),
            canUpsert: ! $mayImport
                || $can(PlatformPermissionService::ACCOUNTS_IMPORT)
                || $can(PlatformPermissionService::ACCOUNTS_IMPORT_UPSERT),

            canWriteNotes: $can(PlatformPermissionService::ACCOUNTS_NOTES_UPDATE),
            canWriteSensitive: $can(PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW),
        );
    }

    /**
     * Why this actor's row loses columns it names, before any account is read.
     *
     * Named rather than silent: an operator whose notes or price column simply
     * had no effect would reasonably read that as the import losing data.
     *
     * One answer for the preview and the apply, so the preview's warning and
     * the apply's result count the same rows. A column the file names counts
     * even when its cell restates the stored value: the operator is told the
     * column has no effect for them, not which values differ.
     *
     * @param  array<string,mixed>  $row
     * @return list<string>
     */
    public function withheldBy(array $row): array
    {
        $reasons = [];
        if (! $this->canWriteNotes && array_key_exists('notes', $row)) {
            $reasons[] = SmartImportPreviewService::WITHHELD_NOTES;
        }
        if (! $this->canWriteSensitive
            && array_intersect_key($row, array_flip(StarlinkAccount::sensitiveColumns())) !== []) {
            $reasons[] = SmartImportPreviewService::WITHHELD_SENSITIVE;
        }

        return $reasons;
    }

    /**
     * The ACTIVE classifications an ACTIVE operator serves, ascending.
     *
     * Empty for everybody else, including a disabled operator row and an
     * operator whose classifications have all been deactivated — both of which
     * mean "no branch", which denies rather than widens.
     *
     * @return list<int>
     */
    private static function operatorClassificationIds(User $actor): array
    {
        /*
         * Resolved from the container rather than threaded through `for()`.
         *
         * This is a static factory, and the alternative is a fourth parameter
         * on six unrelated constructors — SmartImportController,
         * AccountCapabilities, WorkspaceService, ExcelAccountSyncService and
         * both SmartImport services — to delete a duplicated query. The point
         * of the change is that there is ONE definition of an operator's
         * classifications; sixteen mechanical edits would bury that.
         *
         * `operatorFor()` and not the chat-bound variant: an import is a web
         * act by an authenticated person, and no Telegram binding is involved
         * in it. That is the semantics this method already had.
         */
        return app(OperatorHierarchyScopeResolver::class)->classificationIdsFor($actor);
    }

    /**
     * May this actor run this mode?
     *
     * An unrecognised mode is false, not a default — the same rule the classic
     * importer's `permissionFor()` was narrowed to when its third mode went.
     */
    public function allowsMode(string $mode): bool
    {
        return match ($mode) {
            AccountImportBatch::MODE_INSERT_ONLY => $this->canInsert,
            AccountImportBatch::MODE_UPSERT => $this->canUpsert,
            default => false,
        };
    }

    /** Whether this actor may create anything at all in the hierarchy. */
    public function canCreateAnyHierarchy(): bool
    {
        return $this->canCreateClassifications || $this->canCreateEntities || $this->canCreatePlaces;
    }

    /**
     * The capability block the client is given.
     *
     * Real booleans, computed here, so the UI never infers authority from a
     * role string. The server re-derives all of it on apply regardless.
     *
     * @return array<string,bool>
     */
    public function toCapabilities(bool $destructiveAllowed = false): array
    {
        return [
            'can_apply' => $this->canApply,
            'can_create_classifications' => $this->canCreateClassifications,
            'can_create_entities' => $this->canCreateEntities,
            'can_create_distribution_places' => $this->canCreatePlaces,
            'can_write_notes' => $this->canWriteNotes,
            'can_write_sensitive' => $this->canWriteSensitive,
            'can_use_destructive_mode' => $destructiveAllowed && $this->canApply,
            'requires_fresh_2fa' => $destructiveAllowed,
        ];
    }
}
