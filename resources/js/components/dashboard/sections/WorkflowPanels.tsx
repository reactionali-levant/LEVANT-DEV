import {
    OPERATION_TYPES,
    shareOf,
    type ActivationsSection,
    type ApprovalsSection,
    type RequestsSection,
} from '../../../api/dashboardAnalyticsContract';
import { arabicDate } from '../../../lib/arabicDate';
import { ar } from '../../../i18n/ar';
import { AnalyticsSection } from '../AnalyticsSection';
import { CategoryBarChart, type CategoryRow } from '../CategoryBarChart';
import { ChartCard, DataTable, PanelCard } from '../ChartCard';
import { OUTCOME_COLORS, SINGLE_SERIES } from '../chartTheme';
import { MetricCard, MetricRow } from '../MetricCard';
import { StatusList } from '../StatusList';
import { TrendAreaChart } from '../TrendAreaChart';
import { deviceTypeLabel, formatCount, formatDuration, formatPercent, packageLabel, requestTypeLabel } from '../format';

export function RequestsPanel({ requests, periodLabel }: { requests: RequestsSection; periodLabel: string }) {
    const { outcomes, performance, conversions } = requests;
    const mixRows: CategoryRow[] = OPERATION_TYPES.map((type) => ({
        key: type,
        label: requestTypeLabel(type),
        values: { filed: requests.filedByType[type] ?? 0 },
    }));
    // Shown only when it happens: a converted request with no history is
    // counted here rather than given a type nobody filed.
    if ((requests.filedUnknown ?? 0) > 0) {
        mixRows.push({ key: 'unknown', label: ar.dashboard_mix_unknown, values: { filed: requests.filedUnknown ?? 0 } });
    }

    return (
        <AnalyticsSection
            title={ar.dashboard_section_requests}
            description={ar.dashboard_section_requests_desc}
            when={{ label: periodLabel, kind: 'period' }}
        >
            <MetricRow>
                <MetricCard label={ar.dashboard_req_filed} value={formatCount(outcomes.filed)} />
                <MetricCard label={ar.dashboard_req_done} value={formatCount(outcomes.done)} tone="ok" />
                <MetricCard label={ar.dashboard_req_not_done} value={formatCount(outcomes.notDone)} hint={ar.dashboard_req_not_done_hint} />
                <MetricCard label={ar.dashboard_req_rejected} value={formatCount(outcomes.rejected)} />
                <MetricCard label={ar.dashboard_kpi_open_now} value={formatCount(outcomes.openNow)} />
                <MetricCard label={ar.dashboard_req_actionable} value={formatCount(outcomes.actionableNow)} />
            </MetricRow>
            <div className="dash-grid dash-grid--thirds">
                <ChartCard
                    size="md"
                    title={ar.dashboard_mix_title}
                    description={ar.dashboard_mix_desc}
                    empty={(outcomes.filed ?? 0) === 0}
                    table={{ columns: [ar.dashboard_col_type, ar.dashboard_col_count], rows: mixRows.map((row) => [row.label, formatCount(row.values.filed)]) }}
                >
                    <CategoryBarChart rows={mixRows} series={[{ key: 'filed', label: ar.dashboard_col_filed, color: SINGLE_SERIES }]} />
                </ChartCard>
                <PanelCard title={ar.dashboard_speed_title} description={ar.dashboard_speed_desc}>
                    <MetricRow inset>
                        <MetricCard label={ar.dashboard_speed_median} value={formatDuration(performance.leadTime.medianHours)} hint={ar.dashboard_speed_hint} />
                        <MetricCard label={ar.dashboard_speed_p90} value={formatDuration(performance.leadTime.p90Hours)} />
                        <MetricCard label={ar.dashboard_speed_oldest_open} value={formatDuration(performance.oldestOpenHours)} />
                        <MetricCard
                            label={ar.dashboard_speed_overdue}
                            value={formatCount(performance.overdueNow)}
                            hint={ar.dashboard_speed_overdue_hint}
                            tone={(performance.overdueNow ?? 0) > 0 ? 'error' : undefined}
                        />
                    </MetricRow>
                </PanelCard>
                <PanelCard title={ar.dashboard_conv_title} description={ar.dashboard_conv_desc}>
                    <MetricRow inset>
                        <MetricCard label={ar.dashboard_conv_total} value={formatCount(conversions.total)} />
                        <MetricCard label={ar.dashboard_conv_rate} value={formatPercent(shareOf(conversions.filedConverted, conversions.filed))} hint={ar.dashboard_conv_rate_hint} />
                        {conversions.byYou !== undefined && <MetricCard label={ar.dashboard_conv_by_you} value={formatCount(conversions.byYou)} />}
                    </MetricRow>
                    {conversions.pairs.length === 0
                        ? <p className="dash-panel__note">{ar.dashboard_conv_none}</p>
                        : (
                            <div className="dash-panel__table">
                                <DataTable table={{
                                    columns: [ar.dashboard_conv_from, ar.dashboard_conv_to, ar.dashboard_col_count],
                                    rows: conversions.pairs.map((pair) => [requestTypeLabel(pair.from), requestTypeLabel(pair.to), formatCount(pair.count)]),
                                }} />
                            </div>
                        )}
                </PanelCard>
            </div>
        </AnalyticsSection>
    );
}

export function ApprovalsPanel({ approvals }: { approvals: ApprovalsSection }) {
    return (
        <AnalyticsSection title={ar.dashboard_section_approvals}>
            <MetricRow>
                <MetricCard label={ar.dashboard_kpi_awaiting} value={formatCount(approvals.pendingNow)} href="/requests" />
                <MetricCard label={ar.dashboard_appr_approved} value={formatCount(approvals.approved)} tone="ok" />
                <MetricCard label={ar.dashboard_appr_rejected} value={formatCount(approvals.rejected)} />
                <MetricCard label={ar.dashboard_appr_oldest} value={formatDuration(approvals.oldestPendingHours)} />
                <MetricCard label={ar.dashboard_appr_wait} value={formatDuration(approvals.wait.medianHours)} />
            </MetricRow>
        </AnalyticsSection>
    );
}

const WAITING_KEYS = ['waiting_for_account', 'pending', 'awaiting_failure_reason', 'dispatch_failed'] as const;

function splitRows(values: Record<string, number | null>, label: (key: string) => string): CategoryRow[] {
    return Object.entries(values)
        .filter(([key, value]) => key !== 'other' || (value ?? 0) > 0)
        .map(([key, value]) => ({ key, label: label(key), values: { activated: value ?? 0 } }));
}

export function ActivationsPanel({ activations, periodLabel }: { activations: ActivationsSection; periodLabel: string }) {
    const series = [
        { key: 'activated', label: ar.dashboard_act_activated, color: OUTCOME_COLORS.activated },
        { key: 'failed', label: ar.dashboard_act_failed_series, color: OUTCOME_COLORS.failed },
    ];
    const decided = (activations.activated ?? 0) + (activations.failed ?? 0);
    const packages = splitRows(activations.byPackage, packageLabel);
    const devices = splitRows(activations.byDeviceType, deviceTypeLabel);
    const single = [{ key: 'activated', label: ar.dashboard_act_activated, color: SINGLE_SERIES }];

    return (
        <AnalyticsSection
            title={ar.dashboard_section_activations}
            description={ar.dashboard_section_activations_desc}
            when={{ label: periodLabel, kind: 'period' }}
        >
            <MetricRow>
                <MetricCard label={ar.dashboard_kpi_activated} value={formatCount(activations.activated)} tone="ok" />
                <MetricCard label={ar.dashboard_act_failed} value={formatCount(activations.failed)} tone={(activations.failed ?? 0) > 0 ? 'error' : undefined} />
                <MetricCard label={ar.dashboard_act_success_rate} value={formatPercent(activations.successRate)} />
                <MetricCard label={ar.dashboard_act_waiting} value={formatCount(activations.waitingTotal)} href="/requests" />
                <MetricCard label={ar.dashboard_act_oldest} value={formatDuration(activations.oldestWaitingHours)} />
                <MetricCard label={ar.dashboard_act_processing} value={formatDuration(activations.processingTime.medianHours)} />
            </MetricRow>
            <div className="dash-grid dash-grid--split">
                <ChartCard
                    size="lg"
                    title={ar.dashboard_act_trend_title}
                    description={ar.dashboard_act_trend_desc}
                    empty={decided === 0}
                    emptyText={ar.dashboard_no_activity}
                    legend={series}
                    table={{
                        columns: [ar.dashboard_col_date, ar.dashboard_act_activated, ar.dashboard_act_failed_series],
                        rows: activations.trend.map((point) => [arabicDate(point.date), formatCount(point.activated), formatCount(point.failed)]),
                    }}
                >
                    <TrendAreaChart rows={activations.trend.map((point) => ({ ...point }))} series={series} />
                </ChartCard>
                <PanelCard title={ar.dashboard_act_waiting_title} description={ar.dashboard_act_waiting_desc}>
                    <StatusList items={WAITING_KEYS.map((key) => ({
                        key,
                        label: ar[`dashboard_act_${key}`],
                        value: activations.waitingNow[key] ?? null,
                        alert: key === 'dispatch_failed' || key === 'waiting_for_account',
                    }))} />
                </PanelCard>
            </div>
            <div className="dash-grid dash-grid--halves">
                <ChartCard
                    size="sm"
                    title={ar.dashboard_package_title}
                    empty={(activations.activated ?? 0) === 0}
                    table={{ columns: [ar.dashboard_col_type, ar.dashboard_col_count], rows: packages.map((row) => [row.label, formatCount(row.values.activated)]) }}
                >
                    <CategoryBarChart rows={packages} series={single} />
                </ChartCard>
                <ChartCard
                    size="sm"
                    title={ar.dashboard_device_title}
                    empty={(activations.activated ?? 0) === 0}
                    table={{ columns: [ar.dashboard_col_type, ar.dashboard_col_count], rows: devices.map((row) => [row.label, formatCount(row.values.activated)]) }}
                >
                    <CategoryBarChart rows={devices} series={single} />
                </ChartCard>
            </div>
        </AnalyticsSection>
    );
}
