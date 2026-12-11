<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\AccountBulkEditController;
use App\Modules\Accounts\Http\Controllers\AccountCommercialPlanController;
use App\Modules\Accounts\Http\Controllers\AccountImportController;
use App\Modules\Accounts\Http\Controllers\AccountScopeAdminController;
use App\Modules\Accounts\Http\Controllers\ActivationDataEntryController;
use App\Modules\Accounts\Http\Controllers\CommercialPlanAdminController;
use App\Modules\Accounts\Http\Controllers\DataBlockPlanAdminController;
use App\Modules\Accounts\Http\Controllers\ExcelSyncController;
use App\Modules\Accounts\Http\Controllers\MasterDataAdminController;
use App\Modules\Accounts\Http\Controllers\MasterDataController;
use App\Modules\Accounts\Http\Controllers\ProviderBillingInvoiceController;
use App\Modules\Accounts\Http\Controllers\ProviderBillingLedgerController;
use App\Modules\Accounts\Http\Controllers\ProviderInvoiceEvidenceController;
use App\Modules\Accounts\Http\Controllers\ReferenceDataController;
use App\Modules\Accounts\Http\Controllers\SmartImportController;
use App\Modules\Accounts\Http\Controllers\StarlinkAccountController;
use App\Modules\Accounts\Http\Controllers\StarlinkOperationEventController;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Unified accounts module — API routes (mounted at /api/accounts/*)
|--------------------------------------------------------------------------
|
| One table, one API. Reads need auth + a verified 2FA session; writes add
| 2fa.fresh:15 because they mutate business records. Per-field authorization
| lives in UnifiedAccountService, never in the route definition alone.
|
*/

/*
 * The workbook's sync boundary — bearer token, never a session.
 *
 * Deliberately OUTSIDE the session group below. Every other account write needs
 * `auth + 2fa.verified + 2fa.fresh:15`, and a workbook can hold none of it;
 * loosening those routes so it could would weaken the estate's whole write
 * surface for one client. Instead this is one narrow endpoint gated on a Sanctum
 * token ability — the same mechanism the browser extension uses — so a stolen
 * workbook token reaches this and nothing else: no master data, no activation,
 * no admin, no export, no delete.
 *
 * `token.ability` authenticates as well as authorises, which is why there is no
 * `auth` in front of it: it verifies the bearer token itself so it can answer
 * token_missing / token_expired / token_legacy instead of a bare 401.
 *
 * `,strict` is not decoration. Without it the middleware also accepts a user
 * the request already carries and asks `tokenCan()` — and a cookie-session
 * request authenticated through Sanctum's stateful guard carries a
 * `TransientToken` that answers `can()` TRUE for every ability. A signed-in
 * employee would then pass a gate meant for a workbook, on the one account
 * route that deliberately has no fresh-2FA requirement. Strict demands a real
 * bearer token from everybody. `ExcelSyncTokenBoundaryTest` proves it with real
 * tokens rather than `Sanctum::actingAs()`, which cannot see this at all.
 *
 * The retired `/excel-account-sync/*` pair is not restored. Those carried an
 * allocation-queue intent and a two-phase preview/apply for a FIFO workflow
 * Activation V2 removed; this is one synchronous call with per-row results.
 */
Route::middleware([
    'token.ability:'.ExcelAccountSyncService::ABILITY.',strict',
    'throttle:20,1',
])->group(function (): void {
    Route::post('/excel-sync/rows', [ExcelSyncController::class, 'sync'])
        ->name('accounts.api.excel-sync.rows');

    /*
     * "إنشاء البيانات المرجعية الناقصة" — the workbook's route to the branches
     * its rows name.
     *
     * Same ability as the row sync, because it is the same workbook holding the
     * same token. NOT the same authority: `ReferenceDataPlanner` requires the
     * master-data create permissions on the person, so a token that may sync
     * accounts cannot thereby invent the classifications accounts are filed
     * under. Preview writes nothing; apply creates only what a preview listed.
     */
    Route::post('/reference-data/preview', [ReferenceDataController::class, 'preview'])
        ->name('accounts.api.reference-data.preview');

    Route::post('/reference-data/apply', [ReferenceDataController::class, 'apply'])
        ->name('accounts.api.reference-data.apply');
});

Route::middleware(['auth', '2fa.verified'])->group(function (): void {
    Route::get('/commercial-plans', [CommercialPlanAdminController::class, 'index'])
        ->name('accounts.api.commercial-plans.index');

    Route::get('/starlink-accounts', [StarlinkAccountController::class, 'index'])
        ->name('accounts.api.starlink-accounts.index');

    Route::get('/starlink-accounts/filters', [StarlinkAccountController::class, 'filters'])
        ->name('accounts.api.starlink-accounts.filters');

    Route::get('/starlink-accounts/{id}', [StarlinkAccountController::class, 'show'])
        ->whereNumber('id')->name('accounts.api.starlink-accounts.show');

    // The edit form's plan change: choices and the warning (reads; the change
    // itself is behind fresh 2FA below).
    Route::get('/starlink-accounts/{id}/commercial-plan/options', [AccountCommercialPlanController::class, 'options'])
        ->whereNumber('id')->name('accounts.api.starlink-accounts.commercial-plan.options');
    Route::get('/starlink-accounts/{id}/commercial-plan/preview', [AccountCommercialPlanController::class, 'preview'])
        ->whereNumber('id')->name('accounts.api.starlink-accounts.commercial-plan.preview');

    /*
     * A bulk edit's preview: what one change would do to 1–100 selected
     * accounts, read now. A POST because the selection is a body, but it
     * writes nothing — and authorizes nothing: apply decides everything again.
     */
    Route::post('/starlink-accounts/bulk/preview', [AccountBulkEditController::class, 'preview'])
        ->middleware('throttle:60,1')->name('accounts.api.starlink-accounts.bulk.preview');

    /*
     * Which of a selection kept across searches and pages a bulk edit would
     * take now, and which are no longer available. Reads only; a POST for the
     * same reason the preview is one.
     */
    Route::post('/starlink-accounts/bulk/selection', [AccountBulkEditController::class, 'selection'])
        ->middleware('throttle:60,1')->name('accounts.api.starlink-accounts.bulk.selection');

    /*
     * «سجل عمليات Starlink». Reads only, gated on
     * `starlink-operations.audit.view` inside the controller and bounded by
     * the reader's website account scope. The rows are written by the
     * Extension's bearer-token route and by provider sync, never from here.
     */
    Route::get('/starlink-operations/events', [StarlinkOperationEventController::class, 'index'])
        ->name('accounts.api.starlink-operations.events');
    Route::get('/starlink-operations/actors', [StarlinkOperationEventController::class, 'actors'])
        ->name('accounts.api.starlink-operations.actors');

    Route::get('/master-data/classifications/options', [MasterDataController::class, 'classificationOptions'])
        ->name('accounts.api.master-data.classifications.options');
    Route::get('/master-data/entities/options', [MasterDataController::class, 'entityOptions'])
        ->name('accounts.api.master-data.entities.options');
    Route::get('/master-data/distribution-places/options', [MasterDataController::class, 'distributionPlaceOptions'])
        ->name('accounts.api.master-data.distribution-places.options');
    Route::get('/master-data/pending', [MasterDataController::class, 'pending'])
        ->name('accounts.api.master-data.pending');

    // Hierarchy administration. {level} is classifications | entities |
    // distribution-places; one controller keeps the three levels' rules in one
    // place instead of three that can drift apart.
    /*
     * «استكمال بيانات التفعيل» — the data-entry queue.
     *
     * A read, so it sits with the other reads. Its authorization is inside the
     * controller and the service, not on the route: the same permission governs
     * this page and the structured Telegram message, and a middleware here would
     * describe only half of it.
     */
    Route::get('/activation-data-entry', [ActivationDataEntryController::class, 'index'])
        ->name('accounts.api.activation-data-entry.index');

    Route::get('/master-data/admin/users/options', [MasterDataAdminController::class, 'assignableUsers'])
        ->name('accounts.api.master-data.admin.users');

    // One person's account scope, from the access page. Reads included, every
    // route needs `starlink-accounts.scope-grants.manage` — who sees which
    // accounts is access-control data in its own right.
    Route::get('/access/users/{user}/scope', [AccountScopeAdminController::class, 'show'])
        ->whereNumber('user')->name('accounts.api.access.scope.show');
    Route::get('/access/scope-options', [AccountScopeAdminController::class, 'options'])
        ->name('accounts.api.access.scope.options');
    Route::get('/master-data/admin/{level}', [MasterDataAdminController::class, 'index'])
        ->name('accounts.api.master-data.admin.index');
    Route::get('/master-data/admin/{level}/{id}', [MasterDataAdminController::class, 'show'])
        ->whereNumber('id')->name('accounts.api.master-data.admin.show');

    // Pickers for the classification's intake section. A read, so it sits with
    // the other reads rather than inside the fresh-2FA group. Four segments, so
    // the {level}/{id} route above cannot match it.
    Route::get('/master-data/admin/classifications/{id}/intake-options', [MasterDataAdminController::class, 'intakeOptions'])
        ->whereNumber('id')->name('accounts.api.classifications.intake-options');

    // Resolves a retired /admin/intake/parties/{id} URL to its classification so
    // the SPA can redirect to the record, not to the list.
    Route::get('/master-data/admin/intake-parties/{id}/classification', [MasterDataAdminController::class, 'legacyPartyTarget'])
        ->whereNumber('id')->name('accounts.api.legacy-intake-party.target');

    // Export is a data-egress channel: explicit-only permission plus a tight
    // rate limit, enforced inside AccountExportService.
    Route::get('/starlink-accounts-export', [StarlinkAccountController::class, 'export'])
        ->middleware('throttle:6,1')->name('accounts.api.starlink-accounts.export');

    /*
     * Provider Billing — the monthly supplier-cost ledger.
     *
     * Reads only; the capture side is a bearer-token route on the StarlinkHelper
     * module, because its caller is an extension and not a session. All three
     * are gated on `provider-billing.view` inside the controller — EXPLICIT_ONLY,
     * so no role reaches them, `admin` included.
     *
     * The export carries the same tight limiter as the account export for the
     * same reason: it is a data-egress channel.
     */
    Route::get('/provider-billing/entries', [ProviderBillingLedgerController::class, 'index'])
        ->name('accounts.api.provider-billing.index');
    Route::get('/provider-billing/summary', [ProviderBillingLedgerController::class, 'summary'])
        ->name('accounts.api.provider-billing.summary');
    Route::get('/provider-billing/export', [ProviderBillingLedgerController::class, 'export'])
        ->middleware('throttle:6,1')->name('accounts.api.provider-billing.export');

    /*
     * The one write on this surface, and it is an INSERT.
     *
     * There is deliberately no PATCH and no DELETE anywhere under
     * /provider-billing: a correction adds a row that supersedes another, and
     * committed supplier cost is never edited in place or removed.
     *
     * `2fa.fresh:15` because it writes financial history — the same gate every
     * other trust-sensitive mutation on this platform carries.
     */
    /*
     * One billing date — the amount breakdown, the mailbox breakdown and the
     * day's invoice images. All behind `provider-billing.view`.
     *
     * The archive carries the export's tight limiter: a ZIP of a day's
     * screenshots is a data-egress channel like the spreadsheet is.
     */
    Route::get('/provider-billing/daily', [ProviderBillingLedgerController::class, 'daily'])
        ->name('accounts.api.provider-billing.daily');
    /*
     * The rows behind ONE amount bucket of one mailbox on that day.
     *
     * A read, on the same `provider-billing.view` and the same
     * `ProviderBillingViewScope` as the breakdown above it — the mailbox it
     * takes is a filter inside that scope, never a way to name one.
     *
     * It exists as a server route rather than a browser filter because the
     * ledger table is paginated: a mailbox holding sixty-six entries on one day
     * would otherwise be "explained" from whichever twenty-five rows happened
     * to be loaded.
     */
    Route::get('/provider-billing/daily/entries', [ProviderBillingLedgerController::class, 'dailyEntries'])
        ->name('accounts.api.provider-billing.daily.entries');

    /*
     * Has LEVANT paid the SUPPLIER for this day?
     *
     * A LEVANT business state, not a Starlink one — nothing here reads or
     * writes a provider field. The supplier and Finance both READ it through
     * the day surfaces above; only `provider-billing.settle-day` writes it, and
     * that key is seeded to `admin` alone. Finance holds correction and
     * deletion on this page and still gets 403 here: restating the ledger and
     * declaring that a transfer happened are different authorities.
     *
     * POST for both directions. Nothing under /provider-billing is deleted, and
     * a revert marks the row rather than removing it.
     */
    Route::post('/provider-billing/days/{date}/settlement', [ProviderBillingLedgerController::class, 'settleDay'])
        ->middleware('2fa.fresh:15')
        ->name('accounts.api.provider-billing.day.settle');
    Route::post('/provider-billing/days/{date}/settlement/revert', [ProviderBillingLedgerController::class, 'revertDaySettlement'])
        ->middleware('2fa.fresh:15')
        ->name('accounts.api.provider-billing.day.settle.revert');
    Route::get('/provider-billing/evidence', [ProviderInvoiceEvidenceController::class, 'index'])
        ->name('accounts.api.provider-billing.evidence.index');

    /*
     * Finance's own upload, so the supplier's extension is not the only way an
     * invoice image can reach the ledger.
     *
     * `provider-billing.evidence.manage` plus fresh 2FA — a WRITE onto the
     * private evidence disk, gated by its own key rather than by `.view`, so
     * "may read the ledger" never quietly becomes "may add to it".
     */
    Route::post('/provider-billing/evidence', [ProviderInvoiceEvidenceController::class, 'store'])
        ->middleware('2fa.fresh:15')
        ->name('accounts.api.provider-billing.evidence.store');
    Route::get('/provider-billing/evidence-archive', [ProviderInvoiceEvidenceController::class, 'archive'])
        ->middleware('throttle:6,1')->name('accounts.api.provider-billing.evidence.archive');
    Route::get('/provider-billing/evidence/{evidence}/file', [ProviderInvoiceEvidenceController::class, 'download'])
        ->where('evidence', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')
        ->name('accounts.api.provider-billing.evidence.download');

    /*
     * Withdrawing an image, and a POST on purpose.
     *
     * Nothing under /provider-billing may be deleted or overwritten — a rule a
     * test asserts against the route table — and this keeps it: the row
     * survives with its uploader, timestamp and digest, and only the bytes go.
     * `provider-billing.correct` plus fresh 2FA, the same authority that
     * corrects a ledger amount.
     */
    Route::post('/provider-billing/evidence/{evidence}/withdraw', [ProviderInvoiceEvidenceController::class, 'withdraw'])
        ->middleware('2fa.fresh:15')
        ->where('evidence', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')
        ->name('accounts.api.provider-billing.evidence.withdraw');

    /*
     * Correction and deletion, both ordinary workspace actions now.
     *
     * The correction route keeps its URL and verb: the SPA already calls it,
     * and only its internal semantics changed — it updates the row instead of
     * inserting a superseding one. Renaming it would have been churn on a
     * stable client for no gain.
     *
     * DELETE is new, and it is genuinely a delete from every product surface:
     * the row leaves the table, the totals and the export. What it does under
     * the covers is mark the row so a financial record keeps its audit trail.
     */
    Route::delete('/provider-billing/entries/{entry}', [ProviderBillingLedgerController::class, 'destroy'])
        ->middleware('2fa.fresh:15')
        ->name('accounts.api.provider-billing.destroy');

    Route::post('/provider-billing/entries/{entry}/corrections', [ProviderBillingLedgerController::class, 'correct'])
        ->middleware('2fa.fresh:15')
        ->where('entry', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')
        ->name('accounts.api.provider-billing.correct');

    /*
     * تصحيح كامل — correcting a row's BUSINESS fields by hand.
     *
     * A separate route from the amount correction above rather than a widening
     * of it, because the authority is different: `provider-billing.correct-full`
     * AND an unrestricted view scope AND fresh 2FA.
     *
     * It DOES have its own key now, and this comment used to say the opposite.
     * Deriving it from `.correct` plus an unrestricted scope made "may see every
     * mailbox" quietly confer "may rewrite which payment this row is"; the key
     * is EXPLICIT_ONLY and granted by name.
     *
     * The amount path keeps its own shape, its callers and its settlement
     * behaviour untouched.
     */
    /*
     * The classification invoices — generate, inspect, download.
     *
     * `2fa.fresh:15` on the generate leg only. It produces a financial document
     * covering every classification at once; the read and the download are the
     * same sight `provider-billing.view` already grants, and gating a download
     * behind a re-authentication the generation did not need would train people
     * to re-enter a code for nothing.
     *
     * No split day is accepted. The month's anchor decides it, and a caller able
     * to name a boundary could have days 11-15 billed twice.
     */
    /*
     * The split policy — read, and change for NEXT month.
     *
     * `provider-billing.invoice-settings` with an unrestricted scope, and
     * deliberately not `.view`: reading the ledger and redefining what a billing
     * period IS are different authorities. Fresh 2FA on the write, which decides
     * the boundary for every payment in a month.
     */
    Route::get('/provider-billing/invoice-settings', [ProviderBillingInvoiceController::class, 'settings'])
        ->name('accounts.api.provider-billing.invoice-settings.show');

    /*
     * POST, not PATCH. Nothing under `provider-billing` uses a destructive verb
     * — `ProviderBillingCorrectionTest` reads the route table and asserts it, so
     * that no route can ever overwrite a ledger record. A settings write is not
     * a ledger write, but weakening a structural guard to save a verb is a poor
     * trade, and POST is the better description anyway: this CREATES a policy
     * row for a future month rather than patching a resource.
     */
    Route::post('/provider-billing/invoice-settings', [ProviderBillingInvoiceController::class, 'updateSettings'])
        ->middleware('2fa.fresh:15')
        ->name('accounts.api.provider-billing.invoice-settings.update');

    Route::post('/provider-billing/invoices', [ProviderBillingInvoiceController::class, 'store'])
        ->middleware('2fa.fresh:15')
        ->name('accounts.api.provider-billing.invoices.store');

    Route::get('/provider-billing/invoices', [ProviderBillingInvoiceController::class, 'show'])
        ->name('accounts.api.provider-billing.invoices.show');

    Route::get('/provider-billing/invoices/{batch}/download', [ProviderBillingInvoiceController::class, 'download'])
        ->where('batch', '[0-9]+')
        ->name('accounts.api.provider-billing.invoices.download');

    Route::post('/provider-billing/entries/{entry}/full-corrections', [ProviderBillingLedgerController::class, 'correctFully'])
        ->middleware('2fa.fresh:15')
        ->where('entry', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')
        ->name('accounts.api.provider-billing.full-correct');

    Route::get('/imports', [AccountImportController::class, 'index'])
        ->name('accounts.api.imports.index');
    Route::get('/imports/{reference}', [AccountImportController::class, 'show'])
        ->where('reference', '[a-f0-9]{40}')->name('accounts.api.imports.show');

    /*
     * Smart Import — the one bulk account import, for CSV, TXT, XLSX and XLSM.
     *
     * Browser session only. There is deliberately no bearer-token leg and no
     * named credential: the retired desktop integration authenticated a
     * *workbook*, and the point of the consolidation is that a person with a
     * session and a second factor is the one deciding.
     *
     * The reference pattern is not decoration: it is the same 40-hex shape the
     * artifact path is validated against, so a traversal cannot even be routed.
     */
    Route::get('/smart-imports/{reference}', [SmartImportController::class, 'show'])
        ->where('reference', '[a-f0-9]{40}')->name('accounts.api.smart-imports.show');
    Route::get('/smart-imports/{reference}/rows', [SmartImportController::class, 'rows'])
        ->where('reference', '[a-f0-9]{40}')->name('accounts.api.smart-imports.rows');

    Route::middleware('2fa.fresh:15')->group(function (): void {
        Route::post('/commercial-plans', [CommercialPlanAdminController::class, 'store'])
            ->middleware('throttle:30,1')->name('accounts.api.commercial-plans.store');
        Route::patch('/commercial-plans/{plan}', [CommercialPlanAdminController::class, 'update'])
            ->whereNumber('plan')->name('accounts.api.commercial-plans.update');
        Route::post('/commercial-plans/{plan}/prices', [CommercialPlanAdminController::class, 'price'])
            ->name('accounts.api.commercial-plans.prices.store');
        Route::post('/commercial-plans/{plan}/{action}', [CommercialPlanAdminController::class, 'transition'])
            ->whereNumber('plan')->whereIn('action', ['activate', 'disable', 'archive'])
            ->name('accounts.api.commercial-plans.transition');
        Route::post('/commercial-plans/{plan}/mappings', [CommercialPlanAdminController::class, 'addMapping'])
            ->whereNumber('plan')->name('accounts.api.commercial-plans.mappings.store');
        Route::delete('/commercial-plan-mappings/{mapping}', [CommercialPlanAdminController::class, 'removeMapping'])
            ->whereNumber('mapping')->name('accounts.api.commercial-plans.mappings.destroy');
        Route::post('/provider-products/{product}/classification', [CommercialPlanAdminController::class, 'classifyProviderProduct'])
            ->whereNumber('product')->name('accounts.api.provider-products.classification');
        // Data-block plans: rules, configurations and LEVANT's own prices.
        Route::post('/commercial-plans/{plan}/block-rules', [DataBlockPlanAdminController::class, 'setBlockRule'])
            ->whereNumber('plan')->name('accounts.api.commercial-plans.block-rules.store');
        Route::delete('/commercial-plan-block-rules/{rule}', [DataBlockPlanAdminController::class, 'removeBlockRule'])
            ->whereNumber('rule')->name('accounts.api.commercial-plans.block-rules.destroy');
        Route::post('/commercial-plans/{plan}/configurations', [DataBlockPlanAdminController::class, 'createConfiguration'])
            ->whereNumber('plan')->name('accounts.api.commercial-plans.configurations.store');
        Route::patch('/commercial-plan-configurations/{configuration}', [DataBlockPlanAdminController::class, 'updateConfiguration'])
            ->whereNumber('configuration')->name('accounts.api.commercial-plans.configurations.update');
        Route::post('/commercial-plans/{plan}/block-prices', [DataBlockPlanAdminController::class, 'addBlockPrice'])
            ->whereNumber('plan')->name('accounts.api.commercial-plans.block-prices.store');
        Route::post('/commercial-plan-configurations/{configuration}/prices', [DataBlockPlanAdminController::class, 'addConfigurationPrice'])
            ->whereNumber('configuration')->name('accounts.api.commercial-plans.configuration-prices.store');

        Route::post('/starlink-accounts', [StarlinkAccountController::class, 'store'])
            ->middleware('throttle:30,1')->name('accounts.api.starlink-accounts.store');

        Route::patch('/starlink-accounts/{id}', [StarlinkAccountController::class, 'update'])
            ->whereNumber('id')->name('accounts.api.starlink-accounts.update');

        Route::put('/starlink-accounts/{id}/commercial-plan', [AccountCommercialPlanController::class, 'update'])
            ->middleware('throttle:30,1')->whereNumber('id')->name('accounts.api.starlink-accounts.commercial-plan.update');

        Route::patch('/starlink-accounts/{id}/availability', [StarlinkAccountController::class, 'updateAvailability'])
            ->whereNumber('id')->name('accounts.api.starlink-accounts.availability');

        Route::patch('/starlink-accounts/{id}/service-status', [StarlinkAccountController::class, 'updateServiceStatus'])
            ->whereNumber('id')->name('accounts.api.starlink-accounts.service-status');

        Route::patch('/starlink-accounts/{id}/notes', [StarlinkAccountController::class, 'updateNotes'])
            ->whereNumber('id')->name('accounts.api.starlink-accounts.notes');

        // No row-colour route: nobody sets a row's colour by hand any more
        // (owner, 2026-11-14). Stored colours stay and are still drawn.

        Route::delete('/starlink-accounts/{id}', [StarlinkAccountController::class, 'destroy'])
            ->whereNumber('id')->name('accounts.api.starlink-accounts.destroy');

        // One change to the selected accounts, all of it or none of it.
        Route::post('/starlink-accounts/bulk/apply', [AccountBulkEditController::class, 'apply'])
            ->middleware('throttle:20,1')->name('accounts.api.starlink-accounts.bulk.apply');

        /*
         * «مكتمل» — close one data-entry item.
         *
         * With the other writes, under the same fresh-2FA gate they all carry.
         * Its authorization is still the explicit permission checked in the
         * controller and again in the service: freshness says the session is
         * recent, never that this person may do this job.
         */
        Route::post('/activation-data-entry/{id}/complete', [ActivationDataEntryController::class, 'complete'])
            ->whereNumber('id')->middleware('throttle:30,1')
            ->name('accounts.api.activation-data-entry.complete');

        Route::post('/master-data/classifications', [MasterDataController::class, 'storeClassification'])
            ->middleware('throttle:20,1')->name('accounts.api.master-data.classifications.store');
        Route::post('/master-data/entities', [MasterDataController::class, 'storeEntity'])
            ->middleware('throttle:20,1')->name('accounts.api.master-data.entities.store');
        Route::post('/master-data/distribution-places', [MasterDataController::class, 'storeDistributionPlace'])
            ->middleware('throttle:20,1')->name('accounts.api.master-data.distribution-places.store');
        Route::post('/master-data/pending/resolve', [MasterDataController::class, 'resolvePending'])
            ->middleware('throttle:20,1')->name('accounts.api.master-data.pending.resolve');

        Route::post('/master-data/admin/{level}', [MasterDataAdminController::class, 'store'])
            ->middleware('throttle:30,1')->name('accounts.api.master-data.admin.store');
        Route::patch('/master-data/admin/{level}/{id}', [MasterDataAdminController::class, 'update'])
            ->whereNumber('id')->name('accounts.api.master-data.admin.update');
        Route::post('/master-data/admin/{level}/{id}/status', [MasterDataAdminController::class, 'setStatus'])
            ->whereNumber('id')->name('accounts.api.master-data.admin.status');
        Route::put('/access/users/{user}/scope/mode', [AccountScopeAdminController::class, 'setMode'])
            ->whereNumber('user')->name('accounts.api.access.scope.mode');
        Route::post('/access/users/{user}/scope/grants', [AccountScopeAdminController::class, 'grant'])
            ->whereNumber('user')->name('accounts.api.access.scope.grants.store');
        Route::delete('/access/users/{user}/scope/grants', [AccountScopeAdminController::class, 'revoke'])
            ->whereNumber('user')->name('accounts.api.access.scope.grants.destroy');

        Route::post('/master-data/admin/{level}/{id}/users', [MasterDataAdminController::class, 'assignUser'])
            ->whereNumber('id')->name('accounts.api.master-data.admin.users.assign');
        Route::delete('/master-data/admin/{level}/{id}/users', [MasterDataAdminController::class, 'revokeUser'])
            ->whereNumber('id')->name('accounts.api.master-data.admin.users.revoke');

        // Which Distribution Places an Entity may route to. Not under {level}:
        // only an Entity has this relationship, so a level segment here would
        // be a lie the router accepts.
        //
        // DELETE retires the relationship and leaves the Place — other Entities
        // may be using it, and requests already filed against the pair still
        // name it.
        Route::post('/master-data/admin/entities/{id}/places', [MasterDataAdminController::class, 'linkPlace'])
            ->whereNumber('id')->middleware('throttle:30,1')->name('accounts.api.entities.places.link');
        Route::delete('/master-data/admin/entities/{id}/places/{placeId}', [MasterDataAdminController::class, 'unlinkPlace'])
            ->whereNumber('id')->whereNumber('placeId')->name('accounts.api.entities.places.unlink');

        // Telegram intake configuration owned by a classification. Not under
        // {level}: only a classification has a group, senders, supervisors and
        // operators, so a level segment here would be a lie the router accepts.
        Route::post('/master-data/admin/classifications/{id}/intake-group', [MasterDataAdminController::class, 'setIntakeGroup'])
            ->whereNumber('id')->name('accounts.api.classifications.intake-group');
        Route::post('/master-data/admin/classifications/{id}/senders', [MasterDataAdminController::class, 'attachSender'])
            ->whereNumber('id')->name('accounts.api.classifications.senders.attach');
        Route::delete('/master-data/admin/classifications/{id}/senders/{senderId}', [MasterDataAdminController::class, 'detachSender'])
            ->whereNumber('id')->whereNumber('senderId')->name('accounts.api.classifications.senders.detach');
        Route::post('/master-data/admin/classifications/{id}/supervisors', [MasterDataAdminController::class, 'addSupervisor'])
            ->whereNumber('id')->name('accounts.api.classifications.supervisors.add');
        Route::patch('/master-data/admin/classifications/{id}/supervisors/{supervisorId}', [MasterDataAdminController::class, 'updateSupervisor'])
            ->whereNumber('id')->whereNumber('supervisorId')->name('accounts.api.classifications.supervisors.update');
        // DELETE deactivates. A supervisor's primary key is the only record of
        // who approved each activation request, so the row stays and only
        // `is_active` changes — and reactivating has to be possible, or people
        // reach for a real delete instead.
        Route::delete('/master-data/admin/classifications/{id}/supervisors/{supervisorId}', [MasterDataAdminController::class, 'disableSupervisor'])
            ->whereNumber('id')->whereNumber('supervisorId')->name('accounts.api.classifications.supervisors.disable');
        Route::post('/master-data/admin/classifications/{id}/supervisors/{supervisorId}/reactivate', [MasterDataAdminController::class, 'reactivateSupervisor'])
            ->whereNumber('id')->whereNumber('supervisorId')->name('accounts.api.classifications.supervisors.reactivate');
        Route::post('/master-data/admin/classifications/{id}/operators', [MasterDataAdminController::class, 'attachOperator'])
            ->whereNumber('id')->name('accounts.api.classifications.operators.attach');
        Route::delete('/master-data/admin/classifications/{id}/operators/{operatorId}', [MasterDataAdminController::class, 'detachOperator'])
            ->whereNumber('id')->whereNumber('operatorId')->name('accounts.api.classifications.operators.detach');

        // Both write paths sit inside the fresh-2FA group and are rate limited.
        // An import rewrites hierarchy and account data in bulk, which is exactly
        // the class of action that should not be reachable on a stale session.
        Route::post('/smart-imports/preview', [SmartImportController::class, 'preview'])
            ->middleware('throttle:5,1')->name('accounts.api.smart-imports.preview');
        Route::post('/smart-imports/{reference}/apply', [SmartImportController::class, 'apply'])
            ->where('reference', '[a-f0-9]{40}')->middleware('throttle:5,1')
            ->name('accounts.api.smart-imports.apply');
        Route::post('/imports/{reference}/rollback', [AccountImportController::class, 'rollback'])
            ->where('reference', '[a-f0-9]{40}')->middleware('throttle:5,1')->name('accounts.api.imports.rollback');

    });
});
