<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Services\ClassificationIntakeConfigService;
use App\Modules\StarlinkIntake\Http\Requests\StoreIntakePartyRequest;
use App\Modules\StarlinkIntake\Http\Resources\IntakePartyResource;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Deprecated. Kept for the compatibility window only.
 *
 *  GET    /api/platform/admin/intake/parties
 *  PATCH  /api/platform/admin/intake/parties/{id}                      (fresh 2FA)
 *  DELETE /api/platform/admin/intake/parties/{id}/operators/{operator}  (fresh 2FA)
 *
 * The intake party is no longer something anyone owns: a classification owns its
 * Telegram group, senders, supervisors and operators directly. What remains here
 * is a translation layer — `party_id` is resolved to the classification it maps
 * to, and every write is delegated to ClassificationIntakeConfigService.
 *
 * Operations with no classification equivalent are refused rather than emulated:
 *
 *   POST   /parties          creating a party would create a second owner
 *   DELETE /parties/{id}     deleting one would orphan a classification's routing
 *   PATCH  name / is_active  renaming or deactivating is master-data administration
 *
 * Each refusal names the endpoint that does the job instead. The whole
 * controller is removed with the contract release.
 */
final class IntakePartyController extends Controller
{
    public function __construct(private readonly ClassificationIntakeConfigService $intake) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'parties' => IntakePartyResource::collection(
                IntakeParty::with(['group', 'classification:id,name', 'operator.user', 'operators.user'])
                    ->withCount('senders')->orderByDesc('id')->get()
            ),
        ]);
    }

    public function store(StoreIntakePartyRequest $request): JsonResponse
    {
        return $this->moved('POST /api/accounts/master-data/admin/classifications');
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $party = IntakeParty::with('operators')->find($id);
        if ($party === null) {
            return $this->notFound();
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'group_id' => ['sometimes', 'nullable', 'integer', 'exists:intake_groups,id'],
            'classification_id' => ['sometimes', 'nullable', 'integer', 'exists:classifications,id'],
            'operator_id' => ['sometimes', 'nullable', 'integer', 'exists:intake_operators,id'],
            'operator_ids' => ['sometimes', 'array'],
            'operator_ids.*' => ['integer', 'distinct', 'exists:intake_operators,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('name', $data) || array_key_exists('is_active', $data)) {
            return $this->moved('PATCH /api/accounts/master-data/admin/classifications/{id}');
        }

        // Re-pointing a party at a different classification was how the two
        // records used to be linked. There is nothing left to link.
        if (array_key_exists('classification_id', $data)) {
            return $this->moved('the classification detail page');
        }

        $classification = $this->classificationFor($party);
        $actor = User::query()->find($request->user()?->id);
        if ($classification === null || $actor === null) {
            return $this->notFound();
        }

        $syncOperators = array_key_exists('operator_ids', $data) || array_key_exists('operator_id', $data);
        $operatorIds = $this->operatorIdsFromPayload($data, $syncOperators);

        try {
            if (array_key_exists('group_id', $data)) {
                $this->intake->setGroup(
                    $actor,
                    $classification,
                    $data['group_id'] === null ? null : (int) $data['group_id'],
                );
            }

            if ($syncOperators) {
                $this->syncOperators($actor, $classification, $operatorIds);
            }
        } catch (InvalidArgumentException $e) {
            return $this->refused($e);
        }

        return response()->json(['party' => new IntakePartyResource($this->freshParty($party))]);
    }

    public function removeOperator(Request $request, int $partyId, int $operatorId): JsonResponse
    {
        $party = IntakeParty::with('operators')->find($partyId);
        if ($party === null) {
            return $this->notFound();
        }

        $classification = $this->classificationFor($party);
        $actor = User::query()->find($request->user()?->id);
        if ($classification === null || $actor === null) {
            return $this->notFound();
        }

        try {
            $this->intake->detachOperator($actor, $classification, $operatorId);
        } catch (InvalidArgumentException $e) {
            return $this->refused($e);
        }

        return response()->json(['party' => new IntakePartyResource($this->freshParty($party))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return IntakeParty::query()->whereKey($id)->exists()
            ? $this->moved('POST /api/accounts/master-data/admin/classifications/{id}/status')
            : $this->notFound();
    }

    /**
     * Brings the classification's operator set to exactly $operatorIds.
     *
     * Attaches and detaches one at a time rather than syncing the pivot, so
     * every change goes through the service and lands in the audit trail.
     *
     * @param  list<int>  $operatorIds
     */
    private function syncOperators(User $actor, Classification $classification, array $operatorIds): void
    {
        $current = $classification->operators()->pluck('intake_operators.id')
            ->map(fn ($id): int => (int) $id)->all();

        foreach (array_diff($operatorIds, $current) as $add) {
            $this->intake->attachOperator($actor, $classification, $add);
        }

        foreach (array_diff($current, $operatorIds) as $remove) {
            $this->intake->detachOperator($actor, $classification, $remove);
        }
    }

    private function classificationFor(IntakeParty $party): ?Classification
    {
        return $party->classification_id === null
            ? null
            : Classification::query()->find($party->classification_id);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return list<int>
     */
    private function operatorIdsFromPayload(array $data, bool $present): array
    {
        if (! $present) {
            return [];
        }

        if (array_key_exists('operator_ids', $data)) {
            return array_values(array_map('intval', $data['operator_ids'] ?? []));
        }

        if (($data['operator_id'] ?? null) === null) {
            return [];
        }

        return [(int) $data['operator_id']];
    }

    private function freshParty(IntakeParty $party): IntakeParty
    {
        return $party->fresh(['group', 'classification:id,name', 'operator.user', 'operators.user'])->loadCount('senders');
    }

    private function refused(InvalidArgumentException $e): JsonResponse
    {
        return response()->json(
            ['code' => $e->getMessage()],
            $e->getMessage() === 'permission_denied' ? 403 : 422,
        );
    }

    private function moved(string $replacement): JsonResponse
    {
        return response()->json([
            'code' => 'intake_party_endpoint_retired',
            'message' => 'التصنيف يُدار من صفحة التصنيفات. استخدم: '.$replacement,
        ], 422);
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'message' => __('platform.intake.party_not_found'),
            'code' => 'intake_party_not_found',
        ], 404);
    }
}
