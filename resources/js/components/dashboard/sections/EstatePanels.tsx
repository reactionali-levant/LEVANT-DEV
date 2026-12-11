import {
    OPERATION_TYPES,
    hasActivity,
    operationDrilldownPath,
    type AnalyticsPeriodKey,
    type DashboardAnalytics,
    type InventorySection,
    type OperationsSection,
} from '../../../api/dashboardAnalyticsContract';
import { arabicDate } from '../../../lib/arabicDate';
import { ar } from '../../../i18n/ar';
import { AnalyticsSection } from '../AnalyticsSection';
import { CategoryBarChart } from '../CategoryBarChart';
import { ChartCard } from '../ChartCard';
import { CATEGORICAL, OPERATION_COLORS, SINGLE_SERIES } from '../chartTheme';
import { MetricCard, MetricRow } from '../MetricCard';
import { StatusDonut } from '../StatusDonut';
import { TrendAreaChart } from '../TrendAreaChart';
import { deviceTypeLabel, distinctDevices, formatCount, formatUsd, operationLabel, operationsCount, packageLabel, statusLabel } from '../format';

/**
 * The few numbers a reader looks at first, taken from whichever sections this
 * person has. Nothing here is computed: each tile is one server figure, and a
 * section the person does not have contributes no tile.
 */
export function HeadlineKpis({ data }: { data: DashboardAnalytics }) {
    const tiles = [
        data.operations && <MetricCard key="ops" label={ar.dashboard_kpi_operations} value={formatCount(data.operations.total)} hint={ar.dashboard_kpi_operations_hint} />,
        data.inventory && <MetricCard key="active" label={ar.dashboard_kpi_active_now} value={formatCount(data.inventory.activeNow)} hint={ar.dashboard_kpi_active_now_hint} tone="ok" />,
        data.inventory && <MetricCard key="suspended" label={ar.dashboard_kpi_suspended_now} value={formatCount(data.inventory.suspendedNow)} hint={ar.dashboard_kpi_suspended_now_hint} />,
        data.requests && <MetricCard key="open" label={ar.dashboard_kpi_open_now} value={formatCount(data.requests.outcomes.openNow)} />,
        data.approvals && <MetricCard key="awaiting" label={ar.dashboard_kpi_awaiting} value={formatCount(data.approvals.pendingNow)} />,
        data.activations && <MetricCard key="activated" label={ar.dashboard_kpi_activated} value={formatCount(data.activations.activated)} tone="ok" />,
        data.finance && <MetricCard key="supplier" label={ar.dashboard_kpi_supplier_total} value={formatUsd(data.finance.totalAmountUsd)} />,
    ].filter(Boolean);

    // One tile would only repeat the first figure of the one section below it.
    if (tiles.length < 2) return null;

    return (
        <AnalyticsSection title={ar.dashboard_section_summary}>
            <MetricRow>{tiles}</MetricRow>
        </AnalyticsSection>
    );
}

export function OperationsPanel({ operations, periodLabel, periodKey }: { operations: OperationsSection; periodLabel: string; periodKey: AnalyticsPeriodKey }) {
    const series = OPERATION_TYPES.map((type) => ({ key: type, label: operationLabel(type), color: OPERATION_COLORS[type] }));
    const trendRows = operations.trend.map((point) => ({ date: point.date, ...point.values }));
    const byTypeSeries = [
        { key: 'operations', label: ar.dashboard_series_operations, color: CATEGORICAL[0] },
        { key: 'devices', label: ar.dashboard_series_devices, color: CATEGORICAL[1] },
    ];
    const byTypeRows = OPERATION_TYPES.map((type) => ({
        key: type,
        label: operationLabel(type),
        values: { operations: operations.byType[type].count ?? 0, devices: operations.byType[type].devices ?? 0 },
    }));

    return (
        <AnalyticsSection
            title={ar.dashboard_section_operations}
            description={ar.dashboard_section_operations_desc}
            when={{ label: periodLabel, kind: 'period' }}
        >
            <MetricRow>
                {OPERATION_TYPES.map((type) => {
                    const item = operations.byType[type];
                    const isStop = type === 'device_stop' || type === 'device_temporary_stop';
                    // A link only where there are rows to open: the page lists
                    // exactly what this card counts, and a zero has nothing.
                    const hasRows = item.count !== null && item.count > 0;

                    return (
                        <MetricCard
                            key={type}
                            label={operationLabel(type)}
                            value={operationsCount(item.count)}
                            sub={hasRows ? distinctDevices(item.devices) : undefined}
                            hint={isStop ? `${ar.dashboard_ops_count_hint} ${ar.dashboard_op_stop_hint}` : ar.dashboard_ops_count_hint}
                            href={hasRows ? operationDrilldownPath(type, periodKey) : undefined}
                        />
                    );
                })}
            </MetricRow>
            <div className="dash-grid dash-grid--split">
                <ChartCard
                    size="lg"
                    title={ar.dashboard_trend_title}
                    description={ar.dashboard_trend_desc}
                    empty={!hasActivity(operations.trend)}
                    emptyText={ar.dashboard_no_activity}
                    legend={series}
                    table={{
                        columns: [ar.dashboard_col_date, ...series.map((s) => s.label), ar.dashboard_series_not_done],
                        rows: operations.trend.map((point) => [
                            arabicDate(point.date),
                            ...OPERATION_TYPES.map((type) => formatCount(point.values[type])),
                            formatCount(point.notDone),
                        ]),
                    }}
                >
                    <TrendAreaChart rows={trendRows} series={series} stacked />
                </ChartCard>
                <ChartCard
                    size="lg"
                    title={ar.dashboard_by_type_title}
                    description={ar.dashboard_by_type_desc}
                    empty={(operations.total ?? 0) === 0}
                    emptyText={ar.dashboard_no_activity}
                    legend={byTypeSeries}
                    table={{
                        columns: [ar.dashboard_col_type, ar.dashboard_series_operations, ar.dashboard_series_devices],
                        rows: OPERATION_TYPES.map((type) => [operationLabel(type), formatCount(operations.byType[type].count), formatCount(operations.byType[type].devices)]),
                    }}
                >
                    <CategoryBarChart rows={byTypeRows} series={byTypeSeries} />
                </ChartCard>
            </div>
        </AnalyticsSection>
    );
}

function splitRows(split: Record<string, number | null>, label: (key: string) => string) {
    return Object.entries(split)
        .filter(([key, value]) => key !== 'unknown' || (value ?? 0) > 0)
        .map(([key, value]) => ({ key, label: label(key), values: { accounts: value ?? 0 } }));
}

export function InventoryPanel({ inventory }: { inventory: InventorySection }) {
    const total = inventory.total ?? 0;
    const deviceRows = splitRows(inventory.byDeviceType, deviceTypeLabel);
    const packageRows = splitRows(inventory.byPackage, packageLabel);
    const single = [{ key: 'accounts', label: ar.dashboard_col_accounts, color: SINGLE_SERIES }];

    return (
        <AnalyticsSection
            title={ar.dashboard_section_inventory}
            description={ar.dashboard_section_inventory_desc}
            when={{ label: ar.dashboard_when_now, kind: 'now' }}
        >
            <MetricRow>
                <MetricCard label={ar.dashboard_inv_total} value={formatCount(inventory.total)} />
                <MetricCard label={ar.dashboard_kpi_active_now} value={formatCount(inventory.activeNow)} tone="ok" />
                <MetricCard label={ar.dashboard_kpi_suspended_now} value={formatCount(inventory.suspendedNow)} />
                <MetricCard label={ar.dashboard_inv_ready} value={formatCount(inventory.readyNow)} />
                <MetricCard label={ar.dashboard_inv_not_yet} value={formatCount(inventory.notYetActivatedNow)} />
            </MetricRow>
            <div className="dash-grid dash-grid--bento">
                <ChartCard
                    size="lg"
                    title={ar.dashboard_status_title}
                    empty={total === 0}
                    table={{
                        columns: [ar.dashboard_col_status, ar.dashboard_col_count],
                        rows: inventory.statuses.map((bucket) => [statusLabel(bucket), formatCount(bucket.count)]),
                    }}
                >
                    <StatusDonut buckets={inventory.statuses} total={total} />
                </ChartCard>
                <div className="dash-stack">
                    <ChartCard
                        size="sm"
                        title={ar.dashboard_device_title}
                        empty={total === 0}
                        table={{ columns: [ar.dashboard_col_type, ar.dashboard_col_count], rows: deviceRows.map((row) => [row.label, formatCount(row.values.accounts)]) }}
                    >
                        <CategoryBarChart rows={deviceRows} series={single} />
                    </ChartCard>
                    <ChartCard
                        size="sm"
                        title={ar.dashboard_package_title}
                        description={ar.dashboard_package_desc}
                        empty={total === 0}
                        table={{ columns: [ar.dashboard_col_type, ar.dashboard_col_count], rows: packageRows.map((row) => [row.label, formatCount(row.values.accounts)]) }}
                    >
                        <CategoryBarChart rows={packageRows} series={single} />
                    </ChartCard>
                </div>
            </div>
        </AnalyticsSection>
    );
}
