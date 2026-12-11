<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Models\User;
use App\Modules\Accounts\Http\Requests\ReferenceDataRequest;
use App\Modules\Accounts\Services\ReferenceData\ReferenceDataPlanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * "إنشاء البيانات المرجعية الناقصة", from the workbook.
 *
 * Two calls, and the split is the whole point: PREVIEW says what is missing and
 * writes nothing, a human reads the names and confirms, APPLY creates exactly
 * that. A sync that created every unknown name on sight would turn every typo
 * into permanent master data — `شركة الشمأل` would become a real classification
 * and every account filed under it would be filed wrong.
 *
 * ## Syncing an account is not creating a branch
 *
 * The route sits on the same Excel-sync ABILITY as the row sync, because the
 * caller is the same workbook. It does not sit on the same authority: the
 * planner requires the master-data create permissions on the PERSON holding the
 * token, and a workbook whose holder lacks them gets a named refusal in the
 * preview and a refusal from apply. "May sync accounts" must never come to mean
 * "may invent the branches accounts are filed under".
 */
final class ReferenceDataController extends Controller
{
    public function __construct(private readonly ReferenceDataPlanner $planner) {}

    public function preview(ReferenceDataRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            return response()->json($this->planner->preview($user, $request->validated('rows')));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function apply(ReferenceDataRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $result = $this->planner->apply($user, $request->validated('rows'));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        // A plan carrying refusals is answered 422 with the refusals named: the
        // operator confirmed something the domain will not do, and a 200 with
        // `applied: false` reads as success to every client that checks status.
        return response()->json($result, $result['applied'] === true ? 200 : 422);
    }

    private function fail(string $code): JsonResponse
    {
        $status = match ($code) {
            'permission_denied' => 403,
            'classification_not_found', 'entity_not_found' => 404,
            default => 422,
        };

        return response()->json(['code' => $code], $status);
    }
}
