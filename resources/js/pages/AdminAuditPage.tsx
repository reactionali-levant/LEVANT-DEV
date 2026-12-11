import { useEffect, useState } from 'react';
import { adminListAuditEvents, AuditEvent, Paginated } from '../api/auth';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { ar } from '../i18n/ar';

export function AdminAuditPage() {
    const [page, setPage] = useState<Paginated<AuditEvent> | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [moduleF, setModuleF] = useState('');
    const [actionF, setActionF] = useState('');
    const [q, setQ] = useState('');

    async function load(p = 1) {
        try {
            setPage(await adminListAuditEvents({
                module: moduleF || undefined,
                action: actionF || undefined,
                q: q || undefined,
                page: p,
            }));
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        }
    }

    useEffect(() => { void load(); /* eslint-disable-next-line react-hooks/exhaustive-deps */ }, []);

    function resultBadge(r: string) {
        if (r === 'success') return <span className="badge badge-ok">{ar.audit_result_success}</span>;
        if (r === 'denied')  return <span className="badge badge-warn">{ar.audit_result_denied}</span>;
        return <span className="badge badge-error">{ar.audit_result_failure}</span>;
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.admin_audit_title}</h1>
                    <p className="sub">{ar.admin_audit_actor} • {ar.admin_audit_when}</p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            <section className="card" style={{ marginBottom: '1rem' }}>
                <form onSubmit={(e) => { e.preventDefault(); void load(1); }}
                      style={{ display: 'flex', gap: '.5rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
                    <div className="field" style={{ flex: '1 1 160px', marginBottom: 0 }}>
                        <label>{ar.admin_audit_module}</label>
                        <input type="text" value={moduleF} onChange={(e) => setModuleF(e.target.value)} placeholder={ar.admin_audit_filter_module} />
                    </div>
                    <div className="field" style={{ flex: '1 1 160px', marginBottom: 0 }}>
                        <label>{ar.admin_audit_action}</label>
                        <input type="text" value={actionF} onChange={(e) => setActionF(e.target.value)} placeholder={ar.admin_audit_filter_action} />
                    </div>
                    <div className="field" style={{ flex: '2 1 240px', marginBottom: 0 }}>
                        <label>{ar.admin_search}</label>
                        <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={ar.admin_audit_search} />
                    </div>
                    <button type="submit" className="btn btn-sm" style={{ width: 'auto' }}>{ar.cr_apply}</button>
                </form>
            </section>

            {page === null && <p className="empty">{ar.loading}</p>}
            {page && page.items.length === 0 && <p className="empty">{ar.admin_no_results}</p>}

            {page && page.items.length > 0 && (
                <div className="admin-table-wrap admin-table-wrap--scroll" style={{ marginTop: '1rem' }}>
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.admin_audit_when}</th>
                                <th>{ar.admin_audit_module}</th>
                                <th>{ar.admin_audit_action}</th>
                                <th>{ar.admin_audit_result}</th>
                                <th>{ar.admin_audit_actor}</th>
                                <th>{ar.admin_audit_target}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {page.items.map((e) => (
                                <tr key={e.id}>
                                    <td>{e.occurred_at ? new Date(e.occurred_at).toLocaleString('ar') : '—'}</td>
                                    <td><code>{e.module}</code></td>
                                    <td><code>{e.action}</code></td>
                                    <td>{resultBadge(e.result)}</td>
                                    <td>{e.actor ? e.actor.email : '—'}</td>
                                    <td><code>{e.target_id ?? ''}</code></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {page && page.last_page > 1 && (
                <div style={{ display: 'flex', gap: '.5rem', marginTop: '1rem', alignItems: 'center' }}>
                    <button
                        type="button"
                        className="link-btn"
                        disabled={page.page <= 1}
                        onClick={() => load(page.page - 1)}>
                        {ar.pager_prev}
                    </button>
                    <span style={{ color: 'var(--ink-soft)' }}>{ar.pager_page(page.page, page.last_page)}</span>
                    <button
                        type="button"
                        className="link-btn"
                        disabled={page.page >= page.last_page}
                        onClick={() => load(page.page + 1)}>
                        {ar.pager_next}
                    </button>
                </div>
            )}
        </AppShell>
    );
}
