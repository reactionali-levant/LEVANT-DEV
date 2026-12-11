<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Http\Requests\MapPendingClassificationRequest;
use App\Modules\Accounts\Services\PendingClassificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class PendingClassificationController extends Controller
{
    public function __construct(private readonly PendingClassificationService $pending) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        try {
            return response()->json($this->pending->list(
                $request->user(),
                (int) ($validated['page'] ?? 1),
                (int) ($validated['per_page'] ?? 50),
            ));
        } catch (InvalidArgumentException) {
            return response()->json(['code' => 'forbidden'], 403);
        }
    }

    public function map(MapPendingClassificationRequest $request): JsonResponse
    {
        try {
            $result = $this->pending->map(
                $request->user(),
                $request->validated('pending_key'),
                (int) $request->validated('classification_id'),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(
                ['code' => $e->getMessage()],
                $e->getMessage() === 'permission_denied' ? 403 : 409,
            );
        }

        return response()->json(['result' => $result]);
    }
}
