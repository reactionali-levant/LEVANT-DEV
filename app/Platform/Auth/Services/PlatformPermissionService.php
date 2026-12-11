<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Models\PlatformPermission;
use App\Platform\Auth\Models\PlatformUserPermission;
use App\Platform\Auth\Support\PermissionDecision;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final class PlatformPermissionService
{
    public const ACTIVATIONS_VIEW = 'starlink-intake.activations.view';

    public const ACTIVATIONS_PROCESS = 'starlink-intake.activations.process';

    public const ACTIVATIONS_RECOVER = 'starlink-intake.activations.recover';

    public const ACTIVATIONS_FAILURE_REASON_VIEW = 'starlink-intake.activations.failure-reason.view';

    public const ACCOUNTS_VIEW = 'starlink-accounts.view';

    public const ACCOUNTS_IMPORT = 'starlink-accounts.import';

    public const PERMISSIONS_MANAGE = 'platform.permissions.manage';

    // Unified account table — see app/Modules/Accounts.
    public const ACCOUNTS_VIEW_ALL = 'starlink-accounts.view.all';

    public const ACCOUNTS_CREATE = 'starlink-accounts.create';

    public const ACCOUNTS_UPDATE = 'starlink-accounts.update';

    public const ACCOUNTS_UPDATE_LOCATION = 'starlink-accounts.update.location';

    public const ACCOUNTS_AVAILABILITY_UPDATE = 'starlink-accounts.availability.update';

    public const ACCOUNTS_SERVICE_STATUS_UPDATE = 'starlink-accounts.service-status.update';

    public const ACCOUNTS_NOTES_UPDATE = 'starlink-accounts.notes.update';

    /**
     * Retired 2026-11-14: nobody sets a row's colour by hand any more, so no
     * route, bulk operation or service method asks this key. It stays defined
     * because its rows and role grants exist in the database; removing it is
     * a separate data change.
     */
    public const ACCOUNTS_ROW_COLOR_UPDATE = 'starlink-accounts.row-color.update';

    public const ACCOUNTS_SENSITIVE_VIEW = 'starlink-accounts.sensitive-fields.view';

    public const ACCOUNTS_DELETE = 'starlink-accounts.delete';

    public const ACCOUNTS_IMPORT_INSERT = 'starlink-accounts.import.insert';

    public const ACCOUNTS_IMPORT_UPSERT = 'starlink-accounts.import.upsert';

    /**
     * Retired with the Replace All mode.
     *
     * Deliberately absent from KNOWN and EXPLICIT_ONLY, so `allows()` refuses it
     * for everybody and it cannot be granted. The constant survives only so a
     * historical audit row or batch naming it still resolves.
     *
     * `2026_08_06_000001_remove_replace_all_import_permission` removes the key
     * and its grants from the database. Why the mode was retired:
     * `AccountImportBatch::MODE_REPLACE_ALL`.
     */
    public const ACCOUNTS_IMPORT_REPLACE = 'starlink-accounts.import.replace';

    public const ACCOUNTS_EXPORT = 'starlink-accounts.export';

    /**
     * Export within whatever the caller can already see.
     *
     * The role-grantable sibling of ACCOUNTS_EXPORT, which stays EXPLICIT_ONLY.
     * Holding this permits *invoking* the export endpoint and nothing else: the
     * rows still come from AccountScopeResolver, the columns still come from
     * AccountCapabilities, the activation-ready pool is still excluded, and the
     * sensitive financial columns still require their own permission. So an
     * employee exports the whole table because its scope is the whole table,
     * and a classification supervisor exports sixteen columns of one branch
     * because that is what its scope and projection already are.
     *
     * Split in two rather than made role-grantable outright because the
     * unscoped key is the one that can hand somebody a file they could not
     * otherwise assemble; that remains a per-person decision.
     */
    public const ACCOUNTS_EXPORT_SCOPED = 'starlink-accounts.export.scoped';

    public const ACCOUNTS_SCOPE_GRANTS_MANAGE = 'starlink-accounts.scope-grants.manage';

    /**
     * Completing the provider details of an account the activation workflow has
     * just finished: the provider's account id, kit, serial, terminal, billing
     * group, service status and financial value.
     *
     * Explicit-only, and held by no role. The people who do this are already
     * `employee` or `admin`; what varies is whether this particular person does
     * this particular job, and a role would decide that for everybody who shares
     * it. The work also writes provider identifiers and a money amount onto
     * accounts the holder can otherwise only read, so "who exactly" is worth
     * having to grant on purpose and being able to see afterwards.
     *
     * The same key governs both surfaces. The website page reads it, and so does
     * the structured Telegram message — the bot resolves a chat id to a platform
     * user and then asks this. A chat id on its own authorises nothing, which is
     * the rule the lookup bot already follows.
     */
    public const ACTIVATION_DATA_ENTRY_MANAGE = 'accounts.activation-data-entry.manage';

    /**
     * Manage the dynamic commercial-plan catalog (Phase 1 foundation): create,
     * price, map and change the state of the plans LEVANT sells. Explicit-only,
     * because setting a selling price is a money-shaped decision and not a
     * convenience any role should carry by default — held by a named person or
     * by nobody, granted with `platform:grant-explicit-permission`.
     */
    public const PLANS_MANAGE = 'starlink-plans.manage';

    public const MASTER_DATA_CLASSIFICATIONS_MANAGE = 'master-data.classifications.manage';

    public const MASTER_DATA_ENTITIES_MANAGE = 'master-data.entities.manage';

    public const MASTER_DATA_PLACES_MANAGE = 'master-data.distribution-places.manage';

    /**
     * Create reference data, and only create it.
     *
     * The narrow key the workbook's "إنشاء البيانات المرجعية الناقصة" workflow
     * needs. Data Entry receives rows naming branches that do not exist yet,
     * every day, and creating those is the whole of what they need — not
     * renaming one, not retiring one, not the master-data administration pages.
     *
     * The `…manage` keys above are the alternative and they are far too much:
     * each carries create AND update AND deactivate for its level. Handing an
     * operator the ability to rename a Classification so they can add one is
     * the kind of over-grant that is invisible until somebody uses it.
     *
     * So this authorises exactly four acts — create a Classification, create an
     * Entity, create a Distribution Place, and link a Place to an Entity — and
     * is consulted by nothing else. `MasterDataService::update()`,
     * `setActive()` and `resolvePending()` do not accept it, and a holder is
     * confined to their own Classification when linking, exactly as a scoped
     * manager is.
     *
     * EXPLICIT_ONLY: no role confers it, an administrator grants it to a named
     * person with `platform:grant-explicit-permission`.
     */
    public const MASTER_DATA_REFERENCE_CREATE = 'master-data.reference-data.create';

    public const TELEGRAM_LOOKUP_USE = 'telegram-account-lookup.use';

    /**
     * May drive Starlink operations from the unified browser extension.
     *
     * Named after `telegram-account-lookup.use`, which is this repository's
     * `<domain>.use` shape for "may drive this surface at all". It is the
     * PERSON half of the operations gate: the bearer token's
     * `module.starlink.operations` ability says what a paired device may
     * attempt, and this says whether its owner is somebody who operates
     * Starlink. Both are required. Holding it means EVERY account, through the
     * Extension's operations and nowhere else — the Extension rule, decided
     * once in the StarlinkHelper operations module; the website and bot scope
     * does not narrow it and is not widened by it.
     *
     * Role-grantable and seeded to `admin` and `employee` only. That is the
     * seeding migration's own recorded decision rather than a new one: an
     * employee is the internal operator role, which is why
     * `2026_07_30_000003_seed_role_scope_foundation_permissions` gave it
     * `starlink-accounts.view.all`. A supervisor and a sender file requests and
     * do not operate Starlink; billing is refused the account domain outright.
     */
    public const STARLINK_OPERATIONS_USE = 'starlink-operations.use';

    /**
     * May read «سجل عمليات Starlink»: who paused, reactivated or re-billed
     * which account, and what changed on Starlink that nobody recorded.
     *
     * Not part of `starlink-operations.use`: operating is every employee's job,
     * reading everybody's operations is an investigation. Role-grantable and
     * seeded to `admin` only; `billing` can never hold it.
     */
    public const STARLINK_OPERATIONS_AUDIT_VIEW = 'starlink-operations.audit.view';

    public const TELEGRAM_LOOKUP_AUDIT_VIEW = 'telegram-account-lookup.audit.view';

    /**
     * May an account's notes travel to this person in the lookup bot.
     *
     * A permission about the CHANNEL, not the data: the web shows notes to
     * every reader of an account, but Telegram is a third party and a chat
     * history lives on a phone the company does not administer. So whether
     * notes go there is its own decision, per role and per person.
     *
     * Role-grantable. Seeded to the two roles that already received notes on
     * the lookup card (classification supervisor and sender) and to nobody
     * else, so deploying it changes nothing anybody sees; the owner widens it
     * from the roles page. Only ever for an account already inside the
     * reader's scope — the card is rendered after `AccountScopeResolver`.
     */
    public const TELEGRAM_LOOKUP_NOTES_VIEW = 'telegram-account-lookup.notes.view';

    // Scoped variants for a classification supervisor: the same capability as
    // the global key above it, bounded to the branch the actor is assigned to.
    // The bound is enforced by the service that reads them, not by the key.
    public const MASTER_DATA_ENTITIES_MANAGE_OWN = 'master-data.entities.manage.own-classification';

    public const MASTER_DATA_PLACES_MANAGE_OWN = 'master-data.distribution-places.manage.own-classification';

    /**
     * A Sender's lifecycle: invite, add an existing user, link the user,
     * resend, disable / reactivate, delete. Admin and employee anywhere;
     * supervisor inside its classification.
     *
     * It no longer carries the Sender's branches or Telegram chat on its own —
     * those are `senders.entities.manage` and `senders.telegram.manage` below,
     * and a compound act (an invitation names branches; it may name a chat)
     * needs every key it uses. Every holder of this key on the day the split
     * shipped was given both by
     * `2026_10_02_000001_add_intake_identity_management_permissions`, so
     * nobody lost work they did the day before.
     */
    public const SENDERS_MANAGE = 'senders.manage';

    /**
     * Which branches (Entities) a Sender files for: replace, add, sync,
     * remove — and choosing them on an invitation. Bounded exactly like
     * `senders.manage`: a classification supervisor only inside its own
     * Classification, and an entity from another one is refused whatever
     * the id says.
     */
    public const SENDERS_ENTITIES_MANAGE = 'senders.entities.manage';

    /**
     * A Sender's Telegram chat: link, unlink, or name one on an invitation.
     * Only together with `senders.manage`, and bounded like it.
     */
    public const SENDERS_TELEGRAM_MANAGE = 'senders.telegram.manage';

    /*
     * The six Operator and Supervisor keys below are GLOBAL — every
     * Classification, never "the holder's own". Administrator-grade; `admin`
     * holds them by role and no other role is seeded any of them.
     */

    /**
     * An Intake Operator's record: create, activate / deactivate, delete. Not
     * which Classifications they serve, and not putting their chat on duty —
     * each is its own key.
     */
    public const INTAKE_OPERATORS_MANAGE = 'starlink-intake.operators.manage';

    /**
     * The set of Classifications an Operator serves — the authority over whose
     * requests they see and act on. An Operator may serve several. Nobody but
     * an administrator changes their OWN Operator's set.
     */
    public const INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE = 'starlink-intake.operator-classifications.manage';

    /**
     * Putting a person's own Telegram chat on duty as an Operator: creating
     * the record makes the chat their user already holds answer as one, and
     * deleting the person releases it. It never names a chat — the row copies
     * `users.telegram_chat_id`, which only the Users page links (2026-10-17) —
     * and an Operator has no conversation group of their own: a
     * Classification's traffic goes to its Intake Group (2026-10-16). Only
     * together with `starlink-intake.operators.manage`.
     */
    public const INTAKE_OPERATORS_TELEGRAM_MANAGE = 'starlink-intake.operators.telegram.manage';

    /**
     * A Classification Supervisor's identity: invite, link the platform user,
     * resend, disable / reactivate, delete. Not their Classification and not
     * their Telegram chat.
     */
    public const INTAKE_SUPERVISORS_MANAGE = 'starlink-intake.supervisors.manage';

    /**
     * The ONE Classification a Supervisor approves for — chosen on invitation
     * and changed afterwards. It is approval authority over a whole branch.
     */
    public const INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE = 'starlink-intake.supervisor-classifications.manage';

    /**
     * A Supervisor's Telegram chat: link, unlink, or name one on an
     * invitation. Only together with `starlink-intake.supervisors.manage`.
     */
    public const INTAKE_SUPERVISORS_TELEGRAM_MANAGE = 'starlink-intake.supervisors.telegram.manage';

    /**
     * Named-person exception: lets an existing Intake requester FILE for any
     * active destination. It grants no account visibility or request authority.
     *
     * EXPLICIT_ONLY (owner ruling, 2026-10-18): a deliberate exception for a
     * named person, granted to no role, `admin` included. Absent from
     * BILLING_ALLOWED, so `billing` can never use it whatever a grant row says.
     * The integration merge of 2026-10-19 dropped it from EXPLICIT_ONLY and
     * listed it in KNOWN twice — which let a role carry it and refused every
     * named grant (`permission_denied`); `SubmitAnywherePermissionTest` pins
     * both halves now.
     */
    public const INTAKE_REQUESTS_SUBMIT_ANYWHERE = 'starlink-intake.requests.submit-anywhere';

    /**
     * List, mint and revoke browser-extension pairings for your own account.
     *
     * Named because there was nothing to check before it. `GET
     * /extension-tokens`, `POST /pairing` and `DELETE /extension-tokens/{id}`
     * carried authentication and, for the last two, fresh 2FA — and no
     * authorization at all. A sender could call `POST /pairing`, whose own route
     * comment describes it as minting a future bearer-token grant, and pair the
     * extension to their account. Hiding the card in React would have left all
     * three endpoints open.
     *
     * Admin, employee and billing. Not classification supervisor, not sender,
     * not operator — none of them runs the extension. Billing needs the key
     * listed in BILLING_ALLOWED as well, because that role is an allow-list and
     * `deniedToBilling()` refuses everything absent from it regardless of what
     * the role-permission table says.
     */
    public const PAIRED_DEVICES_MANAGE = 'platform.paired-devices.manage';

    /**
     * Record what the Starlink supplier was actually charged for one provider
     * account and billing period.
     *
     * Held by the SUPPLIER, an external party with a Starlink Billing login and
     * no other business here. There is no role whose members are all suppliers,
     * so this is EXPLICIT_ONLY and is granted to a named person.
     *
     * The key is only half of it. A capture also has to name a billing mailbox
     * the person holds a `provider_billing_capturers` row for — the permission
     * says "may capture", the assignment says "for which mailbox". Neither alone
     * writes anything, because the supplier's claim about which Starlink login
     * they are signed into is unverifiable from this side.
     */
    public const PROVIDER_BILLING_CAPTURE = 'provider-billing.capture';

    /**
     * Read the provider billing ledger — the monthly reconciliation workspace.
     *
     * EXPLICIT_ONLY. This is what the company pays its supplier, across every
     * classification at once and unscoped by branch; an `employee` does not need
     * it to do their job, and letting `admin` confer it would put it in front of
     * every administrator on day one.
     */
    public const PROVIDER_BILLING_VIEW = 'provider-billing.view';

    /**
     * Write a correction against committed financial history.
     *
     * Separate from VIEW on purpose: reading the ledger and rewriting it are
     * different acts. The supplier holds neither — a capture is create-only, and
     * a correction is an internal finance decision.
     */
    public const PROVIDER_BILLING_CORRECT = 'provider-billing.correct';

    /**
     * Restate WHICH PAYMENT a committed row is — the ACC, the mailbox, the
     * operation, the dates — rather than only its amount.
     *
     * Its own key, and deliberately not derived. Full correction used to be
     * `provider-billing.correct` AND an unrestricted view scope, which reads as
     * a reasonable shorthand and is not one: it made "may see every mailbox"
     * silently confer "may rewrite which payment a row is". Those are different
     * authorities, and the one that decides a row's identity is the one that
     * moves money between suppliers and months.
     *
     * EXPLICIT_ONLY, and a tier stricter than `.correct` in practice: no role
     * confers it, including `admin`, and the supplier can never hold it —
     * restating an amount is a supplier act, restating what the row IS is not.
     */
    public const PROVIDER_BILLING_CORRECT_FULL = 'provider-billing.correct-full';

    /**
     * Change the split day that decides where a future invoice period ends.
     *
     * A financial POLICY write, and the reason it is not folded into anything
     * beside it. `provider-billing.view` is a READ — letting it confer this
     * would mean everybody who may look at the ledger may also redefine what a
     * billing period IS. And `.correct-full` restates one payment; this decides
     * where the company's boundary falls for every payment in a month. They are
     * unrelated authorities that happen to sit on one page.
     *
     * EXPLICIT_ONLY, granted to no role. The write also requires an unrestricted
     * view scope and fresh 2FA: the policy governs every classification at once,
     * so somebody who can only see one mailbox has no business setting it.
     */
    public const PROVIDER_BILLING_INVOICE_SETTINGS = 'provider-billing.invoice-settings';

    /**
     * Add and withdraw the day's invoice images from the finance workspace.
     *
     * A WRITE, and deliberately not folded into `provider-billing.view`.
     * Reading a month of supplier cost and putting new files on the private
     * evidence disk are different acts; reusing the read key for the write
     * would mean every future holder of "may look at the ledger" could also
     * write to it, which is the widening nobody would notice until it mattered.
     *
     * Narrower than `.correct` too: this touches evidence, never a money row.
     */
    public const PROVIDER_BILLING_EVIDENCE_MANAGE = 'provider-billing.evidence.manage';

    /**
     * Remove a provider-billing entry from the active ledger.
     *
     * A logical removal: the row stays, marked, and stops counting anywhere.
     * Paired with `PROVIDER_BILLING_CORRECT` because they are the two ordinary
     * corrections of a mistyped capture — one fixes the number, the other says
     * the payment should not have been recorded at all.
     *
     * Held by `billing`, `finance` and `admin` as a role default. What bounds
     * it is not the tier but the SCOPE: the endpoint resolves the entry inside
     * the caller's `ProviderBillingViewScope`, so a supplier reaches only rows
     * they can already see.
     */
    public const PROVIDER_BILLING_DELETE = 'provider-billing.delete';

    /**
     * Declaring that LEVANT has paid the SUPPLIER for one payment day.
     *
     * Deliberately NOT bundled with the two keys above, and that separation is
     * the whole point. `finance` holds correction and deletion — it can restate
     * and remove money on this page — and still may not make this statement,
     * because it is not a claim about the ledger. It is a claim that a transfer
     * to an external party happened, and the person who can make it is the one
     * who authorises the transfer.
     *
     * Seeded to `admin` alone. `billing` cannot reach it whatever the role
     * table says: BILLING_ALLOWED is an allow-list and this is not on it.
     */
    public const PROVIDER_BILLING_SETTLE_DAY = 'provider-billing.settle-day';

    /**
     * Record a payment for a STANDALONE Starlink account.
     *
     * The estate holds thousands of independent Starlink accounts, each its own
     * login, and the supplier pays them before Data Entry has synchronised them
     * — often before any request has reached LEVANT at all. There is no
     * aggregate mailbox to assign, no `starlink_accounts` row to match and no
     * hierarchy to check, so `provider_billing_capturers` cannot express this
     * authority and no amount of per-account or per-login grants ever will:
     * three thousand accounts would need three thousand rows, and the next
     * account would need a four-thousandth before its payment could be recorded.
     *
     * One permission covers the whole class instead. That is the only shape
     * that scales, which is exactly why it is EXPLICIT_ONLY and never a role
     * default: it authorises money against accounts nobody has registered, so
     * it names a person and an administrator has to mean it.
     *
     * It does NOT replace `PROVIDER_BILLING_CAPTURE` — both are required. The
     * mailbox path keeps its own assignment check untouched.
     */
    public const PROVIDER_BILLING_DIRECT_CAPTURE = 'provider-billing.direct-capture';

    /** @var list<string> */
    private const KNOWN = [
        self::ACTIVATIONS_VIEW,
        self::ACTIVATIONS_PROCESS,
        self::ACTIVATIONS_RECOVER,
        self::ACTIVATIONS_FAILURE_REASON_VIEW,
        self::ACCOUNTS_VIEW,
        self::ACCOUNTS_IMPORT,
        self::PERMISSIONS_MANAGE,
        self::ACCOUNTS_VIEW_ALL,
        self::ACCOUNTS_CREATE,
        self::ACCOUNTS_UPDATE,
        self::ACCOUNTS_UPDATE_LOCATION,
        self::ACCOUNTS_AVAILABILITY_UPDATE,
        self::ACCOUNTS_SERVICE_STATUS_UPDATE,
        self::ACCOUNTS_NOTES_UPDATE,
        self::ACCOUNTS_ROW_COLOR_UPDATE,
        self::ACCOUNTS_SENSITIVE_VIEW,
        self::ACCOUNTS_DELETE,
        self::ACCOUNTS_IMPORT_INSERT,
        self::ACCOUNTS_IMPORT_UPSERT,
        self::ACCOUNTS_EXPORT,
        self::ACCOUNTS_EXPORT_SCOPED,
        self::ACCOUNTS_SCOPE_GRANTS_MANAGE,
        self::ACTIVATION_DATA_ENTRY_MANAGE,
        self::MASTER_DATA_CLASSIFICATIONS_MANAGE,
        self::MASTER_DATA_ENTITIES_MANAGE,
        self::MASTER_DATA_PLACES_MANAGE,
        self::MASTER_DATA_REFERENCE_CREATE,
        self::TELEGRAM_LOOKUP_USE,
        self::TELEGRAM_LOOKUP_AUDIT_VIEW,
        self::TELEGRAM_LOOKUP_NOTES_VIEW,
        self::STARLINK_OPERATIONS_USE,
        self::STARLINK_OPERATIONS_AUDIT_VIEW,
        self::MASTER_DATA_ENTITIES_MANAGE_OWN,
        self::MASTER_DATA_PLACES_MANAGE_OWN,
        self::SENDERS_MANAGE,
        self::SENDERS_ENTITIES_MANAGE,
        self::SENDERS_TELEGRAM_MANAGE,
        self::INTAKE_OPERATORS_MANAGE,
        self::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE,
        self::INTAKE_OPERATORS_TELEGRAM_MANAGE,
        self::INTAKE_SUPERVISORS_MANAGE,
        self::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE,
        self::INTAKE_SUPERVISORS_TELEGRAM_MANAGE,
        self::INTAKE_REQUESTS_SUBMIT_ANYWHERE,
        self::PAIRED_DEVICES_MANAGE,
        self::PROVIDER_BILLING_CAPTURE,
        self::PROVIDER_BILLING_VIEW,
        self::PROVIDER_BILLING_CORRECT,
        self::PROVIDER_BILLING_CORRECT_FULL,
        self::PROVIDER_BILLING_INVOICE_SETTINGS,
        self::PROVIDER_BILLING_EVIDENCE_MANAGE,
        self::PROVIDER_BILLING_DIRECT_CAPTURE,
        self::PROVIDER_BILLING_DELETE,
        self::PROVIDER_BILLING_SETTLE_DAY,
        self::PLANS_MANAGE,
    ];

    /** @var list<string> */
    private const EXPLICIT_ONLY = [
        /*
         * Not conferrable by any role, `admin` included. It decides which
         * payment a committed row IS, which is the write that moves money
         * between suppliers and months — so it is held by a named person or by
         * nobody.
         */
        self::PROVIDER_BILLING_CORRECT_FULL,
        /*
         * Also role-less. Redefining the invoice boundary is a policy decision
         * about the company's own billing, not an administrative convenience.
         */
        self::PROVIDER_BILLING_INVOICE_SETTINGS,
        self::ACTIVATIONS_RECOVER,
        self::ACTIVATIONS_FAILURE_REASON_VIEW,
        self::ACCOUNTS_IMPORT,
        self::PERMISSIONS_MANAGE,
        // ACCOUNTS_VIEW_ALL is deliberately NOT explicit-only: platform admins
        // already see every account, and making unrestricted visibility an
        // explicit grant would hide the whole inventory from them on day one.
        //
        // Role-grantable, and seeded to `admin` AND `employee` —
        // `2026_07_25_000005_add_unified_account_permissions` gave it to admin
        // and `2026_07_30_000003_seed_role_scope_foundation_permissions` added
        // employee, on the reasoning that an employee is an internal operator.
        // This line said "admin alone", which is the kind of stale comment that
        // costs an investigation a day: it makes "the employee sees no rows" a
        // plausible first theory for any employee-only symptom, when in fact
        // scope is identical for both roles and the cause is elsewhere.
        self::ACCOUNTS_DELETE,
        self::ACCOUNTS_IMPORT_INSERT,
        self::ACCOUNTS_IMPORT_UPSERT,
        self::ACCOUNTS_EXPORT,
        self::ACCOUNTS_SCOPE_GRANTS_MANAGE,
        self::MASTER_DATA_CLASSIFICATIONS_MANAGE,
        self::MASTER_DATA_REFERENCE_CREATE,
        self::ACTIVATION_DATA_ENTRY_MANAGE,
        // Setting a plan's selling price is a money decision, so managing the
        // commercial catalog is never a role-shaped convenience.
        self::PLANS_MANAGE,
        /*
         * The supplier is an external party, so "may capture" is never a
         * role-shaped fact — there is no role whose members are all suppliers.
         *
         * `.correct` stays here for the reason `starlink-accounts.export` does:
         * it rewrites committed financial history, and the widest-consequence
         * act in a domain is worth having to grant to a named person and being
         * able to see afterwards. A Finance job title is who reconciles; it is
         * not automatically who may restate what was already reconciled.
         *
         * `provider-billing.view` is deliberately NOT here any more — see
         * PER_USER_GRANTABLE below.
         */
        self::PROVIDER_BILLING_CAPTURE,
        self::PROVIDER_BILLING_DIRECT_CAPTURE,
        /*
         * Filing a request for any branch in the estate is a named-person
         * exception, not a job title: a role that carried it would hand every
         * member a destination universe their own assignment never gave them.
         */
        self::INTAKE_REQUESTS_SUBMIT_ANYWHERE,

        /*
         * `provider-billing.correct` is deliberately NOT here any more, and
         * `provider-billing.delete` never was.
         *
         * Both restate committed money, which is exactly the kind of key this
         * list exists for — and the owner's decision is that correcting a
         * mistyped amount and removing a mistyped row are ORDINARY workspace
         * actions for the three roles that do this work all day, not
         * ceremonies requiring a named grant per person.
         *
         * The tier is not what makes that safe. Before this change the
         * correction endpoint resolved an entry by bare `public_id` with no
         * scope filter at all — survivable only while two named internal people
         * held the key. Both endpoints now resolve inside the caller's
         * `ProviderBillingViewScope`, so a supplier reaches only rows already
         * visible to them and Finance keeps the global view it already had.
         */
    ];

    /**
     * Keys an administrator may grant to one named person.
     *
     * A superset of EXPLICIT_ONLY, and the distinction is the point:
     *
     *  - EXPLICIT_ONLY means **no role may confer this, ever**.
     *  - PER_USER_GRANTABLE means **a person may hold this by name**.
     *
     * Every EXPLICIT_ONLY key is per-user grantable, but not the reverse. The
     * two provider-billing keys below are role-bundled onto `finance` AND
     * grantable individually, because both are real situations: a Finance hire
     * should get the workspace with the job, and the administrator who was
     * granted `provider-billing.view` by name before the role existed must keep
     * working. Narrowing this to EXPLICIT_ONLY would have silently revoked that
     * person's access the moment the role shipped.
     *
     * @var list<string>
     */
    private const PER_USER_GRANTABLE = [
        ...self::EXPLICIT_ONLY,
        self::PROVIDER_BILLING_VIEW,
        self::PROVIDER_BILLING_EVIDENCE_MANAGE,
        /*
         * Both stay per-user grantable after leaving EXPLICIT_ONLY, for the
         * same reason `provider-billing.view` did: an administrator who granted
         * correction to a named person before the roles carried it must keep
         * working, and `allows()` reads a per-user row before it reads the role
         * table. Removing them here would leave that grant in the database
         * meaning nothing.
         */
        self::PROVIDER_BILLING_CORRECT,
        self::PROVIDER_BILLING_DELETE,
    ];

    /**
     * Everything the `billing` role may ever hold.
     *
     * Billing is a requests-only role: it processes activation work that arrives
     * from Telegram and has no business with the account table, the hierarchy,
     * exports, users, the lookup bot or security administration. Seeding once
     * got that wrong — `starlink-accounts.view` and
     * `starlink-accounts.sensitive-fields.view` were granted to `billing`, which
     * let a billing session read the whole hierarchy administration surface and
     * the sensitive financial columns.
     *
     * An allow-list rather than a deny-list, and enforced here rather than at
     * each endpoint, for one reason: a permission added tomorrow is denied to
     * billing by default. A deny-list would have to be remembered.
     *
     * This is deliberately independent of the seeded rows. Revoking them is the
     * fix; this is the invariant that survives a bad seed, a hand-issued
     * explicit grant, or a future migration that re-adds a row by accident.
     *
     * @var list<string>
     */
    private const BILLING_ALLOWED = [
        self::ACTIVATIONS_VIEW,
        self::ACTIVATIONS_PROCESS,
        self::ACTIVATIONS_RECOVER,
        self::ACTIVATIONS_FAILURE_REASON_VIEW,
        // Billing runs the extension like admin and employee do. Granting the
        // role-permission row alone would not have been enough: this list is an
        // allow-list, and `deniedToBilling()` refuses every key missing from it
        // before the role table is ever consulted.
        self::PAIRED_DEVICES_MANAGE,

        /*
         * The supplier's OWN ability, and the reason this role exists.
         *
         * `billing` is the external Starlink supplier, and capture is the one
         * thing they are here to do. It was missing from this allow-list, so
         * `deniedToBilling()` refused it before the explicit grant was ever
         * read — an administrator could issue `provider-billing.capture` to the
         * supplier, see the grant row in the database, and have it silently
         * mean nothing. `PairingService::abilitiesFor()` asks this same service,
         * so the minted token carried no `module.starlink.provider_billing` and
         * every capture answered 403 after a pairing that looked successful.
         *
         * This does not widen the supplier. The key stays EXPLICIT_ONLY — no
         * role confers it, it is granted to a named person, and appearing here
         * only stops the role from vetoing a grant somebody deliberately made.
         * The three provider-billing READ keys are deliberately still absent:
         * the supplier writes what they paid and does not read the ledger.
         */
        self::PROVIDER_BILLING_CAPTURE,

        // Same reasoning as capture: the supplier IS the billing role, and this
        // is the other half of what that role exists to do. Still EXPLICIT_ONLY
        // — appearing here only stops the role vetoing a grant somebody made.
        self::PROVIDER_BILLING_DIRECT_CAPTURE,

        /*
         * Fixing and removing one's own mistyped capture.
         *
         * This does NOT hand Billing the Finance workspace: `provider-billing.view`
         * is still absent from this list, so a supplier still cannot read the
         * estate's ledger. What they get is the ability to correct or remove a
         * row inside the scope they could already see — their assigned
         * mailboxes and their own direct captures — which is enforced by the
         * endpoint, not by this list.
         */
        self::PROVIDER_BILLING_CORRECT,
        self::PROVIDER_BILLING_DELETE,
    ];

    /** A per-person row that adds the permission. */
    public const EFFECT_ALLOW = 'allow';

    /** A per-person row that withholds the permission whatever the role says. */
    public const EFFECT_DENY = 'deny';

    /**
     * The key that carries a ROLE's default account scope.
     *
     * `starlink-accounts.view.all` stopped being a permission in the sense the
     * access page means: it is how a role says "its members see every
     * account unless told otherwise", and a person's own answer lives in
     * `users.account_scope_mode`. So it is kept out of the role permission
     * editor and out of per-person overrides, and everything that asks "is
     * this person unrestricted" asks `AccountScopeModeResolver`, never
     * `allows()` on this key. Keeping the row rather than migrating it away
     * leaves every existing grant, test and rollback exactly where it was.
     */
    public const SCOPE_DEFAULT_KEY = self::ACCOUNTS_VIEW_ALL;

    public function __construct(private readonly AuditLogger $audit) {}

    public function allows(User $user, string $permission): bool
    {
        return $this->explain($user, $permission)->allowed;
    }

    /**
     * `allows()`, with the reason. Two queries at most — the person's own row
     * and the role row — and the decision itself is `decide()`.
     */
    public function explain(User $user, string $permission): PermissionDecision
    {
        if ($user->isDisabled() || ! in_array($permission, self::KNOWN, true)) {
            return self::decide($user, $permission, null, false);
        }

        return self::decide(
            $user,
            $permission,
            $this->overrideEffects($user, $permission)[$permission] ?? null,
            in_array($permission, $this->roleKeys((string) $user->role), true),
        );
    }

    /**
     * Every catalog key at once, for the access page. The same `decide()` as
     * `allows()`, fed from two queries instead of eighty-eight.
     *
     * @return array<string,PermissionDecision>
     */
    public function explainAll(User $user): array
    {
        $overrides = $user->isDisabled() ? [] : $this->overrideEffects($user);
        $roleKeys = array_flip($user->isDisabled() ? [] : $this->roleKeys((string) $user->role));

        $decisions = [];
        foreach (self::KNOWN as $key) {
            $decisions[$key] = self::decide($user, $key, $overrides[$key] ?? null, isset($roleKeys[$key]));
        }

        return $decisions;
    }

    /**
     * THE precedence, in one place. Nothing else in the codebase decides it.
     *
     *   1. a disabled person holds nothing
     *   2. a key outside the closed catalog is held by nobody
     *   3. `billing` is an allow-list, and nothing below can widen it
     *   4. EXPLICIT_ONLY: a named ALLOW row, or nothing — a role row for such
     *      a key is ignored even if somebody inserted one by hand
     *   5. the scope-default key follows the role only (see SCOPE_DEFAULT_KEY)
     *   6. a named DENY beats the role
     *   7. a named ALLOW beats its absence from the role
     *   8. the role
     *   9. otherwise no
     *
     * Deny outranks allow, and both outrank the role, because the per-person
     * row is the more specific statement: an administrator who wrote "not for
     * this person" meant it for this person whatever the role later becomes.
     */
    private static function decide(User $user, string $permission, ?string $override, bool $roleHolds): PermissionDecision
    {
        if ($user->isDisabled()) {
            return PermissionDecision::refused(PermissionDecision::SOURCE_DISABLED);
        }
        if (! in_array($permission, self::KNOWN, true)) {
            return PermissionDecision::refused(PermissionDecision::SOURCE_UNKNOWN);
        }
        if ($user->role === User::ROLE_BILLING && ! in_array($permission, self::BILLING_ALLOWED, true)) {
            return PermissionDecision::refused(PermissionDecision::SOURCE_BILLING_RESTRICTED);
        }
        if (in_array($permission, self::EXPLICIT_ONLY, true)) {
            return $override === self::EFFECT_ALLOW
                ? PermissionDecision::granted(PermissionDecision::SOURCE_NAMED_GRANT)
                : PermissionDecision::refused(PermissionDecision::SOURCE_NAMED_ONLY);
        }
        if ($permission === self::SCOPE_DEFAULT_KEY) {
            return $roleHolds
                ? PermissionDecision::granted(PermissionDecision::SOURCE_ROLE)
                : PermissionDecision::refused(PermissionDecision::SOURCE_NONE);
        }
        if ($override === self::EFFECT_DENY) {
            return PermissionDecision::refused(PermissionDecision::SOURCE_DENIED);
        }
        if ($override === self::EFFECT_ALLOW) {
            return PermissionDecision::granted(PermissionDecision::SOURCE_ALLOWED);
        }

        return $roleHolds
            ? PermissionDecision::granted(PermissionDecision::SOURCE_ROLE)
            : PermissionDecision::refused(PermissionDecision::SOURCE_NONE);
    }

    /**
     * A NAMED grant: an allow row, for a key a person may hold by name.
     *
     * Only `allow` rows count. Since rows can also be `deny`, a reader that
     * asked "is there a row" would hand a withheld permission to the person it
     * was withheld from — which is why this, and not a bare query, is what
     * every caller uses.
     */
    public function hasExplicitPermission(User $user, string $permission): bool
    {
        if ($user->isDisabled() || ! in_array($permission, self::PER_USER_GRANTABLE, true)
            || ! Schema::hasTable('platform_user_permissions')) {
            return false;
        }
        if ($this->deniedToBilling($user, $permission)) {
            return false;
        }

        return ($this->overrideEffects($user, $permission)[$permission] ?? null) === self::EFFECT_ALLOW;
    }

    /**
     * This person's own rows, `key => effect`. One key when `$only` is given.
     *
     * @return array<string,string>
     */
    public function overrideEffects(User $user, ?string $only = null): array
    {
        if (! Schema::hasTable('platform_user_permissions')) {
            return [];
        }

        return DB::table('platform_user_permissions as up')
            ->join('platform_permissions as p', 'p.id', '=', 'up.permission_id')
            ->where('up.user_id', $user->id)
            ->when($only !== null, fn ($query) => $query->where('p.key', $only))
            ->pluck('up.effect', 'p.key')
            ->map(fn ($effect): string => $effect === self::EFFECT_DENY ? self::EFFECT_DENY : self::EFFECT_ALLOW)
            ->all();
    }

    /**
     * The keys a role grants, from `platform_role_permissions`.
     *
     * @return list<string>
     */
    public function roleKeys(string $role): array
    {
        if ($role === '' || ! Schema::hasTable('platform_role_permissions')) {
            return [];
        }

        return DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role', $role)
            ->pluck('p.key')
            ->map(fn ($key): string => (string) $key)
            ->values()->all();
    }

    /** @return list<string> */
    public function knownKeys(): array
    {
        return self::KNOWN;
    }

    public function isKnown(string $permission): bool
    {
        return in_array($permission, self::KNOWN, true);
    }

    public function isExplicitOnly(string $permission): bool
    {
        return in_array($permission, self::EXPLICIT_ONLY, true);
    }

    /** May `billing` ever hold this key? */
    public function isBillingAllowed(string $permission): bool
    {
        return in_array($permission, self::BILLING_ALLOWED, true);
    }

    /**
     * Keys a role may carry: the catalog minus EXPLICIT_ONLY and minus the
     * scope default, which a role expresses as its default scope instead.
     */
    public function isRoleAssignable(string $permission): bool
    {
        return $this->isKnown($permission)
            && ! $this->isExplicitOnly($permission)
            && $permission !== self::SCOPE_DEFAULT_KEY;
    }

    /** Keys a person may carry an allow/deny row for. */
    public function isOverridable(string $permission): bool
    {
        return $this->isKnown($permission) && $permission !== self::SCOPE_DEFAULT_KEY;
    }

    /**
     * The requests-only invariant, applied to both permission tiers.
     *
     * Checked in the two methods every caller goes through, so a controller,
     * a service, a console command or an endpoint written next year inherits it
     * without knowing it exists.
     */
    private function deniedToBilling(User $user, string $permission): bool
    {
        return $user->role === User::ROLE_BILLING
            && ! in_array($permission, self::BILLING_ALLOWED, true);
    }

    public function authorizeExplicitPermission(User $user, string $permission): void
    {
        $canonical = User::query()->find($user->id);
        if ($canonical === null || ! $this->hasExplicitPermission($canonical, $permission)) {
            throw new InvalidArgumentException('permission_denied');
        }
    }

    public function grantExplicitPermission(User $actor, User $target, string $permission): PlatformUserPermission
    {
        try {
            return DB::transaction(function () use ($actor, $target, $permission): PlatformUserPermission {
                [$lockedActor, $lockedTarget, $permissionModel] = $this->lockGrantContext($actor, $target, $permission);
                $grant = $this->findOrCreateGrant($lockedTarget->id, $permissionModel->id, $lockedActor->id);
                $this->audit->success('platform', 'platform.permission.granted', $lockedActor, [
                    'target_user_id' => $lockedTarget->id,
                    'permission' => $permission,
                    'already_granted' => ! $grant->wasRecentlyCreated,
                ]);

                return $grant;
            }, 3);
        } catch (InvalidArgumentException $e) {
            $this->auditGrantDenial($actor, $target, $permission, 'grant');
            throw $e;
        }
    }

    public function revokeExplicitPermission(User $actor, User $target, string $permission): bool
    {
        try {
            return DB::transaction(function () use ($actor, $target, $permission): bool {
                [$lockedActor, $lockedTarget, $permissionModel] = $this->lockGrantContext($actor, $target, $permission);
                // A revoke removes a GRANT. A deny row is a different
                // statement, made on the access page, and a legacy revoke must
                // not quietly turn "withheld" into "inherited".
                $deleted = PlatformUserPermission::query()
                    ->where('user_id', $lockedTarget->id)
                    ->where('permission_id', $permissionModel->id)
                    ->where('effect', self::EFFECT_ALLOW)
                    ->delete() > 0;
                $this->audit->success('platform', 'platform.permission.revoked', $lockedActor, [
                    'target_user_id' => $lockedTarget->id,
                    'permission' => $permission,
                    'was_granted' => $deleted,
                ]);

                return $deleted;
            }, 3);
        } catch (InvalidArgumentException $e) {
            $this->auditGrantDenial($actor, $target, $permission, 'revoke');
            throw $e;
        }
    }

    public function bootstrapGrant(User $target, string $permission, GrantExplicitPermissionCommand $source): PlatformUserPermission
    {
        // PER_USER_GRANTABLE, not EXPLICIT_ONLY: a key a role also bundles is
        // still one an administrator may issue to a named person.
        if (! in_array($permission, self::PER_USER_GRANTABLE, true)) {
            throw new InvalidArgumentException('permission_not_explicit');
        }

        return DB::transaction(function () use ($target, $permission): PlatformUserPermission {
            $lockedTarget = User::query()->lockForUpdate()->find($target->id);
            $permissionModel = PlatformPermission::query()->where('key', $permission)->lockForUpdate()->first();
            if ($lockedTarget === null || $lockedTarget->isDisabled() || $permissionModel === null) {
                throw new InvalidArgumentException('invalid_target_or_permission');
            }
            $grant = $this->findOrCreateGrant($lockedTarget->id, $permissionModel->id, null);
            $this->audit->success('platform', 'platform.permission.bootstrap_granted', null, [
                'target_user_id' => $lockedTarget->id,
                'permission' => $permission,
                'already_granted' => ! $grant->wasRecentlyCreated,
            ]);

            return $grant;
        }, 3);
    }

    /** @return list<string> */
    /**
     * What `platform:grant-explicit-permission` will accept.
     *
     * PER_USER_GRANTABLE rather than EXPLICIT_ONLY: a key that a role also
     * bundles is still a key an administrator may issue to one person, and the
     * command is how the pre-role holder of `provider-billing.view` keeps it.
     *
     * @return list<string>
     */
    public function explicitPermissionKeys(): array
    {
        return self::PER_USER_GRANTABLE;
    }

    private function findOrCreateGrant(int $userId, int $permissionId, ?int $grantedBy): PlatformUserPermission
    {
        $existing = PlatformUserPermission::query()
            ->where('user_id', $userId)
            ->where('permission_id', $permissionId)
            ->first();
        if ($existing !== null && $existing->effect === self::EFFECT_ALLOW) {
            return $existing;
        }
        if ($existing !== null) {
            // A grant over a deny replaces it: one row per person and key, and
            // the latest explicit statement is the one that stands.
            $existing->forceFill([
                'effect' => self::EFFECT_ALLOW,
                'granted_by_user_id' => $grantedBy,
                'granted_at' => now(),
            ])->save();
            $existing->wasRecentlyCreated = true;

            return $existing;
        }

        $grant = new PlatformUserPermission;
        $grant->forceFill([
            'user_id' => $userId,
            'permission_id' => $permissionId,
            'effect' => self::EFFECT_ALLOW,
            'granted_by_user_id' => $grantedBy,
            'granted_at' => now(),
        ])->save();
        $grant->wasRecentlyCreated = true;

        return $grant;
    }

    /** @return array{User,User,PlatformPermission} */
    private function lockGrantContext(User $actor, User $target, string $permission): array
    {
        $lockedActor = User::query()->lockForUpdate()->find($actor->id);
        $lockedTarget = User::query()->lockForUpdate()->find($target->id);
        $permissionModel = PlatformPermission::query()->where('key', $permission)->lockForUpdate()->first();
        $allowed = $lockedActor !== null
            && $lockedTarget !== null
            && ! $lockedActor->isDisabled()
            && ! $lockedTarget->isDisabled()
            && $lockedActor->id !== $lockedTarget->id
            && $this->hasExplicitPermission($lockedActor, self::PERMISSIONS_MANAGE)
            && $permissionModel !== null
            && in_array($permission, self::PER_USER_GRANTABLE, true);
        if (! $allowed) {
            throw new InvalidArgumentException('permission_denied');
        }

        return [$lockedActor, $lockedTarget, $permissionModel];
    }

    private function auditGrantDenial(User $actor, User $target, string $permission, string $operation): void
    {
        $canonical = User::query()->find($actor->id);
        $this->audit->denied('platform', "platform.permission.{$operation}_denied", $canonical, [
            'target_user_id' => $target->id,
            'permission' => in_array($permission, self::KNOWN, true) ? $permission : 'unknown',
        ]);
    }
}
