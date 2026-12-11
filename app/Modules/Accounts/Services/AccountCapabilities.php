<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkOperation;
use App\Modules\Accounts\Services\SmartImport\SmartImportScope;
use App\Platform\Auth\Services\PlatformPermissionService;

/**
 * Server-computed capability booleans for the SPA.
 *
 * The client never receives permission strings and never evaluates them. It
 * renders an action if and only if the server said it may — which keeps the
 * single source of truth on the server where it belongs.
 */
final class AccountCapabilities
{
    /** @var list<string> */
    private const KEYS = [
        'can_create', 'can_update', 'can_update_location', 'can_update_availability',
        'can_update_service_status', 'can_update_notes',
        'can_delete', 'can_view_sensitive', 'can_view_all',
        'can_manage_classifications', 'can_manage_entities', 'can_manage_distribution_places',
        'can_manage_pending_mappings', 'can_import', 'can_export', 'can_change_commercial_plan',
    ];

    /**
     * The canonical table column order, declared here so the documented order
     * and the shipped order cannot drift apart.
     *
     * Positions 1-18 reproduce the Levant Link operational table exactly, in its
     * order, so an employee moving across recognises the row at a glance.
     * `AccountsTableParityTest` pins this order.
     *
     * HELPER-only columns follow in coherent groups rather than being
     * interleaved through the familiar ones. `operations` is always last and is
     * not a data column.
     *
     * @var list<string>
     */
    private const COLUMN_ORDER = [
        /*
         * --- Position 2 is a deliberate break with Levant Link -------------
         *
         * رمز الأمين is the code Finance's external accounting program uses for
         * the account. It occupied position 12 as `مؤقت للحاجة`, the free-text
         * placeholder Levant Link carried there and never gave a meaning; the
         * business asked for it beside the account number instead, because
         * quoting the pair — our number and theirs — is what reconciling with
         * الأمين actually consists of, and a column twelve places away is one
         * the reader scrolls to.
         *
         * So the Levant Link parity block below is now positions 1 and 3-19
         * rather than 1-18. That promise is deliberately broken here and only
         * here; every other column keeps its Levant Link neighbour, so the row
         * still reads the way the muscle memory expects.
         *
         * Sensitive, exactly as the placeholder was: it is Finance metadata and
         * it travels with the financial category, not beside it.
         */
        'account_number',           //  1  الرقم
        'ameen_code',               //  2  رمز الأمين   [sensitive]

        // --- Levant Link parity block, in LL's own order ------------------
        'device_type',              //  3  النوع  (LL `type` held the device kind)
        'account_name',             //  4  اسم الحساب
        'serial_number',            //  5  S/N
        'kit_number',               //  6  KIT
        'ut_number',                //  7  UT
        'acc_number',               //  8  ACC
        'classification',           //  9  التصنيف  (LL free-text `category`)
        'entity',                   // 10  الجهة
        'distribution_place',       // 11  الجهة الفرعية
        'payment_due_date',         // 12  تاريخ الاستحقاق
        'financial_status',         // 13  الحالة  (LL `status` = الحالة المالية) [sensitive]
        'payment_date',             // 14  تاريخ الدفع
        'ownership_type',           // 15  الملكية
        'billing_account',          // 16  حساب الفوترة  [sensitive]
        'notes',                    // 17  ملاحظات
        'service_status',           // 18  حالة الخدمة

        /*
         * --- HELPER-only: the price ------------------------------------------
         *
         * القيمة المالية — a plain number. It was an amount and a currency
         * stored as two columns and rendered as one cell until the owner
         * removed currency from this field.
         *
         * Appended rather than placed beside `financial_status`, which is the
         * line it is parsed out of and where it belongs by meaning. The first
         * eighteen columns are the Levant Link table in Levant Link's own
         * order, and two tests hold that parity; Levant Link had no such field,
         * so putting it inside the block would break a promise to every person
         * who reads this table by muscle memory.
         *
         * Sensitive, like the line it comes from — it is what the account
         * costs.
         */
        'financial_value',          // 19  [sensitive]

        /*
         * `availability_status`, `inventory_service_status`,
         * `allocation_status`, `allocation_order` and `reserved_at` are NOT
         * here, and their columns still exist.
         *
         * They described the FIFO allocation queue Activation V2 retired.
         * Nothing writes them any more — the import discards the machine
         * column, every new account is force-set to `allocation_status =
         * Disabled`, and the only surviving writer clears pre-V2 leftovers — so
         * displaying them meant every current account showed «غير متاح» under
         * حالة الحجز while حالة الخدمة read جاهز للتفعيل. The retired column
         * looked like the authoritative one.
         *
         * Eligibility is `service_status`, alone. The data stays for the
         * contract-phase drop; the table stops presenting a decommissioned
         * workflow as if an operator could still act on it.
         *
         * `availability_status` is here for a different reason. It is not
         * frozen — `PATCH /availability` still writes it under its own
         * permission — but nothing READS it: `ActivationSerialResolver` selects
         * on service status, device type, no serial, no activated_at and no
         * active job, and availability appears in none of it. An operator
         * marking a جاهز للتفعيل device «موقوف» to hold it back changed
         * nothing, and the table gave no hint. It must not become an
         * eligibility gate, so it stops being displayed as though it were one.
         * The enum, the column, the resource field, the export and the endpoint
         * are all untouched.
         */

        // --- HELPER-only: allocation -------------------------------------
        'intake_party',             // 21

        // --- HELPER-only: activation -------------------------------------
        'activated_at',             // 22
        // The plan the activation workflow recorded, beside the date of the
        // same event. Appended here rather than inserted into the Levant Link
        // parity block above, which reproduces a fixed historical order an
        // employee reads by position.
        'package',
        'active_activation',        // 23

        // --- HELPER-only: provenance -------------------------------------
        'origin',                   // 27
        'type',                     // 28  the legacy, unaudited column - kept so nothing is dropped
        'updated_at',               // 29
    ];

    /**
     * Columns the viewer may never hide.
     *
     * The account number is the row's identity and the operations menu is the
     * only way to act on it; hiding either leaves an unusable table.
     *
     * @var list<string>
     */
    private const MANDATORY_COLUMNS = ['account_number', 'operations'];

    /**
     * Sortable columns, mapped to what the database actually orders by.
     *
     * An allowlist, not a passthrough: the request names a key, never a column.
     * Hierarchy sorts order by the related record's name, which is what the cell
     * displays - ordering by the foreign key would sort by insertion accident.
     *
     * @var array<string,string>
     */
    private const SORTABLE = [
        'account_number' => 'account_number',
        'account_name' => 'account_name',
        'device_type' => 'device_type',
        'classification' => 'classifications.name_normalized',
        'entity' => 'entities.name_normalized',
        'distribution_place' => 'distribution_places.name_normalized',
        'payment_due_date' => 'payment_due_date',
        'payment_date' => 'payment_date',
        'ownership_type' => 'ownership_type',
        'service_status' => 'service_status',
        // The retired queue's sort keys are gone with its columns, and so is
        // availability's. A key outliving its header is a working control for a
        // workflow that no longer exists — see COLUMN_ORDER.
        'origin' => 'origin',
        'created_at' => 'created_at',
        'updated_at' => 'updated_at',
        // Sorting by a hidden column still leaks its ordering, so this one is
        // refused for viewers without sensitive-view - see sortableFor().
        'financial_status' => 'financial_status',
        // `financial_value` is the SPA's table-column key; the sort runs on
        // the database column behind it. The key kept its shorter name when
        // the currency half was dropped, so the two spellings are one field
        // rather than a pair. Refused for viewers without sensitive-view, like
        // the line above it — sorting by a hidden column still leaks its
        // ordering.
        'financial_value' => 'financial_value_amount',
    ];

    /** Columns every permitted viewer may render. */
    private const BASE_COLUMNS = [
        'account_number', 'account_name', 'type', 'device_type',
        'classification', 'entity', 'distribution_place',
        'serial_number', 'kit_number', 'ut_number', 'acc_number',
        'intake_party', 'service_status',
        'ownership_type', 'notes', 'row_color', 'is_active', 'origin',
        'payment_due_date', 'payment_date',
        // `package` sits with the activation fields because that is what it
        // describes — the plan the activation workflow recorded. Placed after
        // `activated_at` rather than inside the Levant Link parity block
        // above, which reproduces a fixed historical order nobody should
        // reshuffle to insert a new column.
        'activated_at', 'package', 'active_activation', 'created_at', 'updated_at',
    ];

    /**
     * The account fields a scoped role may see, in the approved order.
     *
     * A classification supervisor and a sender receive these and nothing else.
     * Everything absent from this list is absent by decision, not by oversight:
     * allocation status and order, availability, inventory service status,
     * reservation and active-activation state, origin, row colour, the
     * pending-import columns and the three sensitive financial fields are all
     * internal to operations or to another role's job.
     *
     * `id` is here because a record has to be addressable; it is the resource
     * key, not a business field.
     *
     * The payload is BUILT from this list — never built in full and then
     * trimmed. A field added to the full resource tomorrow does not silently
     * appear here.
     *
     * @var list<string>
     */
    private const RESTRICTED_FIELDS = [
        'id',
        'account_number',
        'type',
        'account_name',
        'serial_number',
        'kit_number',
        'ut_number',
        'acc_number',
        'classification_name',
        'entity_name',
        'distribution_place_name',
        'payment_due_date',
        'payment_date',
        'ownership_type',
        'notes',
        /*
         * Three operational fields, added on the owner's decision.
         *
         * A scoped viewer could see WHICH devices are theirs and not whether
         * one was running, on what plan, or since when — so the question went
         * to somebody with a wider account every time.
         *
         * They are visibility, not authority: the service-status transition and
         * every edit route keep their own permission checks, and nothing
         * financial moved. `financial_status`, `financial_value_amount`,
         * `billing_account` and `ameen_code` are still absent from this list by
         * decision, as are the allocation and reservation internals.
         */
        'service_status',
        'package',
        'package_label',
        'commercial_plan',
        'activated_at',
        'updated_at',
    ];

    /**
     * The same restriction expressed in table-column keys.
     *
     * The resource names a hierarchy field `classification_name`; the table
     * column is `classification`. Keeping both lists side by side makes the
     * mapping visible instead of hiding it in a translation step.
     *
     * @var list<string>
     */
    private const RESTRICTED_COLUMNS = [
        'account_number',
        'type',
        'account_name',
        'serial_number',
        'kit_number',
        'ut_number',
        'acc_number',
        'classification',
        'entity',
        'distribution_place',
        'payment_due_date',
        'payment_date',
        'ownership_type',
        'notes',
        // The column keys for the three fields above. Kept in the same order
        // so the table reads the way the payload is built.
        'service_status',
        'package',
        'activated_at',
        'updated_at',
    ];

    public const PROJECTION_FULL = 'full';

    public const PROJECTION_RESTRICTED = 'restricted';

    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly UserAssignmentService $assignments,
    ) {}

    /** @return array<string,bool> */
    public function forUser(?User $user): array
    {
        if ($user === null || $user->isDisabled()) {
            return array_fill_keys(self::KEYS, false);
        }

        $can = fn (string $permission): bool => $this->permissions->allows($user, $permission);

        return [
            'can_create' => $can(PlatformPermissionService::ACCOUNTS_CREATE),
            'can_update' => $can(PlatformPermissionService::ACCOUNTS_UPDATE),
            'can_update_location' => $can(PlatformPermissionService::ACCOUNTS_UPDATE_LOCATION),
            'can_update_availability' => $can(PlatformPermissionService::ACCOUNTS_AVAILABILITY_UPDATE),
            'can_update_service_status' => $can(PlatformPermissionService::ACCOUNTS_SERVICE_STATUS_UPDATE),
            'can_update_notes' => $can(PlatformPermissionService::ACCOUNTS_NOTES_UPDATE),
            'can_delete' => $can(PlatformPermissionService::ACCOUNTS_DELETE),
            'can_view_sensitive' => $can(PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW),
            // The effective scope MODE, not the role-default key: a person set
            // to `restricted` inside an `all` role must not be told otherwise.
            'can_view_all' => (new AccountScopeModeResolver($this->permissions, $this->assignments))->isUnrestricted($user),
            'can_manage_classifications' => $can(PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE),
            'can_manage_entities' => $can(PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE),
            'can_manage_distribution_places' => $can(PlatformPermissionService::MASTER_DATA_PLACES_MANAGE),
            'can_manage_pending_mappings' => $can(PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE)
                || $can(PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE)
                || $can(PlatformPermissionService::MASTER_DATA_PLACES_MANAGE),
            /*
             * Asked of the importer itself rather than of the permission table.
             *
             * The three import keys are not the whole authority and have not
             * been for a while: a classification supervisor imports its own
             * branch on its hierarchy permissions, and an Intake Operator now
             * imports its assigned classifications on its operator assignment.
             * Reading only the keys here hid the panel from actors the server
             * would have accepted — a feature nobody could reach.
             */
            'can_import' => SmartImportScope::for($user, $this->permissions, $this->assignments)->canApply,
            // Either key permits invoking the export; neither changes what it
            // contains. Reported as one flag because the button is one button.
            'can_export' => $can(PlatformPermissionService::ACCOUNTS_EXPORT)
                || $can(PlatformPermissionService::ACCOUNTS_EXPORT_SCOPED),
            'can_change_commercial_plan' => $this->canChangeCommercialPlan($user),
        ];
    }

    /**
     * Whether this person may change an account's commercial plan from its
     * edit form (`AccountCommercialPlanChange`, which asks this on every write).
     *
     * It sets the plan LEVANT bills from, so it takes the bar the reviewed sync
     * recovery set for writing money (`ProviderUpgradeReview::mayReview()`):
     * the EXPLICIT_ONLY `starlink-plans.manage`, the financial fields on the
     * unrestricted projection — plus `starlink-accounts.update`, because it is
     * an account edit. The account's scope is the caller's to resolve.
     */
    public function canChangeCommercialPlan(?User $user): bool
    {
        return $user !== null && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::ACCOUNTS_UPDATE)
            && $this->permissions->allows($user, PlatformPermissionService::PLANS_MANAGE)
            && $this->canViewSensitive($user)
            && ! $this->isRestricted($user);
    }

    /**
     * The bulk edits this person may start, in a fixed order: each operation
     * whose one-row permissions they all hold, beside the right to view
     * accounts at all — and none on the restricted projection, whose table
     * does not show what a bulk preview would count. Empty means the table
     * offers no selection.
     *
     * A hint for drawing the page. `AccountBulkEditService` asks the same
     * questions again, of the stored person, on every preview and apply.
     *
     * @return list<string>
     */
    public function bulkOperationsFor(?User $user): array
    {
        // `allows()` refuses a disabled person every key.
        if ($user === null || $this->isRestricted($user)
            || ! $this->permissions->allows($user, PlatformPermissionService::ACCOUNTS_VIEW)) {
            return [];
        }

        return array_values(array_filter(
            AccountBulkOperation::KINDS,
            fn (string $kind): bool => array_reduce(
                AccountBulkOperation::PERMISSIONS[$kind],
                fn (bool $held, string $key): bool => $held && $this->permissions->allows($user, $key),
                true,
            ),
        ));
    }

    /**
     * Which account projection this viewer gets.
     *
     * Driven by the role rather than by a permission, because the restriction
     * is not "may they see field X" — it is "this role's job needs these
     * sixteen fields and no others". Consumed by the API resource, the export
     * and the Telegram card so all three agree.
     */
    public function projectionFor(?User $user): string
    {
        return $user !== null && isset(User::ROLE_ASSIGNMENT_COLUMN[$user->role])
            ? self::PROJECTION_RESTRICTED
            : self::PROJECTION_FULL;
    }

    public function isRestricted(?User $user): bool
    {
        return $this->projectionFor($user) === self::PROJECTION_RESTRICTED;
    }

    /** @return list<string> */
    public function restrictedFields(): array
    {
        return self::RESTRICTED_FIELDS;
    }

    public function canViewSensitive(?User $user): bool
    {
        return $user !== null
            && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);
    }

    /**
     * Does the lookup bot's card carry the financial block for this person —
     * the one decision the bot and the lookup users page both read.
     *
     * The effective sensitive-fields permission, on the full projection only.
     * A sender or classification supervisor gets the restricted card whatever
     * permission rows they hold, and that card never carries money, so for
     * them the answer is no. The page asked `canViewSensitive()` alone and
     * badged such a person «يرى البيانات المالية» while the bot sent them
     * nothing.
     */
    public function canViewLookupFinancial(?User $user): bool
    {
        return ! $this->isRestricted($user) && $this->canViewSensitive($user);
    }

    /**
     * Columns the client may render. Sensitive columns are absent — not null —
     * for users without the sensitive-view permission.
     *
     * @return list<string>
     */
    public function visibleColumns(?User $user): array
    {
        if ($this->isRestricted($user)) {
            // A restricted viewer cannot be offered a column the API will not
            // send; the two lists have to describe the same payload.
            return self::RESTRICTED_COLUMNS;
        }

        return $this->canViewSensitive($user)
            ? [...self::BASE_COLUMNS, ...StarlinkAccount::SENSITIVE_FIELDS]
            : self::BASE_COLUMNS;
    }

    /**
     * The table column order for this viewer, sensitive columns removed.
     *
     * Removed rather than flagged: a column the client never hears about cannot
     * be rendered empty, and cannot be recovered from frontend state.
     *
     * @return list<string>
     */
    public function columnOrder(?User $user): array
    {
        // A restricted viewer first, and this was the bug.
        //
        // `visibleColumns()` returned RESTRICTED_COLUMNS for a scoped role and
        // said in its own comment that the two lists have to describe the same
        // payload — and this method never asked. So a classification supervisor
        // was handed the full column order while the API sent the restricted
        // projection, the table rendered `service_status` for a row that has no
        // such field, and the cell renderer called `.trim()` on undefined.
        //
        // The whole page went white. Not a missing column: a crash.
        if ($this->isRestricted($user)) {
            return self::RESTRICTED_COLUMNS;
        }

        if ($this->canViewSensitive($user)) {
            return self::COLUMN_ORDER;
        }

        $sensitive = StarlinkAccount::SENSITIVE_FIELDS;

        return array_values(array_filter(
            self::COLUMN_ORDER,
            fn (string $column): bool => ! in_array($column, $sensitive, true),
        ));
    }

    /** @return list<string> */
    public function mandatoryColumns(): array
    {
        return self::MANDATORY_COLUMNS;
    }

    /**
     * Sort keys this viewer may use.
     *
     * @return list<string>
     */
    public function sortableFor(?User $user): array
    {
        $keys = array_keys(self::SORTABLE);
        // A restricted reader sorts by its own columns only: ordering by a
        // field the projection never carries (`origin`, `device_type`,
        // `created_at`, the financial ones even with a sensitive grant) still
        // discloses it row against row.
        if ($this->isRestricted($user)) {
            return array_values(array_intersect($keys, self::RESTRICTED_COLUMNS));
        }
        if ($this->canViewSensitive($user)) {
            return array_values($keys);
        }

        $sensitive = StarlinkAccount::SENSITIVE_FIELDS;

        return array_values(array_filter(
            $keys,
            fn (string $key): bool => ! in_array($key, $sensitive, true),
        ));
    }

    /** The database expression for a sort key, or null when it is not sortable. */
    public function sortExpression(string $key): ?string
    {
        return self::SORTABLE[$key] ?? null;
    }
}
