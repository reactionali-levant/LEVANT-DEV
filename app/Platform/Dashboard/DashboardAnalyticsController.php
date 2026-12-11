<?php

declare(strict_types=1);

namespace App\Platform\Dashboard;

use App\Http\Controllers\Controller;
use App\Modules\StarlinkIntake\Services\Analytics\RequestAnalyticsScopeResolver;
use App\Modules\StarlinkIntake\Services\Analytics\RequestOperationDrilldown;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 *  GET /api/platform/dashboard/analytics?period=this_month
 *
 * One endpoint for every workspace. The route is open to any verified session;
 * WHAT comes back is decided per section by `DashboardAnalyticsService` from
 * the caller's own authority, so a person with no analytics gets an empty
 * `sections` list rather than a 403 — the home page is theirs either way.
 */
final class DashboardAnalyticsController extends Controller
{
    public function show(Request $request, DashboardAnalyticsService $analytics): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'period' => ['sometimes', 'string', Rule::in(AnalyticsPeriod::KEYS)],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'code' => 'validation_error',
                'message' => __('platform.validation_error'),
                'errors' => $validator->errors(),
            ], 422);
        }

        $now = CarbonImmutable::now();

        return response()->json($analytics->for(
            $request->user(),
            AnalyticsPeriod::fromKey((string) ($validator->validated()['period'] ?? AnalyticsPeriod::DEFAULT), $now),
            $now,
        ));
    }

    /**
     *  GET /api/platform/dashboard/operations?type=device_stop&period=this_month&page=1
     *
     * The rows behind one operation card. The caller's request scope is
     * resolved here from the session exactly as the dashboard resolves it —
     * nothing in the query string names a Classification, a person or a view,
     * so a crafted URL can narrow to one TYPE of the caller's own rows and
     * never reach anybody else's. `type` is checked against the closed list of
     * request types; anything else is a `validation_error`, never a filter.
     */
    public function operations(
        Request $request,
        RequestAnalyticsScopeResolver $scopes,
        RequestOperationDrilldown $drilldown,
        DashboardAnalyticsService $analytics,
    ): JsonResponse {
        $validated = $this->drilldownQuery($request, $drilldown);
        if ($validated instanceof JsonResponse) {
            return $validated;
        }

        $scope = $scopes->for($request->user());
        if ($scope === null) {
            return $this->denied();
        }

        $period = AnalyticsPeriod::fromKey($validated['period'], CarbonImmutable::now());
        $page = $drilldown->page($scope, $period, $validated['type'], (int) ($validated['page'] ?? 1));

        return response()->json([
            'type' => $validated['type'],
            'period' => $period->toArray(),
            'scope' => $analytics->describeRequestScope($scope),
            'total' => $page['total'],
            'devices' => $page['devices'],
            'shows_executor' => $page['shows_executor'],
            'items' => $page['items'],
            'meta' => [
                'page' => $page['page'],
                'per_page' => $page['per_page'],
                'total' => $page['total'],
                'last_page' => $page['last_page'],
            ],
        ]);
    }

    /**
     *  GET /api/platform/dashboard/export?period=this_month
     *
     * The dashboard as a workbook: one sheet per section this person already
     * sees, built from the same payload the page renders — see
     * `DashboardExportService`.
     */
    public function export(Request $request, DashboardExportService $exports): StreamedResponse|JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'period' => ['sometimes', 'string', Rule::in(AnalyticsPeriod::KEYS)],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $now = CarbonImmutable::now();
        $period = AnalyticsPeriod::fromKey((string) ($validator->validated()['period'] ?? AnalyticsPeriod::DEFAULT), $now);

        try {
            $file = $exports->dashboard($request->user(), $period, $now);
        } catch (InvalidArgumentException $e) {
            return $this->tooLarge($e);
        }

        return $this->download($file);
    }

    /**
     *  GET /api/platform/dashboard/operations/export?type=device_stop&period=this_month
     *
     * Exactly the drill-down page's rows, every page of them, as a file.
     */
    public function exportOperations(
        Request $request,
        RequestAnalyticsScopeResolver $scopes,
        RequestOperationDrilldown $drilldown,
        DashboardExportService $exports,
    ): StreamedResponse|JsonResponse {
        $validated = $this->drilldownQuery($request, $drilldown);
        if ($validated instanceof JsonResponse) {
            return $validated;
        }

        $scope = $scopes->for($request->user());
        if ($scope === null) {
            return $this->denied();
        }

        $now = CarbonImmutable::now();

        try {
            $file = $exports->operations($request->user(), $scope, AnalyticsPeriod::fromKey($validated['period'], $now), $validated['type'], $now);
        } catch (InvalidArgumentException $e) {
            return $this->tooLarge($e);
        }

        return $this->download($file);
    }

    /** @param array{path:string,filename:string} $file */
    private function download(array $file): StreamedResponse
    {
        return response()->streamDownload(function () use ($file): void {
            $handle = fopen($file['path'], 'rb');
            fpassthru($handle);
            fclose($handle);
            // The temp file is the whole payload; leaving it behind would fill
            // the disk one export at a time.
            @unlink($file['path']);
        }, $file['filename'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function tooLarge(InvalidArgumentException $e): JsonResponse
    {
        if ($e->getMessage() !== DashboardExportService::ERR_ROW_LIMIT) {
            throw $e;
        }

        return response()->json([
            'code' => DashboardExportService::ERR_ROW_LIMIT,
            'message' => __('platform.dashboard.row_limit_exceeded'),
        ], 422);
    }

    /**
     * @return array{type:string,period:string,page?:int}|JsonResponse
     */
    private function drilldownQuery(Request $request, RequestOperationDrilldown $drilldown): array|JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'type' => ['required', 'string', Rule::in($drilldown->types())],
            'period' => ['sometimes', 'string', Rule::in(AnalyticsPeriod::KEYS)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $data = $validator->validated();

        return [
            'type' => (string) $data['type'],
            'period' => (string) ($data['period'] ?? AnalyticsPeriod::DEFAULT),
        ] + (isset($data['page']) ? ['page' => (int) $data['page']] : []);
    }

    /** @param array<string,list<string>> $errors */
    private function invalid(array $errors): JsonResponse
    {
        return response()->json([
            'code' => 'validation_error',
            'message' => __('platform.validation_error'),
            'errors' => $errors,
        ], 422);
    }

    /** No request scope: the drill-down is the operations section's, and this caller has none. */
    private function denied(): JsonResponse
    {
        return response()->json([
            'code' => 'permission_denied',
            'message' => __('platform.dashboard.permission_denied'),
        ], 403);
    }
}
