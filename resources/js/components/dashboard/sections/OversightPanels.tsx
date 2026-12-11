import { Link } from 'react-router-dom';
import {
    moneyToNumber,
    type BreakdownRow,
    type BreakdownsSection,
    type FinanceSection,
    type HealthSection,
} from '../../../api/dashboardAnalyticsContract';
import { arabicDate } from '../../../lib/arabicDate';
import { ar } from '../../../i18n/ar';
import { Icon } from '../../Icon';
import { AnalyticsSection } from '../AnalyticsSection';
import { ChartCard, DataTable, PanelCard } from '../ChartCard';
import { SINGLE_SERIES } from '../chartTheme';
import { MetricCard, MetricRow } from '../MetricCard';
import { TrendAreaChart } from '../TrendAreaChart';
import { formatCount, formatUsd } from '../format';

export function FinancePanel({ finance, periodLabel }: { finance: FinanceSection; periodLabel: string }) {
    const rows = finance.daily.map((day) => ({ date: day.date, amount: moneyToNumber(day.amountUsd) }));

    return (
        <AnalyticsSection
            title={ar.dashboard_section_finance}
            description={ar.dashboard_section_finance_desc}
            when={{ label: periodLabel, kind: 'period' }}
        >
            <MetricRow>
                <MetricCard label={ar.dashboard_kpi_supplier_total} value={formatUsd(finance.totalAmountUsd)} href="/tools/provider-billing" />
                <MetricCard label={ar.dashboard_fin_remaining} value={formatUsd(finance.remainingAmountUsd)} />
                <MetricCard label={ar.dashboard_fin_accounts} value={formatCount(finance.accounts)} hint={ar.dashboard_fin_accounts_hint} />
                <MetricCard label={ar.dashboard_fin_days} value={formatCount(finance.paidDays)} />
                <MetricCard label={ar.dashboard_fin_settled} value={formatCount(finance.settledDays)} />
                <MetricCard label={ar.dashboard_fin_review} value={formatCount(finance.needsReviewCount)} tone={(finance.needsReviewCount ?? 0) > 0 ? 'error' : undefined} />
            </MetricRow>
            <div className="dash-grid">
                <ChartCard
                    size="lg"
                    title={ar.dashboard_fin_daily_title}
                    description={finance.timezone === null ? ar.dashboard_fin_daily_desc : `${ar.dashboard_fin_daily_desc} ${ar.dashboard_fin_timezone(finance.timezone)}`}
                    empty={(finance.entryCount ?? 0) === 0}
                    table={{
                        columns: [ar.dashboard_col_date, ar.dashboard_col_amount, ar.dashboard_col_entries],
                        rows: finance.daily.map((day) => [arabicDate(day.date), formatUsd(day.amountUsd), formatCount(day.entries)]),
                    }}
                >
                    <TrendAreaChart
                        rows={rows}
                        series={[{ key: 'amount', label: ar.dashboard_col_amount, color: SINGLE_SERIES }]}
                        formatValue={(value) => `$${value.toLocaleString('en-US', { maximumFractionDigits: 2 })}`}
                        allowDecimals
                    />
                </ChartCard>
            </div>
        </AnalyticsSection>
    );
}

type Column = { key: keyof BreakdownRow; label: string };

const COLUMNS: Column[] = [
    { key: 'accounts', label: ar.dashboard_col_accounts },
    { key: 'active', label: ar.dashboard_col_active },
    { key: 'suspended', label: ar.dashboard_col_suspended },
    { key: 'filed', label: ar.dashboard_col_filed },
    { key: 'done', label: ar.dashboard_col_done },
    { key: 'notDone', label: ar.dashboard_col_not_done },
    { key: 'openNow', label: ar.dashboard_col_open },
];

/**
 * A breakdown table shows only the columns the server sent: an Operator's rows
 * carry no account counts, and an empty "الأجهزة" column would read as zero.
 */
function breakdownTable(rows: BreakdownRow[], first: string) {
    const columns = COLUMNS.filter((column) => rows.some((row) => row[column.key] !== undefined));

    return {
        columns: [first, ...columns.map((column) => column.label)],
        rows: rows.map((row) => [row.name, ...columns.map((column) => formatCount((row[column.key] as number | null | undefined) ?? null))]),
    };
}

export function BreakdownsPanel({ breakdowns }: { breakdowns: BreakdownsSection }) {
    const classifications = breakdowns.byClassification ?? [];
    const entities = breakdowns.byEntity ?? [];
    if (classifications.length === 0 && entities.length === 0) return null;

    return (
        <AnalyticsSection title={ar.dashboard_section_breakdowns} description={ar.dashboard_section_breakdowns_desc}>
            <div className="dash-grid">
                {classifications.length > 0 && (
                    <PanelCard title={ar.dashboard_by_classification}>
                        <DataTable table={breakdownTable(classifications, ar.dashboard_col_classification)} />
                    </PanelCard>
                )}
                {entities.length > 0 && (
                    <PanelCard title={ar.dashboard_by_entity}>
                        <DataTable table={breakdownTable(entities, ar.dashboard_col_entity)} />
                    </PanelCard>
                )}
            </div>
        </AnalyticsSection>
    );
}

export function HealthPanel({ health }: { health: HealthSection }) {
    const clean = (health.classificationsWithoutGroup ?? 0) === 0 && (health.classificationsWithoutOperator ?? 0) === 0;

    return (
        <AnalyticsSection
            title={ar.dashboard_section_health}
            description={ar.dashboard_section_health_desc}
            when={{ label: ar.dashboard_when_now, kind: 'now' }}
        >
            <MetricRow>
                <MetricCard label={ar.dashboard_health_active} value={formatCount(health.classificationsActive)} />
                <MetricCard label={ar.dashboard_health_with_group} value={formatCount(health.classificationsWithGroup)} tone="ok" />
                <MetricCard
                    label={ar.dashboard_health_without_group}
                    value={formatCount(health.classificationsWithoutGroup)}
                    hint={ar.dashboard_health_without_group_hint}
                    tone={(health.classificationsWithoutGroup ?? 0) > 0 ? 'error' : undefined}
                />
                <MetricCard label={ar.dashboard_health_without_operator} value={formatCount(health.classificationsWithoutOperator)} tone={(health.classificationsWithoutOperator ?? 0) > 0 ? 'error' : undefined} />
                <MetricCard label={ar.dashboard_health_dispatch_failed} value={formatCount(health.activationDispatchFailed)} href="/admin/intake/activations" />
                <MetricCard label={ar.dashboard_health_unassigned} value={formatCount(health.accountsWithoutClassification)} href="/tools/accounts" />
            </MetricRow>
            {clean
                ? <p className="dash-health__ok"><Icon name="check" size={16} />{ar.dashboard_health_all_good}</p>
                : (
                    <div className="dash-grid dash-grid--halves">
                        {health.withoutGroup.length > 0 && (
                            <PanelCard title={ar.dashboard_health_without_group}>
                                <ul className="dash-health__list">
                                    {health.withoutGroup.map((item) => (
                                        <li key={item.id}>
                                            <Link to={`/hierarchy/classifications/${item.id}`}>{item.name}</Link>
                                            <span className="badge badge-warn">{ar[`dashboard_health_group_${item.reason}`]}</span>
                                        </li>
                                    ))}
                                </ul>
                            </PanelCard>
                        )}
                        {health.withoutOperator.length > 0 && (
                            <PanelCard title={ar.dashboard_health_without_operator}>
                                <ul className="dash-health__list">
                                    {health.withoutOperator.map((item) => (
                                        <li key={item.id}>
                                            <Link to={`/hierarchy/classifications/${item.id}`}>{item.name}</Link>
                                            <span className="dash-health__go">{ar.dashboard_health_open_classification}</span>
                                        </li>
                                    ))}
                                </ul>
                            </PanelCard>
                        )}
                    </div>
                )}
        </AnalyticsSection>
    );
}
