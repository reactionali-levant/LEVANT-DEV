<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The workbook's sync endpoint. One call, per-row results.
 *
 * Authenticated by a Sanctum token ability, never by a session — see
 * `ExcelAccountSyncService` for why this boundary exists at all rather than the
 * workbook calling the ordinary account routes.
 *
 * Thin, like every other controller here: validation of shape lives in the
 * request rules, and every decision that matters lives in the service.
 */
final class ExcelSyncController extends Controller
{
    public function __construct(private readonly ExcelAccountSyncService $sync) {}

    public function sync(Request $request): JsonResponse
    {
        $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:'.ExcelAccountSyncService::MAX_ROWS],
            'rows.*' => ['required', 'array'],
            // The identity is required per row and is matched as a string, so
            // leading zeros are part of it.
            'rows.*.account_number' => ['required', 'string', 'max:64'],
            'rows.*.row' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $actor = User::query()->find($request->user()?->id);
        if ($actor === null || $actor->isDisabled()) {
            return response()->json([
                'code' => 'unauthenticated',
                'message' => __('auth.unauthenticated'),
            ], 401);
        }

        /*
         * The raw rows, not `validate()`'s return value.
         *
         * `validate()` answers with only the keys it has rules for, so reading
         * its result here would hand the service rows carrying nothing but
         * `account_number` — every one of them "no writable fields". The rules
         * above police the SHAPE; the service's own allow-list decides which
         * fields may be written, and it must see the row the workbook sent.
         */
        $rows = $request->input('rows');

        try {
            $result = $this->sync->sync($actor, is_array($rows) ? array_values($rows) : []);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'code' => $e->getMessage(),
                'message' => __('platform.excel_sync.'.$e->getMessage()),
            ], 422);
        }

        return response()->json($result);
    }
}
