<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use App\Modules\StarlinkHelper\Http\Requests\ClaimPlanChangeExecutionRequest;
use App\Modules\StarlinkHelper\Http\Requests\ReportPlanChangeExecutionRequest;
use App\Modules\StarlinkHelper\Http\Responses\UnresolvedOperationsTarget;
use App\Modules\StarlinkHelper\Services\Operations\BillingTargetResolver;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAuthorizer;
use App\Modules\StarlinkIntake\Exceptions\PlanChangeExecutionRefused;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeExecutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * «تغيير الباقة»: the claim the Extension needs BEFORE its one Starlink write,
 * and the result it reports after.
 *
 * Not a generic `request → execute`: the account is the one the page's own
 * evidence names, resolved exactly as account-context resolves it, and the
 * request must be an open plan change filed against THAT account, visible to
 * this person exactly where account-context would have shown it
 * (`canSee`, full projection). Every way a request is not claimable answers
 * the same, so a reference cannot be probed for. The person is put through
 * `starlink-operations.use`, like every operations route.
 */
final class PlanChangeExecutionController extends Controller
{
    public function claim(
        ClaimPlanChangeExecutionRequest $request,
        OperationsAuthorizer $authorizer,
        BillingTargetResolver $targets,
        AccountCapabilities $capabilities,
        PlanChangeExecutionService $executions,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $authorizer->mayOperate($user)) {
            return response()->json(['code' => OperationsAuthorizer::ERR_FORBIDDEN, 'message' => __('platform.admin.forbidden')], 403);
        }

        $account = $targets->resolve(
            $user,
            $request->aliasEmails(),
            ProviderDeviceIdentity::fromRequest((array) $request->validated()),
        );
        if (is_string($account)) {
            return UnresolvedOperationsTarget::for($account);
        }

        // Where account-context would not have named the request, it is not
        // this person's to execute — with the same answer as any refusal.
        if (! $authorizer->canSee($user, (int) $account->getKey()) || $capabilities->isRestricted($user)) {
            return $this->refused(PlanChangeExecutionService::NOT_CLAIMABLE, 'not_visible');
        }

        try {
            $execution = $executions->claim(
                $user,
                $account,
                (string) $request->validated('request_reference'),
                (int) $request->validated('command_revision'),
                $request->validated('current_package'),
                $request->validated('target_package'),
                (string) $request->validated('current_product_id'),
                (string) $request->validated('target_product_id'),
                $request->validated('current_product_description'),
                $request->validated('target_product_description'),
                (string) $request->validated('service_line_id'),
                (string) $request->validated('subscription_reference_id'),
                $request->has('current_plan_id') ? (int) $request->validated('current_plan_id') : null,
                $request->has('target_plan_id') ? (int) $request->validated('target_plan_id') : null,
                (array) ($request->validated('eligibility') ?? []),
            );
        } catch (PlanChangeExecutionRefused $refused) {
            return $this->refused($refused->codeName, $refused->reason);
        }

        return response()->json(['execution' => $this->present($execution)], 201);
    }

    public function report(
        ReportPlanChangeExecutionRequest $request,
        string $execution,
        OperationsAuthorizer $authorizer,
        PlanChangeExecutionService $executions,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $authorizer->mayOperate($user)) {
            return response()->json(['code' => OperationsAuthorizer::ERR_FORBIDDEN, 'message' => __('platform.admin.forbidden')], 403);
        }

        $details = (array) ($request->validated('details') ?? []);
        try {
            $reported = $executions->report(
                $user,
                $execution,
                (string) $request->validated('outcome'),
                isset($details['http_status']) ? (int) $details['http_status'] : null,
                array_values(array_map('strval', (array) ($details['provider_error_codes'] ?? []))),
            );
        } catch (PlanChangeExecutionRefused $refused) {
            return $this->refused($refused->codeName, $refused->reason);
        }

        return response()->json(['execution' => $this->present($reported)]);
    }

    /** @return array<string,mixed> */
    private function present(IntakePlanChangeExecution $execution): array
    {
        return [
            'id' => $execution->public_id,
            'correlation_id' => $execution->correlation_id,
            'state' => $execution->state,
            'request_reference' => $execution->submission_reference,
            'command_revision' => $execution->command_revision,
            'current_package' => $execution->current_package,
            'target_package' => $execution->target_package,
            ...($execution->target_plan_id === null ? [] : [
                'current_plan_id' => $execution->current_plan_id,
                'target_plan_id' => $execution->target_plan_id,
            ]),
            // What a data-block grant lets the worker write — the
            // configuration's blocks, never the client's (2026-10-31).
            ...(! $execution->isDataBlock() ? [] : ['data_blocks' => [
                'kind' => $execution->execution_kind,
                'base_product_id' => $execution->target_product_id,
                'data_pool_id' => $execution->data_pool_id,
                'blocks' => $execution->target_blocks,
            ]]),
            'lease_seconds' => IntakePlanChangeExecution::LEASE_SECONDS,
        ];
    }

    private function refused(string $code, string $reason): JsonResponse
    {
        return match ($code) {
            PlanChangeExecutionService::EXECUTION_EXISTS => response()->json([
                'code' => $code,
                'message' => 'This request is already being, or has been, carried out on Starlink. Nothing was granted.',
                // Only after every check the claimant passed: how the request is held.
                'hold' => in_array($reason, ['in_progress', 'unresolved', 'scheduled', 'verified'], true) ? $reason : 'in_progress',
            ], 409),
            PlanChangeExecutionService::NOT_FOUND => response()->json(['code' => $code, 'message' => 'No such execution.'], 404),
            // Decided from the products alone, before any request is read, so
            // it says nothing about a request. (Reached only once the account
            // resolved and is visible — what account-context already says.)
            PlanChangeExecutionService::PRODUCT_NOT_TRUSTED => response()->json([
                'code' => $code,
                'message' => 'A product this write names is not one LEVANT knows by id. Nothing was granted.',
                'product' => $reason === 'current_product' ? 'current' : 'target',
            ], 422),
            PlanChangeExecutionService::STATE_CONFLICT => response()->json(['code' => $code, 'message' => 'This result does not follow the execution\'s current state.'], 409),
            // Automated plan-change writes are turned off at the master
            // kill-switch. A distinct code so the panel says "complete by hand",
            // not a transient "try again": nothing is granted until an owner
            // turns the switch back on.
            PlanChangeExecutionService::AUTOMATION_DISABLED => response()->json([
                'code' => $code,
                'message' => 'Automated plan-change execution is turned off. Nothing was granted; complete the request by hand.',
            ], 409),
            default => response()->json([
                'code' => PlanChangeExecutionService::NOT_CLAIMABLE,
                'message' => 'This request may not be carried out on Starlink now. Nothing was granted.',
            ], 409),
        };
    }
}
