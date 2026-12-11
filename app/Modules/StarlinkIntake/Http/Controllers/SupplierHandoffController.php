<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StarlinkIntake\Exceptions\SupplierHandoffRefused;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterProjector;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 *  POST /api/platform/requests/{id}/supplier-handoff
 *  {reason: payment_due|other, reason_text?, revision}
 *  POST /api/platform/requests/{id}/supplier-handoff/withdraw
 *  {handoff_id, revision}
 *
 * «إحالة للمورد» from the Request Center's assigned view. The route is behind
 * a verified session and fresh 2FA; the decision — this person is an active
 * Operator, the request is theirs, still pending and actionable, at the
 * revision they saw, not already with the supplier — is made in
 * `SupplierHandoffService` under the request's row lock. Answers the
 * Operator's projection of the request, as the status change does.
 */
final class SupplierHandoffController extends Controller
{
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'request_not_found' => 404,
        'state_conflict' => 409,
        'stale_action' => 409,
        'supplier_destination_missing' => 409,
        'validation_error' => 422,
    ];

    public function __construct(
        private readonly RequestCenterService $centre,
        private readonly RequestCenterProjector $projector,
        private readonly SupplierHandoffService $handoffs,
    ) {}

    public function store(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reason' => ['required', 'string', Rule::in(IntakeSupplierHandoff::REASONS)],
            'reason_text' => ['nullable', 'string', 'max:'.SupplierHandoffService::REASON_TEXT_MAX],
            'revision' => ['required', 'integer', 'min:0'],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'code' => 'validation_error',
                'message' => __('platform.validation_error'),
                'errors' => $validator->errors(),
            ], 422);
        }
        $data = $validator->validated();

        /** @var User $actor */
        $actor = $request->user();
        $operator = $this->centre->activeOperator($actor);
        if ($operator === null) {
            return $this->fail('permission_denied');
        }

        try {
            $handoff = $this->handoffs->create(
                $actor,
                $operator,
                $id,
                (string) $data['reason'],
                isset($data['reason_text']) ? (string) $data['reason_text'] : null,
                (int) $data['revision'],
            );
        } catch (SupplierHandoffRefused $refused) {
            if ($refused->reason === 'card_number') {
                // Named, so the page can say WHY: a card number is never taken.
                return response()->json([
                    'code' => 'validation_error',
                    'message' => __('platform.validation_error'),
                    'errors' => ['reason_text' => ['card_number']],
                ], 422);
            }

            return $this->fail($refused->codeName);
        }

        $submission = $handoff->submission()->firstOrFail();

        return response()->json([
            'request' => $this->projector->forOperator(
                $submission,
                $this->centre->operatorRowCapabilities($submission, $this->handoffs->supplierDestinationReady()),
            ),
        ], 201);
    }

    /**
     *  POST /api/platform/requests/{id}/supplier-handoff/withdraw
     *  {handoff_id, revision}
     *
     * «إلغاء الإحالة للمورد» — the same authority as creating one, decided
     * again in `SupplierHandoffService::withdraw()` under the request's row
     * lock. `handoff_id` is the handoff the page showed, so a question that was
     * answered — or replaced by another — since is refused rather than a
     * different one withdrawn. Answers the Operator's projection, actionable
     * again.
     */
    public function withdraw(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'handoff_id' => ['required', 'integer', 'min:1'],
            'revision' => ['required', 'integer', 'min:0'],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'code' => 'validation_error',
                'message' => __('platform.validation_error'),
                'errors' => $validator->errors(),
            ], 422);
        }
        $data = $validator->validated();

        /** @var User $actor */
        $actor = $request->user();
        $operator = $this->centre->activeOperator($actor);
        if ($operator === null) {
            return $this->fail('permission_denied');
        }

        try {
            $handoff = $this->handoffs->withdraw($actor, $operator, $id, (int) $data['handoff_id'], (int) $data['revision']);
        } catch (SupplierHandoffRefused $refused) {
            return $this->fail($refused->codeName);
        }

        $submission = $handoff->submission()->firstOrFail();

        return response()->json([
            'request' => $this->projector->forOperator(
                $submission,
                $this->centre->operatorRowCapabilities($submission, $this->handoffs->supplierDestinationReady()),
            ),
        ]);
    }

    private function fail(string $code): JsonResponse
    {
        return response()->json(['code' => $code], self::ERROR_STATUS[$code] ?? 422);
    }
}
