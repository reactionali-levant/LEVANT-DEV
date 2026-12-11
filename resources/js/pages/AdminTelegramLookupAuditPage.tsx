import { FormEvent, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { LookupAuditFilters, LookupAuditPage, listLookupAudit } from '../api/telegramLookup';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { AppShell } from '../components/AppShell';
import { Select } from '../components/Select';
import { ar } from '../i18n/ar';

const PATH = '/admin/telegram-lookup/audit';

/** Arabic labels for the audit actions the server declares. */
const ACTION_LABELS: Record<string, string> = {
    'lookup.attempt': ar.tl_action_attempt,
    'lookup.succeeded': ar.tl_action_succeeded,
    'lookup.multiple_matches': ar.tl_action_multiple,
    'lookup.not_found': ar.tl_action_not_found,
    'lookup.denied': ar.tl_action_denied,
    'lookup.rate_limited': ar.tl_action_rate_limited,
    'lookup.send_failed': ar.tl_action_send_failed,
    'lookup.duplicate_update': ar.tl_action_duplicate,
    'lookup.chat_link.set': ar.tl_action_link_set,
    'lookup.chat_link.removed': ar.tl_action_link_removed,
};

const RESULT_CLASS: Record<string, string> = {
    success: 'badge-ok',
    denied: 'badge-warn',
    error: 'badge-error',
};

/**
 * The lookup bot's audit trail, read from the platform's own `audit_events`.
 *
 * Rows are projections the server chose. Nothing here renders raw metadata, so
 * a field added to an audit payload later cannot leak onto this page by default.
 */
export function AdminTelegramLookupAuditPage() {
    const [page, setPage] = useState<LookupAuditPage | null>(null);
    const [filters, setFilters] = useState<LookupAuditFilters>({});
    const [draft, setDraft] = useState<LookupAuditFilters>({});
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const navigate = useNavigate();

    async function load(next: LookupAuditFilters = filters) {
        setBusy(true); setError(null);
        try {
            setPage(await listLookupAudit(next));
        } catch (err) {
            if (isFresh2faError(err)) {
                navigate('/two-factor', { replace: true, state: { from: { pathname: PATH } } });
                return;
            }
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(false);
        }
    }

    useEffect(() => { void load({}); /* eslint-disable-next-line */ }, []);

    function submit(e: FormEvent) {
        e.preventDefault();
        const next = { ...Object.fromEntries(Object.entries(draft).filter(([, v]) => v !== '' && v !== undefined)), page: 1 };
        setFilters(next);
        void load(next);
    }

    return <AppShell>
        <div className="page-header">
            <div>
                <h1>{ar.tl_audit_title}</h1>
                <p className="sub">{ar.tl_audit_intro}</p>
            </div>
        </div>
        <div className="gold-rule"></div>
        {error && <div className="alert alert-error">{error}</div>}

        <section className="card" style={{ marginBottom: '1rem' }}>
            <form onSubmit={submit} style={{ display: 'flex', gap: '.65rem', flexWrap: 'wrap', alignItems: 'end' }}>
                <div className="field" style={{ flex: '1 1 220px', marginBottom: 0 }}>
                    <label>{ar.tl_col_action}</label>
                    <Select
                        value={draft.action ?? ''}
                        placeholder={ar.all}
                        options={(page?.actions ?? []).map((action) => ({
                            value: action,
                            label: ACTION_LABELS[action] ?? action,
                        }))}
                        onChange={(next) => setDraft({ ...draft, action: next })}
                    />
                </div>
                <div className="field" style={{ flex: '1 1 160px', marginBottom: 0 }}>
                    <label>{ar.tl_col_result}</label>
                    <Select
                        value={draft.result ?? ''}
                        placeholder={ar.all}
                        options={[
                            { value: 'success', label: ar.tl_result_success },
                            { value: 'denied', label: ar.tl_result_denied },
                            { value: 'error', label: ar.tl_result_error },
                        ]}
                        onChange={(next) => setDraft({ ...draft, result: next })}
                    />
                </div>
                <div className="field" style={{ flex: '1 1 150px', marginBottom: 0 }}>
                    <label>{ar.tl_since}</label>
                    <input type="date" value={draft.since ?? ''} onChange={(e) => setDraft({ ...draft, since: e.target.value })} />
                </div>
                <div className="field" style={{ flex: '1 1 150px', marginBottom: 0 }}>
                    <label>{ar.tl_until}</label>
                    <input type="date" value={draft.until ?? ''} onChange={(e) => setDraft({ ...draft, until: e.target.value })} />
                </div>
                <button className="btn btn-sm" disabled={busy}>{ar.apply}</button>
            </form>
        </section>

        {!page && !error && <p className="empty">{ar.loading}</p>}
        {page && page.items.length === 0 && <p className="empty">{ar.analytics_no_data}</p>}

        {page && page.items.length > 0 && <div className="admin-table-wrap admin-table-wrap--scroll">
            <table className="admin-table">
                <thead><tr>
                    <th>{ar.tl_col_when}</th>
                    <th>{ar.tl_col_user}</th>
                    <th>{ar.tl_col_action}</th>
                    <th>{ar.tl_col_result}</th>
                    <th>{ar.tl_col_search_type}</th>
                    <th>{ar.tl_col_count}</th>
                    <th>{ar.tl_col_account}</th>
                    <th>{ar.tl_col_duration}</th>
                    <th>{ar.tl_col_failure}</th>
                </tr></thead>
                <tbody>{page.items.map((row) => <tr key={row.id}>
                    <td>{new Date(row.occurred_at).toLocaleString('ar')}</td>
                    <td>{row.user_name ?? <span className="muted">—</span>}</td>
                    <td>{ACTION_LABELS[row.action] ?? row.action}</td>
                    <td><span className={`badge ${RESULT_CLASS[row.result] ?? 'badge-soft'}`}>{row.result}</span></td>
                    <td>{row.search_type ?? '—'}</td>
                    <td>{row.result_count ?? '—'}</td>
                    <td>{row.account_number ? <code>{row.account_number}</code> : '—'}</td>
                    <td>{row.duration_ms === null ? '—' : `${row.duration_ms} ms`}</td>
                    <td>{row.failure_category ?? '—'}</td>
                </tr>)}</tbody>
            </table>
        </div>}

        {page && page.meta.last_page > 1 && <div className="pagination">
            <button className="link-btn" disabled={page.meta.page <= 1 || busy} onClick={() => void load({ ...filters, page: page.meta.page - 1 })}>{ar.previous}</button>
            <span>{page.meta.page} / {page.meta.last_page}</span>
            <button className="link-btn" disabled={page.meta.page >= page.meta.last_page || busy} onClick={() => void load({ ...filters, page: page.meta.page + 1 })}>{ar.next}</button>
        </div>}
    </AppShell>;
}
