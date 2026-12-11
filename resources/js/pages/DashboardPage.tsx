import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { friendlyMessage } from '../api/client';
import {
    DEFAULT_ANALYTICS_PERIOD,
    dashboardExportUrl,
    fetchDashboardAnalytics,
    type AnalyticsPeriodKey,
    type DashboardAnalytics,
} from '../api/dashboardAnalytics';
import { AppShell } from '../components/AppShell';
import { EmptyState } from '../components/EmptyState';
import { Icon, type IconName } from '../components/Icon';
import { AnalyticsPeriodPicker } from '../components/dashboard/AnalyticsPeriodPicker';
import { ActivationsPanel, ApprovalsPanel, RequestsPanel } from '../components/dashboard/sections/WorkflowPanels';
import { HeadlineKpis, InventoryPanel, OperationsPanel } from '../components/dashboard/sections/EstatePanels';
import { BreakdownsPanel, FinancePanel, HealthPanel } from '../components/dashboard/sections/OversightPanels';
import { periodLine, scopeLine } from '../components/dashboard/format';
import { useAuth } from '../state/AuthContext';
import { ar } from '../i18n/ar';

/**
 * The admin tools, with descriptions that are not the heading again.
 *
 * Navigation for administrators, not data: every one of these pages checks
 * the administrator gate for itself.
 */
const ADMIN_TOOLS: Array<{ to: string; title: string; desc: string }> = [
    { to: '/admin/users',      title: ar.admin_dashboard_users, desc: ar.dash_admin_users_desc },
    { to: '/admin/extensions', title: ar.admin_ext_dashboard,   desc: ar.dash_admin_ext_desc },
    { to: '/admin/analytics',  title: ar.analytics_dashboard,   desc: ar.dash_admin_analytics_desc },
    { to: '/admin/audit',      title: ar.admin_dashboard_audit, desc: ar.dash_admin_audit_desc },
];

/** The sidebar's own icon for each workspace entry; anything new falls back to a chevron. */
const NAV_ICONS: Record<string, IconName> = {
    extensions: 'puzzle',
    accounts: 'database',
    devices: 'link',
    security: 'shield',
    help: 'help',
    requests: 'inbox',
    new_request: 'plus',
    my_entity: 'tree',
    hierarchy: 'tree',
    senders: 'users',
    provider_billing: 'coins',
    activation_data_entry: 'sheet',
};

/**
 * When the numbers were computed, in the SERVER's timezone — the one the
 * period boundaries are in — never the browser's.
 */
function generatedTime(data: DashboardAnalytics): string {
    try {
        return new Date(data.generatedAt).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: data.period.timezone });
    } catch {
        return data.generatedAt;
    }
}

/**
 * The home page: operational analytics for whoever is looking.
 *
 * The server decides which sections this person gets; the page renders what
 * arrived, in a fixed reading order — headline figures, what happened in the
 * period, the estate as it is now, requests, then the role-specific depth, then
 * configuration health. Nothing here reads a role to decide what to show.
 *
 * Changing the period keeps the previous numbers on screen, dimmed, until the
 * new ones arrive, so the layout never jumps under the reader.
 */
export function DashboardPage() {
    const { user, workspace } = useAuth();
    const [period, setPeriod] = useState<AnalyticsPeriodKey>(DEFAULT_ANALYTICS_PERIOD);
    const [data, setData] = useState<DashboardAnalytics | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        let cancelled = false;
        setLoading(true);
        setError(null);
        fetchDashboardAnalytics(period)
            .then((result) => { if (!cancelled) setData(result); })
            .catch((err: unknown) => { if (!cancelled) setError(friendlyMessage(err, ar.dashboard_error)); })
            .finally(() => { if (!cancelled) setLoading(false); });

        return () => { cancelled = true; };
    }, [period, attempt]);

    const displayName = user?.name || user?.email || '';
    const quickLinks = (workspace?.navigation ?? []).filter((item) => item.key !== 'dashboard');
    // The period the numbers on screen actually cover — the server's answer,
    // not the button just pressed, so a refetch in flight cannot mislabel them.
    const periodLabel = data === null ? '' : ar[`dashboard_period_${data.period.key}`];

    return (
        <AppShell>
            <div className="app-topbar">
                <div className="app-topbar__greeting">
                    <div>{ar.dash_hero_welcome(displayName)}</div>
                    <span>{new Date().toLocaleDateString('ar-EG', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}</span>
                </div>
            </div>

            {/* One toolbar: what this is, what it covers, and the one filter
                that scopes everything below it — with the period it resolved
                to stated beside the control, not repeated in every card. */}
            <section className="card dash-toolbar">
                <div className="dash-toolbar__intro">
                    <h1>{ar.dashboard_page_title}</h1>
                    {data !== null && <p className="dash-toolbar__scope">{scopeLine(data.scope)}</p>}
                </div>
                <div className="dash-toolbar__filters">
                    <AnalyticsPeriodPicker value={period} onChange={setPeriod} />
                    {data !== null && (
                        <p className="dash-toolbar__range">
                            <Icon name="calendar" size={15} />
                            <strong>{periodLabel}</strong>
                            <span>{periodLine(data.period)}</span>
                            {data.generatedAt !== '' && <span className="dash-toolbar__generated">{ar.dashboard_generated(generatedTime(data))}</span>}
                        </p>
                    )}
                    {/* A plain navigation to a streamed file: the session
                        cookie authorises it and the server builds only the
                        sections this person already sees above. */}
                    {data !== null && data.sections.length > 0 && (
                        <a className="btn btn-secondary btn-sm dash-toolbar__export" href={dashboardExportUrl(data.period.key)} rel="noopener" title={ar.dashboard_export_hint}>
                            <Icon name="sheet" size={15} />
                            {ar.dashboard_export}
                        </a>
                    )}
                </div>
            </section>

            {data === null && loading && <DashboardSkeleton />}

            {error !== null && (
                <div className="alert alert-error dash-error" role="alert">
                    <span>{error}</span>
                    <button type="button" className="btn btn-secondary btn-sm" onClick={() => setAttempt((n) => n + 1)}>{ar.dashboard_retry}</button>
                </div>
            )}

            {data !== null && (
                <div className={`dash-body${loading ? ' is-refreshing' : ''}`} aria-busy={loading}>
                    {data.sections.length === 0
                        ? <EmptyState icon="chart" title={ar.dashboard_empty_title} body={ar.dashboard_empty_body} />
                        : (
                            <>
                                <HeadlineKpis data={data} />
                                {data.operations && <OperationsPanel operations={data.operations} periodLabel={periodLabel} periodKey={data.period.key} />}
                                {data.inventory && <InventoryPanel inventory={data.inventory} />}
                                {data.requests && <RequestsPanel requests={data.requests} periodLabel={periodLabel} />}
                                {data.approvals && <ApprovalsPanel approvals={data.approvals} />}
                                {data.activations && <ActivationsPanel activations={data.activations} periodLabel={periodLabel} />}
                                {data.finance && <FinancePanel finance={data.finance} periodLabel={periodLabel} />}
                                {data.breakdowns && <BreakdownsPanel breakdowns={data.breakdowns} />}
                                {data.health && <HealthPanel health={data.health} />}
                            </>
                        )}
                </div>
            )}

            {quickLinks.length > 0 && (
                <section className="dash-section">
                    <header className="dash-section__header">
                        <div className="dash-section__titles"><h2>{ar.dash_section_quick}</h2></div>
                    </header>
                    <nav className="dash-shortcuts" aria-label={ar.dash_section_quick}>
                        {quickLinks.map((item) => (
                            <Link key={item.key} to={item.href} className="dash-shortcut">
                                <span className="dash-shortcut__icon"><Icon name={NAV_ICONS[item.key] ?? 'chevron'} /></span>
                                <span className="dash-shortcut__label">{(ar as unknown as Record<string, string>)[item.label] ?? item.label}</span>
                                <Icon name="chevron" size={16} className="dash-shortcut__go" />
                            </Link>
                        ))}
                    </nav>
                </section>
            )}

            {user?.is_admin && (
                <section className="dash-section">
                    <header className="dash-section__header">
                        <div className="dash-section__titles"><h2>{ar.dash_section_admin}</h2></div>
                    </header>
                    <div className="tools-grid">
                        {ADMIN_TOOLS.map(({ to, title, desc }) => (
                            <Link key={to} to={to} className="tool-card">
                                <h3>{title}</h3>
                                <p>{desc}</p>
                            </Link>
                        ))}
                    </div>
                </section>
            )}
        </AppShell>
    );
}

/** Placeholders with the page's own shape, so the first paint does not jump. */
function DashboardSkeleton() {
    return (
        <div className="dash-skeleton" aria-busy="true" aria-label={ar.dashboard_loading}>
            <div className="dash-skeleton__row" />
            <div className="dash-skeleton__grid">
                <div className="dash-skeleton__card" />
                <div className="dash-skeleton__card" />
            </div>
            <div className="dash-skeleton__row" />
        </div>
    );
}
