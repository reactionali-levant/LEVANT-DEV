<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Services\ClassificationIntakeConfigService;
use App\Modules\StarlinkIntake\Http\Requests\StoreIntakePartySupervisorRequest;
use App\Modules\StarlinkIntake\Http\Requests\UpdateIntakePartySupervisorRequest;
use App\Modules\StarlinkIntake\Http\Resources\IntakePartySupervisorResource;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Deprecated. Kept for the compatibility window only.
 *
 * Every mutation delegates to ClassificationIntakeConfigService, the only writer
 * for a classification's supervisors. There is deliberately no decision-making
 * left here: the rules, the authorization and the audit trail are identical
 * whichever endpoint a client calls, because they are the same code.
 *
 * `party_id` in the request is translated to the classification the party maps
 * to. Removed with the contract release, together with the party column.
 */
final class IntakePartySupervisorController extends Controller
{
    public function __construct(private readonly ClassificationIntakeConfigService $intake) {}

    public function index(Request $request): JsonResponse
    {
        $query = IntakePartySupervisor::query()->orderByDesc('id');

        if ($partyId = $request->query('party_id')) {
            // An unmapped party has no supervisors. Filtering on an impossible
            // id is right: returning everything would be worse than nothing.
            $query->where('classification_id', $this->classificationIdForParty((int) $partyId) ?? 0);
        }

        return response()->json([
            'supervisors' => IntakePartySupervisorResource::collection($query->get()),
        ]);
    }

    public function store(StoreIntakePartySupervisorRequest $request): JsonResponse
    {
        $data = $request->validated();
        $classificationId = $this->classificationIdForParty((int) $data['party_id']);
        if ($classificationId === null) {
            return $this->notFound();
        }

        return $this->delegate($request, $classificationId, function (User $actor, Classification $c) use ($data): array {
            $supervisor = $this->intake->addSupervisor($actor, $c, [
                'name' => $data['name'],
                'telegram_id' => $data['telegram_id'],
            ]);

            if (array_key_exists('is_active', $data) && (bool) $data['is_active'] === false) {
                $supervisor = $this->intake->disableSupervisor($actor, $c, $supervisor->id);
            }

            return ['supervisor' => new IntakePartySupervisorResource($supervisor), 'status' => 201];
        });
    }

    public function update(UpdateIntakePartySupervisorRequest $request, int $id): JsonResponse
    {
        $supervisor = IntakePartySupervisor::query()->find($id);
        if ($supervisor === null) {
            return $this->notFound();
        }

        $data = $request->validated();
        $targetParty = array_key_exists('party_id', $data) ? (int) $data['party_id'] : null;
        unset($data['party_id']);

        $classificationId = $targetParty !== null
            ? $this->classificationIdForParty($targetParty)
            : ($supervisor->classification_id === null ? null : (int) $supervisor->classification_id);

        if ($classificationId === null) {
            return $this->notFound();
        }

        $current = (int) $supervisor->classification_id;

        return $this->delegate($request, $classificationId, function (User $actor, Classification $c) use ($supervisor, $data, $current): array {
            // Moving between classifications is a reassignment, so it goes
            // through the service rather than a direct column write.
            if ($current !== $c->id) {
                $this->intake->moveSupervisor($actor, $c, $supervisor->id);
            }

            return ['supervisor' => new IntakePartySupervisorResource(
                $this->intake->updateSupervisor($actor, $c, $supervisor->id, $data)
            )];
        });
    }

    /**
     * DELETE deactivates. It does not delete, and it never did for a supervisor
     * with history — now it does not for any of them.
     *
     * The URL and the verb are kept so existing clients keep working, but the
     * semantics are "take this supervisor off the rota". A supervisor's primary
     * key is the only record of who approved or rejected each activation
     * request; removing the row would rewrite that history, and it cannot be
     * reconstructed. The response says `deactivated` so a caller cannot mistake
     * the outcome, and keeps `deleted: false` for the clients that read it.
     *
     * Reactivating goes through `PATCH` with `is_active: true`, or the
     * classification's own reactivate endpoint.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $supervisor = IntakePartySupervisor::query()->find($id);
        if ($supervisor === null || $supervisor->classification_id === null) {
            return $this->notFound();
        }

        return $this->delegate($request, (int) $supervisor->classification_id, function (User $actor, Classification $c) use ($id): array {
            return [
                'supervisor' => new IntakePartySupervisorResource(
                    $this->intake->disableSupervisor($actor, $c, $id)
                ),
                'deactivated' => true,
                'deleted' => false,
            ];
        });
    }

    /** @param callable(User, Classification):array<string,mixed> $action */
    private function delegate(Request $request, int $classificationId, callable $action): JsonResponse
    {
        $classification = Classification::query()->find($classificationId);
        $actor = User::query()->find($request->user()?->id);
        if ($classification === null || $actor === null) {
            return $this->notFound();
        }

        try {
            $payload = $action($actor, $classification);
        } catch (InvalidArgumentException $e) {
            return response()->json(
                ['code' => $e->getMessage()],
                $e->getMessage() === 'permission_denied' ? 403 : 422,
            );
        }

        $status = (int) ($payload['status'] ?? 200);
        unset($payload['status']);

        return response()->json($payload, $status);
    }

    private function classificationIdForParty(int $partyId): ?int
    {
        $value = DB::table('intake_parties')->where('id', $partyId)->value('classification_id');

        return $value === null ? null : (int) $value;
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'message' => __('platform.intake.party_supervisor_not_found'),
            'code' => 'intake_party_supervisor_not_found',
        ], 404);
    }
}
