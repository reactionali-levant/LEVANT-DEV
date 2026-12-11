<?php

declare(strict_types=1);

namespace App\Platform\Dashboard;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Analytics\RequestAnalyticsScope;
use App\Modules\StarlinkIntake\Services\Analytics\RequestAnalyticsScopeResolver;
use App\Modules\StarlinkIntake\Services\Analytics\RequestOperationDrilldown;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The dashboard as a file, and one card's rows as a file.
 *
 * ## Nothing here decides who sees what
 *
 * The workbook is built from `DashboardAnalyticsService::for()` — the very
 * payload the page renders — so a section the person may not have is absent
 * from the response and therefore has no sheet. The operation rows come from
 * `RequestOperationDrilldown::query()`, the drill-down page's own query, in the
 * request scope the dashboard resolved. There is no second authorisation to
 * drift from the first, and no field reaches a file that did not already reach
 * the screen: no amount but the finance section's own, no رمز الأمين, no
 * financial status, and no executor for a Sender.
 *
 * Every cell goes through `DashboardWorkbook` → `SpreadsheetSafeCell`, so a
 * branch or person named `=HYPERLINK(...)` stays text.
 *
 * Unlike opening the dashboard, an export is recorded: a file leaves the
 * system, and `audit_events` says who took which slice.
 */
final readonly class DashboardExportService
{
    public const ERR_ROW_LIMIT = 'row_limit_exceeded';

    /** Operation rows one file may carry; a longer period is a narrower one. */
    public const ROW_LIMIT = 10000;

    private const SECTION_TITLES = [
        'summary' => 'الملخص',
        'operations' => 'العمليات',
        'requests' => 'الطلبات',
        'activations' => 'التفعيلات',
        'inventory' => 'الأجهزة',
        'finance' => 'المالية',
        'breakdowns' => 'حسب التصنيف والجهة',
    ];

    private const PERIODS = [
        'today' => 'اليوم',
        'last_7_days' => 'آخر 7 أيام',
        'last_30_days' => 'آخر 30 يومًا',
        'this_month' => 'هذا الشهر',
        'previous_month' => 'الشهر الماضي',
        'last_90_days' => 'آخر 90 يومًا',
    ];

    private const SCOPES = [
        'global' => 'كل التصنيفات',
        'classification' => 'تصنيف واحد',
        'classifications' => 'تصنيفات محددة',
        'own' => 'الطلبات التي قدّمتها، وأجهزة جهاتك',
        'accounts' => 'الحسابات ضمن نطاقك',
        'activations' => 'معالجة طلبات التفعيل',
        'finance' => 'دفعات المورد ضمن نطاقك',
        'none' => 'لا شيء',
    ];

    public function __construct(
        private DashboardAnalyticsService $analytics,
        private RequestAnalyticsScopeResolver $scopes,
        private RequestOperationDrilldown $drilldown,
        private IntakeMessageCatalog $messages,
        private AuditLogger $audit,
        private int $rowLimit = self::ROW_LIMIT,
    ) {}

    /**
     * @return array{path:string,filename:string}
     *
     * @throws InvalidArgumentException ERR_ROW_LIMIT
     */
    public function dashboard(User $user, AnalyticsPeriod $period, CarbonImmutable $now): array
    {
        $data = $this->analytics->for($user, $period, $now);
        $sections = $data['sections'];
        $scope = in_array('operations', $sections, true) ? $this->scopes->for($user) : null;
        $rowCount = $scope === null ? 0 : $this->countWithinLimit($scope, $period, null);

        $book = new DashboardWorkbook;
        $book->sheet(self::SECTION_TITLES['summary'], $this->summary($data, $now));
        if ($scope !== null) {
            $book->sheet(self::SECTION_TITLES['operations'], [$this->operationRows($scope, $period, null)]);
        }
        if (isset($data['requests'])) {
            $book->sheet(self::SECTION_TITLES['requests'], $this->requests($data['requests'], $data['approvals'] ?? null));
        }
        if (isset($data['activations'])) {
            $book->sheet(self::SECTION_TITLES['activations'], $this->activations($data['activations']));
        }
        if (isset($data['inventory'])) {
            $book->sheet(self::SECTION_TITLES['inventory'], $this->inventory($data['inventory']));
        }
        if (isset($data['finance'])) {
            $book->sheet(self::SECTION_TITLES['finance'], $this->finance($data['finance']));
        }
        if (isset($data['breakdowns'])) {
            $book->sheet(self::SECTION_TITLES['breakdowns'], $this->breakdowns($data['breakdowns']));
        }
        $path = $book->save();

        $this->audit->success('platform', 'dashboard.exported', $user, [
            'period' => $period->key,
            'sections' => array_values(array_diff($sections, ['health'])),
            'operation_rows' => $rowCount,
        ]);

        return ['path' => $path, 'filename' => "levant-dashboard-{$period->key}-{$now->format('Ymd-Hi')}.xlsx"];
    }

    /**
     * Exactly the drill-down page's rows: one type, one period, one scope.
     *
     * @return array{path:string,filename:string}
     *
     * @throws InvalidArgumentException ERR_ROW_LIMIT
     */
    public function operations(User $user, RequestAnalyticsScope $scope, AnalyticsPeriod $period, string $type, CarbonImmutable $now): array
    {
        $rowCount = $this->countWithinLimit($scope, $period, $type);

        $book = new DashboardWorkbook;
        $book->sheet(self::SECTION_TITLES['operations'], [$this->operationRows($scope, $period, $type)]);
        $book->sheet(self::SECTION_TITLES['summary'], [[
            'rows' => [
                ['نوع العملية', $this->messages->requestTypeLabel($type)],
                ...$this->periodRows($period->toArray(), $now),
                ['النطاق', $this->scopeLabel($this->analytics->describeRequestScope($scope))],
                ['عدد العمليات', $rowCount],
                ['عدد الأجهزة المختلفة', $this->drilldown->devices($scope, $period, $type)],
            ],
        ]]);
        $path = $book->save();

        $this->audit->success('platform', 'dashboard.operations_exported', $user, [
            'type' => $type,
            'period' => $period->key,
            'rows' => $rowCount,
        ]);

        return ['path' => $path, 'filename' => "levant-operations-{$type}-{$period->key}-{$now->format('Ymd-Hi')}.xlsx"];
    }

    private function countWithinLimit(RequestAnalyticsScope $scope, AnalyticsPeriod $period, ?string $type): int
    {
        $count = $this->drilldown->query($scope, $period, $type)->count();
        if ($count > $this->rowLimit) {
            // Refused before a row is read into memory.
            throw new InvalidArgumentException(self::ERR_ROW_LIMIT);
        }

        return $count;
    }

    /** @return array{headers:list<string>,rows:list<list<string|int|null>>} */
    private function operationRows(RequestAnalyticsScope $scope, AnalyticsPeriod $period, ?string $type): array
    {
        $showsExecutor = $this->drilldown->showsExecutor($scope);
        $timezone = (string) config('app.timezone');
        $headers = ['رقم الطلب', 'النوع', 'نوع المعرّف', 'معرّف الجهاز', 'رقم الحساب', 'تاريخ الإنجاز'];
        if ($showsExecutor) {
            $headers[] = 'المنفّذ';
        }
        array_push($headers, 'التصنيف', 'الجهة', 'الجهة الفرعية', 'الربط بالهيكل', 'الحالة النهائية');

        $rows = [];
        $this->drilldown->query($scope, $period, $type)->chunk(500, function ($chunk) use (&$rows, $showsExecutor, $timezone): void {
            foreach ($chunk as $submission) {
                /** @var IntakeSubmission $submission */
                $row = $this->drilldown->row($submission, $showsExecutor);
                $cells = [
                    $row['reference'],
                    $this->messages->requestTypeLabel((string) $row['type']),
                    match ($row['identifier_type']) {
                        'serial' => 'رقم تسلسلي',
                        'account_number' => 'رقم حساب',
                        default => $row['identifier_type'],
                    },
                    $row['identifier_value'],
                    $row['account_number'],
                    $submission->status_updated_at === null ? null
                        : Carbon::parse($submission->status_updated_at)->setTimezone($timezone)->format('Y-m-d H:i'),
                ];
                if ($showsExecutor) {
                    $cells[] = $row['executor'] ?? 'غير مسجل';
                }
                array_push(
                    $cells,
                    $row['classification'],
                    $row['entity'],
                    $row['distribution_place'],
                    $row['hierarchy_resolved'] ? 'مرتبط' : 'نص تاريخي غير مرتبط',
                    $row['final_state'],
                );
                $rows[] = $cells;
            }
        });

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return list<array{heading?:string,headers?:list<string>,rows:list<list<string|int|float|null>>}>
     */
    private function summary(array $data, CarbonImmutable $now): array
    {
        $blocks = [[
            'rows' => [
                ...$this->periodRows($data['period'], $now),
                ['النطاق', $this->scopeLabel($data['scope'])],
                ['الأقسام', implode('، ', array_map(
                    fn (string $key): string => self::SECTION_TITLES[$key] ?? $key,
                    array_values(array_diff($data['sections'], ['health', 'approvals'])),
                ))],
            ],
        ]];

        $figures = [];
        if (isset($data['operations'])) {
            $figures[] = ['عمليات مكتملة في الفترة', $data['operations']['total']];
        }
        if (isset($data['inventory'])) {
            $figures[] = ['الأجهزة الفعالة حاليًا', $data['inventory']['active_now']];
            $figures[] = ['المتوقفة حاليًا', $data['inventory']['suspended_now']];
        }
        if (isset($data['requests'])) {
            $figures[] = ['طلبات مفتوحة الآن', $data['requests']['outcomes']['open_now']];
        }
        if (isset($data['approvals'])) {
            $figures[] = ['بانتظار موافقة المشرف', $data['approvals']['pending_now']];
        }
        if (isset($data['activations'])) {
            $figures[] = ['تفعيلات ناجحة في الفترة', $data['activations']['activated']];
        }
        if (isset($data['finance'])) {
            $figures[] = ['مدفوعات المورد في الفترة (USD)', $data['finance']['total_amount_usd']];
        }
        if ($figures !== []) {
            $blocks[] = ['heading' => 'أهم الأرقام', 'headers' => ['المؤشر', 'القيمة'], 'rows' => $figures];
        }

        if (isset($data['operations'])) {
            $blocks[] = [
                'heading' => 'العمليات حسب النوع',
                'headers' => ['النوع', 'العمليات', 'الأجهزة المختلفة'],
                'rows' => array_map(
                    fn (string $type): array => [
                        $this->messages->requestTypeLabel($type),
                        $data['operations']['operations'][$type]['count'],
                        $data['operations']['operations'][$type]['devices'],
                    ],
                    $data['operations']['types'],
                ),
            ];
        }

        return $blocks;
    }

    /**
     * @param  array<string,mixed>  $period
     * @return list<list<string>>
     */
    private function periodRows(array $period, CarbonImmutable $now): array
    {
        return [
            ['الفترة', self::PERIODS[$period['key']] ?? (string) $period['key']],
            ['رمز الفترة', (string) $period['key']],
            ['من', (string) $period['start']],
            ['إلى', (string) $period['end']],
            ['المنطقة الزمنية', (string) $period['timezone']],
            ['وقت الإنشاء', $now->setTimezone((string) $period['timezone'])->format('Y-m-d H:i')],
        ];
    }

    /** @param array{kind:string,classifications:list<array{id:int,name:string}>} $scope */
    private function scopeLabel(array $scope): string
    {
        $label = self::SCOPES[$scope['kind']] ?? $scope['kind'];
        $names = array_column($scope['classifications'], 'name');

        return $names === [] ? $label : $label.': '.implode('، ', $names);
    }

    /**
     * @param  array<string,mixed>  $requests
     * @param  array<string,mixed>|null  $approvals
     * @return list<array{heading?:string,headers?:list<string>,rows:list<list<string|int|float|null>>}>
     */
    private function requests(array $requests, ?array $approvals): array
    {
        $outcomes = $requests['outcomes'];
        $performance = $requests['performance'];
        $conversions = $requests['conversions'];

        $blocks = [
            ['heading' => 'النتائج', 'headers' => ['المؤشر', 'القيمة'], 'rows' => [
                ['مقدَّمة في الفترة', $outcomes['filed']],
                ['أُنجزت', $outcomes['done']],
                ['لم تُنجز', $outcomes['not_done']],
                ['رفضها المشرف', $outcomes['rejected']],
                ['مفتوحة الآن', $outcomes['open_now']],
                ['بانتظار موافقة المشرف الآن', $outcomes['awaiting_approval_now']],
                ['قابلة للمعالجة الآن', $outcomes['actionable_now']],
            ]],
            ['heading' => 'المقدَّمة حسب النوع الذي قُدّمت به', 'headers' => ['النوع', 'العدد'], 'rows' => array_map(
                fn (string $type, int $n): array => [$type === 'unknown' ? 'غير معروف' : $this->messages->requestTypeLabel($type), $n],
                array_keys($requests['filed_by_type']),
                array_values($requests['filed_by_type']),
            )],
            ['heading' => 'السرعة', 'headers' => ['المؤشر', 'القيمة'], 'rows' => [
                ['طلبات مُقاسة', $performance['lead_time']['count']],
                ['الوسيط (ساعات)', $performance['lead_time']['median_hours']],
                ['المئين 90 (ساعات)', $performance['lead_time']['p90_hours']],
                ['المئين 95 (ساعات)', $performance['lead_time']['p95_hours']],
                ['أقدم طلب مفتوح (ساعات)', $performance['oldest_open_hours']],
                ['متأخرة الآن', $performance['overdue_now']],
            ]],
            ['heading' => 'تحويلات النوع', 'headers' => ['من', 'إلى', 'العدد'], 'rows' => array_map(
                fn (array $pair): array => [$this->messages->requestTypeLabel($pair['from']), $this->messages->requestTypeLabel($pair['to']), $pair['count']],
                $conversions['pairs'],
            )],
        ];

        if ($approvals !== null) {
            $blocks[] = ['heading' => 'موافقات المشرف', 'headers' => ['المؤشر', 'القيمة'], 'rows' => [
                ['بانتظار الموافقة الآن', $approvals['pending_now']],
                ['وافق عليها في الفترة', $approvals['approved']],
                ['رفضها في الفترة', $approvals['rejected']],
                ['أقدم طلب بانتظار الموافقة (ساعات)', $approvals['oldest_pending_hours']],
                ['وسيط الانتظار (ساعات)', $approvals['wait']['median_hours']],
            ]];
        }

        return $blocks;
    }

    /**
     * @param  array<string,mixed>  $activations
     * @return list<array{heading?:string,headers?:list<string>,rows:list<list<string|int|float|null>>}>
     */
    private function activations(array $activations): array
    {
        return [
            ['heading' => 'التفعيلات', 'headers' => ['المؤشر', 'القيمة'], 'rows' => [
                ['بانتظار المعالجة الآن', $activations['waiting_total']],
                ['أقدم انتظار (ساعات)', $activations['oldest_waiting_hours']],
                ['نجحت في الفترة', $activations['activated']],
                ['لم تنجح في الفترة', $activations['failed']],
                ['نسبة النجاح (%)', $activations['success_rate']],
                ['وسيط زمن المعالجة (ساعات)', $activations['processing_time']['median_hours']],
            ]],
            ['heading' => 'الناجحة حسب الباقة', 'headers' => ['الباقة', 'العدد'], 'rows' => $this->pairs($activations['by_package'], [
                '100gb' => '100 GB', 'unlimited' => 'غير محدود', 'other' => 'أخرى',
            ])],
            ['heading' => 'الناجحة حسب نوع الجهاز', 'headers' => ['النوع', 'العدد'], 'rows' => $this->pairs($activations['by_device_type'], [
                'standard' => 'قياسي', 'mini' => 'ميني', 'other' => 'أخرى',
            ])],
        ];
    }

    /**
     * @param  array<string,mixed>  $inventory
     * @return list<array{heading?:string,headers?:list<string>,rows:list<list<string|int|float|null>>}>
     */
    private function inventory(array $inventory): array
    {
        return [
            ['heading' => 'الأجهزة الآن', 'headers' => ['المؤشر', 'القيمة'], 'rows' => [
                ['إجمالي الأجهزة', $inventory['total']],
                ['فعالة', $inventory['active_now']],
                ['إيقاف مؤقت', $inventory['suspended_now']],
                ['جاهزة للتفعيل', $inventory['ready_now']],
                ['غير مفعّلة بعد', $inventory['not_yet_activated_now']],
            ]],
            ['heading' => 'حسب حالة الخدمة', 'headers' => ['الحالة', 'العدد'], 'rows' => array_map(
                fn (array $bucket): array => [match ($bucket['kind']) {
                    'legacy' => $bucket['status'].' (قيمة قديمة)',
                    'unset' => 'بلا حالة',
                    'other' => 'قيم غير معتمدة',
                    default => (string) $bucket['status'],
                }, $bucket['count']],
                $inventory['by_service_status'],
            )],
            ['heading' => 'حسب نوع الجهاز', 'headers' => ['النوع', 'العدد'], 'rows' => $this->pairs($inventory['by_device_type'], [
                'standard' => 'قياسي', 'mini' => 'ميني', 'unknown' => 'غير محدد',
            ])],
            ['heading' => 'حسب الباقة', 'headers' => ['الباقة', 'العدد'], 'rows' => $this->pairs($inventory['by_package'], [
                '100gb' => '100 GB', 'unlimited' => 'غير محدود', 'unknown' => 'غير محدد',
            ])],
        ];
    }

    /**
     * Money leaves exactly as the ledger computed it — a decimal string summed
     * in integer cents, never a float.
     *
     * @param  array<string,mixed>  $finance
     * @return list<array{heading?:string,headers?:list<string>,rows:list<list<string|int|float|null>>}>
     */
    private function finance(array $finance): array
    {
        return [
            ['heading' => 'مدفوعات المورد', 'headers' => ['المؤشر', 'القيمة'], 'rows' => [
                ['المجموع (USD)', $finance['total_amount_usd']],
                ['المتبقي للدفع (USD)', $finance['remaining_amount_usd']],
                ['الدفعات', $finance['entry_count']],
                ['الحسابات', $finance['accounts']],
                ['أيام فيها دفعات', $finance['paid_days']],
                ['أيام مسدّدة', $finance['settled_days']],
                ['مشاكل تحتاج متابعة', $finance['needs_review_count']],
            ]],
            ['heading' => 'حسب يوم الدفع', 'headers' => ['اليوم', 'المبلغ (USD)', 'الدفعات'], 'rows' => array_map(
                fn (array $day): array => [$day['date'], $day['amount_usd'], $day['entries']],
                array_values(array_filter($finance['daily'], fn (array $day): bool => $day['entries'] > 0)),
            )],
        ];
    }

    /**
     * @param  array<string,list<array<string,mixed>>>  $breakdowns
     * @return list<array{heading?:string,headers?:list<string>,rows:list<list<string|int|float|null>>}>
     */
    private function breakdowns(array $breakdowns): array
    {
        $blocks = [];
        foreach (['by_classification' => ['التصنيفات', 'التصنيف'], 'by_entity' => ['الجهات', 'الجهة']] as $key => [$heading, $column]) {
            if (! isset($breakdowns[$key])) {
                continue;
            }
            $blocks[] = [
                'heading' => $heading,
                'headers' => [$column, 'الأجهزة', 'فعالة', 'إيقاف مؤقت', 'مقدَّمة', 'أُنجزت', 'لم تُنجز', 'مفتوحة الآن'],
                'rows' => array_map(fn (array $row): array => [
                    $row['name'],
                    $row['accounts'] ?? null,
                    $row['active'] ?? null,
                    $row['suspended'] ?? null,
                    $row['filed'] ?? null,
                    $row['done'] ?? null,
                    $row['not_done'] ?? null,
                    $row['open_now'] ?? null,
                ], $breakdowns[$key]),
            ];
        }

        return $blocks;
    }

    /**
     * @param  array<string,int>  $split
     * @param  array<string,string>  $labels
     * @return list<list<string|int>>
     */
    private function pairs(array $split, array $labels): array
    {
        $rows = [];
        foreach ($split as $key => $n) {
            $rows[] = [$labels[$key] ?? (string) $key, $n];
        }

        return $rows;
    }
}
