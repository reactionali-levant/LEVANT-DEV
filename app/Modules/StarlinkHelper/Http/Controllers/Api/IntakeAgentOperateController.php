<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StarlinkIntake\Exceptions\CompletionAccountNotFound;
use App\Modules\StarlinkIntake\Exceptions\SupplierHandoffRefused;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff;
use App\Modules\StarlinkIntake\Services\Claim\RequestClaimService;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeExecutionService;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterProjector;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffService;
use App\Platform\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The Hermes agent's WRITE window onto its operator work — Phase 2.
 *
 * Separate from the read controller so that one stays read-only by construction
 * and this one is reached only by a token carrying
 * `module.starlink.intake.operate` (the write ability), not the read one. Like
 * every agent surface, it adds no lifecycle of its own: `resolveOperator()`
 * resolves the operator identity behind the token and refuses an admin one, then
 * each action delegates to the SAME service a human operator and the Telegram
 * bot use, which holds the row lock, the authority re-check, the audit row and
 * the settlement. The agent and the humans therefore race fairly for the same
 * request.
 *
 * Actions:
 *   - `claim`    → `RequestClaimService` (first-claim-wins, offer-card settlement)
 *   - `escalate` → `SupplierHandoffService::create` (hand the request to the supplier)
 *   - `withdraw` → `SupplierHandoffService::withdraw` (end the agent's own handoff)
 *   - `convert`  → `RequestConversionService::convert` (propose a type change — a
 *                  Supervisor still approves it)
 *   - `complete` → `RequestCompletionService::complete`, but ONLY on verified
 *                  execution evidence (never the agent's own assertion)
 *
 * None of them writes anything on the customer's Starlink line: a claim records
 * ownership, an escalation routes the request to the supplier (who then acts), a
 * withdrawal returns it to the operator, and a conversion only PROPOSES a type
 * change the Classification Supervisor must still approve. Completion is the only
 * one that finalises a request, and it is the one place the agent does MORE than
 * the web operator: the web «تم» trusts the operator's assertion, but the agent
 * may mark a request `done` ONLY against verified execution evidence (today, a
 * verified plan-change execution) — never on its own say-so (owner rule).
 *
 * Conversion is restricted to the non-plan-change targets. A `plan_change`
 * conversion needs a target package from the live catalog and a matched preview
 * — the plan-SELECTION decision, which stays off the agent surface until the
 * gated autonomous path is authorised (DECISIONS.md, 2026-11-01).
 *
 * The escalation reason is `payment_due` ONLY on this surface — no free text.
 * An agent authoring a free-text `other` reason would copy LLM-chosen words,
 * derived from customer text it can read estate-wide, into the supplier's
 * Telegram group, which the channel rule makes unrecallable. A human operator is
 * accountable for that field; the agent is not (DECISIONS.md, 2026-11-01).
 *
 * Ships dormant: pairing never mints the operate ability, so until the audited
 * provisioning command issues one (OPERATIONS.md § 2) nothing reaches here.
 */
final class IntakeAgentOperateController extends Controller
{
    /**
     * The supplier-handoff refusal codes, mapped to HTTP exactly as the web
     * `SupplierHandoffController` maps them — one contract, two transports.
     * `permission_denied` is handled by the controller before the service call,
     * so it is not reached through here.
     */
    private const HANDOFF_ERROR_STATUS = [
        'request_not_found' => 404,
        'state_conflict' => 409,
        'stale_action' => 409,
        'supplier_destination_missing' => 409,
        'validation_error' => 422,
    ];

    /** An Arabic message for each handoff refusal code, so the envelope is whole. */
    private const HANDOFF_ERROR_MESSAGE = [
        'request_not_found' => 'لا يوجد طلب بهذا المعرّف ضمن نطاقك.',
        'state_conflict' => 'لا يمكن تنفيذ هذا الإجراء على الطلب في حالته الحالية.',
        'stale_action' => 'تغيّر الطلب منذ قراءته؛ أعد القراءة ثم حاول مجدداً.',
        'supplier_destination_missing' => 'وجهة المورد غير مهيّأة.',
        'validation_error' => 'تعذّر التحقق من البيانات.',
    ];

    /**
     * The non-plan-change conversion targets the agent may propose (the
     * `RequestConversionService::TARGETS` command strings minus `plan_change`).
     * A client sending any other value — including `plan_change` — is a
     * `validation_error`.
     */
    private const CONVERT_TARGETS = [
        'stopped_device_reactivation',
        'device_stop',
        'device_temporary_stop',
        'fault',
    ];

    /** The two agent-completion evidence refusals (both 409), with Arabic messages. */
    private const COMPLETION_REFUSAL_MESSAGE = [
        'completion_evidence_required' => 'لا يمكن إنهاء تغيير الباقة بنجاح بلا تنفيذ مُتحقَّق؛ نفّذ التغيير وتحقّق منه أولاً.',
        'completion_evidence_unavailable' => 'لا يمكن للوكيل إنهاء هذا النوع من الطلبات بنجاح بعد؛ لا يوجد نموذج دليل تنفيذ له.',
    ];

    public function __construct(
        private readonly OperatorHierarchyScopeResolver $operatorScope,
        private readonly RequestClaimService $claims,
        private readonly RequestCenterService $centre,
        private readonly RequestCenterProjector $projector,
        private readonly SupplierHandoffService $handoffs,
        private readonly RequestConversionService $conversions,
        private readonly RequestCompletionService $completion,
        private readonly PlanChangeExecutionService $executions,
        private readonly IntakeAuthorizationService $authorization,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Claim an unowned request the operator may work — first-claim-wins under
     * the row lock, exactly as «📌 حجز الطلب» on the web. A request that is not
     * this operator's to see or take answers `request_not_found`, so an id
     * cannot be probed; a live race answers `request_already_claimed`.
     */
    public function claim(Request $request, int $id): JsonResponse
    {
        $operator = $this->resolveOperator($request);
        if ($operator instanceof JsonResponse) {
            return $operator;
        }

        ['outcome' => $outcome, 'submission' => $submission] = $this->claims->claim($operator, $id);

        return match ($outcome) {
            RequestClaimService::CLAIMED, RequestClaimService::ALREADY_YOURS => response()->json([
                'request' => $this->project($submission),
            ]),
            RequestClaimService::TAKEN => response()->json([
                'code' => 'request_already_claimed',
                'message' => 'طلبٌ حجزه مشغّلٌ آخر قبلك.',
            ], 409),
            RequestClaimService::NOT_CLAIMABLE => response()->json([
                'code' => 'request_not_claimable',
                'message' => 'هذا الطلب لم يعد متاحاً للحجز.',
            ], 409),
            // FORBIDDEN: a missing id, one outside the operator's scope, or a
            // revoked classification — all the same answer, so a missing and a
            // foreign id cannot be told apart. (A disabled user never reaches
            // here: the strict gate refuses its token with 401 first.) An
            // in-scope-but-not-claimable request answers the 409 above, which
            // does disclose that the id exists in a coarse state — exactly as
            // the web claim does within its classifications.
            default => response()->json([
                'code' => 'request_not_found',
                'message' => 'لا يوجد طلب بهذا المعرّف ضمن نطاقك.',
            ], 404),
        };
    }

    /**
     * Escalate a claimed request to the supplier — «إحالة للمورد» on the web.
     *
     * Delegates whole to `SupplierHandoffService::create`, which decides under
     * the request's row lock that this is the request's OWN operator
     * (`ownedBy` = owner match plus `operatorCanManage`), the request pending and
     * actionable — the Supervisor-approval gate is inside
     * `SupplierHandoffEligibility::stateRefusal` → `isOperatorActionable()` — at
     * the revision the agent read, not already with the supplier, and with no
     * completion outcome staged. Nothing is written on the customer's Starlink
     * line and the request is not completed; it is routed to the supplier, who
     * acts and answers.
     *
     * The reason is `payment_due` only, with no free text — see the class note.
     * `revision` is the request's `command_revision` the agent read (the
     * stale-action guard), so a request that moved since is refused.
     */
    public function escalate(Request $request, int $id): JsonResponse
    {
        $operator = $this->resolveOperator($request);
        if ($operator instanceof JsonResponse) {
            return $operator;
        }

        // `payment_due` ONLY on the agent surface, and no `reason_text`: a
        // free-text `other` reason would carry LLM-authored words to the
        // supplier's Telegram group (see the class note). `create()` still
        // validates the reason against `REASONS` behind this.
        $validator = Validator::make($request->all(), [
            'reason' => ['required', 'string', Rule::in([IntakeSupplierHandoff::REASON_PAYMENT_DUE])],
            'revision' => ['required', 'integer', 'min:0'],
        ]);
        if ($validator->fails()) {
            return $this->validationFailure($validator->errors()->toArray());
        }
        $data = $validator->validated();

        /** @var User $actor */
        $actor = $request->user();

        try {
            $handoff = $this->handoffs->create(
                $actor,
                $operator,
                $id,
                (string) $data['reason'],
                null,
                (int) $data['revision'],
                SupplierHandoffService::CHANNEL_AGENT,
            );
        } catch (SupplierHandoffRefused $refused) {
            return $this->handoffRefusal($refused);
        }

        return response()->json(['request' => $this->project($handoff->submission()->firstOrFail())], 201);
    }

    /**
     * Withdraw the agent's own supplier handoff — «إلغاء الإحالة للمورد».
     *
     * The reverse of `escalate`, so the agent can undo a handoff it filed rather
     * than wait on the supplier. Delegates whole to
     * `SupplierHandoffService::withdraw`, which re-checks the same ownership
     * under the request's row lock and refuses a `handoff_id` that was already
     * decided or replaced. The request is untouched and actionable again when it
     * commits. (A handoff of a request whose ownership was released — e.g. the
     * operator was deactivated — can no longer be withdrawn by anyone; the
     * supplier still resolves it. See OPERATIONS.md § 2.)
     */
    public function withdraw(Request $request, int $id): JsonResponse
    {
        $operator = $this->resolveOperator($request);
        if ($operator instanceof JsonResponse) {
            return $operator;
        }

        $validator = Validator::make($request->all(), [
            'handoff_id' => ['required', 'integer', 'min:1'],
            'revision' => ['required', 'integer', 'min:0'],
        ]);
        if ($validator->fails()) {
            return $this->validationFailure($validator->errors()->toArray());
        }
        $data = $validator->validated();

        /** @var User $actor */
        $actor = $request->user();

        try {
            $handoff = $this->handoffs->withdraw(
                $actor,
                $operator,
                $id,
                (int) $data['handoff_id'],
                (int) $data['revision'],
                SupplierHandoffService::CHANNEL_AGENT,
            );
        } catch (SupplierHandoffRefused $refused) {
            return $this->handoffRefusal($refused);
        }

        return response()->json(['request' => $this->project($handoff->submission()->firstOrFail())]);
    }

    /**
     * Propose a type conversion for a claimed request — the agent equivalent of
     * the Operator bot's «تحويل الطلب». Delegated whole to
     * `RequestConversionService::convert`, which, under the request's row lock,
     * re-checks that this is the request's own operator, the request pending and
     * actionable, at the revision the agent read, and then records the proposal
     * and raises the Classification Supervisor's approval card. A conversion
     * ALWAYS waits for that Supervisor (ConversionResult's contract); this
     * surface never puts a type change into effect on the agent's word alone.
     *
     * `plan_change` is NOT an allowed target here — it needs a catalog package
     * and a matched preview (the gated plan-selection decision). `reason` is the
     * owner-directed justification the Supervisor reads; `revision` is the
     * stale-action guard.
     */
    public function convert(Request $request, int $id): JsonResponse
    {
        $operator = $this->resolveOperator($request);
        if ($operator instanceof JsonResponse) {
            return $operator;
        }

        $validator = Validator::make($request->all(), [
            'target' => ['required', 'string', Rule::in(self::CONVERT_TARGETS)],
            'reason' => ['required', 'string', 'min:'.RequestConversionService::REASON_MIN, 'max:'.RequestConversionService::REASON_MAX],
            'revision' => ['required', 'integer', 'min:0'],
        ]);
        if ($validator->fails()) {
            return $this->validationFailure($validator->errors()->toArray());
        }
        $data = $validator->validated();

        $result = $this->conversions->convert(
            $operator,
            $id,
            (int) $data['revision'],
            (string) $data['target'],
            (string) $data['reason'],
        );

        if ($result->ok()) {
            /** @var IntakeSubmission $submission */
            $submission = $result->submission;
            // Send the Supervisor's approval card now. The conversion planned the
            // durable delivery inside its transaction; the SEND is the caller's
            // duty, exactly as the Operator bot does it (OperatorConversionFlow).
            // Resolved with app() after commit, not injected: IntakeApprovalService
            // → OperatorBotService → the bot flow is a constructor cycle the
            // container cannot build, and a rolled-back conversion must not send.
            // deliverFor() is idempotent (it claims only pending rows), so the
            // 5-minute recovery sweep stays a harmless backstop.
            app(IntakeApprovalService::class)->requestApproval($submission);

            return response()->json(['request' => $this->project($submission)], 201);
        }

        return $this->conversionRefusal((string) $result->refusal);
    }

    /**
     * Finalise a request the agent owns — but ONLY on verified execution
     * evidence, never on the agent's own say-so (owner rule). This is the one
     * place the agent path deliberately does MORE than the web operator path:
     * the web «تم» trusts the operator's assertion and completes a plan change
     * as a MANUAL one, which an automated operator must never do.
     *
     *   - `not_done` (any type): allowed — it records that the operation did NOT
     *     happen (no account write, no false "success"), via the same
     *     `RequestCompletionService` the web uses.
     *   - `done` + `plan_change`: allowed ONLY when a VERIFIED
     *     `IntakePlanChangeExecution` exists for this submission at its current
     *     revision — the output of the existing execute → report →
     *     `confirmFromLiveSync` flow the extension drives. The completion then
     *     reuses the service (which idempotently returns the Data-Entry item the
     *     verification already queued, on the `(submission_id, operation)` unique
     *     key — no duplicate). Without that evidence: `409 completion_evidence_required`.
     *   - `done` + any other type: `409 completion_evidence_unavailable` — their
     *     provider-sync evidence model is a later increment.
     *
     * The service re-checks ownership, pending state, the Supervisor-approval
     * gate and idempotency under the row lock; this method's pre-checks give the
     * agent precise answers and collapse a foreign/out-of-scope id to 404.
     */
    public function complete(Request $request, int $id): JsonResponse
    {
        $operator = $this->resolveOperator($request);
        if ($operator instanceof JsonResponse) {
            return $operator;
        }

        $validator = Validator::make($request->all(), [
            'outcome' => ['required', 'string', Rule::in([IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE])],
            'revision' => ['required', 'integer', 'min:0'],
        ]);
        if ($validator->fails()) {
            return $this->validationFailure($validator->errors()->toArray());
        }
        $data = $validator->validated();
        $outcome = (string) $data['outcome'];
        $revision = (int) $data['revision'];

        // `operatorWork()` so a New Activation (never an operator's) collapses to
        // 404, not a later state code. Not theirs / out of scope / missing are
        // one answer, so an id cannot be probed.
        $submission = IntakeSubmission::query()->operatorWork()->find($id);
        if ($submission === null || ! $this->authorization->operatorMayWork($operator, $submission)) {
            return response()->json(['code' => 'request_not_found', 'message' => 'لا يوجد طلب بهذا المعرّف ضمن نطاقك.'], 404);
        }
        if ((int) $submission->command_revision !== $revision) {
            return response()->json(['code' => 'stale_action', 'message' => 'تغيّر الطلب منذ قراءته؛ أعد القراءة ثم حاول مجدداً.'], 409);
        }
        // A staged completion draft may hold a prior human owner's customer note;
        // the agent must not publish it (the sibling write actions refuse one too).
        if (IntakeCompletionDraft::query()->where('submission_id', $submission->getKey())->exists()) {
            return response()->json(['code' => 'state_conflict', 'message' => 'يوجد مسوّدة إنهاء على الطلب؛ لا يُنهيه الوكيل.'], 409);
        }

        // The evidence gate — the whole reason this endpoint exists. The commit
        // is then bound to THIS revision under the lock, so a conversion racing
        // it cannot turn the evidence into a write for another command.
        $evidence = null;
        if ($outcome === IntakeSubmission::STATUS_DONE) {
            [$code, $evidence] = $this->doneEvidence($submission);
            if ($code !== null) {
                $this->audit->denied('starlink-intake', 'intake.agent.completion_refused', $request->user(), [
                    'submission_id' => $submission->getKey(), 'reason' => $code, 'channel' => 'agent',
                ]);

                return response()->json(['code' => $code, 'message' => self::COMPLETION_REFUSAL_MESSAGE[$code]], 409);
            }
        } elseif ($this->executions->holdFor((int) $submission->getKey()) !== null) {
            // `not_done` must not close a request whose plan-change execution is
            // in flight, unknown or verified: a later sync could still verify it
            // and queue Data Entry for a request the agent just marked not-done.
            return response()->json(['code' => 'state_conflict', 'message' => 'يوجد تنفيذ تغيير باقة قيد المعالجة؛ لا يمكن تعليم الطلب كغير مُنفَّذ الآن.'], 409);
        }

        $auditContext = ['channel' => 'agent'];
        if ($evidence !== null) {
            $auditContext += ['evidence_execution_id' => $evidence->public_id, 'verified_via' => $evidence->verified_via];
        }

        try {
            $completed = $this->completion->complete($operator, $submission, $outcome, $revision, $auditContext);
        } catch (CompletionAccountNotFound) {
            // The account named by the request does not exist; nothing changed —
            // the same answer the web completion gives, so the agent can tell
            // "fix the data" from "retry".
            return response()->json(['code' => 'account_not_matched', 'message' => 'الحساب المرتبط بالطلب غير موجود؛ لم يتغيّر شيء.'], 404);
        } catch (ValidationException $e) {
            return $this->validationFailure($e->errors());
        }

        if ($completed === null) {
            // Nothing to finalise under the lock: finished by an earlier call,
            // awaiting the Supervisor, the revision moved, or no longer
            // actionable. Nothing changed; re-read before retrying.
            return response()->json(['code' => 'state_conflict', 'message' => 'لا يمكن إنهاء الطلب في حالته الحالية.'], 409);
        }

        return response()->json(['request' => $this->project($completed->submission->fresh() ?? $completed->submission)]);
    }

    /**
     * The evidence decision for a `done`: a refusal code (and null execution), or
     * null code and the VERIFIED execution to cite in the audit. Only a plan
     * change is closeable by the agent today, and only against a verified
     * execution for the request's current revision (`verifiedFor`, the one
     * canonical predicate); every other lifecycle `done` waits for its own
     * evidence model.
     *
     * @return array{0:?string,1:?IntakePlanChangeExecution}
     */
    private function doneEvidence(IntakeSubmission $submission): array
    {
        if ((string) $submission->command !== 'plan_change') {
            return ['completion_evidence_unavailable', null];
        }
        $execution = $this->executions->verifiedFor($submission);

        return $execution === null ? ['completion_evidence_required', null] : [null, $execution];
    }

    /**
     * Resolve the operator identity behind the token, or the refusal to send.
     *
     * Every operate action shares two gates, so they live here once, and a
     * denial is audited here so a misprovisioned or stolen token leaves a trail:
     *
     *   1. The token's user must be an active operator — 403 `permission_denied`
     *      otherwise (a valid operate token is the device gate, not the
     *      authorisation; the operator identity is).
     *   2. The user must NOT be an admin. The agent operate surface serves ONLY
     *      the non-interactive service operator (Hermes), which is never an
     *      admin. The lifecycle services gate on `operatorCanManage()`, whose
     *      `is_admin` shortcut bypasses the classification scope entirely — and
     *      these routes have no `2fa.fresh:15`, unlike their web siblings.
     *      Refusing an admin here keeps every write scope equal to the read
     *      scope (held classifications only) and enforces the "Hermes is never
     *      an admin" invariant at runtime; a human admin-operator uses the web
     *      path. `intake:verify-identities` enforces it at provisioning.
     *
     * @return IntakeOperator|JsonResponse the operator, or the refusal to return
     */
    private function resolveOperator(Request $request): IntakeOperator|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $operator = $this->operatorScope->operatorFor($user);
        if ($operator === null) {
            return $this->denied($user, 'not_operator', 'هذا الحساب ليس مشغّلاً نشطاً.');
        }

        if ($user->isAdmin()) {
            return $this->denied($user, 'admin_identity', 'واجهة الوكيل لا تخدم هوية إدارية.');
        }

        return $operator;
    }

    /**
     * Audit a refused agent attempt and answer `403 permission_denied`. The
     * reason tells a misprovisioned operator apart from an admin-identity token;
     * the token itself is never recorded.
     */
    private function denied(User $user, string $reason, string $message): JsonResponse
    {
        $this->audit->denied('starlink-intake', 'intake.agent.denied', $user, [
            'reason' => $reason,
            'channel' => SupplierHandoffService::CHANNEL_AGENT,
        ]);

        return response()->json(['code' => 'permission_denied', 'message' => $message], 403);
    }

    /** The operator's projection of a request, with the agent's row capabilities. */
    private function project(IntakeSubmission $submission): array
    {
        return $this->projector->forOperator(
            $submission,
            $this->centre->assignedRowCapabilities($submission, $this->handoffs->supplierDestinationReady()),
        );
    }

    /** @param array<string,array<int,string>> $errors */
    private function validationFailure(array $errors): JsonResponse
    {
        return response()->json([
            'code' => 'validation_error',
            'message' => __('platform.validation_error'),
            'errors' => $errors,
        ], 422);
    }

    private function handoffRefusal(SupplierHandoffRefused $refused): JsonResponse
    {
        $code = $refused->codeName;

        return response()->json(
            ['code' => $code, 'message' => self::HANDOFF_ERROR_MESSAGE[$code] ?? __('platform.validation_error')],
            self::HANDOFF_ERROR_STATUS[$code] ?? 422,
        );
    }

    /**
     * Map a `RequestConversionService` refusal reason to the shared envelope.
     * `forbidden`/`not_found` collapse to `request_not_found` (so an id cannot be
     * probed); a stale revision is `stale_action`; an invalid target or reason is
     * `validation_error`; every other "cannot convert now" state is
     * `state_conflict`. No new error codes — all four are already registered.
     * One table, so a code's status and message can never drift apart.
     */
    private function conversionRefusal(string $reason): JsonResponse
    {
        [$code, $status, $message] = match ($reason) {
            'forbidden', 'not_found' => ['request_not_found', 404, 'لا يوجد طلب بهذا المعرّف ضمن نطاقك.'],
            'stale' => ['stale_action', 409, 'تغيّر الطلب منذ قراءته؛ أعد القراءة ثم حاول مجدداً.'],
            'invalid_target', 'invalid_reason' => ['validation_error', 422, 'تعذّر التحقق من بيانات التحويل.'],
            default => ['state_conflict', 409, 'لا يمكن تحويل هذا الطلب في حالته الحالية.'],
        };

        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
