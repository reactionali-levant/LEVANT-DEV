<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\PendingClassificationController;
use App\Modules\StarlinkHelper\Http\Controllers\Admin\StarlinkAccountAccessController;
use App\Modules\StarlinkIntake\Http\Controllers\Admin\ActivationOperationsController;
use App\Modules\StarlinkIntake\Http\Controllers\Admin\IntakeAnnouncementController;
use App\Modules\StarlinkIntake\Http\Controllers\Admin\IntakeBotSettingsController;
use App\Modules\StarlinkIntake\Http\Controllers\Admin\IntakeGroupController;
use App\Modules\StarlinkIntake\Http\Controllers\Admin\IntakeOperationsController;
use App\Modules\StarlinkIntake\Http\Controllers\Admin\IntakeOperatorController;
use App\Modules\StarlinkIntake\Http\Controllers\Admin\IntakePartyController;
use App\Modules\StarlinkIntake\Http\Controllers\Admin\IntakePartySupervisorController;
use App\Modules\StarlinkIntake\Http\Controllers\Admin\IntakeSubmissionController;
use App\Modules\StarlinkIntake\Http\Controllers\Admin\SupervisorIdentityController;
use App\Modules\StarlinkIntake\Http\Controllers\RequestCenterController;
use App\Modules\StarlinkIntake\Http\Controllers\SenderManagementController;
use App\Modules\StarlinkIntake\Http\Controllers\SenderWorkspaceController;
use App\Modules\StarlinkIntake\Http\Controllers\SupervisorApprovalController;
use App\Modules\StarlinkIntake\Http\Controllers\SupervisorIdentityStatusController;
use App\Modules\StarlinkIntake\Http\Controllers\SupplierHandoffController;
use App\Modules\StarlinkIntake\Http\Controllers\SupplierTaskController;
use App\Platform\Admin\AccessController;
use App\Platform\Admin\AnalyticsController;
use App\Platform\Admin\AuditController;
use App\Platform\Admin\CodeRequestsController;
use App\Platform\Admin\ExplicitPermissionController;
use App\Platform\Admin\ExtensionsAdminController;
use App\Platform\Admin\HelpLinksAdminController;
use App\Platform\Admin\SystemLogController;
use App\Platform\Admin\TelegramBotMaintenanceController;
use App\Platform\Admin\UsersController;
use App\Platform\Auth\Controllers\InviteController;
use App\Platform\Auth\Controllers\LoginController;
use App\Platform\Auth\Controllers\ProfileSecurityController;
use App\Platform\Auth\Controllers\TwoFactorChallengeController;
use App\Platform\Auth\Controllers\TwoFactorSetupController;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Dashboard\DashboardAnalyticsController;
use App\Platform\Telegram\BotRuntimeMaintenance;
use App\Platform\Tokens\Controllers\ExtensionTokensController;
use App\Platform\Tokens\Controllers\PairingController;
use App\Platform\Web\AppShellController;
use App\Platform\Web\ExtensionDownloadController;
use App\Platform\Web\ExtensionsController;
use App\Platform\Web\HealthController;
use App\Platform\Web\ModulesController;
use App\Platform\Web\PlatformHelpLinksController;
use App\Platform\Workspace\WorkspaceController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Controllers\CsrfCookieController;

/*
|--------------------------------------------------------------------------
| Platform web routes
|--------------------------------------------------------------------------
|
| Auth endpoints live here because they use cookie-session auth (Sanctum
| stateful) and need the full `web` middleware stack: cookies, session,
| CSRF. URLs are namespaced under /api/platform/* for the React client.
|
*/

Route::get('/healthz', HealthController::class)->name('platform.healthz');

Route::get('/sanctum/csrf-cookie', [CsrfCookieController::class, 'show'])
    ->name('sanctum.csrf-cookie');

Route::prefix('api/platform')->group(function (): void {
    // Public auth.
    Route::post('/login', [LoginController::class, 'login'])->name('platform.api.login');
    Route::get('/invite', [InviteController::class, 'show'])->name('platform.api.invite.show');
    Route::post('/invite/accept', [InviteController::class, 'accept'])->name('platform.api.invite.accept');

    // NOTE: /api/platform/pairing/exchange does NOT live here.
    //
    // The Chrome extension calls it from a chrome-extension:// origin with
    // no Laravel session, so it must NOT go through the web middleware
    // stack (cookies, session, CSRF). Instead it lives in routes/api.php
    // under the api middleware group — see that file.
    //
    // Security is preserved by the exchange controller itself:
    //   - short-lived (5 min) hashed pairing code
    //   - one-time use enforced via row lock
    //   - per-IP rate limit (10 / 5 min)
    //   - generic `invalid_pairing_code` response
    //   - audit-logged failures (with sanitized IP / UA)

    // Authenticated but BEFORE 2FA — these are how a user reaches verified state.
    Route::middleware('auth')->group(function (): void {
        Route::post('/logout', [LoginController::class, 'logout'])->name('platform.api.logout');
        Route::get('/me', [LoginController::class, 'me'])->name('platform.api.me');

        // 2FA setup (no enrolment yet, or finishing enrolment).
        Route::get('/2fa/setup', [TwoFactorSetupController::class, 'start'])->name('platform.api.2fa.setup.start');
        Route::post('/2fa/setup', [TwoFactorSetupController::class, 'confirm'])->name('platform.api.2fa.setup.confirm');

        // 2FA challenge (already enrolled, this session not yet verified).
        Route::post('/2fa/challenge', [TwoFactorChallengeController::class, 'verify'])->name('platform.api.2fa.challenge');
    });

    // Authenticated AND verified — sensitive actions go behind 2fa.fresh.
    Route::middleware(['auth', '2fa.verified'])->group(function (): void {
        Route::get('/modules', [ModulesController::class, 'index'])->name('platform.api.modules');

        // What this user's platform looks like: workspace key, home, menu and
        // page capabilities. The server decides all of it; the SPA renders it.
        // Separate from /me, which answers the auth question and is fetched
        // before 2FA is complete.
        Route::get('/workspace', [WorkspaceController::class, 'show'])
            ->name('platform.api.workspace');

        // The home dashboard's analytics. Open to every verified session; each
        // SECTION is decided inside `DashboardAnalyticsService` by the authority
        // that guards the matching page, and one the caller may not have is
        // absent from the response. Read-only; throttled because one load is a
        // few dozen aggregate queries.
        Route::get('/dashboard/analytics', [DashboardAnalyticsController::class, 'show'])
            ->middleware('throttle:60,1')
            ->name('platform.api.dashboard.analytics');
        // The rows behind one operation card: the operations section's own
        // query (`RequestOperationsAnalytics::operationRows()`) inside the
        // caller's request scope, resolved from the session. `type` is a
        // closed list; nothing in the query string widens anything.
        Route::get('/dashboard/operations', [DashboardAnalyticsController::class, 'operations'])
            ->middleware('throttle:60,1')
            ->name('platform.api.dashboard.operations');
        // The same two things as files: the dashboard's visible sections, and
        // one card's rows. Built from the payloads above, so a file can hold
        // nothing the page does not; each export is audited.
        Route::get('/dashboard/operations/export', [DashboardAnalyticsController::class, 'exportOperations'])
            ->middleware('throttle:10,1')
            ->name('platform.api.dashboard.operations.export');
        Route::get('/dashboard/export', [DashboardAnalyticsController::class, 'export'])
            ->middleware('throttle:10,1')
            ->name('platform.api.dashboard.export');

        // Self-service token management, for the roles that run the extension.
        //
        // All three of these carried authentication, and two carried fresh 2FA,
        // and none carried an authorization decision — so a sender could list
        // and mint browser-extension pairings. `permission:` states the decision
        // on the route itself; ownership is separate and already enforced in the
        // controller, which scopes every query to the caller's own tokens.
        Route::get('/extension-tokens', [ExtensionTokensController::class, 'index'])
            ->middleware('permission:'.PlatformPermissionService::PAIRED_DEVICES_MANAGE)
            ->name('platform.api.extension-tokens.index');

        // Self-service profile / security page.
        Route::get('/profile/security', [ProfileSecurityController::class, 'show'])
            ->name('platform.api.profile.security');

        // Self-serve display-name change (no fresh-2FA — low-risk field).
        Route::patch('/profile', [ProfileSecurityController::class, 'updateProfile'])
            ->name('platform.api.profile.update');

        // Extensions catalog (Hub page).
        Route::get('/extensions', [ExtensionsController::class, 'index'])
            ->name('platform.api.extensions.index');

        Route::get('/extensions/{key}/download', [ExtensionDownloadController::class, 'show'])
            ->where('key', '[A-Za-z0-9._\-]{1,64}')
            ->name('platform.api.extensions.download');

        // Platform-wide help links shown above the extensions hub.
        // Read-only for every verified employee; admin CRUD lives
        // under /admin/help-links below.
        Route::get('/help-links', [PlatformHelpLinksController::class, 'index'])
            ->name('platform.api.help-links.index');

        // Fresh-2FA gated.
        Route::middleware('2fa.fresh:15')->group(function (): void {
            Route::post('/2fa/regenerate-recovery', [TwoFactorSetupController::class, 'regenerateRecoveryCodes'])->name('platform.api.2fa.recovery.regenerate');
            Route::post('/2fa/disable', [TwoFactorSetupController::class, 'disable'])->name('platform.api.2fa.disable');

            // Pairing start mints a future bearer-token grant — sensitive.
            Route::post('/pairing', [PairingController::class, 'start'])
                ->middleware('permission:'.PlatformPermissionService::PAIRED_DEVICES_MANAGE)
                ->name('platform.api.pairing.start');

            Route::delete('/extension-tokens/{id}', [ExtensionTokensController::class, 'destroy'])
                ->middleware('permission:'.PlatformPermissionService::PAIRED_DEVICES_MANAGE)
                ->whereNumber('id')
                ->name('platform.api.extension-tokens.destroy');

            // Self-service password change.
            Route::post('/profile/password', [ProfileSecurityController::class, 'changePassword'])
                ->name('platform.api.profile.password.change');
        });

        // -- Sender workspace (`المرسلون`) ---------------------------------
        //
        // Not under /admin, because a classification supervisor manages the
        // senders in its own branch and is not an administrator. Authorisation
        // is the `senders.manage` permission, checked in the service along with
        // the scope: a supervisor's classification comes from its own
        // assignment, never from the request, and every write re-reads both
        // hierarchy records rather than trusting an id that arrived.
        //
        // Reads need a verified session. Everything that changes who can send,
        // where they send from, or which chat they answer to needs fresh 2FA —
        // the same bar the platform already applies to user administration.
        // -- Request Center -------------------------------------------------
        //
        // One surface over the existing intake lifecycle, serving whichever of
        // the four views the actor genuinely holds. The `view` parameter may
        // only name one of those; the query and the action re-derive the
        // authority behind it either way, so it grants nothing.
        //
        // Every action delegates to the service the Telegram bots already
        // call, so the two surfaces cannot reach different final states.
        Route::prefix('requests')->group(function (): void {
            Route::get('/', [RequestCenterController::class, 'index'])
                ->name('platform.api.requests.index');
            // «طلبات المورد»: what the Operator's Classifications asked the
            // supplier. SupplierTaskService decides; the list is scoped to the
            // Classifications the Operator holds.
            Route::get('/supplier-tasks', [SupplierTaskController::class, 'index'])
                ->name('platform.api.requests.supplier-tasks.index');

            Route::middleware('2fa.fresh:15')->group(function (): void {
                Route::post('/{id}/approve', [RequestCenterController::class, 'approve'])
                    ->whereNumber('id')->name('platform.api.requests.approve');
                Route::post('/{id}/reject', [RequestCenterController::class, 'reject'])
                    ->whereNumber('id')->name('platform.api.requests.reject');
                Route::post('/{id}/assigned', [RequestCenterController::class, 'updateAssigned'])
                    ->whereNumber('id')->name('platform.api.requests.assigned.update');
                // «📌 حجز الطلب»: an Operator of the request's Classification
                // claims an unowned request; RequestClaimService decides under
                // the row lock, first claimant wins.
                Route::post('/{id}/claim', [RequestCenterController::class, 'claim'])
                    ->whereNumber('id')->name('platform.api.requests.claim');
                // «إحالة للمورد»: the request's own Operator hands it to the
                // supplier; SupplierHandoffService decides under the row lock.
                Route::post('/{id}/supplier-handoff', [SupplierHandoffController::class, 'store'])
                    ->whereNumber('id')->name('platform.api.requests.supplier-handoff.store');
                // «إلغاء الإحالة للمورد»: the same Operator ends the sub-task.
                Route::post('/{id}/supplier-handoff/withdraw', [SupplierHandoffController::class, 'withdraw'])
                    ->whereNumber('id')->name('platform.api.requests.supplier-handoff.withdraw');
                // «طلبات المورد»: an active Operator asks the supplier to pay an
                // account or add a card to it, for a device in a Classification
                // they operate.
                Route::post('/supplier-tasks', [SupplierTaskController::class, 'store'])
                    ->name('platform.api.requests.supplier-tasks.store');
                // «سحب الطلب»: the same authority ends an open task without the supplier.
                Route::post('/supplier-tasks/{id}/withdraw', [SupplierTaskController::class, 'withdraw'])
                    ->where('id', '[0-9A-Za-z]{1,64}')->name('platform.api.requests.supplier-tasks.withdraw');
                // Keyed on the activation job, which is what Billing acts on.
                Route::post('/activations/{job}/complete', [RequestCenterController::class, 'completeActivation'])
                    ->whereNumber('job')->name('platform.api.requests.activations.complete');
                Route::post('/activations/{job}/fail', [RequestCenterController::class, 'failActivation'])
                    ->whereNumber('job')->name('platform.api.requests.activations.fail');
            });
        });

        Route::prefix('intake')->group(function (): void {
            // -- The sender's own workspace ---------------------------------
            //
            // Both routes derive everything from the authenticated user. There
            // is no user, entity or classification parameter to send, so there
            // is nothing to forge: the only identifier a caller may supply is
            // which of their *own* places a request is for, and that is
            // re-resolved and re-authorised server-side regardless.
            //
            // Creation is not behind `2fa.fresh`. Filing a request is ordinary
            // work a sender does many times a day, and no other request-filing
            // surface — the Telegram bot included — asks for a step-up. Adding
            // one here only for the web would make the safer surface the more
            // annoying one, which is how people end up back in the chat. The
            // session is still authenticated and 2FA-verified.
            /*
             * Plural. A sender may cover more than one branch, and the page
             * that shows them their codes has to show all of them or it is
             * telling them there is one choice when Telegram is about to offer
             * two.
             */
            Route::get('/my-entities', [SenderWorkspaceController::class, 'myEntities'])
                ->name('platform.api.intake.my-entities');
            Route::get('/commercial-plans/{direction}', [SenderWorkspaceController::class, 'commercialPlans'])
                ->name('platform.api.intake.commercial-plans');

            // The single-entity shape, kept until the page is rebuilt against
            // the plural one. It reports the first authorised branch and is
            // wrong for anybody covering several.
            Route::get('/my-entity', [SenderWorkspaceController::class, 'myEntity'])
                ->name('platform.api.intake.my-entity');
            Route::post('/my-requests', [SenderWorkspaceController::class, 'store'])
                ->middleware('throttle:30,1')
                ->name('platform.api.intake.my-requests.store');
            // A Supervisor's or Operator's own New Activation is committed by
            // THEIR package decision — the bot's package keyboard, on the web.
            // Fresh 2FA because it commits an activation exactly as the
            // Request Center's approve does; the service decides who may.
            Route::post('/my-requests/{id}/activation-package', [SenderWorkspaceController::class, 'commitActivationPackage'])
                ->whereNumber('id')
                ->middleware(['throttle:30,1', '2fa.fresh:15'])
                ->name('platform.api.intake.my-requests.activation-package');

            // A supervisor's own identity status: what is configured and what
            // is missing, so an empty workspace can be told apart from an
            // unfinished account.
            Route::get('/my-identity', [SupervisorIdentityStatusController::class, 'show'])
                ->name('platform.api.intake.my-identity');

            // The web half of the approval a supervisor already does over
            // Telegram — same service, same locks, same attribution.
            Route::get('/approvals', [SupervisorApprovalController::class, 'index'])
                ->name('platform.api.intake.approvals.index');
            Route::get('/approvals/{id}', [SupervisorApprovalController::class, 'show'])
                ->whereNumber('id')->name('platform.api.intake.approvals.show');

            Route::get('/senders', [SenderManagementController::class, 'index'])
                ->name('platform.api.intake.senders.index');
            Route::get('/senders/hierarchy', [SenderManagementController::class, 'hierarchy'])
                ->name('platform.api.intake.senders.hierarchy');
            // Reads people, so it sits with the reads. It answers only
            // eligible users and only for a term, which is what keeps it a
            // selector rather than a directory of the platform.
            Route::get('/senders/eligible-users', [SenderManagementController::class, 'eligibleUsers'])
                ->name('platform.api.intake.senders.eligible-users');
            Route::get('/senders/{id}', [SenderManagementController::class, 'show'])
                ->whereNumber('id')->name('platform.api.intake.senders.show');
            Route::get('/senders/{id}/deletion-impact', [SenderManagementController::class, 'deletionImpact'])
                ->whereNumber('id')->name('platform.api.intake.senders.deletion-impact');

            Route::middleware('2fa.fresh:15')->group(function (): void {
                // Deciding a request is a sensitive write like any other.
                Route::post('/approvals/{id}/approve', [SupervisorApprovalController::class, 'approve'])
                    ->whereNumber('id')->name('platform.api.intake.approvals.approve');
                Route::post('/approvals/{id}/reject', [SupervisorApprovalController::class, 'reject'])
                    ->whereNumber('id')->name('platform.api.intake.approvals.reject');

                Route::post('/senders/invite', [SenderManagementController::class, 'invite'])
                    ->name('platform.api.intake.senders.invite');
                // The same provisioning for somebody who already has an
                // account. Gated identically to the invitation, because it
                // grants the same access — it just does not mint a credential.
                Route::post('/senders/from-user', [SenderManagementController::class, 'addFromUser'])
                    ->name('platform.api.intake.senders.from-user');
                Route::post('/senders/invites/{invite}/resend', [SenderManagementController::class, 'resendInvite'])
                    ->whereNumber('invite')->name('platform.api.intake.senders.invites.resend');
                Route::post('/senders/{id}/entity', [SenderManagementController::class, 'assignEntity'])
                    ->whereNumber('id')->name('platform.api.intake.senders.entity');
                // Plural, and a different verb from the one above on purpose.
                // `/entity` replaces — it deletes every other grant — and
                // `/entities` adds. Overloading one endpoint with a flag would
                // make a client that forgets the flag revoke access while
                // trying to grant it.
                Route::post('/senders/{id}/entities', [SenderManagementController::class, 'addEntity'])
                    ->whereNumber('id')->name('platform.api.intake.senders.entities.add');
                Route::put('/senders/{id}/entities', [SenderManagementController::class, 'syncEntities'])
                    ->whereNumber('id')->name('platform.api.intake.senders.entities.sync');
                Route::delete('/senders/{id}/entities/{entityId}', [SenderManagementController::class, 'removeEntity'])
                    ->whereNumber('id')->whereNumber('entityId')->name('platform.api.intake.senders.entities.remove');
                Route::post('/senders/{id}/link-user', [SenderManagementController::class, 'linkUser'])
                    ->whereNumber('id')->name('platform.api.intake.senders.link-user');
                Route::post('/senders/{id}/telegram', [SenderManagementController::class, 'linkTelegram'])
                    ->whereNumber('id')->name('platform.api.intake.senders.telegram.link');
                Route::delete('/senders/{id}/telegram', [SenderManagementController::class, 'unlinkTelegram'])
                    ->whereNumber('id')->name('platform.api.intake.senders.telegram.unlink');
                // Disable/reactivate is always available. Hard deletion is
                // separately guarded by a locked historical-reference check.
                Route::post('/senders/{id}/active', [SenderManagementController::class, 'setActive'])
                    ->whereNumber('id')->name('platform.api.intake.senders.active');
                Route::delete('/senders/{id}', [SenderManagementController::class, 'destroy'])
                    ->whereNumber('id')->name('platform.api.intake.senders.destroy');
            });
        });
    });

    // -- Intake identity administration, delegated by permission ----------------
    //
    // Operators and Classification Supervisors used to sit in the admin group
    // below. They are out of it on purpose, and nothing else from it moved: each
    // action here is decided by `IntakeIdentityManagementAuthorizer` on named
    // permissions — an identity's record, where it acts (Classifications), and
    // its Telegram chat are three different keys, and `admin` holds them all by
    // role. The URLs keep their `/admin` prefix so every client keeps working;
    // the prefix is history, not authority. Writes keep fresh 2FA: they bind bot
    // identity and grant or revoke approval and request authority.
    Route::prefix('admin/intake')
        ->middleware(['auth', '2fa.verified'])
        ->group(function (): void {
            Route::get('/operators', [IntakeOperatorController::class, 'index'])
                ->name('platform.api.admin.intake.operators.index');
            // The Operator-create selector. Answers a search term only, so it
            // can never become the platform's user directory.
            Route::get('/operators/eligible-users', [IntakeOperatorController::class, 'eligibleUsers'])
                ->name('platform.api.admin.intake.operators.eligible-users');
            // Which supervisor records have a platform user yet, and which do not.
            Route::get('/supervisor-identities', [SupervisorIdentityController::class, 'index'])
                ->name('platform.api.admin.intake.supervisor-identities.index');
            Route::get('/supervisor-identities/{id}/deletion-impact', [SupervisorIdentityController::class, 'deletionImpact'])
                ->whereNumber('id')->name('platform.api.admin.intake.supervisor-identities.deletion-impact');

            Route::middleware('2fa.fresh:15')->group(function (): void {
                Route::post('/operators', [IntakeOperatorController::class, 'store'])
                    ->name('platform.api.admin.intake.operators.store');
                Route::patch('/operators/{id}', [IntakeOperatorController::class, 'update'])
                    ->whereNumber('id')->name('platform.api.admin.intake.operators.update');
                Route::delete('/operators/{id}', [IntakeOperatorController::class, 'destroy'])
                    ->whereNumber('id')->name('platform.api.admin.intake.operators.destroy');
                // The whole set of classifications an operator serves, replaced
                // in one transaction. Grants and revokes hierarchy authority.
                Route::put('/operators/{id}/classifications', [IntakeOperatorController::class, 'syncClassifications'])
                    ->whereNumber('id')->name('platform.api.admin.intake.operators.classifications.sync');

                // Supervisor platform identities. Linking attaches a user to
                // the record that already exists; it never replaces it, because
                // every approval it granted names its primary key.
                Route::post('/supervisor-identities/invite', [SupervisorIdentityController::class, 'invite'])
                    ->name('platform.api.admin.intake.supervisor-identities.invite');
                Route::post('/supervisor-identities/{id}/link-user', [SupervisorIdentityController::class, 'linkUser'])
                    ->whereNumber('id')->name('platform.api.admin.intake.supervisor-identities.link-user');
                Route::post('/supervisor-identities/invites/{invite}/resend', [SupervisorIdentityController::class, 'resendInvite'])
                    ->whereNumber('invite')->name('platform.api.admin.intake.supervisor-identities.invites.resend');
                Route::post('/supervisor-identities/{id}/telegram', [SupervisorIdentityController::class, 'linkTelegram'])
                    ->whereNumber('id')->name('platform.api.admin.intake.supervisor-identities.telegram.link');
                Route::delete('/supervisor-identities/{id}/telegram', [SupervisorIdentityController::class, 'unlinkTelegram'])
                    ->whereNumber('id')->name('platform.api.admin.intake.supervisor-identities.telegram.unlink');
                Route::put('/supervisor-identities/{id}/classification', [SupervisorIdentityController::class, 'assignClassification'])
                    ->whereNumber('id')->name('platform.api.admin.intake.supervisor-identities.classification');
                // Deactivate/reactivate is always available. Hard deletion is
                // separately guarded by a locked historical-reference check.
                Route::post('/supervisor-identities/{id}/active', [SupervisorIdentityController::class, 'setActive'])
                    ->whereNumber('id')->name('platform.api.admin.intake.supervisor-identities.active');
                Route::delete('/supervisor-identities/{id}', [SupervisorIdentityController::class, 'destroy'])
                    ->whereNumber('id')->name('platform.api.admin.intake.supervisor-identities.destroy');
            });
        });

    // -- Admin scope ----------------------------------------------------------
    // Layered guards: auth → 2fa.verified → admin.
    // Sensitive write paths additionally require fresh 2FA.
    Route::prefix('admin')
        ->middleware(['auth', '2fa.verified', 'admin'])
        ->group(function (): void {
            Route::get('/users', [UsersController::class, 'index'])
                ->name('platform.api.admin.users.index');

            Route::get('/users/{id}', [UsersController::class, 'show'])
                ->whereNumber('id')
                ->name('platform.api.admin.users.show');
            // What deleting would refuse on, remove and retire — counts only.
            Route::get('/users/{id}/deletion-impact', [UsersController::class, 'deletionImpact'])
                ->whereNumber('id')
                ->name('platform.api.admin.users.deletion-impact');

            Route::get('/users/{id}/extension-tokens', [ExtensionTokensController::class, 'adminIndexForUser'])
                ->whereNumber('id')
                ->name('platform.api.admin.users.tokens');
            Route::get('/users/{id}/explicit-permissions', [ExplicitPermissionController::class, 'index'])
                ->whereNumber('id')->name('platform.api.admin.users.explicit-permissions.index');

            // «إدارة الأدوار والصلاحيات» — reads. Any administrator may look;
            // the services decide who may change anything
            // (`platform.permissions.manage`, held by name).
            Route::get('/access/catalog', [AccessController::class, 'catalog'])
                ->name('platform.api.admin.access.catalog');
            Route::get('/access/roles', [AccessController::class, 'roles'])
                ->name('platform.api.admin.access.roles.index');
            Route::get('/access/users/{id}', [AccessController::class, 'user'])
                ->whereNumber('id')->name('platform.api.admin.access.users.show');

            Route::get('/audit', [AuditController::class, 'index'])
                ->name('platform.api.admin.audit.index');

            /*
             * System Logs. Read-only, and the file is never named by the
             * client — `LogFileCatalog` enumerates what may be opened and
             * the browser sends an opaque id back.
             *
             * Admin-only for the same reason the audit log is: the log is
             * unscoped by branch and contains whatever every past version
             * of this application chose to write.
             */
            Route::get('/system-logs/files', [SystemLogController::class, 'files'])
                ->name('platform.api.admin.system-logs.files');

            Route::get('/system-logs/entries', [SystemLogController::class, 'entries'])
                ->name('platform.api.admin.system-logs.entries');

            Route::get('/analytics', [AnalyticsController::class, 'show'])
                ->name('platform.api.admin.analytics');

            Route::get('/code-requests', [CodeRequestsController::class, 'index'])
                ->name('platform.api.admin.code-requests.index');

            // Starlink account access (per-user allow-list).
            // List is read-only, gated by admin only. Writes go behind
            // 2fa.fresh:15 in the inner group below.
            Route::get('/starlink/users/{user}/accounts',
                [StarlinkAccountAccessController::class, 'index'])
                ->whereNumber('user')
                ->name('platform.api.admin.starlink.accounts.index');

            // Intake bot — admin reads.
            Route::get('/intake/groups', [IntakeGroupController::class, 'index'])
                ->name('platform.api.admin.intake.groups.index');
            Route::get('/intake/parties', [IntakePartyController::class, 'index'])
                ->name('platform.api.admin.intake.parties.index');
            Route::get('/intake/party-supervisors', [IntakePartySupervisorController::class, 'index'])
                ->name('platform.api.admin.intake.party-supervisors.index');
            Route::get('/intake/submissions', [IntakeSubmissionController::class, 'index'])
                ->name('platform.api.admin.intake.submissions.index');
            Route::get('/intake/operations', [IntakeOperationsController::class, 'show'])
                ->name('platform.api.admin.intake.operations.show');
            Route::get('/intake/activations', [ActivationOperationsController::class, 'index'])
                ->name('platform.api.admin.intake.activations.index');
            Route::get('/intake/inventory-readiness', [ActivationOperationsController::class, 'inventoryReadiness'])
                ->name('platform.api.admin.intake.inventory-readiness');
            Route::get('/intake/activations/{id}', [ActivationOperationsController::class, 'show'])
                ->whereNumber('id')->name('platform.api.admin.intake.activations.show');
            Route::get('/accounts/pending-classifications', [PendingClassificationController::class, 'index'])
                ->name('platform.api.admin.accounts.pending-classifications.index');
            Route::get('/intake/announcements', [IntakeAnnouncementController::class, 'index'])
                ->name('platform.api.admin.intake.announcements.index');
            Route::get('/intake/announcements/{id}/deliveries', [IntakeAnnouncementController::class, 'deliveries'])
                ->whereNumber('id')->name('platform.api.admin.intake.announcements.deliveries');
            Route::get('/intake/announcements/{id}/runs', [IntakeAnnouncementController::class, 'runs'])
                ->whereNumber('id')->name('platform.api.admin.intake.announcements.runs');
            Route::get('/intake/announcements/eligible-users', [IntakeAnnouncementController::class, 'eligibleUsers'])
                ->name('platform.api.admin.intake.announcements.eligible-users');
            // A read, so not behind fresh 2FA: it counts an audience and sends nothing.
            Route::post('/intake/announcements/audience-preview', [IntakeAnnouncementController::class, 'preview'])
                ->name('platform.api.admin.intake.announcements.audience-preview');
            Route::get('/intake/bot-settings/admins', [IntakeBotSettingsController::class, 'index'])
                ->name('platform.api.admin.intake.bot-settings.index');
            Route::get('/intake/bot-settings/destinations', [IntakeBotSettingsController::class, 'destinations'])
                ->name('platform.api.admin.intake.bot-settings.destinations');
            // A bot's maintenance state: the administrator's switch and
            // whether the server forces it (2026-10-22). Only the bots
            // `BotRuntimeMaintenance::CONTROLLABLE` names.
            Route::get('/telegram/bots/{bot}/maintenance', [TelegramBotMaintenanceController::class, 'show'])
                ->whereIn('bot', BotRuntimeMaintenance::CONTROLLABLE)
                ->name('platform.api.admin.telegram.maintenance.show');

            // Extensions CRUD. Read paths require admin only; writes
            // require fresh 2FA below.
            Route::get('/extensions', [ExtensionsAdminController::class, 'index'])
                ->name('platform.api.admin.extensions.index');
            Route::get('/extensions/{id}', [ExtensionsAdminController::class, 'show'])
                ->whereNumber('id')
                ->name('platform.api.admin.extensions.show');

            // Platform help-links — admin read.
            Route::get('/help-links', [HelpLinksAdminController::class, 'index'])
                ->name('platform.api.admin.help-links.index');

            Route::middleware('2fa.fresh:15')->group(function (): void {
                Route::patch('/users/{id}', [UsersController::class, 'update'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.users.update');

                Route::post('/users/{id}/revoke-all-tokens', [UsersController::class, 'revokeAllTokens'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.users.tokens.revoke-all');

                Route::post('/users/{id}/disable', [UsersController::class, 'disable'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.users.disable');

                Route::post('/users/{id}/enable', [UsersController::class, 'enable'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.users.enable');

                Route::post('/users/{id}/reset-password', [UsersController::class, 'resetPassword'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.users.reset-password');

                Route::post('/users/{id}/reset-2fa', [UsersController::class, 'reset2FA'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.users.reset-2fa');

                Route::post('/users/invite', [UsersController::class, 'invite'])
                    ->name('platform.api.admin.users.invite');

                Route::post('/users/{id}/telegram', [UsersController::class, 'linkTelegram'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.users.telegram.link');

                Route::delete('/users/{id}/telegram', [UsersController::class, 'unlinkTelegram'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.users.telegram.unlink');

                Route::delete('/users/{id}', [UsersController::class, 'destroy'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.users.destroy');
                Route::post('/users/{id}/explicit-permissions', [ExplicitPermissionController::class, 'store'])
                    ->whereNumber('id')->name('platform.api.admin.users.explicit-permissions.store');
                Route::delete('/users/{id}/explicit-permissions', [ExplicitPermissionController::class, 'destroy'])
                    ->whereNumber('id')->name('platform.api.admin.users.explicit-permissions.destroy');

                // Roles and per-person overrides — writes.
                Route::post('/access/roles', [AccessController::class, 'storeRole'])
                    ->name('platform.api.admin.access.roles.store');
                Route::patch('/access/roles/{role}', [AccessController::class, 'updateRole'])
                    ->where('role', '[a-z][a-z0-9_]{0,31}')->name('platform.api.admin.access.roles.update');
                Route::put('/access/roles/{role}/permissions', [AccessController::class, 'syncRolePermissions'])
                    ->where('role', '[a-z][a-z0-9_]{0,31}')->name('platform.api.admin.access.roles.permissions');
                Route::delete('/access/roles/{role}', [AccessController::class, 'destroyRole'])
                    ->where('role', '[a-z][a-z0-9_]{0,31}')->name('platform.api.admin.access.roles.destroy');
                Route::put('/access/users/{id}/permission-overrides', [AccessController::class, 'setOverride'])
                    ->whereNumber('id')->name('platform.api.admin.access.users.overrides');

                Route::delete('/extension-tokens/{id}', [ExtensionTokensController::class, 'adminDestroy'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.tokens.destroy');

                Route::post('/extensions', [ExtensionsAdminController::class, 'store'])
                    ->name('platform.api.admin.extensions.store');
                Route::put('/extensions/{id}', [ExtensionsAdminController::class, 'update'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.extensions.update');
                Route::delete('/extensions/{id}', [ExtensionsAdminController::class, 'destroy'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.extensions.destroy');

                // Platform help-links — admin write.
                Route::post('/help-links', [HelpLinksAdminController::class, 'store'])
                    ->name('platform.api.admin.help-links.store');
                Route::patch('/help-links/{id}', [HelpLinksAdminController::class, 'update'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.help-links.update');
                Route::delete('/help-links/{id}', [HelpLinksAdminController::class, 'destroy'])
                    ->whereNumber('id')
                    ->name('platform.api.admin.help-links.destroy');
                Route::post('/accounts/pending-classifications/map', [PendingClassificationController::class, 'map'])
                    ->middleware('throttle:10,1')->name('platform.api.admin.accounts.pending-classifications.map');

                // Starlink account access — write paths.
                Route::post('/starlink/users/{user}/accounts',
                    [StarlinkAccountAccessController::class, 'store'])
                    ->whereNumber('user')
                    ->name('platform.api.admin.starlink.accounts.store');
                Route::delete('/starlink/users/{user}/accounts/{access}',
                    [StarlinkAccountAccessController::class, 'destroy'])
                    ->whereNumber('user')->whereNumber('access')
                    ->name('platform.api.admin.starlink.accounts.destroy');

                // Intake bot — groups writes.
                Route::post('/intake/groups', [IntakeGroupController::class, 'store'])
                    ->name('platform.api.admin.intake.groups.store');
                Route::patch('/intake/groups/{id}', [IntakeGroupController::class, 'update'])
                    ->whereNumber('id')->name('platform.api.admin.intake.groups.update');
                Route::delete('/intake/groups/{id}', [IntakeGroupController::class, 'destroy'])
                    ->whereNumber('id')->name('platform.api.admin.intake.groups.destroy');

                // Intake bot — parties writes.
                Route::post('/intake/parties', [IntakePartyController::class, 'store'])
                    ->name('platform.api.admin.intake.parties.store');
                Route::patch('/intake/parties/{id}', [IntakePartyController::class, 'update'])
                    ->whereNumber('id')->name('platform.api.admin.intake.parties.update');
                Route::delete('/intake/parties/{party}/operators/{operator}', [IntakePartyController::class, 'removeOperator'])
                    ->whereNumber('party')->whereNumber('operator')->name('platform.api.admin.intake.parties.operators.destroy');
                Route::delete('/intake/parties/{id}', [IntakePartyController::class, 'destroy'])
                    ->whereNumber('id')->name('platform.api.admin.intake.parties.destroy');

                // Intake bot — party supervisor writes.
                Route::post('/intake/party-supervisors', [IntakePartySupervisorController::class, 'store'])
                    ->name('platform.api.admin.intake.party-supervisors.store');
                Route::patch('/intake/party-supervisors/{id}', [IntakePartySupervisorController::class, 'update'])
                    ->whereNumber('id')->name('platform.api.admin.intake.party-supervisors.update');
                Route::delete('/intake/party-supervisors/{id}', [IntakePartySupervisorController::class, 'destroy'])
                    ->whereNumber('id')->name('platform.api.admin.intake.party-supervisors.destroy');

                // Senders are written only through «المرسلون» (/senders,
                // `SenderManagementController`); the second, older writer
                // here was retired on 2026-10-16.

                // Activation recovery — explicit permission is also checked inside services.
                Route::post('/intake/activations/{id}/recover-allocation', [ActivationOperationsController::class, 'recoverAllocation'])
                    ->whereNumber('id')->middleware('throttle:12,1')->name('platform.api.admin.intake.activations.recover-allocation');
                Route::post('/intake/activations/{id}/deliveries/{destination}/retry', [ActivationOperationsController::class, 'retryDelivery'])
                    ->whereNumber('id')->whereIn('destination', ['activation', 'billing'])->middleware('throttle:12,1')->name('platform.api.admin.intake.activations.deliveries.retry');
                Route::post('/intake/activations/{id}/deliveries/{delivery}/reconcile', [ActivationOperationsController::class, 'reconcile'])
                    ->whereNumber('id')->whereNumber('delivery')->middleware('throttle:12,1')->name('platform.api.admin.intake.activations.deliveries.reconcile');
                Route::post('/intake/activations/{id}/completion/{delivery}/retry', [ActivationOperationsController::class, 'retryCompletion'])
                    ->whereNumber('id')->whereNumber('delivery')->middleware('throttle:12,1')->name('platform.api.admin.intake.activations.completion.retry');
                Route::post('/intake/activations/{id}/completion/{delivery}/reconcile', [ActivationOperationsController::class, 'reconcileCompletion'])
                    ->whereNumber('id')->whereNumber('delivery')->middleware('throttle:12,1')->name('platform.api.admin.intake.activations.completion.reconcile');
                Route::post('/intake/activations/{id}/prompts/{prompt}/recover', [ActivationOperationsController::class, 'recoverPrompt'])
                    ->whereNumber('id')->whereNumber('prompt')->middleware('throttle:12,1')->name('platform.api.admin.intake.activations.prompts.recover');

                // Intake bot — bot settings.
                Route::post('/intake/bot-settings/admins', [IntakeBotSettingsController::class, 'store'])
                    ->name('platform.api.admin.intake.bot-settings.store');
                Route::patch('/intake/bot-settings/admins/{id}', [IntakeBotSettingsController::class, 'update'])
                    ->whereNumber('id')->name('platform.api.admin.intake.bot-settings.update');
                Route::delete('/intake/bot-settings/admins/{id}', [IntakeBotSettingsController::class, 'destroy'])
                    ->whereNumber('id')->name('platform.api.admin.intake.bot-settings.destroy');
                Route::put('/intake/bot-settings/destinations', [IntakeBotSettingsController::class, 'updateDestinations'])
                    ->name('platform.api.admin.intake.bot-settings.destinations.update');
                // «إيقاف البوت مؤقتًا» / «إعادة تشغيل البوت»: the runtime
                // maintenance switch. It can only add maintenance; the
                // server's variables are never lifted from here.
                Route::put('/telegram/bots/{bot}/maintenance', [TelegramBotMaintenanceController::class, 'update'])
                    ->whereIn('bot', BotRuntimeMaintenance::CONTROLLABLE)
                    ->name('platform.api.admin.telegram.maintenance.update');

                // Intake bot — announcements.
                Route::post('/intake/announcements', [IntakeAnnouncementController::class, 'store'])
                    ->name('platform.api.admin.intake.announcements.store');
                Route::post('/intake/announcements/{id}/test', [IntakeAnnouncementController::class, 'sendTest'])
                    ->whereNumber('id')->name('platform.api.admin.intake.announcements.test');
                Route::patch('/intake/announcements/{id}', [IntakeAnnouncementController::class, 'update'])
                    ->whereNumber('id')->name('platform.api.admin.intake.announcements.update');
                // Send, or send again: every press is a new run (2026-10-16).
                Route::post('/intake/announcements/{id}/runs', [IntakeAnnouncementController::class, 'startRun'])
                    ->whereNumber('id')->name('platform.api.admin.intake.announcements.runs.store');

                // Intake bot — submission status/note update.
                Route::patch('/intake/submissions/{id}', [IntakeSubmissionController::class, 'update'])
                    ->whereNumber('id')->name('platform.api.admin.intake.submissions.update');
                Route::delete('/intake/submissions/{id}', [IntakeSubmissionController::class, 'destroy'])
                    ->whereNumber('id')->name('platform.api.admin.intake.submissions.destroy');
            });
        });
});

// -- SPA shell ---------------------------------------------------------------
//
// Module routes (registered by the ModuleRegistry under /tools/{module-key}/*)
// are loaded first and win over this catch-all when they exist. The Starlink
// module currently registers no web routes, so /tools/starlink falls through
// here to the React SPA — which renders the Extensions Hub page on that URL.
//
Route::get('/{any?}', AppShellController::class)
    ->where('any', '^(?!api/|sanctum/|healthz$).*$');
