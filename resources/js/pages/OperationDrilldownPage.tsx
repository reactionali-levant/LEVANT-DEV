import { useEffect, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { friendlyMessage } from '../api/client';
import {
    DEFAULT_ANALYTICS_PERIOD,
    fetchOperationDrilldown,
    isAnalyticsPeriodKey,
    isOperationType,
    operationDrilldownExportUrl,
    type AnalyticsPeriodKey,
    type OperationDrilldown,
    type OperationDrilldownRow,
} from '../api/dashboardAnalytics';
import { AdminTable } from '../components/AdminTable';
import { AppShell } from '../components/AppShell';
import { EmptyState } from '../components/EmptyState';
import { Icon } from '../components/Icon';
import { AnalyticsPeriodPicker } from '../components/dashboard/AnalyticsPeriodPicker';
import { distinctDevices, instantIn, operationLabel, operationsCount, periodLine, scopeLine } from '../components/dashboard/format';
import { ar } from '../i18n/ar';

/** Server tone → the badge class that carries it, as on the Request Center. */
const TONES: Record<string, string> = {
    ok: 'badge-ok',
    error: 'badge-error',
    waiting: 'badge-warn',
    active: 'badge-warn',
};

function identifierKind(row: OperationDrilldownRow): string {
    if (row.identifierType === 'serial') return ar.drill_identifier_serial;
    if (row.identifierType === 'account_number') return ar.drill_identifier_account;

    return row.identifierType ?? '';
}

/**
 * The rows behind one operation card: `/dashboard/operations/:type?period=`.
 *
 * The page names a type, a period and a page number, and nothing else — the
 * server resolves whose rows these are from the session, with the same
 * resolver the dashboard uses, and returns exactly the rows the card counts.
 * The period comes with the link from the dashboard and can be changed here;
 * the URL carries it, so a copied link opens the same slice.
 *
 * The executor column exists only when the server says so. A Sender's rows
 * name nobody, and the page does not print «غير مسجل» over a name that was
 * recorded — it leaves the column out.
 */
export function OperationDrilldownPage() {
    const { type: rawType } = useParams();
    const [searchParams, setSearchParams] = useSearchParams();
    const type = isOperationType(rawType) ? rawType : null;
    const requestedPeriod = searchParams.get('period');
    const period: AnalyticsPeriodKey = isAnalyticsPeriodKey(requestedPeriod) ? requestedPeriod : DEFAULT_ANALYTICS_PERIOD;
    const requestedPage = Number(searchParams.get('page') ?? '1');
    const page = Number.isInteger(requestedPage) && requestedPage >= 1 ? requestedPage : 1;

    const [data, setData] = useState<OperationDrilldown | null>(null);
    const [loading, setLoading] = useState(type !== null);
    const [error, setError] = useState<string | null>(null);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        if (type === null) return undefined;

        let cancelled = false;
        setLoading(true);
        setError(null);
        fetchOperationDrilldown(type, period, page)
            .then((result) => { if (!cancelled) setData(result); })
            .catch((err: unknown) => { if (!cancelled) setError(friendlyMessage(err, ar.drill_error)); })
            .finally(() => { if (!cancelled) setLoading(false); });

        return () => { cancelled = true; };
    }, [type, period, page, attempt]);

    const navigate = (next: { period?: AnalyticsPeriodKey; page?: number }) => {
        const params = new URLSearchParams(searchParams);
        if (next.period !== undefined) {
            params.set('period', next.period);
            params.delete('page');
        }
        if (next.page !== undefined) params.set('page', String(next.page));
        setSearchParams(params);
    };

    if (type === null) {
        return (
            <AppShell>
                <Link to="/dashboard" className="drill-back"><Icon name="chevron" size={14} />{ar.drill_back}</Link>
                <EmptyState icon="chart" title={ar.drill_unknown_type} body="" />
            </AppShell>
        );
    }

    const showsExecutor = data?.showsExecutor === true;
    const periodKey = data?.period.key ?? period;

    return (
        <AppShell>
            <Link to={`/dashboard`} className="drill-back"><Icon name="chevron" size={14} />{ar.drill_back}</Link>

            <section className="card dash-toolbar">
                <div className="dash-toolbar__intro">
                    <h1>{operationLabel(type)}</h1>
                    {data !== null && <p className="dash-toolbar__scope">{scopeLine(data.scope)}</p>}
                </div>
                <div className="dash-toolbar__filters">
                    <AnalyticsPeriodPicker value={period} onChange={(next) => navigate({ period: next })} />
                    {data !== null && (
                        <p className="dash-toolbar__range">
                            <Icon name="calendar" size={15} />
                            <strong>{ar[`dashboard_period_${data.period.key}`]}</strong>
                            <span>{periodLine(data.period)}</span>
                        </p>
                    )}
                    {data !== null && (data.total ?? 0) > 0 && (
                        <a className="btn btn-secondary btn-sm dash-toolbar__export" href={operationDrilldownExportUrl(type, periodKey)} rel="noopener" title={ar.drill_export_hint}>
                            <Icon name="sheet" size={15} />
                            {ar.drill_export}
                        </a>
                    )}
                </div>
            </section>

            {error !== null && (
                <div className="alert alert-error dash-error" role="alert">
                    <span>{error}</span>
                    <button type="button" className="btn btn-secondary btn-sm" onClick={() => setAttempt((n) => n + 1)}>{ar.dashboard_retry}</button>
                </div>
            )}

            {data === null && loading && <p className="empty" aria-busy="true">{ar.drill_loading}</p>}

            {data !== null && (
                <div className={`dash-body${loading ? ' is-refreshing' : ''}`} aria-busy={loading}>
                    <p className="drill-summary">
                        <strong>{ar.drill_summary(operationsCount(data.total), distinctDevices(data.devices))}</strong>
                    </p>

                    {data.items.length === 0
                        ? <EmptyState icon="chart" title={ar.drill_empty} body="" />
                        : (
                            <AdminTable className="drill-table" aria-label={operationLabel(type)}>
                                <thead>
                                    <tr>
                                        <th scope="col">{ar.drill_col_reference}</th>
                                        <th scope="col">{ar.drill_col_identifier}</th>
                                        <th scope="col">{ar.drill_col_account}</th>
                                        <th scope="col">{ar.drill_col_completed}</th>
                                        {showsExecutor && <th scope="col">{ar.drill_col_executor}</th>}
                                        <th scope="col">{ar.drill_col_classification}</th>
                                        <th scope="col">{ar.drill_col_entity}</th>
                                        <th scope="col">{ar.drill_col_place}</th>
                                        <th scope="col">{ar.drill_col_state}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {data.items.map((row, index) => (
                                        <tr key={`${row.reference ?? 'row'}-${index}`}>
                                            <td>{row.reference ?? '—'}</td>
                                            <td>
                                                <span dir="ltr">{row.identifierValue ?? '—'}</span>
                                                {row.identifierValue !== null && <span className="drill-muted"> · {identifierKind(row)}</span>}
                                            </td>
                                            <td><span dir="ltr">{row.accountNumber ?? '—'}</span></td>
                                            <td>{instantIn(row.completedAt, data.period.timezone)}</td>
                                            {showsExecutor && (
                                                <td className={row.executor === null ? 'drill-muted' : undefined}>
                                                    {row.executor ?? ar.drill_not_recorded}
                                                </td>
                                            )}
                                            <td className="drill-table__wrap">
                                                {row.classification ?? '—'}
                                                {!row.hierarchyResolved && (
                                                    <span className="badge badge-warn hierarchy-trail__badge" title={ar.hierarchy_historical_hint}>{ar.hierarchy_historical}</span>
                                                )}
                                            </td>
                                            <td className="drill-table__wrap">{row.entity ?? '—'}</td>
                                            <td className="drill-table__wrap">{row.distributionPlace ?? '—'}</td>
                                            <td><span className={`badge ${TONES[row.finalStateTone] ?? ''}`}>{row.finalState || '—'}</span></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </AdminTable>
                        )}

                    {data.meta.lastPage > 1 && (
                        <nav className="pagination" aria-label={ar.drill_page(data.meta.page, data.meta.lastPage)}>
                            <button type="button" className="link-btn" disabled={data.meta.page <= 1 || loading} onClick={() => navigate({ page: data.meta.page - 1 })}>{ar.previous}</button>
                            <span>{ar.drill_page(data.meta.page, data.meta.lastPage)}</span>
                            <button type="button" className="link-btn" disabled={data.meta.page >= data.meta.lastPage || loading} onClick={() => navigate({ page: data.meta.page + 1 })}>{ar.next}</button>
                        </nav>
                    )}
                </div>
            )}
        </AppShell>
    );
}
