<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationSettingsService;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterProjector;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffEligibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Hermes agent's READ window onto its operator work — Phase 1.
 *
 * Hermes reaches the intake lifecycle through the SAME services and scoping the
 * web Request Center and the Telegram bots use; this controller adds no model,
 * status or query of its own. It is authenticated by a bearer token carrying
 * `module.starlink.intake.read` (the device gate) and authorised by the
 * operator identity behind that token: `OperatorHierarchyScopeResolver` resolves
 * the operator, and both actions read EXACTLY the scope
 * `RequestCenterService::assignedWorkQuery()` returns — own plus claimable, the
 * same query the web assigned view uses. There is no `IntakeAuthorizationService`
 * / `operatorCanManage` call here, deliberately: that path has an `is_admin`
 * shortcut, and this read must never hand an admin-operator a wider window than
 * the query gives. For the automated operator that scope is org-wide via
 * `operates_all_classifications`; the resolver, not this controller, grants it.
 *
 * Read-only by construction: there is no claim, write or completion here. The
 * write actions live on `IntakeAgentOperateController`, behind the separate
 * `module.starlink.intake.operate` ability (claim and escalation shipped;
 * execute/complete/convert follow). The autonomous-mode flag is reported so Hermes
 * knows its mode; it gates the (not-yet-built) autonomous worker, never these
 * reads.
 */
final class IntakeAgentController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(
        private readonly OperatorHierarchyScopeResolver $operatorScope,
        private readonly RequestCenterService $centre,
        private readonly RequestCenterProjector $projector,
        private readonly SupplierHandoffEligibility $handoffs,
        private readonly ActivationSettingsService $settings,
        private readonly CommandRegistry $registry,
    ) {}

    /**
     * The agent's work queue: requests it owns, plus the unowned ones it may
     * claim — the same scoping as «طلباتي», org-wide for the automated operator.
     */
    public function index(Request $request): JsonResponse
    {
        $operator = $this->operatorScope->operatorFor($request->user());
        if ($operator === null) {
            return $this->notOperator();
        }

        $filters = $request->validate([
            // One source for the known request types, exactly as the web list,
            // so an unknown `type` is refused rather than silently matching none.
            'type' => ['nullable', Rule::in($this->registry->keys())],
            'status' => ['nullable', 'string', 'max:32'],
            'reference' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $held = $this->operatorScope->heldClassificationIdsFor($request->user());
        $supplierReachable = $this->handoffs->supplierDestinationReady();

        $page = $this->centre->assignedWorkQuery($operator, $held)
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['type']), fn ($q) => $q->where('command', $filters['type']))
            // Same unescaped LIKE as the web assigned view, deliberately — the
            // two surfaces must filter identically, and the parameter is bound,
            // so `%`/`_` are at worst broadening wildcards, never injection.
            ->when(isset($filters['reference']), fn ($q) => $q->where('reference', 'like', '%'.$filters['reference'].'%'))
            ->when(isset($filters['from']), fn ($q) => $q->whereDate('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($q) => $q->whereDate('created_at', '<=', $filters['to']))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $filters['page'] ?? 1);

        return response()->json([
            'requests' => array_map(
                fn (IntakeSubmission $s): array => $this->projector->forOperator(
                    $s,
                    $this->centre->assignedRowCapabilities($s, $supplierReachable),
                ),
                $page->items(),
            ),
            'meta' => $this->meta((bool) ($operator->operates_all_classifications ?? false)) + [
                'total' => $page->total(),
                'page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /**
     * One request, for owner-directed diagnosis — in EXACTLY the scope `index()`
     * returns (own, plus claimable). Resolved through the same
     * `assignedWorkQuery` so there is no wider path here: a request that is
     * another operator's, not operator-work, or in no scope answers the same
     * `request_not_found` as a missing id, so neither an id nor another
     * operator's work can be probed. No admin shortcut — an admin who is also an
     * operator reads only what that operator would.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $operator = $this->operatorScope->operatorFor($request->user());
        if ($operator === null) {
            return $this->notOperator();
        }

        $held = $this->operatorScope->heldClassificationIdsFor($request->user());
        $submission = $this->centre->assignedWorkQuery($operator, $held)->whereKey($id)->first();
        if ($submission === null) {
            return response()->json([
                'code' => 'request_not_found',
                'message' => 'لا يوجد طلب بهذا المعرّف ضمن نطاقك.',
            ], 404);
        }

        $supplierReachable = $this->handoffs->supplierDestinationReady();

        return response()->json([
            'request' => $this->projector->forOperator(
                $submission,
                $this->centre->assignedRowCapabilities($submission, $supplierReachable),
            ),
            'meta' => $this->meta((bool) ($operator->operates_all_classifications ?? false)),
        ]);
    }

    /** @return array{autonomous_enabled:bool,operator_scope:string} */
    private function meta(bool $orgWide): array
    {
        return [
            'autonomous_enabled' => $this->settings->hermesAutonomousEnabled(),
            'operator_scope' => $orgWide ? 'all_classifications' : 'assigned_classifications',
        ];
    }

    /**
     * The ability admitted the token; the identity behind it is not an active
     * operator. Worded `permission_denied` (403) — the SAME code and status the
     * web assigned view (`RequestCenterController::assignedIndex`) returns for
     * "not an active Operator", rather than a second code for one meaning.
     */
    private function notOperator(): JsonResponse
    {
        return response()->json([
            'code' => 'permission_denied',
            'message' => 'هذا الحساب ليس مشغّلاً نشطاً.',
        ], 403);
    }
}
