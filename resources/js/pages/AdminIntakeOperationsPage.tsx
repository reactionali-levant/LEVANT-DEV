import { useEffect, useState } from 'react';
import { adminIntakeOperations, IntakeOperationsSummary } from '../api/intake';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { ar } from '../i18n/ar';

const commandLabel: Record<string, string> = {
    new_activation: ar.intake_cmd_new_activation,
    fault: ar.intake_cmd_fault,
    password_change: ar.intake_cmd_password_change,
};

export function AdminIntakeOperationsPage() {
    const [data, setData] = useState<IntakeOperationsSummary | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        adminIntakeOperations()
            .then(setData)
            .catch((err) => setError(friendlyMessage(err, ar.generic_error)));
    }, []);

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.intake_ops_title}</h1>
                    {data && <p className="sub">{ar.analytics_generated_at}: {new Date(data.generated_at).toLocaleString('ar')}</p>}
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}
            {!data && !error && <p className="empty">{ar.loading}</p>}

            {data && (
                <>
                    <div className="metric-grid">
                        <Metric label={ar.intake_ops_pending} value={data.summary.pending} />
                        <Metric label={ar.intake_ops_overdue} value={data.summary.overdue} variant="error" />
                        <Metric label={ar.intake_ops_resolved} value={data.summary.resolved} variant="ok" />
                        <Metric label={ar.intake_ops_avg_resolution} value={data.summary.avg_resolution_hours ?? '—'} />
                    </div>

                    <section className="card" style={{ marginTop: '1rem' }}>
                        <h2>{ar.intake_ops_sla_title}</h2>
                        <div style={{ display: 'flex', gap: '.75rem', flexWrap: 'wrap' }}>
                            {Object.entries(data.sla_hours).map(([command, hours]) => (
                                <span key={command} className="badge">{commandLabel[command] ?? command}: {hours.toLocaleString('ar')} {ar.intake_ops_hours}</span>
                            ))}
                        </div>
                    </section>

                    <h3 style={{ marginTop: '1.5rem', color: 'var(--ink)' }}>{ar.intake_ops_overdue_list}</h3>
                    {data.overdue.length === 0 ? <p className="empty">{ar.intake_ops_no_overdue}</p> : (
                        <div className="admin-table-wrap admin-table-wrap--scroll">
                            <table className="admin-table">
                                <thead>
                                    <tr>
                                        <th>{ar.intake_col_reference}</th>
                                        <th>{ar.intake_col_command}</th>
                                        <th>الأولوية</th>
                                        <th>{ar.intake_col_identifier}</th>
                                        <th>{ar.intake_col_sender}</th>
                                        <th>{ar.intake_ops_party}</th>
                                        <th>{ar.intake_ops_group}</th>
                                        <th>{ar.intake_col_owner}</th>
                                        <th>{ar.intake_ops_age}</th>
                                        <th>{ar.intake_ops_sla}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {data.overdue.map((row) => (
                                        <tr key={row.id}>
                                            <td><code>{row.reference ?? '—'}</code></td>
                                            <td>{commandLabel[row.command] ?? row.command}</td>
                                            <td>{row.priority_label}</td>
                                            <td><code>{row.identifier_value}</code></td>
                                            <td>{row.sender_label ?? '—'}</td>
                                            <td>{row.party_name ?? '—'}</td>
                                            <td>{row.group_name ?? '—'}</td>
                                            <td>{row.owner_name ?? '—'}</td>
                                            <td>{formatHours(row.age_hours)}</td>
                                            <td>{row.sla_hours.toLocaleString('ar')} {ar.intake_ops_hours}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    <h3 style={{ marginTop: '1.5rem', color: 'var(--ink)' }}>{ar.intake_ops_pending_by_operator}</h3>
                    <SimpleTable rows={data.pending_by_operator.map((row) => ({
                        key: String(row.operator_id ?? 'unassigned'),
                        cols: [row.operator_name ?? ar.intake_party_unassigned, row.pending, row.overdue],
                    }))} headers={[ar.intake_col_owner, ar.intake_ops_pending, ar.intake_ops_overdue]} />

                    <h3 style={{ marginTop: '1.5rem', color: 'var(--ink)' }}>{ar.intake_ops_pending_by_party}</h3>
                    <SimpleTable rows={data.pending_by_party.map((row) => ({
                        key: String(row.party_id ?? 'unassigned'),
                        cols: [row.party_name ?? ar.intake_party_no_group, row.group_name ?? '—', row.pending, row.overdue, row.assigned_operators_count],
                    }))} headers={[ar.intake_ops_party, ar.intake_ops_group, ar.intake_ops_pending, ar.intake_ops_overdue, ar.intake_ops_assigned_operators]} />

                    <h3 style={{ marginTop: '1.5rem', color: 'var(--ink)' }}>{ar.intake_ops_operator_stats}</h3>
                    <SimpleTable rows={data.operator_stats.map((row) => ({
                        key: String(row.operator_id),
                        cols: [row.operator_name ?? '—', row.pending, row.overdue, row.resolved, formatHours(row.avg_resolution_hours)],
                    }))} headers={[ar.intake_col_owner, ar.intake_ops_pending, ar.intake_ops_overdue, ar.intake_ops_resolved, ar.intake_ops_avg_resolution]} />
                </>
            )}
        </AppShell>
    );
}

function formatHours(value: number | string | null): string {
    if (value === null) return '—';
    if (typeof value === 'string') return value;
    return `${value.toLocaleString('ar')} ${ar.intake_ops_hours}`;
}

function Metric({ label, value, variant }: { label: string; value: number | string; variant?: 'ok' | 'error' }) {
    const color = variant === 'ok' ? 'var(--teal)' : variant === 'error' ? 'var(--danger)' : 'var(--ink)';
    return (
        <div className="metric-card">
            <div className="metric-label">{label}</div>
            <div className="metric-value" style={{ color }}>{typeof value === 'number' ? value.toLocaleString('ar') : value}</div>
        </div>
    );
}

function SimpleTable({ headers, rows }: { headers: string[]; rows: Array<{ key: string; cols: Array<string | number> }> }) {
    if (rows.length === 0) return <p className="empty">{ar.analytics_no_data}</p>;
    return (
        <div className="admin-table-wrap">
            <table className="admin-table">
                <thead><tr>{headers.map((h) => <th key={h}>{h}</th>)}</tr></thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={row.key}>{row.cols.map((col, i) => <td key={i}>{typeof col === 'number' ? col.toLocaleString('ar') : col}</td>)}</tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
