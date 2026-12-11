<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Exceptions\WorkbookStructureException;
use App\Modules\Accounts\Jobs\ApplySmartImportJob;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportArtifact;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\Services\SmartImport\SmartImportScope;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use RuntimeException;

/**
 * Preview → apply for Smart Hierarchy Import.
 *
 * The preview is a read model. It creates nothing, and the batch it returns holds
 * counts, the deduplicated hierarchy plan and bounded samples — never the rows.
 * Row-level results are paginated out of a private artifact by `rows()`, one page
 * at a time, so a 10,000-row file never becomes a 10,000-element response.
 *
 * ## Capabilities are computed here, not asked for
 *
 * Every response carries a `capabilities` block resolved from `SmartImportScope`.
 * The UI reads it to decide which buttons exist. That is a *convenience*, and the
 * distinction matters: the same scope is re-resolved inside the apply service, so
 * a client that lies about its capabilities — or replays a response captured when
 * it had more authority — changes nothing about what actually gets written.
 *
 * Nothing in a request is allowed to influence authority. There is no `role`,
 * `scope`, `can_create` or `classification_id` input anywhere on these endpoints;
 * the only inputs are the file, the mode, and pagination.
 */
final class SmartImportController extends Controller
{
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'import_not_found' => 404,
        'invalid_import_mode' => 422,
        'invalid_import_file' => 422,
        'empty_file' => 422,
        'row_limit_exceeded' => 422,
        'import_has_no_applicable_rows' => 422,
        'import_file_missing' => 409,
        'import_hash_mismatch' => 409,
        'import_expired' => 409,
        'import_in_progress' => 409,
        // Busy, not broken: 429 tells a client to retry later, which is exactly
        // what an operator whose other import is still running should do.
        'import_actor_limit_reached' => 429,
        'import_system_limit_reached' => 429,
        // 422, not 429: retrying unchanged will never succeed. The file has to be
        // split, which is a different instruction from "come back later".
        'smart_import_apply_row_limit_exceeded' => 422,
        'import_state_conflict' => 409,
        // The file is not the account workbook: wrong sheet, or the nineteen
        // contract headers do not match in order.
        'workbook_structure_invalid' => 422,
    ];

    public function __construct(
        private readonly SmartImportPreviewService $previews,
        private readonly SmartImportApplyService $applies,
        private readonly SmartImportArtifact $artifact,
        private readonly PlatformPermissionService $permissions,
        private readonly UserAssignmentService $assignments,
    ) {}

    public function preview(Request $request): JsonResponse
    {
        // `max` is in kilobytes and mirrors the byte limit the service enforces.
        // Both exist on purpose: this one rejects an oversized upload before it is
        // copied anywhere, and the service's check is the one that cannot be
        // bypassed by reaching the service another way.
        $maxKilobytes = (int) ceil(((int) config('accounts.smart_import.max_file_bytes')) / 1024);

        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.$maxKilobytes],
            'mode' => ['required', Rule::in(AccountImportBatch::MODES)],
        ]);

        try {
            $result = $this->previews->create($this->actor($request), $request->file('file'), $data['mode']);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        } catch (WorkbookStructureException $e) {
            // The structural detail names which headers are wrong, which is the
            // one thing an operator can act on without guessing. It quotes the
            // CONTRACT's spellings, never the file's cells.
            return $this->fail($e->errorCode, $e->status, ['errors' => $e->errors]);
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        return response()->json([
            'batch' => $this->shape($result['batch']),
            'capabilities' => $result['scope']->toCapabilities(),
        ], 201);
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $actor = $this->actor($request);
        $scope = SmartImportScope::for($actor, $this->permissions, $this->assignments);
        if (! $scope->canPreview) {
            return $this->fail('permission_denied');
        }

        $batch = $this->find($actor, $reference);
        if ($batch === null) {
            return $this->fail('import_not_found');
        }

        return response()->json([
            'batch' => $this->shape($batch),
            'capabilities' => $scope->toCapabilities(),
        ]);
    }

    /**
     * One page of row-level results.
     *
     * Paginated server-side and capped by config, so neither a large file nor a
     * client asking for everything can turn this into an unbounded response.
     */
    public function rows(Request $request, string $reference): JsonResponse
    {
        $actor = $this->actor($request);
        $scope = SmartImportScope::for($actor, $this->permissions, $this->assignments);
        if (! $scope->canPreview) {
            return $this->fail('permission_denied');
        }

        // Ownership is checked on the batch before the artifact is touched. The
        // artifact path is derived from the reference, so reaching it without this
        // check would make the reference alone sufficient to read someone's rows.
        $batch = $this->find($actor, $reference);
        if ($batch === null) {
            return $this->fail('import_not_found');
        }

        $perPage = (int) config('accounts.smart_import.preview_page_size');
        $page = max(1, (int) $request->integer('page', 1));

        // Both filters are server-side, because the page is what bounds the
        // response: a client filtering locally would first have to be sent
        // everything, which is the thing pagination exists to prevent.
        $status = $request->string('status')->toString();
        $search = mb_substr(trim($request->string('search')->toString()), 0, 64);

        return response()->json($this->artifact->page(
            $batch->reference, $page, $perPage,
            $status === '' ? null : $status,
            $search === '' ? null : $search,
        ));
    }

    /**
     * Hand the apply to the queue and answer immediately.
     *
     * Five thousand rows is roughly twenty thousand writes, which is 40 s of
     * work — outside any request budget, and its worst failure is a request
     * killed mid-write leaving a claim nobody releases. So the request does the
     * refusals an operator should hear immediately, marks the batch, and
     * dispatches; `show()` is how the page follows it.
     *
     * 202, not 200: nothing has been written when this returns.
     */
    public function apply(Request $request, string $reference): JsonResponse
    {
        $actor = $this->actor($request);

        try {
            $batch = $this->applies->precheck($actor, $reference);

            // Already finished. Returning it rather than re-queueing makes a
            // double-submit — or an impatient retry — harmless.
            if (! in_array($batch->status, ['completed', 'partial'], true)) {
                $this->applies->markQueued($batch);
                ApplySmartImportJob::dispatch((int) $actor->getKey(), $batch->reference);
            }
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        } catch (RuntimeException $e) {
            // The reason is a fixed failure code from the service, never an
            // exception message built from imported data.
            return $this->fail('smart_import_failed', 409, ['reason' => $e->getMessage()]);
        }

        // Re-read, because under a synchronous queue the job has already run and
        // the caller should see the outcome rather than the moment before it.
        $batch = $this->find($actor, $reference) ?? $batch;

        return response()->json(['batch' => $this->shape($batch)], 202);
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
            'completed_chunks' => (int) $batch->last_completed_chunk,
            'expires_at' => $batch->expires_at?->toIso8601String(),
            'completed_at' => $batch->completed_at?->toIso8601String(),
            'created_at' => $batch->created_at?->toIso8601String(),
        ];
    }

    private function find(User $actor, string $reference): ?AccountImportBatch
    {
        return AccountImportBatch::query()
            ->where('reference', $reference)
            ->where('actor_user_id', $actor->getKey())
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
