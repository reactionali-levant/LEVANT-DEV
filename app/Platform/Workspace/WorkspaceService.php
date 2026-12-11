<?php

declare(strict_types=1);

namespace App\Platform\Workspace;

use App\Models\User;
use App\Modules\Accounts\Services\MasterDataAccessGate;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Modules\Accounts\Services\SmartImport\SmartImportScope;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundIntakeGate;
use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityManagementAuthorizer;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\PlatformRoleRegistry;
use Illuminate\Support\Facades\Route;

/**
 * What this person's platform looks like: which workspace they are in, where it
 * starts, what is in the menu, and what the pages may offer.
 *
 * The server decides all of it. React renders what it is given and never infers
 * authority from a role string — a menu built client-side from `user.role` is a
 * menu that disagrees with the API the moment a permission changes, and the way
 * it disagrees is by offering links that 403.
 *
 * **Removing a navigation entry is not a security boundary.** Every route is
 * still authorised server-side; the menu exists so people are not offered doors
 * that will not open. Both halves are computed from the same permission
 * service, so they cannot drift.
 *
 * Failure is closed. A disabled user, a scoped role whose assignment is
 * missing, duplicated or pointing at a deactivated record, and a role with no
 * workspace yet all get the same safe minimum: profile, security and logout.
 * That is deliberate — a supervisor whose assignment broke resolves to an empty
 * scope anyway, so offering it the accounts page would only produce a blank
 * screen and a support ticket.
 */
final readonly class WorkspaceService
{
    /** Workspace keys. Presentation only — never an authorisation input. */
    public const WORKSPACE_ADMIN = 'admin';

    public const WORKSPACE_STAFF = 'staff';

    public const WORKSPACE_SUPERVISOR = 'classification_supervisor';

    public const WORKSPACE_BILLING = 'billing';

    /** Internal financial staff. Provider Billing and nothing else, by design. */
    public const WORKSPACE_FINANCE = 'finance';

    public const WORKSPACE_MINIMAL = 'minimal';

    public const WORKSPACE_SENDER = 'sender';

    // -- sidebar sections -----------------------------------------------------
    //
    // The admin menu used to carry two values — null and 'admin' — in whatever
    // order the items happened to be written, and `groupedNavigation()` groups by
    // *consecutive run*. One item without a section sat in the middle of the
    // admin block, so the menu rendered as five groups with the إدارة header
    // twice and an unlabelled group between them. React also saw duplicate keys,
    // because the group key was the section name.
    //
    // Sections are ids now, and `orderNavigation()` sorts by SECTION_ORDER
    // before the payload leaves the server. A section cannot appear twice
    // because every item carrying that id is adjacent by construction, and it
    // cannot appear empty because a group only exists if an item put it there.

    /** Filing and following requests. */
    public const SECTION_REQUESTS = 'requests';

    /** The account estate and its hierarchy. */
    public const SECTION_ACCOUNTS = 'accounts';

    /** Intake configuration and the identities behind it. */
    public const SECTION_INTAKE = 'intake';

    /**
     * The lookup bot, which is a different bot.
     *
     * Its own section rather than a card inside the intake area. It has its own
     * token and its own webhook, and filing it under الاستقبال would repeat the
     * conflation this reorganisation exists to undo — under a tidier name, which
     * is worse than under an obviously wrong one.
     */
    public const SECTION_TELEGRAM_TOOLS = 'telegram_tools';

    /** Running the platform itself. */
    public const SECTION_PLATFORM = 'platform';

    /** Your own account. Always last, because it is never what you came for. */
    public const SECTION_ACCOUNT = 'account';

    /**
     * The order sections appear in, once and for the whole platform.
     *
     * `null` first: the entry point every workspace has. Anything not listed
     * sorts after everything listed rather than vanishing — a new section with
     * no order is visible at the bottom, which is a bug somebody notices,
     * instead of an item that silently disappears.
     *
     * @var list<?string>
     */
    private const SECTION_ORDER = [
        null,
        self::SECTION_REQUESTS,
        self::SECTION_ACCOUNTS,
        self::SECTION_INTAKE,
        self::SECTION_TELEGRAM_TOOLS,
        self::SECTION_PLATFORM,
        self::SECTION_ACCOUNT,
    ];

    public function __construct(
        private PlatformPermissionService $permissions,
        private UserAssignmentService $assignments,
        private RequestCenterService $requests,
        private EntityBoundIntakeGate $entityBound,
        private MasterDataAccessGate $masterData,
        private ProviderBillingAuthorizer $providerBilling,
        private PlatformRoleRegistry $roles,
        private IntakeIdentityManagementAuthorizer $intakeIdentities,
    ) {}

    /**
     * The whole contract for one user.
     *
     * @return array{key:string,home:string,navigation:list<array{key:string,label:string,href:string,section?:string}>,capabilities:array<string,bool>,notice:?string}
     */
    public function for(User $user): array
    {
        // A disabled account keeps its role in the database and loses every
        // door. Checked first so nothing below has to remember to.
        if ($user->isDisabled()) {
            return $this->minimal('account_disabled');
        }

        return match ($user->role) {
            User::ROLE_ADMIN => $this->admin($user),
            User::ROLE_EMPLOYEE => $this->staff($user),
            User::ROLE_CLASSIFICATION_SUPERVISOR => $this->supervisor($user),
            User::ROLE_BILLING => $this->billing($user),
            User::ROLE_FINANCE => $this->finance($user),
            User::ROLE_SENDER => $this->sender($user),
            // An administrator-created role. The staff workspace is the one
            // whose every tool is gated by a permission, so a custom role
            // shows exactly what its permissions reach and nothing else. It is
            // never the sender or supervisor workspace: those are intake
            // identities, and a platform role cannot make anybody one.
            default => $this->roles->isCustom((string) $user->role)
                ? $this->staff($user)
                : $this->minimal('workspace_unavailable'),
        };
    }

    // ---- workspaces ---------------------------------------------------------------

    /** @return array<string,mixed> */
    private function admin(User $user): array
    {
        $can = $this->checker($user);

        return [
            'key' => self::WORKSPACE_ADMIN,
            'home' => '/dashboard',
            'navigation' => $this->orderNavigation([
                $this->item('dashboard', 'nav_dashboard', '/dashboard'),
                $this->item('extensions', 'nav_extensions', '/extensions'),
                $this->item('accounts', 'nav_accounts', '/tools/accounts', self::SECTION_ACCOUNTS),
                // The hierarchy, reachable directly instead of through a card inside
                // a page named after a Telegram bot. An administrator previously had
                // no route to it at all except that card, while a supervisor had a
                // clean one — the wrong way round. Offered because the gate says so:
                // the menu describes the decision, it is never the decision.
                ...($this->masterData->allows($user)
                    ? [$this->item('hierarchy', 'nav_hierarchy', '/hierarchy', self::SECTION_ACCOUNTS)]
                    : []),
                ...($can(PlatformPermissionService::PLANS_MANAGE)
                    ? [$this->item('plan_catalog', 'nav_plan_catalog', '/admin/plans', self::SECTION_ACCOUNTS)]
                    : []),
                ...$this->activationDataEntryNavigation($can),
                ...$this->providerBillingNavigation($can),
                ...($this->excelLabMounted() ? [$this->item('excel_lab', 'nav_excel_lab', '/tools/excel-lab', self::SECTION_ACCOUNTS)] : []),
                $this->item('devices', 'nav_devices', '/tokens', self::SECTION_ACCOUNT),
                $this->item('users', 'nav_users', '/admin/users', self::SECTION_PLATFORM),
                // Readable by every administrator; edits are decided by the
                // named `platform.permissions.manage` / scope-grant keys.
                $this->item('access', 'nav_access', '/admin/access', self::SECTION_PLATFORM),
                $this->item('extensions_admin', 'nav_extensions_admin', '/admin/extensions', self::SECTION_PLATFORM),
                ...($this->excelLabMounted() ? [$this->item('excel_lab_admin', 'nav_excel_lab_admin', '/admin/excel-lab/jobs', self::SECTION_PLATFORM)] : []),
                $this->item('analytics', 'nav_analytics', '/admin/analytics', self::SECTION_PLATFORM),
                $this->item('code_requests', 'nav_code_requests', '/admin/code-requests', self::SECTION_REQUESTS),
                $this->item('requests', 'nav_requests', '/requests', self::SECTION_REQUESTS),
                $this->item('intake', 'nav_intake', '/admin/intake', self::SECTION_INTAKE),
                $this->item('lookup_bot', 'nav_lookup_bot', '/admin/telegram-lookup/users', self::SECTION_TELEGRAM_TOOLS),
                // The identity workspaces, reachable from the menu rather than
                // only from a card inside the intake area — offered from the
                // same permissions their endpoints decide on.
                ...$this->intakeIdentityNavigation($user),
                $this->item('audit', 'nav_audit', '/admin/audit', self::SECTION_PLATFORM),
                ...$this->starlinkOperationsLogNavigation($can),
                // Read-only application log. Admin-only for the same reason the
                // audit log is: it is unscoped by branch.
                $this->item('system_logs', 'nav_system_logs', '/admin/system-logs', self::SECTION_PLATFORM),
                $this->item('help', 'nav_help', '/help', self::SECTION_ACCOUNT),
                $this->item('security', 'nav_security', '/profile/security', self::SECTION_ACCOUNT),
            ]),
            'capabilities' => $this->accountCapabilities($can, $user) + $this->hierarchyCapabilities($can) + [
                'can_view_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_VIEW),
                'can_correct_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_CORRECT),
                'can_fully_correct_provider_billing' => $this->providerBilling->mayCorrectFully($user),
                // Whether the generation panel renders. The routes decide for
                // themselves regardless — this only keeps a button off a page
                // where pressing it would be refused.
                'can_generate_provider_billing_invoices' => $this->providerBilling->mayGenerateInvoices($user),
                // Whether the split-day control renders. A policy write, so it
                // is its own capability rather than riding on generation.
                'can_configure_provider_billing_invoices' => $this->providerBilling->mayConfigureInvoices($user),
                'can_delete_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_DELETE),
                // Whether the mark-paid / revert actions render at all. The
                // server refuses the write regardless — this only stops the
                // supplier and Finance being shown a button that would 403.
                'can_settle_provider_billing_days' => $can(PlatformPermissionService::PROVIDER_BILLING_SETTLE_DAY),
                'can_manage_provider_billing_evidence' => $can(PlatformPermissionService::PROVIDER_BILLING_EVIDENCE_MANAGE),
                'can_upload_provider_billing_evidence' => $this->mayUploadProviderBillingEvidence($user),
                'can_manage_senders' => $can(PlatformPermissionService::SENDERS_MANAGE),
                'can_manage_paired_devices' => $can(PlatformPermissionService::PAIRED_DEVICES_MANAGE),
                'can_manage_supervisor_identities' => $this->intakeIdentities->mayView($user, IntakeIdentityManagementAuthorizer::SUPERVISOR),
                'can_view_approvals' => false,
                'can_approve' => false,
                'can_reject' => false,
            ],
            'notice' => null,
        ];
    }

    /**
     * Employee: operational work, no administration.
     *
     * Deliberately without users, roles, permissions, classification
     * administration, import or security administration — every one of those
     * would be a link that only ever 403s.
     *
     * @return array<string,mixed>
     */
    private function staff(User $user): array
    {
        $can = $this->checker($user);
        $navigation = [
            $this->item('dashboard', 'nav_dashboard', '/dashboard'),
            $this->item('extensions', 'nav_extensions', '/extensions'),
        ];
        if ($can(PlatformPermissionService::ACCOUNTS_VIEW)) {
            $navigation[] = $this->item('accounts', 'nav_accounts', '/tools/accounts', self::SECTION_ACCOUNTS);
        }
        if ($can(PlatformPermissionService::PLANS_MANAGE)) {
            $navigation[] = $this->item('plan_catalog', 'nav_plan_catalog', '/admin/plans', self::SECTION_ACCOUNTS);
        }
        $navigation = [...$navigation, ...$this->activationDataEntryNavigation($can)];
        $navigation = [...$navigation, ...$this->providerBillingNavigation($can)];
        if ($this->excelLabMounted()) {
            $navigation[] = $this->item('excel_lab', 'nav_excel_lab', '/tools/excel-lab', self::SECTION_ACCOUNTS);
        }
        // An ordinary employee has no part in requests. The entry appears only
        // for somebody actually carrying an operator assignment, which is
        // additive and says nothing about the role.
        if ($this->requests->activeOperator($user) !== null) {
            $navigation[] = $this->item('requests', 'nav_requests_assigned', '/requests', self::SECTION_REQUESTS);
        }
        $navigation = [...$navigation, ...$this->intakeIdentityNavigation($user)];
        $navigation = [...$navigation, ...$this->starlinkOperationsLogNavigation($can)];
        $navigation[] = $this->item('devices', 'nav_devices', '/tokens', self::SECTION_ACCOUNT);
        $navigation[] = $this->item('help', 'nav_help', '/help', self::SECTION_ACCOUNT);
        $navigation[] = $this->item('security', 'nav_security', '/profile/security', self::SECTION_ACCOUNT);

        return [
            'key' => self::WORKSPACE_STAFF,
            'home' => '/dashboard',
            'navigation' => $this->orderNavigation($navigation),
            'capabilities' => $this->accountCapabilities($can, $user) + $this->hierarchyCapabilities($can) + [
                'can_view_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_VIEW),
                'can_correct_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_CORRECT),
                'can_fully_correct_provider_billing' => $this->providerBilling->mayCorrectFully($user),
                // Whether the generation panel renders. The routes decide for
                // themselves regardless — this only keeps a button off a page
                // where pressing it would be refused.
                'can_generate_provider_billing_invoices' => $this->providerBilling->mayGenerateInvoices($user),
                // Whether the split-day control renders. A policy write, so it
                // is its own capability rather than riding on generation.
                'can_configure_provider_billing_invoices' => $this->providerBilling->mayConfigureInvoices($user),
                'can_delete_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_DELETE),
                // Whether the mark-paid / revert actions render at all. The
                // server refuses the write regardless — this only stops the
                // supplier and Finance being shown a button that would 403.
                'can_settle_provider_billing_days' => $can(PlatformPermissionService::PROVIDER_BILLING_SETTLE_DAY),
                'can_manage_provider_billing_evidence' => $can(PlatformPermissionService::PROVIDER_BILLING_EVIDENCE_MANAGE),
                'can_upload_provider_billing_evidence' => $this->mayUploadProviderBillingEvidence($user),
                'can_manage_senders' => $can(PlatformPermissionService::SENDERS_MANAGE),
                'can_manage_paired_devices' => $can(PlatformPermissionService::PAIRED_DEVICES_MANAGE),
                'can_manage_supervisor_identities' => $this->intakeIdentities->mayView($user, IntakeIdentityManagementAuthorizer::SUPERVISOR),
                'can_view_approvals' => false,
                'can_approve' => false,
                'can_reject' => false,
            ],
            'notice' => null,
        ];
    }

    /**
     * Classification supervisor: one branch of the organisation, end to end.
     *
     * The assignment is resolved here rather than trusted from anywhere, and an
     * unusable one drops the whole workspace to the safe minimum. A supervisor
     * with a broken assignment resolves to zero accounts and zero requests, so
     * a menu full of empty pages would be a worse answer than a clear one.
     *
     * @return array<string,mixed>
     */
    private function supervisor(User $user): array
    {
        $classificationId = $this->assignments->classificationIdFor($user);
        if ($classificationId === null) {
            return $this->minimal('assignment_invalid');
        }

        $can = $this->checker($user);

        return [
            'key' => self::WORKSPACE_SUPERVISOR,
            'home' => '/tools/accounts',
            'navigation' => $this->orderNavigation([
                /*
                 * The operations dashboard, for their one Classification. It
                 * was absent while the dashboard carried nothing but platform
                 * statistics; it now answers what happened in their branch this
                 * month and what the estate looks like now. The HOME is
                 * unchanged — a supervisor still lands on the accounts page.
                 */
                $this->item('dashboard', 'nav_dashboard', '/dashboard'),
                $this->item('accounts', 'nav_accounts', '/tools/accounts', self::SECTION_ACCOUNTS),
                $this->item('requests', 'nav_approvals', '/requests', self::SECTION_REQUESTS),
                ...($this->masterData->allows($user)
                    ? [$this->item('hierarchy', 'nav_hierarchy', '/hierarchy', self::SECTION_ACCOUNTS)]
                    : []),
                ...($can(PlatformPermissionService::PLANS_MANAGE)
                    ? [$this->item('plan_catalog', 'nav_plan_catalog', '/admin/plans', self::SECTION_ACCOUNTS)]
                    : []),
                ...$this->activationDataEntryNavigation($can),
                ...$this->intakeIdentityNavigation($user),
                $this->item('security', 'nav_security', '/profile/security', self::SECTION_ACCOUNT),
            ]),
            'capabilities' => $this->accountCapabilities($can, $user) + $this->hierarchyCapabilities($can) + [
                'can_view_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_VIEW),
                'can_correct_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_CORRECT),
                'can_fully_correct_provider_billing' => $this->providerBilling->mayCorrectFully($user),
                // Whether the generation panel renders. The routes decide for
                // themselves regardless — this only keeps a button off a page
                // where pressing it would be refused.
                'can_generate_provider_billing_invoices' => $this->providerBilling->mayGenerateInvoices($user),
                // Whether the split-day control renders. A policy write, so it
                // is its own capability rather than riding on generation.
                'can_configure_provider_billing_invoices' => $this->providerBilling->mayConfigureInvoices($user),
                'can_delete_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_DELETE),
                // Whether the mark-paid / revert actions render at all. The
                // server refuses the write regardless — this only stops the
                // supplier and Finance being shown a button that would 403.
                'can_settle_provider_billing_days' => $can(PlatformPermissionService::PROVIDER_BILLING_SETTLE_DAY),
                'can_manage_provider_billing_evidence' => $can(PlatformPermissionService::PROVIDER_BILLING_EVIDENCE_MANAGE),
                'can_upload_provider_billing_evidence' => $this->mayUploadProviderBillingEvidence($user),
                'can_manage_senders' => $can(PlatformPermissionService::SENDERS_MANAGE),
                'can_manage_paired_devices' => $can(PlatformPermissionService::PAIRED_DEVICES_MANAGE),
                'can_manage_supervisor_identities' => $this->intakeIdentities->mayView($user, IntakeIdentityManagementAuthorizer::SUPERVISOR),
                'can_view_approvals' => true,
                'can_approve' => true,
                'can_reject' => true,
            ],
            'notice' => null,
        ];
    }

    /**
     * Billing: requests only, and now with somewhere to do them.
     *
     * Billing may hold only the four activation permissions, so the Request
     * Center plus its own account is the entire workspace. There is
     * deliberately no accounts, hierarchy, users, senders, import/export or
     * lookup entry — see the Billing allow-list in PlatformPermissionService.
     * Those are not merely hidden: the routes refuse billing regardless, and
     * the Request Center reaches its data through the activation workflow
     * rather than by giving billing any account visibility.
     *
     * @return array<string,mixed>
     */
    private function billing(User $user): array
    {
        $can = $this->checker($user);
        $canProcess = $can(PlatformPermissionService::ACTIVATIONS_PROCESS);

        $navigation = [];
        // The dashboard shows Billing the activation workflow in aggregate —
        // counts only, never a branch — and a supplier's own ledger figures.
        // Offered only when one of those two exists for this person.
        if ($canProcess || $this->providerBilling->viewScopeFor($user) !== null) {
            $navigation[] = $this->item('dashboard', 'nav_dashboard', '/dashboard');
        }
        // The Request Center is the whole of billing's platform. Everything
        // else it might be offered — accounts, hierarchy, users, senders,
        // import, export, lookup administration — is outside the requests-only
        // allow-list and would only ever answer 403.
        if ($canProcess) {
            $navigation[] = $this->item('requests', 'nav_requests', '/requests', self::SECTION_REQUESTS);
        }
        // Always empty for billing — the allow-list refuses the key even when a
        // grant row exists. Asked anyway so the refusal comes from the
        // permission service, which is the thing that decides.
        $navigation = [...$navigation, ...$this->activationDataEntryNavigation($can)];

        /*
         * فواتير المورد — the supplier's own invoices.
         *
         * The page was built for Finance and the supplier was left with only the
         * extension; that was wrong. They reconcile the same invoices on the
         * website as part of the ordinary workflow and upload a day's images
         * from a laptop, and they see exactly the mailboxes they are assigned —
         * `ProviderBillingAuthorizer::viewScopeFor()` decides that, on every
         * request, from `provider_billing_capturers`.
         *
         * Offered on the same authority the API enforces rather than on the
         * role, so a capturer whose last assignment is revoked loses the link
         * and the data together. Navigation is not the boundary: every route
         * re-derives the scope for itself.
         */
        if ($this->providerBilling->viewScopeFor($user) !== null) {
            $navigation[] = $this->item(
                'provider_billing', 'nav_provider_billing', '/tools/provider-billing', self::SECTION_ACCOUNTS,
            );
        }

        /*
         * أجهزتي — the pairing page, for the role that runs an extension.
         *
         * The capability below was already computed and
         * `platform.paired-devices.manage` is in the billing allow-list, so
         * every paired-device route already answered this person correctly. The
         * only thing missing was the link, which meant the Starlink supplier
         * could not reach the page that mints their pairing code and so could
         * not install the billing extension at all.
         *
         * Gated on the same key the routes check rather than on the role: a
         * billing account that has not been granted it sees nothing, and the
         * server decides either way. This is navigation, not authorisation.
         */
        if ($can(PlatformPermissionService::PAIRED_DEVICES_MANAGE)) {
            $navigation[] = $this->item('devices', 'nav_devices', '/tokens', self::SECTION_ACCOUNT);
        }

        $navigation[] = $this->item('security', 'nav_security', '/profile/security', self::SECTION_ACCOUNT);

        return [
            'key' => self::WORKSPACE_BILLING,
            'home' => $canProcess ? '/requests' : '/profile/security',
            'navigation' => $this->orderNavigation($navigation),
            'capabilities' => [
                'can_view_accounts' => false,
                'can_export' => false,
                'can_import' => false,
                // True for a supplier with assignments, and it means "you have
                // a scoped view", not the Finance view.
                'can_view_provider_billing' => $this->providerBilling->viewScopeFor($user) !== null,
                /*
                 * Correction and deletion are ordinary supplier actions now.
                 *
                 * They were hard-coded false when the keys were EXPLICIT_ONLY
                 * and no supplier could hold them. They are role defaults for
                 * `billing` today, so the flags answer the permission — and
                 * showing the buttons is not what authorises anything: every
                 * request resolves the entry inside this supplier's own scope,
                 * so the two buttons reach only rows already on their screen.
                 */
                'can_correct_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_CORRECT),
                'can_fully_correct_provider_billing' => $this->providerBilling->mayCorrectFully($user),
                // Whether the generation panel renders. The routes decide for
                // themselves regardless — this only keeps a button off a page
                // where pressing it would be refused.
                'can_generate_provider_billing_invoices' => $this->providerBilling->mayGenerateInvoices($user),
                // Whether the split-day control renders. A policy write, so it
                // is its own capability rather than riding on generation.
                'can_configure_provider_billing_invoices' => $this->providerBilling->mayConfigureInvoices($user),
                'can_delete_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_DELETE),
                // Whether the mark-paid / revert actions render at all. The
                // server refuses the write regardless — this only stops the
                // supplier and Finance being shown a button that would 403.
                'can_settle_provider_billing_days' => $can(PlatformPermissionService::PROVIDER_BILLING_SETTLE_DAY),
                'can_manage_provider_billing_evidence' => false,
                'can_upload_provider_billing_evidence' => $this->mayUploadProviderBillingEvidence($user),
                'can_manage_senders' => false,
                'can_manage_paired_devices' => $can(PlatformPermissionService::PAIRED_DEVICES_MANAGE),
                'can_manage_supervisor_identities' => false,
                'can_view_approvals' => false,
                'can_approve' => false,
                'can_reject' => false,
                'can_process_activations' => $canProcess,
            ],
            // A billing account that cannot process activations has nothing to
            // do here yet, and saying so beats an empty page.
            'notice' => $canProcess ? null : 'billing_workspace_pending',
        ];
    }

    /**
     * Finance: the supplier ledger, and deliberately nothing else.
     *
     * An `employee` sees accounts, the hierarchy, requests and the data-entry
     * queue because an employee is the internal operator role. Finance is not
     * that: they reconcile what the supplier billed, and every extra entry in
     * their sidebar is a door they will never open and a page whose permissions
     * somebody has to keep thinking about.
     *
     * ## Hiding is not the boundary
     *
     * Nothing here authorises anything. The four Provider Billing routes each
     * re-check `provider-billing.view` themselves, and an administrator holding
     * that key by name reaches the page with no Finance role at all — the menu
     * only decides what is OFFERED. That separation is asserted in
     * `FinanceRoleAndEvidenceTest`, which checks both directions: a Finance user's nav
     * carries no unrelated module, and a non-Finance holder of the permission
     * still gets a 200 from the API.
     *
     * @return array<string,mixed>
     */
    private function finance(User $user): array
    {
        $can = $this->checker($user);
        $canView = $can(PlatformPermissionService::PROVIDER_BILLING_VIEW);

        $navigation = [$this->item('dashboard', 'nav_dashboard', '/dashboard')];

        if ($canView) {
            $navigation[] = $this->item(
                'provider_billing', 'nav_provider_billing', '/tools/provider-billing', self::SECTION_ACCOUNTS,
            );
        }

        // Their own account, and only that. `devices` is absent on purpose:
        // Finance does not run the supplier extension, and a pairing card is an
        // invitation to mint a token nothing would accept.
        $navigation[] = $this->item('help', 'nav_help', '/help', self::SECTION_ACCOUNT);
        $navigation[] = $this->item('security', 'nav_security', '/profile/security', self::SECTION_ACCOUNT);

        return [
            'key' => self::WORKSPACE_FINANCE,
            'home' => $canView ? '/tools/provider-billing' : '/profile/security',
            'navigation' => $this->orderNavigation($navigation),
            'capabilities' => [
                'can_view_accounts' => false,
                'can_export' => false,
                'can_import' => false,
                'can_view_provider_billing' => $canView,
                'can_correct_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_CORRECT),
                'can_fully_correct_provider_billing' => $this->providerBilling->mayCorrectFully($user),
                // Whether the generation panel renders. The routes decide for
                // themselves regardless — this only keeps a button off a page
                // where pressing it would be refused.
                'can_generate_provider_billing_invoices' => $this->providerBilling->mayGenerateInvoices($user),
                // Whether the split-day control renders. A policy write, so it
                // is its own capability rather than riding on generation.
                'can_configure_provider_billing_invoices' => $this->providerBilling->mayConfigureInvoices($user),
                'can_delete_provider_billing' => $can(PlatformPermissionService::PROVIDER_BILLING_DELETE),
                // Whether the mark-paid / revert actions render at all. The
                // server refuses the write regardless — this only stops the
                // supplier and Finance being shown a button that would 403.
                'can_settle_provider_billing_days' => $can(PlatformPermissionService::PROVIDER_BILLING_SETTLE_DAY),
                'can_manage_provider_billing_evidence' => $can(PlatformPermissionService::PROVIDER_BILLING_EVIDENCE_MANAGE),
                'can_upload_provider_billing_evidence' => $this->mayUploadProviderBillingEvidence($user),
                'can_manage_senders' => false,
                'can_manage_paired_devices' => false,
                'can_manage_supervisor_identities' => false,
                'can_view_approvals' => false,
                'can_approve' => false,
                'can_reject' => false,
            ],
            // A Finance account whose permission has not been issued yet has
            // nothing to do here, and saying so beats an empty page.
            'notice' => $canView ? null : 'finance_workspace_pending',
        ];
    }

    /**
     * Sender: nothing yet, deliberately.
     *
     * Web request submission is a later phase and depends on the entity-bound
     * intake flow. Until then a sender's work happens in Telegram, and the
     * platform account exists so they can hold an identity and their 2FA.
     *
     * @return array<string,mixed>
     */
    private function sender(User $user): array
    {
        // The three pages exist now, so the pending notice is gone. What
        // remains conditional is filing: `تقديم طلب` is only useful once the
        // rollout flag is on, and offering a page that would answer 503 is
        // worse than not offering it.
        //
        // `جهتي` and `طلباتي` are always available. Reading your own entity's
        // codes and your own request history does not depend on the flag, and a
        // sender mid-rollout needs the codes precisely so they are ready.
        $canSubmit = $this->entityBound->enabled();

        // Their own requests and their own Entities' devices, in aggregate.
        // Home stays the request form or the request list.
        $navigation = [$this->item('dashboard', 'nav_dashboard', '/dashboard')];
        if ($canSubmit) {
            $navigation[] = $this->item('new_request', 'nav_new_request', '/requests/new', self::SECTION_REQUESTS);
        }
        $navigation[] = $this->item('requests', 'nav_my_requests', '/requests', self::SECTION_REQUESTS);
        $navigation[] = $this->item('my_entity', 'nav_my_entity', '/my-entity', self::SECTION_REQUESTS);
        // Same one rule as everywhere else: the key opens the door, the role
        // does not. Empty unless somebody was granted it by name.
        $navigation = [...$navigation, ...$this->activationDataEntryNavigation($this->checker($user))];
        $navigation[] = $this->item('security', 'nav_security', '/profile/security', self::SECTION_ACCOUNT);

        return [
            'key' => self::WORKSPACE_SENDER,
            'home' => $canSubmit ? '/requests/new' : '/requests',
            'navigation' => $this->orderNavigation($navigation),
            'capabilities' => [
                // Deliberately every flag the contract declares, all false
                // except the two a sender genuinely has. A sender administers
                // nothing, sees no accounts, exports nothing and approves
                // nothing — stating that here means the client never has to
                // infer it from a role name.
                'can_view_accounts' => false,
                'can_export' => false,
                'can_import' => false,
                'can_view_provider_billing' => false,
                'can_correct_provider_billing' => false,
                'can_delete_provider_billing' => false,
                'can_manage_provider_billing_evidence' => false,
                'can_upload_provider_billing_evidence' => $this->mayUploadProviderBillingEvidence($user),
                'can_manage_senders' => false,
                // A sender does not run the extension. Stated, not inferred from
                // the role name, and false here regardless of what the
                // permission table says.
                'can_manage_paired_devices' => false,
                'can_manage_supervisor_identities' => false,
                'can_view_approvals' => false,
                'can_approve' => false,
                'can_reject' => false,
                'can_view_own_requests' => true,
                'can_submit_request' => $canSubmit,
            ],
            'notice' => $canSubmit ? null : 'sender_submission_pending',
        ];
    }

    /** The safe floor: your own account, and the way out. */
    private function minimal(?string $notice): array
    {
        return [
            'key' => self::WORKSPACE_MINIMAL,
            'home' => '/profile/security',
            'navigation' => $this->orderNavigation([
                $this->item('security', 'nav_security', '/profile/security', self::SECTION_ACCOUNT),
            ]),
            'capabilities' => [
                'can_view_accounts' => false,
                'can_export' => false,
                'can_import' => false,
                'can_view_provider_billing' => false,
                'can_correct_provider_billing' => false,
                'can_delete_provider_billing' => false,
                'can_manage_provider_billing_evidence' => false,
                // The floor has no user to ask about. Nothing is granted here.
                'can_upload_provider_billing_evidence' => false,
                'can_manage_senders' => false,
                // The pre-2FA floor. Nothing is granted here on purpose.
                'can_manage_paired_devices' => false,
                'can_manage_supervisor_identities' => false,
                'can_view_approvals' => false,
                'can_approve' => false,
                'can_reject' => false,
            ],
            'notice' => $notice,
        ];
    }

    // ---- capability groups ------------------------------------------------------------

    /**
     * The provider-billing workspace entry, offered only where the gate says so.
     *
     * `provider-billing.view` is EXPLICIT_ONLY, so this is absent for everybody
     * — administrators included — until an administrator names somebody. The
     * menu describes the decision; it is never the decision, and the four
     * routes behind it re-check the same key themselves.
     *
     * @param  callable(string):bool  $can
     * @return list<array{key:string,label:string,href:string,section?:string}>
     */
    /**
     * Whether this person may put a day's invoice images on the private disk.
     *
     * Two different authorities reach the same button, which is why it is not
     * `can_manage_provider_billing_evidence`: Finance holds
     * `provider-billing.evidence.manage` and may file any date, while the
     * supplier holds no such key and may file only the dates their assigned
     * mailboxes bill on. Naming the capability after the ACTION rather than
     * after Finance's permission is what lets one button serve both without the
     * page having to know which actor is looking at it.
     *
     * `provider-billing.view` alone is deliberately NOT enough — reading the
     * ledger is not writing to it, and `ProviderInvoiceEvidenceController::store`
     * enforces exactly this split server-side.
     */
    private function mayUploadProviderBillingEvidence(User $user): bool
    {
        if ($this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_EVIDENCE_MANAGE)) {
            return true;
        }

        $scope = $this->providerBilling->viewScopeFor($user);

        return $scope !== null && ! $scope->isUnrestricted;
    }

    /**
     * «سجل عمليات Starlink», for whoever holds its read permission — an
     * administrator by role, anybody else only by name. The route and the
     * endpoint each ask the same key; the menu only describes the answer.
     *
     * @param  callable(string):bool  $can
     * @return list<array{key:string,label:string,href:string,section?:string}>
     */
    private function starlinkOperationsLogNavigation(callable $can): array
    {
        return $can(PlatformPermissionService::STARLINK_OPERATIONS_AUDIT_VIEW)
            ? [$this->item('starlink_operations_log', 'nav_starlink_operations_log', '/admin/starlink-operations', self::SECTION_PLATFORM)]
            : [];
    }

    /**
     * The Intake identity pages, each offered to whoever holds any authority
     * over that identity type — the same `IntakeIdentityManagementAuthorizer`
     * answer the page's own endpoints read. Called from every workspace that
     * administers anything (admin, staff and custom roles, supervisor), so a
     * per-person grant works wherever the person lives, and a per-person deny
     * removes the entry from an administrator's menu too.
     *
     * A classification supervisor reaches «المرسلون» exactly as before, through
     * the sender keys its role holds — the page bounds it to its own branch.
     *
     * @return list<array{key:string,label:string,href:string,section?:string}>
     */
    private function intakeIdentityNavigation(User $user): array
    {
        $entries = [
            IntakeIdentityManagementAuthorizer::OPERATOR => ['intake_operators', 'nav_intake_operators', '/admin/intake/operators'],
            IntakeIdentityManagementAuthorizer::SENDER => ['senders', 'nav_senders', '/senders'],
            IntakeIdentityManagementAuthorizer::SUPERVISOR => ['supervisor_identities', 'nav_supervisor_identities', '/admin/intake/supervisor-identities'],
        ];

        $navigation = [];
        foreach ($entries as $type => [$key, $label, $href]) {
            if ($this->intakeIdentities->mayView($user, $type)) {
                $navigation[] = $this->item($key, $label, $href, self::SECTION_INTAKE);
            }
        }

        return $navigation;
    }

    private function providerBillingNavigation(callable $can): array
    {
        return $can(PlatformPermissionService::PROVIDER_BILLING_VIEW)
            ? [$this->item('provider_billing', 'nav_provider_billing', '/tools/provider-billing', self::SECTION_ACCOUNTS)]
            : [];
    }

    /**
     * The data-entry queue, for whoever actually holds the permission.
     *
     * Offered from the key and from nothing else. It is explicit-only and
     * granted per person, so an admin who does not do this job gets no entry
     * and an employee who does gets one — which is the whole point of granting
     * it by name. It used to be written inline in `admin()` alone, so the
     * grant worked (the endpoint reads the same key) while the page was
     * unreachable: no menu line, and `RequireWorkspaceEntry` bounces anybody
     * whose workspace has no `activation_data_entry` entry. A permission that
     * authorises an API nobody can navigate to is a permission that does
     * nothing.
     *
     * Called from every workspace that has a menu, including billing, where
     * `allows()` refuses the key outright through the requests-only allow-list
     * — so the entry is provably never produced there, and it is refused by the
     * permission service rather than by a role check written here that could
     * disagree with it later.
     *
     * Hiding the entry stays a courtesy: the SPA route and the endpoint each
     * re-check the same permission.
     *
     * @param  callable(string):bool  $can
     * @return list<array{key:string,label:string,href:string,section?:string}>
     */
    private function activationDataEntryNavigation(callable $can): array
    {
        if (! $can(PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE)) {
            return [];
        }

        /*
         * There is no separate import entry beside this one.
         *
         * Bulk import lives inside «حسابات ستارلينك» as one panel that reads
         * Excel and CSV alike. A second menu line existed while there were two
         * importers, and its only remaining effect would be to make an
         * operator choose between them.
         */
        return [
            $this->item('activation_data_entry', 'nav_activation_data_entry', '/activation-data-entry', self::SECTION_ACCOUNTS),
        ];
    }

    /**
     * @param  callable(string):bool  $can
     * @return array<string,bool>
     */
    private function accountCapabilities(callable $can, User $user): array
    {
        return [
            'can_view_accounts' => $can(PlatformPermissionService::ACCOUNTS_VIEW),
            // Scoped export is the operational grant a supervisor holds; the
            // unrestricted one is an explicit admin grant. Either yields the
            // button, and the export service decides the rows and the columns.
            'can_export' => $can(PlatformPermissionService::ACCOUNTS_EXPORT)
                || $can(PlatformPermissionService::ACCOUNTS_EXPORT_SCOPED),
            // Asked of the importer rather than of one key, for the same reason
            // AccountCapabilities does: a supervisor's branch import and an
            // operator's assigned-classification import are both real authority
            // that no import key expresses.
            'can_import' => SmartImportScope::for($user, $this->permissions, $this->assignments)->canApply,
        ];
    }

    /**
     * @param  callable(string):bool  $can
     * @return array<string,bool>
     */
    private function hierarchyCapabilities(callable $can): array
    {
        $entities = $can(PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE)
            || $can(PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN);
        $places = $can(PlatformPermissionService::MASTER_DATA_PLACES_MANAGE)
            || $can(PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN);
        // Classification administration is never part of a scoped workspace:
        // a supervisor administering the classification it is assigned to could
        // widen its own scope.
        $classifications = $can(PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);

        return [
            'can_create_classification' => $classifications,
            'can_update_classification' => $classifications,
            'can_deactivate_classification' => $classifications,
            'can_create_entity' => $entities,
            'can_update_entity' => $entities,
            'can_deactivate_entity' => $entities,
            'can_create_distribution_place' => $places,
            'can_update_distribution_place' => $places,
            'can_deactivate_distribution_place' => $places,
        ];
    }

    // ---- plumbing ----------------------------------------------------------------------

    /** @return callable(string):bool */
    private function checker(User $user): callable
    {
        return fn (string $permission): bool => $this->permissions->allows($user, $permission);
    }

    /**
     * One menu entry.
     *
     * `label` is an i18n key, not text: the Arabic strings live in the SPA
     * beside every other label, and shipping them from PHP would split the
     * translation surface in two.
     *
     * @return array{key:string,label:string,href:string,section?:string}
     */

    /**
     * Whether the Excel Lab module is actually mounted.
     *
     * Asked of the route table rather than of the config flag, deliberately. The
     * menu's promise is that a page exists behind the entry, and the route table
     * is the only thing that knows. A second reading of EXCEL_LAB_ENABLED could
     * drift from the manifest list; this cannot.
     *
     * The module is unmounted in production (see config/platform.php) and mounted
     * in tests, so this returns false on the server and true under phpunit — and
     * the navigation follows without either being told about the other.
     */
    private function excelLabMounted(): bool
    {
        return Route::has('excel-lab.api.job.my-list');
    }

    /**
     * Sort a workspace's menu into section order, stably.
     *
     * Stable so that the order items are written in still decides their order
     * *within* a section — the code stays the place you read to know what comes
     * first, and only the grouping is imposed here.
     *
     * @param  list<array<string,string>>  $navigation
     * @return list<array<string,string>>
     */
    private function orderNavigation(array $navigation): array
    {
        $ordered = [];
        foreach (self::SECTION_ORDER as $section) {
            foreach ($navigation as $item) {
                if (($item['section'] ?? null) === $section) {
                    $ordered[] = $item;
                }
            }
        }

        // Anything carrying a section nobody listed. Kept rather than dropped:
        // a menu entry that disappears because somebody forgot to add an order
        // is far harder to notice than one sitting at the bottom.
        foreach ($navigation as $item) {
            if (! in_array($item['section'] ?? null, self::SECTION_ORDER, true)) {
                $ordered[] = $item;
            }
        }

        return $ordered;
    }

    private function item(string $key, string $label, string $href, ?string $section = null): array
    {
        $item = ['key' => $key, 'label' => $label, 'href' => $href];
        if ($section !== null) {
            $item['section'] = $section;
        }

        return $item;
    }
}
