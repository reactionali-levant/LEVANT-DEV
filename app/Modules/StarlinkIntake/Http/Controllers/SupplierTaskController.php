<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StarlinkIntake\Exceptions\SupplierTaskRefused;
use App\Modules\StarlinkIntake\Models\IntakeSupplierTask;
use App\Modules\StarlinkIntake\Models\IntakeSupplierTaskDelivery;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterService;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskCopy;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 *  GET  /api/platform/requests/supplier-tasks?page=
 *  POST /api/platform/requests/supplier-tasks  {identifier, type, note?}
 *  POST /api/platform/requests/supplier-tasks/{id}/withdraw
 *
 * «طلبات المورد» on the Request Center: what the Operator's Classifications
 * have asked the supplier, and a new one. Reads need a verified session;
 * creating one needs fresh 2FA as well. The decision — this person is an
 * active Operator, the device resolves inside a Classification they operate,
 * nothing identical is already waiting — is `SupplierTaskService`'s, under
 * the Operator's row lock; the Operator bot's «/مورد» ends in the same call.
 * Withdrawing one is the same authority, also behind fresh 2FA.
 */
final class SupplierTaskController extends Controller
{
    private const PER_PAGE = 25;

    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'account_not_matched' => 404,
        'supplier_task_not_found' => 404,
        'supplier_task_exists' => 409,
        'state_conflict' => 409,
        'supplier_destination_missing' => 409,
        'validation_error' => 422,
        // As «تقديم طلب» answers with the flag off.
        'entity_bound_disabled' => 503,
    ];

    public function __construct(
        private readonly RequestCenterService $centre,
        private readonly OperatorHierarchyScopeResolver $scope,
        private readonly SupplierTaskService $tasks,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), ['page' => ['sometimes', 'integer', 'min:1']]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        /** @var User $actor */
        $actor = $request->user();
        if ($this->centre->activeOperator($actor) === null) {
            return $this->fail('permission_denied');
        }

        // The Classifications the Operator holds — retired ones too, so the
        // history of a branch retired last week is still readable — plus an
        // OPEN task on an account that has since moved into a Classification
        // they operate: it is what answers `supplier_task_exists` for that
        // account, and the one Operator who can now withdraw it must see it.
        $held = $this->scope->heldClassificationIdsFor($actor);
        $operated = $this->scope->classificationIdsFor($actor);
        $page = IntakeSupplierTask::query()
            ->with(['requestedBy:id,name', 'decidedBy:id,name', 'deliveries', 'account:id,classification_id'])
            ->where(fn ($q) => $q->whereIn('classification_id', $held)
                ->orWhere(fn ($open) => $open->where('status', IntakeSupplierTask::STATUS_OPEN)
                    ->whereHas('account', fn ($account) => $account->whereIn('classification_id', $operated))))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', (int) ($validator->validated()['page'] ?? 1));

        return response()->json([
            'items' => array_map(fn (IntakeSupplierTask $task): array => $this->present($task, $held, $operated), $page->items()),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
            'capabilities' => ['can_create' => $this->tasks->supplierDestinationReady()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'identifier' => ['required', 'string', 'max:64'],
            'type' => ['required', 'string', Rule::in(IntakeSupplierTask::TYPES)],
            'note' => ['nullable', 'string', 'max:'.SupplierTaskCopy::NOTE_MAX],
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }
        $data = $validator->validated();

        /** @var User $actor */
        $actor = $request->user();

        try {
            $task = $this->tasks->createByIdentifier(
                $actor,
                (string) $data['identifier'],
                (string) $data['type'],
                isset($data['note']) ? (string) $data['note'] : null,
                SupplierTaskService::CHANNEL_WEB,
            );
        } catch (SupplierTaskRefused $refused) {
            if ($refused->reason === 'card_number') {
                // Named, so the page can say WHY: a card number is never taken.
                return $this->validationError(['note' => ['card_number']]);
            }

            return $this->fail($refused->codeName);
        }

        $task->load(['requestedBy:id,name', 'decidedBy:id,name', 'deliveries', 'account:id,classification_id']);

        return response()->json(['task' => $this->present($task, $this->scope->heldClassificationIdsFor($actor), $this->scope->classificationIdsFor($actor))], 201);
    }

    /**
     * «سحب الطلب» — an open task ended without the supplier. Decided again in
     * `SupplierTaskService::withdraw()` under the Operator's and the task's
     * row locks; the id is the task's public id, never its key.
     */
    public function withdraw(Request $request, string $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            $task = $this->tasks->withdraw($actor, $id, SupplierTaskService::CHANNEL_WEB);
        } catch (SupplierTaskRefused $refused) {
            return $this->fail($refused->codeName);
        }

        $task->load(['requestedBy:id,name', 'decidedBy:id,name', 'deliveries', 'account:id,classification_id']);

        return response()->json(['task' => $this->present($task, $this->scope->heldClassificationIdsFor($actor), $this->scope->classificationIdsFor($actor))]);
    }

    /**
     * @param  list<int>  $held  the Classifications the actor holds, retired included
     * @param  list<int>  $operated  the active ones they operate
     * @return array<string,mixed>
     */
    private function present(IntakeSupplierTask $task, array $held, array $operated): array
    {
        return [
            'id' => $task->public_id,
            'type' => $task->type,
            'status' => $task->status,
            'account_number' => $task->account_number,
            'note' => $task->note,
            'outcome_note' => $task->outcome_note,
            'requested_by' => $task->requestedBy?->name,
            'requested_at' => $task->created_at?->toIso8601String(),
            'decided_by' => $task->decidedBy?->name,
            'decided_at' => $task->decided_at?->toIso8601String(),
            // Whether the card reached the supplier's group. No token, chat or
            // message id leaves the server.
            'supplier_delivery' => $task->deliveries
                ->firstWhere('recipient', IntakeSupplierTaskDelivery::TO_SUPPLIER)?->status,
            // A hint, by `SupplierTaskService::mayWithdraw()`'s rule from sets
            // read once per page; `withdraw()` decides again.
            'can_withdraw' => $task->isOpen() && (
                in_array((int) $task->classification_id, $held, true)
                || ($task->account?->classification_id !== null && in_array((int) $task->account->classification_id, $operated, true))
            ),
        ];
    }

    /** @param array<string,mixed> $errors */
    private function validationError(array $errors): JsonResponse
    {
        return response()->json([
            'code' => 'validation_error',
            'message' => __('platform.validation_error'),
            'errors' => $errors,
        ], 422);
    }

    /** The code alone, as the handoff's answers are: the page words it. */
    private function fail(string $code): JsonResponse
    {
        return response()->json(['code' => $code], self::ERROR_STATUS[$code] ?? 409);
    }
}
