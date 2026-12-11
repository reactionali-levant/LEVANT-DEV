import { api } from './client';
import {
    normalizeDashboardAnalytics,
    normalizeOperationDrilldown,
    type AnalyticsPeriodKey,
    type DashboardAnalytics,
    type OperationDrilldown,
    type OperationType,
} from './dashboardAnalyticsContract';

/**
 * The home dashboard's analytics for one period.
 *
 * The server decides which sections come back; this only refuses a payload it
 * cannot read, so the page shows an error rather than numbers it had to guess.
 */
export async function fetchDashboardAnalytics(period: AnalyticsPeriodKey): Promise<DashboardAnalytics> {
    const { data } = await api.get<unknown>('/api/platform/dashboard/analytics', { params: { period } });
    const parsed = normalizeDashboardAnalytics(data);
    if (parsed === null) {
        throw new Error('dashboard_analytics_unreadable');
    }

    return parsed;
}

/**
 * One page of the rows behind an operation card. The server resolves whose
 * rows these are from the session; the page names only a type and a period.
 */
export async function fetchOperationDrilldown(type: OperationType, period: AnalyticsPeriodKey, page: number): Promise<OperationDrilldown> {
    const { data } = await api.get<unknown>('/api/platform/dashboard/operations', { params: { type, period, page } });
    const parsed = normalizeOperationDrilldown(data);
    if (parsed === null) {
        throw new Error('operation_drilldown_unreadable');
    }

    return parsed;
}

export * from './dashboardAnalyticsContract';
