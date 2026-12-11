<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Services\AccountImportBatchService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The record of what an import did: listing batches, and undoing one.
 *
 * Performing an import is Smart Import's job — this controller used to do that
 * too, through the classic importer, and those endpoints went with it. What is
 * left applies to every batch whichever importer wrote it, because they share
 * the batch table and the journal.
 *
 * `preview` and `confirm` are deliberately absent. Their routes are gone rather
 * than left returning 410: an endpoint that answers at all is one somebody will
 * write a client against.
 */
final class AccountImportController extends Controller
{
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'import_not_found' => 404,
        'import_file_missing' => 409,
        'import_hash_mismatch' => 409,
        'import_expired' => 409,
        'import_in_progress' => 409,
        'import_state_conflict' => 409,
        'import_rollback_unavailable' => 409,
    ];

    public function __construct(
        private readonly AccountImportBatchService $batches,
        private readonly PlatformPermissionService $permissions,
    ) {}

    public function show(Request $request, string $reference): JsonResponse
    {
        if (! $this->canView($request)) {
            return $this->fail('permission_denied');
        }

        $batch = $this->find($request, $reference);
        if ($batch === null) {
            return $this->fail('import_not_found');
        }

        return response()->json(['batch' => $this->shape($batch)]);
    }

    public function index(Request $request): JsonResponse
    {
        if (! $this->canView($request)) {
            return $this->fail('permission_denied');
        }

        $batches = AccountImportBatch::query()
            ->where('actor_user_id', $request->user()?->id)
            ->orderByDesc('id')->limit(20)->get();

        return response()->json([
            'items' => $batches->map(fn (AccountImportBatch $b): array => $this->shape($b))->all(),
        ]);
    }

    public function rollback(Request $request, string $reference): JsonResponse
    {
        try {
            $counts = $this->batches->rollback($this->actor($request), $reference);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return response()->json(['result' => $counts]);
    }

    /** @return array<string,mixed> */
    private function shape(AccountImportBatch $batch): array
    {
        return [
            'reference' => $batch->reference,
            'mode' => $batch->mode,
            'filename' => $batch->original_filename,
            'status' => $batch->status,
            'summary' => $batch->summary,
            'result' => $batch->result_summary,
            'failure_code' => $batch->failure_code,
            'expires_at' => $batch->expires_at?->toIso8601String(),
            'completed_at' => $batch->completed_at?->toIso8601String(),
            'rollback_available' => $batch->isRollbackAvailable(),
            'rollback_expires_at' => $batch->rollback_expires_at?->toIso8601String(),
            'rolled_back_at' => $batch->rolled_back_at?->toIso8601String(),
            'created_at' => $batch->created_at?->toIso8601String(),
        ];
    }

    /**
     * May this caller look at the importer at all?
     *
     * The two read endpoints had no check of their own — they scoped by
     * `actor_user_id`, which stops one operator reading another's batch but
     * leaves the importer reachable by anyone with a session, including roles
     * that must not touch account data. The write paths were always gated
     * inside the importer by the per-mode explicit permission; this
     * closes the reads against the same account-view boundary the rest of the
     * module uses.
     */
    private function canView(Request $request): bool
    {
        $actor = User::query()->find($request->user()?->id);

        return $actor !== null
            && $this->permissions->allows($actor, PlatformPermissionService::ACCOUNTS_VIEW);
    }

    private function find(Request $request, string $reference): ?AccountImportBatch
    {
        return AccountImportBatch::query()
            ->where('reference', $reference)
            ->where('actor_user_id', $request->user()?->id)
            ->first();
    }

    private function actor(Request $request): User
    {
        return User::query()->findOrFail($request->user()?->id);
    }

    /** @param array<string,mixed> $extra */
    private function fail(string $code, ?int $status = null, array $extra = []): JsonResponse
    {
        return response()->json(['code' => $code] + $extra, $status ?? self::ERROR_STATUS[$code] ?? 422);
    }
}
