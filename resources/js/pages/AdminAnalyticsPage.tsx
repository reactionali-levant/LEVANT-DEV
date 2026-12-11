import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { adminAnalytics, AnalyticsSummary } from '../api/auth';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { MiniChart } from '../components/MiniChart';
import { ar } from '../i18n/ar';

const sourceLabel: Record<string, string> = {
    telegram:  ar.analytics_source_telegram,
    extension: ar.analytics_source_extension,
    api:       ar.analytics_source_api,
    web:       ar.analytics_source_web,
};

const statusLabel: Record<string, string> = {
    found:         ar.cr_status_found,
    not_found:     ar.cr_status_not_found,
    empty:         ar.cr_status_empty,
    auth_error:    ar.cr_status_auth_error,
    service_error: ar.cr_status_service_error,
    forbidden:     ar.cr_status_forbidden,
    invalid_input: ar.cr_status_invalid_input,
};

export function AdminAnalyticsPage() {
    const [data, setData] = useState<AnalyticsSummary | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        adminAnalytics()
            .then(setData)
            .catch((err) => setError(friendlyMessage(err, ar.generic_error)));
    }, []);

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.analytics_title}</h1>
                    {data && (
                        <p className="sub">{ar.analytics_generated_at}: {new Date(data.generated_at).toLocaleString('ar')}</p>
                    )}
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}
            {!data && !error && <p className="empty">{ar.loading}</p>}

            {data && (
                <>
                    {/* Top stat cards */}
                    <div className="metric-grid">
                        <Metric label={ar.analytics_card_today} value={data.codes.today} />
                        <Metric label={ar.analytics_card_7d}    value={data.codes.last_7d} />
                        <Metric label={ar.analytics_card_30d}   value={data.codes.last_30d} />
                        <Metric label={ar.analytics_card_success} value={data.codes.success_30d} variant="ok" />
                        <Metric label={ar.analytics_card_failed}  value={data.codes.failed_30d}  variant="error" />
                        <Metric label={ar.analytics_card_active_tokens} value={data.active_extension_tokens} />
                    </div>

                    {/* 7-day code-request chart */}
                    <section className="card" style={{ marginTop: '1rem' }}>
                        <h2>{ar.dash_chart_title}</h2>
                        <MiniChart data={data.codes.daily_7d} />
                    </section>

                    {/* Source split */}
                    <h3 style={{ marginTop: '1.5rem', color: 'var(--ink)' }}>{ar.analytics_section_sources}</h3>
                    <div className="metric-grid">
                        {Object.entries(data.sources_30d).map(([k, v]) => (
                            <Metric key={k} label={sourceLabel[k] ?? k} value={v} />
                        ))}
                    </div>

                    {/* Pairing counts */}
                    <h3 style={{ marginTop: '1.5rem', color: 'var(--ink)' }}>{ar.analytics_section_pairing}</h3>
                    <div className="metric-grid">
                        <Metric label={ar.analytics_pairing_started}   value={data.pairing.started_30d} />
                        <Metric label={ar.analytics_pairing_completed} value={data.pairing.completed_30d} variant="ok" />
                        <Metric label={ar.analytics_pairing_failed}    value={data.pairing.failed_30d}    variant="error" />
                    </div>

                    {/* Top users */}
                    <h3 style={{ marginTop: '1.5rem', color: 'var(--ink)' }}>{ar.analytics_section_top_users}</h3>
                    {data.top_users_30d.length === 0
                        ? <p className="empty">{ar.analytics_no_data}</p>
                        : (
                            <div className="admin-table-wrap">
                                <table className="admin-table">
                                    <thead>
                                        <tr><th>{ar.admin_user_name}</th><th>{ar.analytics_email}</th><th>{ar.analytics_count}</th></tr>
                                    </thead>
                                    <tbody>
                                        {data.top_users_30d.map((u) => (
                                            <tr key={u.user_id ?? u.email}>
                                                <td>{u.name ?? '—'}</td>
                                                <td><code>{u.email ?? '—'}</code></td>
                                                <td>{u.count}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}

                    {/* Recent requests — answers "this mailbox was
                        requested by this person, when, with what outcome".
                        Replaces the older Top Emails panel: the activity
                        log is more useful than a frequency leaderboard. */}
                    <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'baseline', marginTop: '1.5rem', flexWrap: 'wrap', gap: '.5rem' }}>
                        <h3 style={{ margin: 0, color: 'var(--ink)' }}>{ar.analytics_section_recent_req}</h3>
                        <Link to="/admin/code-requests" className="link-btn">{ar.analytics_view_all_requests}</Link>
                    </div>
                    {data.recent_requests.length === 0
                        ? <p className="empty">{ar.analytics_no_data}</p>
                        : (
                            <div className="admin-table-wrap admin-table-wrap--scroll">
                                <table className="admin-table">
                                    <thead>
                                        <tr>
                                            <th>{ar.analytics_when}</th>
                                            <th>{ar.analytics_recent_user}</th>
                                            <th>{ar.analytics_recent_target}</th>
                                            <th>{ar.analytics_status}</th>
                                            <th>{ar.analytics_source}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.recent_requests.map((row, i) => (
                                            <tr key={i}>
                                                <td>{row.occurred_at ? new Date(row.occurred_at).toLocaleString('ar') : '—'}</td>
                                                <td>
                                                    {row.user_name ? (
                                                        <div style={{ display: 'flex', flexDirection: 'column' }}>
                                                            <strong style={{ color: 'var(--ink)' }}>{row.user_name}</strong>
                                                            {row.user_email && (
                                                                <code style={{ background: 'transparent', padding: 0, color: 'var(--ink-soft)', fontSize: '.82rem' }}>
                                                                    {row.user_email}
                                                                </code>
                                                            )}
                                                        </div>
                                                    ) : (
                                                        <span style={{ color: 'var(--ink-soft)' }}>—</span>
                                                    )}
                                                </td>
                                                <td><code>{row.email}</code></td>
                                                <td>
                                                    {row.success
                                                        ? <span className="badge badge-ok">{statusLabel[row.status] ?? row.status}</span>
                                                        : <span className="badge badge-error">{statusLabel[row.status] ?? row.status}</span>}
                                                </td>
                                                <td><code>{sourceLabel[row.source] ?? row.source}</code></td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}

                    {/* Recent failures */}
                    <h3 style={{ marginTop: '1.5rem', color: 'var(--ink)' }}>{ar.analytics_section_failures}</h3>
                    {data.recent_failures.length === 0
                        ? <p className="empty">{ar.analytics_no_data}</p>
                        : (
                            <div className="admin-table-wrap">
                                <table className="admin-table">
                                    <thead>
                                        <tr>
                                            <th>{ar.analytics_when}</th>
                                            <th>{ar.analytics_source}</th>
                                            <th>{ar.analytics_status}</th>
                                            <th>{ar.analytics_email}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.recent_failures.map((row, i) => (
                                            <tr key={i}>
                                                <td>{row.occurred_at ? new Date(row.occurred_at).toLocaleString('ar') : '—'}</td>
                                                <td><code>{sourceLabel[row.source] ?? row.source}</code></td>
                                                <td><span className="badge badge-error">{statusLabel[row.status] ?? row.status}</span></td>
                                                <td><code>{row.email}</code></td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                </>
            )}
        </AppShell>
    );
}

function Metric({ label, value, variant }: { label: string; value: number; variant?: 'ok' | 'error' }) {
    const color =
        variant === 'ok'    ? 'var(--teal)' :
        variant === 'error' ? 'var(--danger)' :
                              'var(--ink)';
    return (
        <div className="metric-card">
            <div className="metric-label">{label}</div>
            <div className="metric-value" style={{ color }}>{value.toLocaleString('ar')}</div>
        </div>
    );
}
