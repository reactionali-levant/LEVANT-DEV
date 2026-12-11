<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Every API route must say where its authorization decision comes from.
 *
 * ## Why this exists
 *
 * `RouteAuthenticationAndFreshnessMatrixTest` proves that somebody is logged in
 * and, for destructive routes, recently re-authenticated. It never asks whether
 * it is the *right* somebody — and it was called the route authorization matrix
 * while it did that, which is how `POST /pairing` shipped authenticated,
 * fresh-2FA gated and completely unauthorized. A sender could mint a
 * browser-extension bearer grant, and the suite was green, because an unguarded
 * endpoint and a correct one are indistinguishable from the route table alone.
 *
 * Authorization in this codebase legitimately lives in several places: some
 * routes carry middleware, most consult `PlatformPermissionService` inside the
 * controller, some derive scope from the caller's assignments, and some are
 * about the caller's own record and need nothing more than a session. All four
 * are valid. What is not valid is a route where nobody decided.
 *
 * So this test does not judge whether a decision is *right* — the behavioural
 * role matrices in the module suites do that, one request at a time. It judges
 * that a decision was *made and written down*. A new route is unclassified until
 * somebody classifies it, and an unclassified route fails this test.
 *
 * ## Reading the categories
 *
 * `REVIEW` is deliberately a passing value. A route whose authorization has not
 * yet been verified is honest data, and forcing it to be `SESSION` to get the
 * suite green would be the same lie in a new place. What it must never be is
 * absent. `docs/security/ROUTE_AUTHORIZATION_AUDIT.md` carries the verdicts and
 * the open items; this file carries the guarantee that nothing is missing from
 * that document.
 */
final class RouteAuthorizationClassificationTest extends TestCase
{
    /** The controller consults PlatformPermissionService before acting. */
    private const PERMISSION = 'permission';

    /** Rows are filtered by AccountScopeResolver or an assignment-derived scope. */
    private const SCOPE = 'scope';

    /** Derived from the caller's own sender or supervisor identity, server-side. */
    private const IDENTITY = 'identity';

    /** The caller's own record, and only ever their own. */
    private const OWN = 'own-resource';

    /**
     * Authentication is the whole decision, and that is correct.
     *
     * Reserved for routes where every authenticated user is genuinely entitled:
     * logging out, reading your own workspace, listing the modules the platform
     * has. A *write* classified this way is the shape `POST /pairing` had, so
     * they are enumerated separately below and reviewed as a set.
     */
    private const SESSION = 'session';

    /** Deliberately reachable without a session — webhooks, login, invitations. */
    private const OPEN = 'public-or-secret';

    // There is deliberately no `review` classification.
    //
    // There was one, and the argument for it was that a route whose
    // authorization has not been verified is honest data. It is — but honest
    // data that ships green in main reads as "reviewed" to everybody who was not
    // in the conversation where it was written, and that is the same failure as
    // a route authorization matrix that never checked authorization.
    //
    // A classification meaning "we have not decided" belongs in
    // docs/security/ROUTE_AUTHORIZATION_AUDIT.md, which has no green to borrow.
    // Here, a route either has a decision or the suite fails.

    /**
     * How many `api/` routes production serves.
     *
     * 200 with Excel Lab mounted, 187 without. Its thirteen went with it: the
     * eleven that were classified here, plus two behind `EnsureAdmin` that never
     * needed an entry — which is why subtracting the registry entries alone gives
     * the wrong answer, as my first attempt at this number did.
     *
     * Was 192, then 189, now 187. The inventory importer's three went first —
     * preview, confirm and show under `/platform/admin/accounts/imports`. The
     * classic importer's write pair followed: `imports/preview` and
     * `imports/{reference}/confirm`. Its read and rollback routes stay, because
     * they describe batches that every importer writes, Smart Import included.
     *
     * This assertion is the reason neither change could be quiet: it failed both
     * times, and updating it is the acknowledgement.
     *
     * 188 adds `intake/my-entities`. A sender may now be assigned to more than
     * one branch, and the workspace page that shows them their public codes has
     * to show all of them — a page called «جهتي» that lists one while Telegram
     * offers two is worse than no page. The single-entity route stays until the
     * front end is rebuilt against the plural one; both are removed to one route
     * in that commit.
     *
     * 192 adds the four assignment-management routes. Two let an administrator
     * add and remove a sender's branches without deleting the others; two let
     * one Distribution Place serve several Entities. They exist because the
     * alternative was direct SQL against production, which is not something to
     * leave as the only way to express a routine change.
     *
     * 193 adds the activation data-entry queue — one read, «استكمال بيانات
     * التفعيل», behind `accounts.activation-data-entry.manage`. The work itself
     * arrives back as a structured Telegram message rather than as a form, so
     * the page needs no write endpoint of its own.
     */
    // Two bearer-only Excel account-sync routes were added at 202. Their
    // named token ability and the service's independently re-read explicit
    // permission are both required; Apply repeats the decision under locks.
    // Two more at 204: the batch Preview/Apply legs for a multi-row workbook
    // selection. Same bearer credential and the same explicit permission, plus
    // a per-capability check of the CURRENT user for hierarchy, notes,
    // ownership and allocation-queue intent — the token ability is entry, never
    // authority.
    //
    // 205 adds «مكتمل» — the one write the data-entry queue has. It closes a
    // work item and writes nothing else; the note at 193 said the page needed no
    // write endpoint, which was true only while the sole way to finish an item
    // was the Telegram message. An item finished any other way had no way out of
    // «قيد الانتظار».
    //
    // 206 adds the Excel reconciliation report. Same bearer credential and the
    // same explicit permission as the other Excel legs, and it is the only one
    // that writes nothing: it answers which account numbers the workbook and the
    // estate disagree about, scoped by AccountScopeResolver like every other
    // read of that table.
    // 206 → 210: the four Web Excel Import legs (upload, show, rows, confirm).
    //
    // 210 → 201: the import consolidation. Smart Import became the one bulk
    // import and reads XLSX/XLSM itself, so the four Web Excel legs and the
    // five bearer-only Excel Desktop legs went with the workbook macro that
    // was their only client. Nothing moved to a new route: the four formats
    // enter through `smart-imports.preview`, which was already here.
    // 201 -> 200: Activation V2 retired the allocation-queue row action
    // (PATCH starlink-accounts/{id}/allocation-queue) with the queue itself.
    //
    // 200 -> 201: the workbook's sync leg returns, as ONE endpoint rather than
    // the five bearer-only Excel Desktop legs that were removed above. Those
    // carried an allocation-queue intent and a two-phase preview/apply for a
    // FIFO workflow that no longer exists; this is a single synchronous call
    // with per-row results, gated on its own Sanctum ability so a stolen
    // workbook token reaches nothing else in the module.
    //
    // 225 -> 226: finance's own upload of a day's invoice evidence
    // (POST accounts/provider-billing/evidence). The supplier's extension
    // already wrote these rows through its own capture route; this exists
    // because the supplier is not the only person who ever holds a screenshot,
    // and the alternative was issuing finance a supplier credential.
    //
    // 226 -> 227: an operator's whole set of classifications, replaced in one
    // save (PUT admin/intake/operators/{id}/classifications). The pivot was
    // always many-to-many and could only be written one classification page at
    // a time, so assigning somebody five branches meant five requests with five
    // chances to stop halfway. Same rows, same admin + fresh-2FA stack as the
    // sibling operator writes.
    //
    // 227 -> 228: removing one provider-billing entry
    // (DELETE accounts/provider-billing/entries/{entry}). The ledger shipped
    // append-only and had no destructive route at all; the owner tested that
    // against real invoices and ruled that a mistyped capture has to be
    // removable. It is a logical removal — the row stops counting everywhere
    // and keeps its audit trail.
    // 228 -> 229: the rows behind one amount bucket
    // (GET accounts/provider-billing/daily/entries). The day breakdown already
    // reported «bg.10 — 66 جهاز» and its per-amount composition; the supplier
    // could see that twenty of them cost $115 and had no way to see WHICH
    // twenty. A read on the same permission and the same view scope as the
    // breakdown it drills into — server-side because the ledger table is
    // paginated and a browser-side filter would explain sixty-six rows from
    // twenty-five.
    // 229 -> 231: has LEVANT paid the supplier for this day
    // (POST accounts/provider-billing/days/{date}/settlement and its revert).
    // A LEVANT business state rather than a Starlink one. Both are gated on
    // `provider-billing.settle-day`, which is seeded to `admin` alone —
    // deliberately NOT to `finance`, which already holds correction and
    // deletion here: restating the ledger and declaring that a transfer to an
    // external party happened are different authorities.
    // 231 -> 234: the supplier's Needs Review queue and the path that resolves
    // an unresolved billing cycle later
    // (POST starlink/provider-billing/review, .../entries/{entry}/cycle-proposal
    // and .../entries/{entry}/cycle-corrections). A reactivation begins while
    // Starlink publishes no current cycle, so the money is recorded and the
    // cycle left unresolved; only a logged-in provider session can read the
    // cycle afterwards, which is why these sit on the supplier surface. All
    // three reuse the existing supplier scope rather than adding authorization,
    // and only the third writes.
    // 234 -> 235: full correction of a row's business fields
    // (POST accounts/provider-billing/entries/{entry}/full-corrections). The
    // owner's approved requirement that a wrong business record be fully
    // correctable. A separate route from the amount correction rather than a
    // widening of it, because the authority differs: provider-billing.correct
    // AND an unrestricted view scope AND fresh 2FA, which is Finance-or-Admin
    // expressed in permissions that already exist. The supplier holds the
    // first and cannot hold the second.
    // 235 -> 238: the classification invoices — generate, inspect, download
    // (POST and GET accounts/provider-billing/invoices, GET
    // accounts/provider-billing/invoices/{batch}/download). Generating is a
    // REPORTING act over rows the caller can already see: it writes only the
    // invoice tables, never the ledger, and every figure in the document is
    // derivable from what provider-billing.view already shows. So it reuses
    // that permission with an unrestricted scope rather than adding a key —
    // the invoice covers every classification at once, so a supplier
    // generating one would be handed the whole estate's cost in a file.
    // Fresh 2FA on the generate leg alone: the read and the download are the
    // same sight the permission already grants, and asking for a code to
    // download what was just generated trains people to re-enter one for
    // nothing.
    // 238 -> 240: the invoice split-policy settings
    // (GET and POST accounts/provider-billing/invoice-settings). POST, not
    // PATCH: nothing under provider-billing may carry a mutating verb other
    // than POST, and ProviderBillingCorrectionTest asserts that structurally.
    // The owner's
    // requirement was that 15 -> 10 is changeable WITHOUT a deploy; the domain
    // service could already do it and nothing in the product could call it,
    // which is not the same thing. Its own EXPLICIT_ONLY key rather than a
    // reuse: provider-billing.view is a READ, and letting it carry this would
    // mean everybody who may look at the ledger may also redefine what a
    // billing period IS. .correct-full restates one payment; this decides the
    // boundary for every payment in a month. Unrestricted scope and fresh 2FA
    // on the write.
    // 240 -> 253: «إدارة الأدوار والصلاحيات». Eight under
    // /api/platform/admin/access (catalog, role CRUD and permission set, one
    // person's effective permissions and their overrides) — admin middleware,
    // with the writes on fresh 2FA and authorised again inside
    // PlatformRoleService / UserPermissionOverrideService on the named
    // `platform.permissions.manage`. Five under /api/accounts/access for a
    // person's account scope (mode, grants including exact accounts, and the
    // chooser) — every one, reads included, on the EXPLICIT_ONLY
    // `starlink-accounts.scope-grants.manage`.
    // 255 -> 256: POST /api/starlink/operations/provider-sync, direct
    // Starlink -> LEVANT sync. In the operations group (strict
    // `module.starlink.operations`, `throttle:starlink-operations`); the person
    // through `starlink-operations.use` and the account through the
    // operations scope, both inside ProviderSyncService via ProviderSyncAccess.
    // 256 -> 259: «سجل عمليات Starlink». POST /api/starlink/operations/events
    // in the operations group (strict `module.starlink.operations`, the person
    // through `starlink-operations.use` in ExtensionOperationEventService), and
    // two session reads under /api/accounts/starlink-operations on
    // `starlink-operations.audit.view`, row-bounded by the reader's website
    // account scope in StarlinkOperationEventLog.
    // 259 -> 262: the dashboard's drill-down and its two files.
    // GET /api/platform/dashboard/operations lists one card's rows;
    // GET .../operations/export and GET /api/platform/dashboard/export are
    // the same rows and the visible sections as XLSX. All three resolve the
    // caller's scope from the session with the dashboard's own resolvers
    // (RequestAnalyticsScopeResolver, DashboardAnalyticsService::for()).
    // 262 -> 263: POST /api/platform/requests/{id}/supplier-handoff,
    // «إحالة للمورد». Fresh 2FA; the Operator identity, ownership, state and
    // revision are decided in SupplierHandoffService under the row lock.
    // 263 -> 264: POST .../supplier-handoff/withdraw — the same Operator ends
    // the sub-task (fresh 2FA; SupplierHandoffService::withdraw decides).
    // 264 -> 265: GET admin/intake/operators/eligible-users, the Operator-create
    // selector. Operator administration left the admin group to be delegated
    // by permission, and its page used to fill the selector from /admin/users
    // — the whole user directory, which holding the Operator keys is no reason
    // to read. This answers a search term only, at most 25 active non-Operator
    // users, on the same keys creating an Operator needs.
    // 265 -> 266: POST /api/starlink/operations/account-context, the LEVANT
    // panel inside Starlink. Bearer token with the operations ability; the
    // person through starlink-operations.use, the account through
    // BillingTargetResolver, and what LEVANT holds only inside canSee().
    // Reads only; one page's evidence in, at most one account out.
    // 266 -> 268: POST /api/starlink/operations/plan-change/executions and
    // .../{execution}/result — the ONE grant a «تغيير الباقة» Starlink write
    // needs, and its result. Same device gate and person
    // (starlink-operations.use); the account through BillingTargetResolver,
    // the request only where account-context would show it (canSee, full
    // projection), decided under the request's row lock by
    // PlanChangeExecutionService; a result only from the claimant.
    // 268 -> 270: GET and POST /api/platform/requests/supplier-tasks,
    // «طلبات المورد». A verified session (POST fresh 2FA); an active Operator
    // through RequestCenterService::activeOperator, the list bounded to the
    // Classifications they hold, and a new task decided by
    // SupplierTaskService under the Operator's row lock for a device the
    // canonical resolver finds inside a Classification they operate.
    // 270 -> 271: POST /api/platform/requests/supplier-tasks/{id}/withdraw,
    // «سحب الطلب». Fresh 2FA; an active Operator holding the task's
    // Classification (retired included) or operating the account's current
    // one, decided by SupplierTaskService::withdraw() under the Operator's
    // and the task's row locks; unknown and anybody else's answer alike.
    // 271 -> 272: GET /api/platform/admin/users/{id}/deletion-impact, what
    // deleting a user would refuse on, remove and retire. The admin group
    // (`admin` middleware) like the delete itself; counts only, the same
    // answer UserDeletionService acts on, and a deleted user is not found.
    // 272 -> 268: the second Sender administration retired (2026-10-16) —
    // GET, POST, PATCH and DELETE /api/platform/admin/intake/senders, all
    // `admin`. Senders are written only through /api/platform/intake/senders.
    // 268 -> 272: announcements as content sent in runs (2026-10-16), all
    // `admin`: GET {id}/runs (history), GET eligible-users (the named-people
    // selector), POST audience-preview (counts only), PATCH {id}; POST
    // {id}/runs (send or re-send, fresh 2FA) replaces POST {id}/send-all. The
    // audience is decided in AnnouncementAudienceResolver from the actor's scope.
    // 272 -> 274: bulk account edits (2026-10-17) — POST
    // starlink-accounts/bulk/preview and POST .../bulk/apply (fresh 2FA). Each
    // asks view plus the one-row permission of its operation, and the scope of
    // every selected row, in AccountBulkEditService.
    // 274 -> 275: «📌 حجز الطلب» (2026-10-22) — POST requests/{id}/claim
    // (fresh 2FA). The Operator record behind the session, then
    // RequestClaimService under the row lock.
    // 275 -> 277: the Intake bot's runtime maintenance switch (2026-10-22) —
    // GET and PUT admin/telegram/bots/{bot}/maintenance, behind `admin`
    // (PUT with fresh 2FA); BotRuntimeMaintenance re-checks the administrator.
    // 277 -> 286: dynamic commercial plan administration adds seven routes
    // protected by `starlink-plans.manage` in CommercialPlanAdminController;
    // read-only provider catalog capture adds one route guarded by
    // OperationsAuthorizer, and explicit provider-product classification adds
    // one route under the same plan permission. 286 -> 287 exposes safe offers after sender
    // identity resolution. No route grants permission by group membership.
    // 287 -> 289: the Hermes agent intake read bridge (2026-10-31) — GET
    // starlink/intake/requests and GET starlink/intake/requests/{id}, behind
    // the module.starlink.intake.read token ability; the operator identity
    // behind the token scopes the rows. Reads only; writes are a later phase.
    // 289 -> 290: the Hermes agent intake WRITE path (Phase 2, 2026-10-31) —
    // POST starlink/intake/requests/{id}/claim, behind the separate
    // module.starlink.intake.operate ability; RequestClaimService decides under
    // the row lock. Claim is the first action; execute/complete follow.
    // 290 -> 292: the Hermes agent escalation + withdrawal (Phase 2, 2026-11-01)
    // — POST starlink/intake/requests/{id}/supplier-handoff and
    // .../supplier-handoff/withdraw, on the same operate ability;
    // SupplierHandoffService decides under the row lock. No Starlink write and no
    // completion — the request is routed to the supplier, or returned.
    // 292 -> 293: the Hermes agent conversion (Phase 2, 2026-11-01) — POST
    // starlink/intake/requests/{id}/convert, same operate ability;
    // RequestConversionService decides under the row lock and a Supervisor still
    // approves. Non-plan-change targets only; no Starlink write, no completion.
    // 293 -> 299: data-block plan administration (2026-10-30) — six writes,
    // block rules POST and DELETE, configurations POST and PATCH, block
    // prices and configuration prices, each behind fresh 2FA and
    // `starlink-plans.manage` checked by PlanConfigurationService and
    // ConfigurationPriceService.
    // 299 -> 300: the Hermes agent completion (Phase 2, 2026-11-01) — POST
    // starlink/intake/requests/{id}/complete, same operate ability;
    // RequestCompletionService decides under the row lock, but a `done` only on
    // verified execution evidence (a verified plan-change execution).
    // 300 -> 303: the account edit form's plan change (2026-11-14) — GET
    // starlink-accounts/{id}/commercial-plan/options and .../preview (reads),
    // and PUT starlink-accounts/{id}/commercial-plan behind fresh 2FA;
    // AccountCommercialPlanChange::mayChange() decides (accounts update +
    // starlink-plans.manage + financial fields, unrestricted projection) after
    // AccountScopeResolver resolved the account.
    // 303 -> 302: PATCH starlink-accounts/{id}/row-color removed (2026-11-14) —
    // nobody sets a row's colour by hand any more (owner); stored colours are
    // still sent and drawn, and no other route writes one.
    // 302 -> 303: POST starlink-accounts/bulk/selection (2026-11-15) — a read:
    // which of a selection kept across searches and pages a bulk edit would
    // take now. AccountBulkEditService::selection() decides: the stored person,
    // offered a bulk edit (view, full projection), the same scope query.
    private const PRODUCTION_API_ROUTES = 304;

    /**
     * @var array<string,string>
     */
    private const CLASSIFIED = [
        // -- accounts, hierarchy and imports ---------------------------------
        //
        // The workbook's one write. Authenticated by a token ability rather
        // than a session, then scope-checked per row against the person the
        // token acts as — see ExcelAccountSyncService for why it is not on the
        // session routes.
        'accounts.api.excel-sync.rows' => self::SCOPE,

        /*
         * The workbook's route to the branches its rows name. Same Excel-sync
         * ability as the row sync above — same workbook, same token — and
         * deliberately NOT the same authority: `ReferenceDataPlanner` requires
         * the master-data create permissions on the person holding it, so
         * "may sync accounts" never becomes "may invent a classification".
         * Preview writes nothing; apply creates only what a preview listed.
         */
        'accounts.api.reference-data.preview' => self::SCOPE,
        'accounts.api.reference-data.apply' => self::SCOPE,
        'accounts.api.imports.index' => self::PERMISSION,
        'accounts.api.imports.show' => self::PERMISSION,
        'accounts.api.imports.rollback' => self::PERMISSION,
        'accounts.api.smart-imports.show' => self::PERMISSION,
        'accounts.api.smart-imports.rows' => self::PERMISSION,
        'accounts.api.smart-imports.preview' => self::PERMISSION,
        'accounts.api.smart-imports.apply' => self::PERMISSION,

        'accounts.api.starlink-accounts.index' => self::SCOPE,
        'accounts.api.starlink-accounts.show' => self::SCOPE,
        'accounts.api.starlink-accounts.filters' => self::SCOPE,
        // «سجل عمليات Starlink»: the permission, then the reader's website
        // scope decides which rows. Reads only.
        'accounts.api.starlink-operations.events' => self::SCOPE,
        'accounts.api.starlink-operations.actors' => self::SCOPE,
        // The same explicit plan-management permission is checked by the
        // controller for reads and writes; writes also require fresh 2FA.
        'accounts.api.commercial-plans.index' => self::PERMISSION,
        'accounts.api.commercial-plans.store' => self::PERMISSION,
        'accounts.api.commercial-plans.update' => self::PERMISSION,
        'accounts.api.commercial-plans.prices.store' => self::PERMISSION,
        'accounts.api.commercial-plans.transition' => self::PERMISSION,
        'accounts.api.commercial-plans.mappings.store' => self::PERMISSION,
        'accounts.api.commercial-plans.mappings.destroy' => self::PERMISSION,
        'accounts.api.provider-products.classification' => self::PERMISSION,
        // Data-block plans (2026-10-30): `starlink-plans.manage` in the
        // configuration and price services; every one behind fresh 2FA.
        'accounts.api.commercial-plans.block-rules.store' => self::PERMISSION,
        'accounts.api.commercial-plans.block-rules.destroy' => self::PERMISSION,
        'accounts.api.commercial-plans.configurations.store' => self::PERMISSION,
        'accounts.api.commercial-plans.configurations.update' => self::PERMISSION,
        'accounts.api.commercial-plans.block-prices.store' => self::PERMISSION,
        'accounts.api.commercial-plans.configuration-prices.store' => self::PERMISSION,
        /*
         * Provider billing — the finance workspace.
         *
         * PERMISSION on `provider-billing.view`, which is EXPLICIT_ONLY: no role
         * reaches these, `admin` included. Deliberately NOT scope-filtered — a
         * billing mailbox spans seventy-five accounts across many
         * classifications, so a branch-scoped view of a supplier invoice would
         * total to a number matching nothing. The correction route additionally
         * needs `provider-billing.correct` and `2fa.fresh:15`.
         */
        'accounts.api.provider-billing.index' => self::PERMISSION,
        'accounts.api.provider-billing.summary' => self::PERMISSION,
        'accounts.api.provider-billing.export' => self::PERMISSION,
        'accounts.api.provider-billing.correct' => self::PERMISSION,
        'accounts.api.provider-billing.full-correct' => self::PERMISSION,
        'accounts.api.provider-billing.invoices.store' => self::PERMISSION,
        'accounts.api.provider-billing.invoices.show' => self::PERMISSION,
        'accounts.api.provider-billing.invoices.download' => self::PERMISSION,
        'accounts.api.provider-billing.invoice-settings.show' => self::PERMISSION,
        'accounts.api.provider-billing.invoice-settings.update' => self::PERMISSION,
        // Same decision as correction, in the same service: the permission
        // says whether this person may remove a row at all, and
        // `ProviderBillingAuthorizer::entryInScopeFor()` says WHICH rows —
        // a supplier reaches only their own mailboxes and direct captures.
        'accounts.api.provider-billing.destroy' => self::PERMISSION,

        /*
         * The day's breakdown and its invoice images — `provider-billing.view`,
         * with the withdrawal on `provider-billing.correct` plus fresh 2FA.
         *
         * The download and archive routes name a ULID and a DATE; the bytes come
         * from a `disk_path` the server wrote, so no request value ever reaches
         * a filesystem path. `provider-billing.capture` is deliberately NOT
         * accepted on any of them: uploading evidence is not a licence to read
         * the estate's financial images.
         */
        'accounts.api.provider-billing.daily' => self::PERMISSION,
        // The bucket drill-down. Same key, same scope: the `billing_account` it
        // accepts narrows INSIDE `ProviderBillingViewScope` rather than
        // selecting it, so naming another supplier's mailbox returns nothing
        // rather than their rows.
        'accounts.api.provider-billing.daily.entries' => self::PERMISSION,
        // `provider-billing.settle-day` + `2fa.fresh:15`. The supplier and
        // Finance both READ the state through the day surfaces and both get
        // 403 here; hiding the button is not the control.
        'accounts.api.provider-billing.day.settle' => self::PERMISSION,
        'accounts.api.provider-billing.day.settle.revert' => self::PERMISSION,
        // `provider-billing.evidence.manage`, which is PER_USER_GRANTABLE and
        // carried by the `finance` role — deliberately NOT `.correct`, because
        // filing a day's screenshot is routine and superseding a committed
        // amount is not.
        'accounts.api.provider-billing.evidence.store' => self::PERMISSION,
        'accounts.api.provider-billing.evidence.index' => self::PERMISSION,
        'accounts.api.provider-billing.evidence.download' => self::PERMISSION,
        'accounts.api.provider-billing.evidence.archive' => self::PERMISSION,
        'accounts.api.provider-billing.evidence.withdraw' => self::PERMISSION,

        'accounts.api.starlink-accounts.export' => self::SCOPE,
        'accounts.api.starlink-accounts.store' => self::PERMISSION,
        'accounts.api.starlink-accounts.update' => self::PERMISSION,
        'accounts.api.starlink-accounts.destroy' => self::PERMISSION,
        'accounts.api.starlink-accounts.availability' => self::PERMISSION,
        'accounts.api.starlink-accounts.notes' => self::PERMISSION,
        'accounts.api.starlink-accounts.commercial-plan.options' => self::PERMISSION,
        'accounts.api.starlink-accounts.commercial-plan.preview' => self::PERMISSION,
        'accounts.api.starlink-accounts.commercial-plan.update' => self::PERMISSION,
        'accounts.api.starlink-accounts.bulk.preview' => self::PERMISSION,
        'accounts.api.starlink-accounts.bulk.selection' => self::PERMISSION,
        'accounts.api.starlink-accounts.bulk.apply' => self::PERMISSION,
        'accounts.api.starlink-accounts.service-status' => self::PERMISSION,

        'accounts.api.master-data.admin.index' => self::PERMISSION,
        'accounts.api.master-data.admin.show' => self::PERMISSION,
        'accounts.api.master-data.admin.store' => self::PERMISSION,
        'accounts.api.master-data.admin.update' => self::PERMISSION,
        'accounts.api.master-data.admin.status' => self::PERMISSION,
        'accounts.api.master-data.admin.users' => self::PERMISSION,
        // A person's account scope. The controller checks
        // `starlink-accounts.scope-grants.manage` on every route, reads
        // included, and ScopeGrantService checks it again under row locks.
        'accounts.api.access.scope.show' => self::PERMISSION,
        'accounts.api.access.scope.options' => self::PERMISSION,
        'accounts.api.access.scope.mode' => self::PERMISSION,
        'accounts.api.access.scope.grants.store' => self::PERMISSION,
        'accounts.api.access.scope.grants.destroy' => self::PERMISSION,
        'accounts.api.master-data.admin.users.assign' => self::PERMISSION,
        'accounts.api.master-data.admin.users.revoke' => self::PERMISSION,
        // Which Places an Entity may route to. The decision is inside
        // EntityPlaceAssignmentService: place administration, plus — for a
        // scoped manager — its own classification, resolved from its own
        // assignment and never from the request.
        // The queue of accounts waiting for their provider details. The
        // decision is in ActivationDataEntryService, which the Telegram handler
        // asks the same question of — one permission, two surfaces.
        'accounts.api.activation-data-entry.index' => self::PERMISSION,
        // «مكتمل». Same service, same permission, re-read under a row lock; the
        // fresh-2FA middleware on the route is about the session's age and
        // decides nothing about who may close an item.
        'accounts.api.activation-data-entry.complete' => self::PERMISSION,
        'accounts.api.entities.places.link' => self::PERMISSION,
        'accounts.api.entities.places.unlink' => self::PERMISSION,
        'accounts.api.classifications.intake-group' => self::PERMISSION,
        'accounts.api.classifications.intake-options' => self::PERMISSION,
        'accounts.api.classifications.operators.attach' => self::PERMISSION,
        'accounts.api.classifications.operators.detach' => self::PERMISSION,
        'accounts.api.classifications.senders.attach' => self::PERMISSION,
        'accounts.api.classifications.senders.detach' => self::PERMISSION,
        'accounts.api.classifications.supervisors.add' => self::PERMISSION,
        'accounts.api.classifications.supervisors.update' => self::PERMISSION,
        'accounts.api.classifications.supervisors.disable' => self::PERMISSION,
        'accounts.api.classifications.supervisors.reactivate' => self::PERMISSION,
        'accounts.api.legacy-intake-party.target' => self::PERMISSION,

        'accounts.api.master-data.classifications.options' => self::SCOPE,
        'accounts.api.master-data.entities.options' => self::SCOPE,
        'accounts.api.master-data.distribution-places.options' => self::SCOPE,
        'accounts.api.master-data.classifications.store' => self::PERMISSION,
        'accounts.api.master-data.entities.store' => self::PERMISSION,
        'accounts.api.master-data.distribution-places.store' => self::PERMISSION,
        'accounts.api.master-data.pending' => self::PERMISSION,
        'accounts.api.master-data.pending.resolve' => self::PERMISSION,

        // -- intake ----------------------------------------------------------
        'platform.api.intake.senders.index' => self::PERMISSION,
        'platform.api.intake.senders.show' => self::PERMISSION,
        'platform.api.intake.senders.hierarchy' => self::PERMISSION,
        'platform.api.intake.senders.invite' => self::PERMISSION,
        // Adding somebody who already has an account. Same authority as the
        // invitation — it grants the same access without minting a credential —
        // and the eligible-user list is the read behind its selector. Both need
        // `senders.manage` AND `senders.entities.manage`, because both choose
        // the branches the person lands in.
        'platform.api.intake.senders.from-user' => self::PERMISSION,
        'platform.api.intake.senders.eligible-users' => self::PERMISSION,
        'platform.api.intake.senders.invites.resend' => self::PERMISSION,
        'platform.api.intake.senders.entity' => self::PERMISSION,
        // The additive pair. Same permission as the replacing route above —
        // `senders.entities.manage` — because adding a branch is the same
        // authority as swapping one, and gating the safe operation harder than
        // the destructive one would be backwards.
        'platform.api.intake.senders.entities.add' => self::PERMISSION,
        'platform.api.intake.senders.entities.remove' => self::PERMISSION,
        'platform.api.intake.senders.entities.sync' => self::PERMISSION,
        'platform.api.intake.senders.deletion-impact' => self::PERMISSION,
        'platform.api.intake.senders.destroy' => self::PERMISSION,
        'platform.api.intake.senders.link-user' => self::PERMISSION,
        'platform.api.intake.senders.active' => self::PERMISSION,
        // `senders.telegram.manage` AND `senders.manage`: each identity type
        // has its own chat key, and none works without the type's record key.
        'platform.api.intake.senders.telegram.link' => self::PERMISSION,
        'platform.api.intake.senders.telegram.unlink' => self::PERMISSION,

        // Operators and Classification Supervisors, out of the admin group
        // and decided by IntakeIdentityManagementAuthorizer on named keys: the
        // record, where it acts, and its Telegram chat are separate
        // permissions, and a compound act (create an Operator — which binds
        // their chat; invite a Supervisor — which names their Classification)
        // needs every one it uses. `/admin` in the path is not the decision.
        'platform.api.admin.intake.operators.index' => self::PERMISSION,
        'platform.api.admin.intake.operators.eligible-users' => self::PERMISSION,
        'platform.api.admin.intake.operators.store' => self::PERMISSION,
        'platform.api.admin.intake.operators.update' => self::PERMISSION,
        'platform.api.admin.intake.operators.destroy' => self::PERMISSION,
        'platform.api.admin.intake.operators.classifications.sync' => self::PERMISSION,
        'platform.api.admin.intake.supervisor-identities.index' => self::PERMISSION,
        'platform.api.admin.intake.supervisor-identities.deletion-impact' => self::PERMISSION,
        'platform.api.admin.intake.supervisor-identities.invite' => self::PERMISSION,
        'platform.api.admin.intake.supervisor-identities.link-user' => self::PERMISSION,
        'platform.api.admin.intake.supervisor-identities.invites.resend' => self::PERMISSION,
        'platform.api.admin.intake.supervisor-identities.telegram.link' => self::PERMISSION,
        'platform.api.admin.intake.supervisor-identities.telegram.unlink' => self::PERMISSION,
        'platform.api.admin.intake.supervisor-identities.classification' => self::PERMISSION,
        'platform.api.admin.intake.supervisor-identities.active' => self::PERMISSION,
        'platform.api.admin.intake.supervisor-identities.destroy' => self::PERMISSION,

        // Everything below derives the actor's entity or classification
        // server-side. There is no hierarchy parameter to forge.
        'platform.api.intake.commercial-plans' => self::IDENTITY,
        'platform.api.intake.my-entities' => self::IDENTITY,
        'platform.api.intake.my-entity' => self::IDENTITY,
        'platform.api.intake.my-requests.store' => self::IDENTITY,
        'platform.api.intake.my-requests.activation-package' => self::IDENTITY,
        'platform.api.intake.my-identity' => self::OWN,
        'platform.api.intake.approvals.index' => self::IDENTITY,
        'platform.api.intake.approvals.show' => self::IDENTITY,
        'platform.api.intake.approvals.approve' => self::IDENTITY,
        'platform.api.intake.approvals.reject' => self::IDENTITY,
        'platform.api.requests.index' => self::IDENTITY,
        'platform.api.requests.approve' => self::IDENTITY,
        'platform.api.requests.reject' => self::IDENTITY,
        'platform.api.requests.assigned.update' => self::IDENTITY,
        // «📌 حجز الطلب» (2026-10-22): the active Operator record behind the
        // session, then RequestClaimService under the row lock — the
        // Classification read live, first claimant wins.
        'platform.api.requests.claim' => self::IDENTITY,
        'platform.api.requests.supplier-handoff.store' => self::IDENTITY,
        'platform.api.requests.supplier-handoff.withdraw' => self::IDENTITY,
        'platform.api.requests.supplier-tasks.index' => self::IDENTITY,
        'platform.api.requests.supplier-tasks.store' => self::IDENTITY,
        'platform.api.requests.supplier-tasks.withdraw' => self::IDENTITY,
        'platform.api.requests.activations.complete' => self::IDENTITY,
        'platform.api.requests.activations.fail' => self::IDENTITY,

        // -- your own account ------------------------------------------------
        'platform.api.me' => self::OWN,
        'platform.api.logout' => self::OWN,
        'platform.api.workspace' => self::OWN,
        // Every section is bounded by the authority behind its own page —
        // AccountScopeResolver, the Request Center's views, Billing's permission,
        // the ledger's view scope; an unauthorised section is absent.
        'platform.api.dashboard.analytics' => self::SCOPE,
        // The operations section's rows, and the files built from what the
        // dashboard already shows: the same resolvers, the same boundaries.
        'platform.api.dashboard.operations' => self::SCOPE,
        'platform.api.dashboard.operations.export' => self::SCOPE,
        'platform.api.dashboard.export' => self::SCOPE,
        'platform.api.profile.security' => self::OWN,
        'platform.api.profile.update' => self::OWN,
        'platform.api.profile.password.change' => self::OWN,
        'platform.api.2fa.challenge' => self::OWN,
        'platform.api.2fa.setup.start' => self::OWN,
        'platform.api.2fa.setup.confirm' => self::OWN,
        'platform.api.2fa.disable' => self::OWN,
        'platform.api.2fa.recovery.regenerate' => self::OWN,

        // -- read-only platform catalogues -----------------------------------
        'platform.api.modules' => self::SESSION,
        'platform.api.extensions.index' => self::SESSION,
        'platform.api.extensions.download' => self::SESSION,
        'platform.api.help-links.index' => self::SESSION,

        // -- ExcelLab --------------------------------------------------------
        // Nothing. The module is unmounted in production, so none of its routes
        // exists and none can be classified here.
        //
        // Its two upload endpoints were the last open item in this audit — any
        // authenticated user, a sender included, could create a job — and the
        // owner's answer was to switch the module off rather than invent a
        // permission for something nobody is running. That is a deferral, and
        // the deferral is now enforced: re-mounting the module brings back eleven
        // unclassified routes and this test fails until somebody decides who may
        // call them.

        // -- the unified extension's operations bridge -----------------------
        //
        // Bearer-token routes, and the ability alone is deliberately NOT the
        // decision. Each one puts the person through
        // `starlink-operations.use` and the target account through
        // `AccountScopeResolver` — see OperationsAuthorizer — so the
        // classification is SCOPE rather than the token gate that admits them.
        //
        // `capabilities` is the exception and is classified OWN: it reports
        // facts about the caller's own token and their own eligibility, reaches
        // no account, and is gated on the CODE ability on purpose so a legacy
        // token can find out that it needs to re-pair.
        /*
         * Provider billing — the supplier's capture bridge.
         *
         * PERMISSION rather than SCOPE, and the difference is the point.
         * `AccountScopeResolver` is not consulted here: the caller is the
         * external supplier, holds no hierarchy grant, and would resolve to zero
         * rows under it. Their boundary is `provider-billing.capture` plus a
         * `provider_billing_capturers` row naming the billing mailbox, and the
         * ACC they send is resolved server-side by exact match without ever
         * disclosing whether it exists.
         */
        /*
         * The day rather than the account. Same three gates as the capture
         * routes, plus one more on the upload: the evidence DATE must belong to
         * the billing family of the mailbox the caller resolved, so a day-18
         * supplier cannot open an evidence set on day 6's date.
         *
         * The billing day an upload is filed under comes from that resolved
         * mailbox key and is refused if a client sends it.
         */
        'starlink.api.provider-billing.daily-summary' => self::PERMISSION,
        'starlink.api.provider-billing.evidence.upload' => self::PERMISSION,

        /*
         * The Needs Review queue and the cycle-resolution path.
         *
         * Same third ability on the route. Beyond it: `index` and
         * `cycleProposal` resolve the caller's own `ProviderBillingViewScope`
         * and answer nothing outside it; `cycleCorrection` additionally
         * requires `provider-billing.correct` on the PERSON, checked at the
         * write. The entry lookup is `entryInScopeFor()`, so unknown,
         * not-yours and already-deleted share one 404.
         */
        'starlink.api.provider-billing.review' => self::PERMISSION,
        'starlink.api.provider-billing.cycle-proposal' => self::PERMISSION,
        'starlink.api.provider-billing.cycle-correction' => self::PERMISSION,
        'starlink.api.provider-billing.context' => self::PERMISSION,
        'starlink.api.provider-billing.capture' => self::PERMISSION,

        // The Extension rule: `starlink-operations.use` decides, for every
        // account — no AccountScopeResolver on these five (OperationsAuthorizer).
        'starlink.api.billing.reserve' => self::PERMISSION,
        'starlink.api.billing.verify' => self::PERMISSION,
        'starlink.api.billing.commit' => self::PERMISSION,
        'starlink.api.billing.release' => self::PERMISSION,
        'starlink.api.operations.report' => self::PERMISSION,
        'starlink.api.operations.provider-sync' => self::PERMISSION,
        'starlink.api.operations.events' => self::PERMISSION,
        'starlink.api.operations.account-context' => self::PERMISSION,
        'starlink.api.operations.plan-change.claim' => self::PERMISSION,
        'starlink.api.operations.plan-change.report' => self::OWN,
        'starlink.api.operations.capabilities' => self::OWN,
        // Existing extension read flow sends only a provider catalog snapshot;
        // the controller checks the existing operations permission and adds no
        // provider-write ability.
        'starlink.api.operations.provider-products.catalog-capture' => self::PERMISSION,
        // Hermes agent intake reads (Phase 1): the token ability is the device
        // gate, then the operator identity behind the token scopes the rows —
        // its own/claimable work, org-wide for the automated operator. Reads.
        'starlink.api.intake.requests.index' => self::OWN,
        'starlink.api.intake.requests.show' => self::OWN,
        // Hermes agent intake WRITE (Phase 2): a separate operate ability is the
        // device gate, then the lifecycle service decides under the row lock on
        // the operator identity behind the token — exactly as the web siblings
        // (platform.api.requests.claim / .supplier-handoff.store), hence IDENTITY.
        'starlink.api.intake.requests.claim' => self::IDENTITY,
        'starlink.api.intake.requests.supplier-handoff' => self::IDENTITY,
        'starlink.api.intake.requests.supplier-handoff.withdraw' => self::IDENTITY,
        'starlink.api.intake.requests.convert' => self::IDENTITY,
        'starlink.api.intake.requests.complete' => self::IDENTITY,

        // -- deliberately unauthenticated ------------------------------------
        'platform.api.login' => self::OPEN,
        'platform.api.invite.show' => self::OPEN,
        'platform.api.invite.accept' => self::OPEN,
        'platform.api.pairing.exchange' => self::OPEN,
        'starlink.api.telegram.webhook' => self::OPEN,
        'starlink.api.latest-code' => self::OPEN,
        'starlink.api.fetch-reset-link' => self::OPEN,
        'starlink-intake.api.telegram.webhook' => self::OPEN,
        'telegram-account-lookup.api.webhook' => self::OPEN,
        'legacy.starlink.telegram.webhook' => self::OPEN,
        'legacy.starlink.latest-code' => self::OPEN,
    ];

    /**
     * Writes for which being logged in is the entire decision.
     *
     * Empty, and it should stay that way. `POST /pairing` is what a populated
     * version of this list looks like: a state-changing route that any
     * authenticated user could reach, which read as fine because every other
     * check around it passed. Adding an entry here is a decision a reviewer
     * gets to see and argue with.
     *
     * @var list<string>
     */
    private const SESSION_WRITES_ALLOWED = [];

    public function test_every_api_route_declares_where_its_authorization_comes_from(): void
    {
        $unclassified = [];

        foreach ($this->apiRoutes() as $route) {
            if ($this->carriesAuthorizationMiddleware($route)) {
                continue;
            }
            $name = $route->getName();
            if ($name === null || ! array_key_exists($name, self::CLASSIFIED)) {
                $unclassified[] = sprintf(
                    '%s %s (%s)',
                    implode('|', array_diff($route->methods(), ['HEAD'])),
                    $route->uri(),
                    $name ?? 'unnamed',
                );
            }
        }

        $this->assertSame([], $unclassified, sprintf(
            "%d route(s) carry no authorization middleware and are not classified.\n"
            ."Add each to RouteAuthorizationClassificationTest::CLASSIFIED, and to\n"
            ."docs/security/ROUTE_AUTHORIZATION_AUDIT.md, saying where the decision is made.\n"
            ."`review` is an acceptable answer; absent is not.\n\n  %s",
            count($unclassified),
            implode("\n  ", $unclassified),
        ));
    }

    public function test_no_state_changing_route_rests_on_the_session_alone(): void
    {
        // The exact shape of the paired-devices defect: a write reachable by any
        // authenticated user, with nothing else deciding.
        $offenders = [];

        foreach ($this->apiRoutes() as $route) {
            $name = $route->getName();
            if ($name === null || ($this->classificationOf($name) !== self::SESSION)) {
                continue;
            }
            if (in_array($name, self::SESSION_WRITES_ALLOWED, true)) {
                continue;
            }
            $writes = array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']);
            if ($writes !== []) {
                $offenders[] = $name.' ['.implode('|', $writes).' '.$route->uri().']';
            }
        }

        $this->assertSame([], $offenders,
            "A state-changing route is classified `session`, meaning any authenticated\n"
            ."user may call it and nothing else decides. That is what `POST /pairing`\n"
            ."was. Give it a real authorization decision, or add it to\n"
            ."SESSION_WRITES_ALLOWED with a reason a reviewer can weigh:\n  "
            .implode("\n  ", $offenders),
        );
    }

    public function test_the_classification_list_has_no_stale_entries(): void
    {
        // A registry that keeps entries for deleted routes stops describing the
        // application and starts describing its history, and the first test
        // above would then pass on a stale map.
        $live = [];
        foreach ($this->apiRoutes() as $route) {
            if ($route->getName() !== null) {
                $live[$route->getName()] = true;
            }
        }

        $stale = array_values(array_diff(array_keys(self::CLASSIFIED), array_keys($live)));

        $this->assertSame([], $stale,
            'These classified routes no longer exist and should be removed: '.implode(', ', $stale));
    }

    /**
     * The production API surface, pinned.
     *
     * A count rather than a floor. Every other assertion here reacts to a route
     * appearing or disappearing, but only after somebody has already changed the
     * classification list to match — this one fires first, on the change itself,
     * and makes growing or shrinking the API a deliberate edit rather than a
     * side effect somebody notices later.
     *
     * It also guards the guard: every assertion above passes vacuously against an
     * empty route table, which is exactly the failure mode this exercise exists
     * to stop.
     *
     * Update it when the surface genuinely changes, in the same commit, and say
     * why in the message.
     */
    public function test_the_production_api_surface_is_the_expected_size(): void
    {
        $this->assertCount(
            self::PRODUCTION_API_ROUTES,
            $this->apiRoutes(),
            'the API surface changed size. If that was intended, update '
            .'PRODUCTION_API_ROUTES in the same commit and say why.',
        );
    }

    /** @return list<RoutingRoute> */
    private function apiRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            static fn (RoutingRoute $r): bool => str_starts_with($r->uri(), 'api/'),
        ));
    }

    private function carriesAuthorizationMiddleware(RoutingRoute $route): bool
    {
        $middleware = implode(' ', app(Router::class)->gatherRouteMiddleware($route));

        // A route stating its decision in the route table needs no entry here —
        // the declaration is the middleware.
        return str_contains($middleware, 'EnsureAdmin')
            || str_contains($middleware, 'EnsurePermission');
    }

    private function classificationOf(string $name): ?string
    {
        return self::CLASSIFIED[$name] ?? null;
    }
}
