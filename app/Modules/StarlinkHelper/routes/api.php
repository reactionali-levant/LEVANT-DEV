<?php

declare(strict_types=1);

use App\Modules\StarlinkHelper\Http\Controllers\Api\BillingReservationController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\BillingAllocationVerificationController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\CodeController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\IntakeAgentController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\IntakeAgentOperateController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\OperationEventController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\OperationsAccountContextController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\OperationsController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\OpsReportController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\PlanChangeExecutionController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\ProviderBillingCaptureController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\ProviderBillingDailyController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\ProviderBillingReviewController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\ProviderProductCatalogCaptureController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\ProviderSyncController;
use App\Modules\StarlinkHelper\Http\Controllers\Api\ResetLinkController;
use App\Modules\StarlinkHelper\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Starlink Helper module — API routes
|--------------------------------------------------------------------------
|
| Mounted at /api/starlink/* by the Platform's ModuleRegistry.
|
*/

Route::middleware([
    // token.ability handles auth itself (sets the user resolver after
    // verifying the bearer token) so it can return our friendly codes
    // (token_missing / token_expired / token_legacy) instead of Sanctum's
    // generic 401/403. For tests that use Sanctum::actingAs() — and for
    // any future cookie-session caller — the middleware also accepts an
    // already-resolved user and checks tokenCan().
    'token.ability:module.starlink.code.request',
    'throttle:starlink-code',
])->group(function (): void {
    Route::post('/latest-code', [CodeController::class, 'latest'])->name('starlink.api.latest-code');

    // Same auth + throttle pair as latest-code: the token must carry the
    // module.starlink.code.request ability, and the per-user rate limit
    // is shared with the code endpoint to keep the overall request budget
    // bounded.
    Route::post('/fetch-reset-link', [ResetLinkController::class, 'fetch'])
        ->name('starlink.api.fetch-reset-link');
});

/*
|--------------------------------------------------------------------------
| Unified extension — operations bridge
|--------------------------------------------------------------------------
|
| A SECOND ability, never a widening of the code one. Every extension in the
| field holds a code-only token, and reinterpreting those as operations tokens
| would hand a new authority to devices nobody re-authorised — so a legacy
| token answers token_legacy here and keeps working for codes.
|
| `,strict` on every route: these WRITE. Without it the middleware's acting-as
| branch would admit a cookie-session request, whose TransientToken answers
| can() true for every ability, on routes that deliberately carry no fresh-2FA
| gate because a browser extension cannot satisfy one.
|
| The ability is only the DEVICE gate. Each route additionally puts the person
| through starlink-operations.use, which — the Extension rule — reaches every
| account; the website scope does not narrow it. See OperationsAuthorizer.
*/
Route::middleware([
    'token.ability:module.starlink.operations,strict',
    'throttle:starlink-operations',
])->group(function (): void {
    Route::post('/billing-account/verify', BillingAllocationVerificationController::class)
        ->name('starlink.api.billing.verify');
    Route::post('/billing-account/reservations', [BillingReservationController::class, 'store'])
        ->name('starlink.api.billing.reserve');
    Route::post('/billing-account/reservations/{reservation}/commit', [BillingReservationController::class, 'commit'])
        ->name('starlink.api.billing.commit');
    Route::delete('/billing-account/reservations/{reservation}', [BillingReservationController::class, 'destroy'])
        ->name('starlink.api.billing.release');

    Route::post('/operations/report', [OpsReportController::class, 'send'])
        ->name('starlink.api.operations.report');

    // Direct Starlink -> LEVANT sync. Raw provider evidence in; the server
    // derives the account, decides, and writes only in live mode.
    Route::post('/operations/provider-sync', [ProviderSyncController::class, 'sync'])
        ->name('starlink.api.operations.provider-sync');

    // Read-only Starlink plan options, captured into the admin catalogue.
    // This route never calls a provider write endpoint.
    Route::post('/operations/provider-products/catalog-capture', [ProviderProductCatalogCaptureController::class, 'store'])
        ->name('starlink.api.operations.provider-products.catalog-capture');

    // «سجل عمليات Starlink»: one operation the Extension performed, or saw
    // the employee perform on Starlink's page. Recorded against the token's
    // person; which account is derived on the server.
    Route::post('/operations/events', [OperationEventController::class, 'store'])
        ->name('starlink.api.operations.events');

    // The LEVANT panel inside Starlink: which account this page's evidence
    // names, resolved as a billing reservation resolves it. Reads only.
    Route::post('/operations/account-context', [OperationsAccountContextController::class, 'show'])
        ->name('starlink.api.operations.account-context');

    // «تغيير الباقة»: the ONE grant a Starlink plan-change write needs, taken
    // under the request's row lock right before it — and what Starlink then
    // answered. The account is the page's evidence's; the request must be an
    // open, approved plan change filed against it.
    Route::post('/operations/plan-change/executions', [PlanChangeExecutionController::class, 'claim'])
        ->name('starlink.api.operations.plan-change.claim');
    Route::post('/operations/plan-change/executions/{execution}/result', [PlanChangeExecutionController::class, 'report'])
        ->whereUuid('execution')
        ->name('starlink.api.operations.plan-change.report');
});

/*
| Gated on the CODE ability on purpose: a legacy token is exactly the caller
| that needs this answer, and discovering a missing ability by failing a
| billing write mid-task is the worst way to find out. Nothing sensitive is
| returned — facts about the caller's own token, never its value.
*/
Route::middleware([
    'token.ability:module.starlink.code.request,strict',
    'throttle:starlink-operations',
])->get('/operations/capabilities', [OperationsController::class, 'capabilities'])
    ->name('starlink.api.operations.capabilities');

/*
|--------------------------------------------------------------------------
| Hermes agent — intake read bridge (Phase 1)
|--------------------------------------------------------------------------
|
| A FOURTH ability, never a widening of operations. These are READS: the
| automated operator's work queue and one request's detail, for owner-directed
| diagnosis and (later) autonomous processing. `,strict` for the same reason as
| operations — a real bearer token only, no cookie-session TransientToken — and
| the controller re-derives the operator identity behind the token, so the
| ability is the device gate and the operator scope is the authorisation. No
| write lives in THIS group; the write actions are the operate group below,
| behind the separate module.starlink.intake.operate ability.
*/
Route::middleware([
    'token.ability:module.starlink.intake.read,strict',
    'throttle:starlink-operations',
])->group(function (): void {
    Route::get('/intake/requests', [IntakeAgentController::class, 'index'])
        ->name('starlink.api.intake.requests.index');
    Route::get('/intake/requests/{id}', [IntakeAgentController::class, 'show'])
        ->whereNumber('id')
        ->name('starlink.api.intake.requests.show');
});

/*
|--------------------------------------------------------------------------
| Hermes agent — intake operator WRITE actions (Phase 2)
|--------------------------------------------------------------------------
|
| The write sibling of the read bridge, behind a SEPARATE ability
| (module.starlink.intake.operate) so a read/diagnosis token can never mutate a
| request. `,strict` for the same reason — a real bearer only, no cookie-session
| TransientToken. Each action re-derives the operator identity behind the token
| and delegates to the SAME lifecycle service a human operator uses, so the
| agent and the humans race fairly under one row lock. Increments so far: claim,
| escalate/withdraw (supplier handoff), convert (type change, Supervisor still
| approves), and complete (a `done` only on verified execution evidence). The
| Starlink `execute` write itself rides the separate operations ability, not this
| one. Ships dormant — pairing never mints it (OPERATIONS.md § 2).
*/
Route::middleware([
    'token.ability:module.starlink.intake.operate,strict',
    'throttle:starlink-operations',
])->group(function (): void {
    Route::post('/intake/requests/{id}/claim', [IntakeAgentOperateController::class, 'claim'])
        ->whereNumber('id')
        ->name('starlink.api.intake.requests.claim');
    // «إحالة للمورد»: the request's own operator hands it to the supplier;
    // SupplierHandoffService decides under the row lock. No Starlink write, no
    // completion — the request is routed to the supplier, who acts. The reason
    // is payment_due only on this surface (no free text to the supplier group).
    Route::post('/intake/requests/{id}/supplier-handoff', [IntakeAgentOperateController::class, 'escalate'])
        ->whereNumber('id')
        ->name('starlink.api.intake.requests.supplier-handoff');
    // «إلغاء الإحالة للمورد»: the same operator ends its own handoff, so the
    // agent can undo an escalation rather than wait on the supplier.
    Route::post('/intake/requests/{id}/supplier-handoff/withdraw', [IntakeAgentOperateController::class, 'withdraw'])
        ->whereNumber('id')
        ->name('starlink.api.intake.requests.supplier-handoff.withdraw');
    // «تحويل الطلب»: propose a type change (non-plan-change targets only);
    // RequestConversionService decides under the row lock and a Supervisor still
    // approves. No Starlink write, no completion.
    Route::post('/intake/requests/{id}/convert', [IntakeAgentOperateController::class, 'convert'])
        ->whereNumber('id')
        ->name('starlink.api.intake.requests.convert');
    // Finalise a request — but a `done` only on verified execution evidence
    // (today a verified plan-change execution), never the agent's assertion.
    // RequestCompletionService decides under the row lock.
    Route::post('/intake/requests/{id}/complete', [IntakeAgentOperateController::class, 'complete'])
        ->whereNumber('id')
        ->name('starlink.api.intake.requests.complete');
});

/*
|--------------------------------------------------------------------------
| Supplier extension — provider billing capture
|--------------------------------------------------------------------------
|
| A THIRD ability, never a widening of the other two. The holder is the external
| Starlink supplier; `module.starlink.operations` would additionally hand them
| the billing allocator and the report relay, which no per-request check on
| these two routes would take back.
|
| `,strict` for the same reason the operations group carries it: these WRITE,
| and a cookie session's TransientToken answers `can()` true for every ability.
|
| The ability is only the DEVICE gate. Each route additionally puts the person
| through `provider-billing.capture` and the claimed mailbox through the
| capturer assignments — see ProviderBillingAuthorizer.
*/
Route::middleware([
    'token.ability:module.starlink.provider_billing,strict',
    'throttle:starlink-provider-billing',
])->group(function (): void {
    Route::post('/provider-billing/context', [ProviderBillingCaptureController::class, 'context'])
        ->name('starlink.api.provider-billing.context');

    Route::post('/provider-billing/entries', [ProviderBillingCaptureController::class, 'store'])
        ->name('starlink.api.provider-billing.capture');

    /*
     * The day rather than the account: حسبة اليوم and the day's invoice images.
     *
     * Same ability, same person gate, same mailbox gate. The billing DAY an
     * upload is filed under is taken from the resolved mailbox key and never
     * from the request — a client that could name its own billing day could
     * write into another family's evidence set.
     *
     * There is deliberately no evidence LIST, no id and no download here. The
     * supplier is told a count; reading the images is finance's, behind a
     * different permission on the Accounts module.
     */
    Route::post('/provider-billing/daily-summary', [ProviderBillingDailyController::class, 'summary'])
        ->name('starlink.api.provider-billing.daily-summary');

    Route::post('/provider-billing/evidence', [ProviderBillingDailyController::class, 'upload'])
        ->name('starlink.api.provider-billing.evidence.upload');

    /*
     * ---- Needs Review, and resolving a cycle later --------------------------
     *
     * A reactivation begins while Starlink has no current cycle to publish, so
     * the money is recorded and the cycle left unresolved rather than guessed.
     * The cycle appears afterwards — and only a logged-in provider session can
     * read it, which is why the surface that resolves a review item lives on
     * the supplier's side rather than the website's.
     *
     * All three reuse the supplier's EXISTING scope. `viewScopeFor()` already
     * answers which rows this person may see, and `entryInScopeFor()` already
     * collapses unknown, not-yours and already-deleted into one 404 so an id
     * cannot probe another supplier's payments.
     *
     * POST throughout: the first two are reads, but the proposal carries an
     * evidence body and the list shares the group's shape. Only the third
     * writes.
     */
    Route::post('/provider-billing/review', [ProviderBillingReviewController::class, 'index'])
        ->name('starlink.api.provider-billing.review');

    // Computes a difference and touches nothing — the service it calls has no
    // path to the database.
    Route::post('/provider-billing/entries/{entry}/cycle-proposal', [ProviderBillingReviewController::class, 'cycleProposal'])
        ->name('starlink.api.provider-billing.cycle-proposal');

    /*
     * The only write. It re-runs `CurrentBillingCycleResolver` server-side over
     * the submitted evidence and never accepts a month, a due date or a state —
     * a client able to assert one could file cost into a period finance had
     * already closed.
     */
    Route::post('/provider-billing/entries/{entry}/cycle-corrections', [ProviderBillingReviewController::class, 'cycleCorrection'])
        ->name('starlink.api.provider-billing.cycle-correction');
});

Route::middleware(['telegram.secret'])
    ->post('/telegram/webhook', [TelegramWebhookController::class, 'handle'])
    ->name('starlink.api.telegram.webhook');
