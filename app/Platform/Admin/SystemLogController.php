<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Http\Controllers\Controller;
use App\Platform\Admin\Requests\SystemLogQueryRequest;
use App\Platform\SystemLogs\LogFileCatalog;
use App\Platform\SystemLogs\LogModuleClassifier;
use App\Platform\SystemLogs\SystemLogReader;
use Illuminate\Http\JsonResponse;

/**
 * Read-only access to the application log, for administrators.
 *
 * ## Two gates, and the route carries both
 *
 * `auth + 2fa.verified + admin` — the same stack the audit log and user
 * administration sit behind. A log file is the least filtered surface this
 * platform has: it contains whatever every version of the application ever
 * decided to write, about every account, and it is not scoped by classification
 * or by branch. There is no employee-visible subset of it, so there is no
 * per-permission variant to offer.
 *
 * ## The controller decides nothing
 *
 * Which files exist is `LogFileCatalog`; how much may be read is
 * `SystemLogReader`; what may be shown is `LogRedactor`. This validates input
 * shape and shapes the response, which is all a controller should do with a
 * primitive this sharp.
 *
 * ## Deliberately not audited per view
 *
 * Reading this page writes no `audit_events` row and no log line. It would be
 * the only page in the platform whose use appends to the very file it displays,
 * and an administrator paging through an incident would push the incident off
 * the first screen. Authorization FAILURES still log through the ordinary
 * middleware, which is the half that matters.
 */
final class SystemLogController extends Controller
{
    public function __construct(
        private readonly LogFileCatalog $catalog,
        private readonly SystemLogReader $reader,
    ) {}

    /** The log files this viewer may open, newest first. */
    public function files(): JsonResponse
    {
        return response()->json([
            'files' => $this->catalog->all(),
            'modules' => LogModuleClassifier::all(),
            'levels' => ['ERROR', 'WARNING', 'INFO', 'DEBUG'],
            'max_per_page' => SystemLogReader::MAX_LIMIT,
        ]);
    }

    public function entries(SystemLogQueryRequest $request): JsonResponse
    {
        $data = $request->validated();

        $fileId = $data['file'] ?? $this->catalog->newest();
        if ($fileId === null) {
            // No log file at all: an empty workspace, not an error.
            return response()->json($this->emptyPage(null));
        }

        $file = $this->catalog->find($fileId);
        $path = $file === null ? null : $this->catalog->pathFor($fileId);
        if ($file === null || $path === null) {
            return response()->json([
                'code' => 'log_file_not_found',
                'message' => __('platform.admin.log_file_not_found'),
            ], 404);
        }

        $module = $data['module'] ?? null;
        if (is_string($module) && $module !== '' && ! LogModuleClassifier::isKnown($module)) {
            $module = null;
        }

        $page = $this->reader->read(
            $path,
            ['level' => $data['level'] ?? null, 'module' => $module, 'search' => $data['q'] ?? null],
            (int) ($data['per_page'] ?? SystemLogReader::DEFAULT_LIMIT),
            isset($data['cursor']) ? (int) $data['cursor'] : null,
        );

        return response()->json([
            'file' => $file,
            'entries' => $page['records'],
            'next_cursor' => $page['next_cursor'],
            'exhausted' => $page['exhausted'],
            'scanned_bytes' => $page['scanned_bytes'],
            'counts' => $page['counts'],
        ]);
    }

    /** @return array<string,mixed> */
    private function emptyPage(?array $file): array
    {
        return [
            'file' => $file,
            'entries' => [],
            'next_cursor' => null,
            'exhausted' => true,
            'scanned_bytes' => 0,
            'counts' => ['total' => 0, 'ERROR' => 0, 'WARNING' => 0, 'INFO' => 0, 'DEBUG' => 0],
        ];
    }
}
