import { FormEvent, useEffect, useState } from 'react';
import { adminListCodeRequests, CodeRequestFilter, CodeRequestRow, Paginated } from '../api/auth';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { Select } from '../components/Select';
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

/**
 * Full archive of code_request_logs. Mirrors the audit-log page shape:
 *  - filter bar (search + status + source + success + date range)
 *  - paginated table
 *  - one row per request with the user, target email, status, source.
 *
 * Plaintext emails are shown — admin-gated; admins are expected to see
 * the full record.
 */
export function AdminCodeRequestsPage() {
    const [page, setPage] = useState<Paginated<CodeRequestRow> | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    // Filter draft, applied via the "تطبيق" button.
    const [draft, setDraft] = useState<CodeRequestFilter>({});
    const [active, setActive] = useState<CodeRequestFilter>({});

    async function load(filter: CodeRequestFilter) {
        setError(null); setBusy(true);
        try {
            setPage(await adminListCodeRequests(filter));
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        } finally { setBusy(false); }
    }

    useEffect(() => { void load({}); /* eslint-disable-next-line */ }, []);

    function onApply(e: FormEvent) {
        e.preventDefault();
        const next = { ...draft, page: 1 };
        setActive(next);
        void load(next);
    }

    function onReset() {
        setDraft({});
        setActive({});
        void load({});
    }

    function gotoPage(p: number) {
        const next = { ...active, page: p };
        setActive(next);
        void load(next);
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.cr_title}</h1>
                    <p className="sub">{ar.cr_intro}</p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            <section className="card" style={{ marginBottom: '1rem' }}>
                <form onSubmit={onApply} noValidate
                      style={{ display: 'flex', gap: '.5rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
                    <div className="field" style={{ flex: '2 1 240px', marginBottom: 0 }}>
                        <label>{ar.admin_search}</label>
                        <input type="search" value={draft.q ?? ''} onChange={(e) => setDraft({ ...draft, q: e.target.value })}
                               placeholder={ar.cr_search_ph} />
                    </div>
                    <div className="field" style={{ flex: '1 1 130px', marginBottom: 0 }}>
                        <label>{ar.analytics_status}</label>
                        <input type="text" value={draft.status ?? ''} onChange={(e) => setDraft({ ...draft, status: e.target.value })}
                               placeholder={ar.cr_filter_status} />
                    </div>
                    <div className="field" style={{ flex: '1 1 130px', marginBottom: 0 }}>
                        <label>{ar.analytics_source}</label>
                        <Select
                            value={draft.source ?? ''}
                            placeholder={ar.cr_filter_source}
                            options={[
                                { value: 'telegram', label: ar.analytics_source_telegram },
                                { value: 'extension', label: ar.analytics_source_extension },
                                { value: 'api', label: ar.analytics_source_api },
                                { value: 'web', label: ar.analytics_source_web },
                            ]}
                            onChange={(next) => setDraft({ ...draft, source: next || undefined })}
                        />
                    </div>
                    <div className="field" style={{ flex: '1 1 130px', marginBottom: 0 }}>
                        <label>{ar.cr_filter_success}</label>
                        <Select
                            value={draft.success ?? ''}
                            placeholder={ar.cr_filter_all}
                            options={[
                                { value: '1', label: ar.cr_filter_succeeded },
                                { value: '0', label: ar.cr_filter_failed },
                            ]}
                            onChange={(next) => setDraft({ ...draft, success: (next as '0' | '1') || undefined })}
                        />
                    </div>
                    <div className="field" style={{ flex: '1 1 150px', marginBottom: 0 }}>
                        <label>{ar.cr_filter_since}</label>
                        <input type="date" value={draft.since ?? ''} onChange={(e) => setDraft({ ...draft, since: e.target.value || undefined })} />
                    </div>
                    <div className="field" style={{ flex: '1 1 150px', marginBottom: 0 }}>
                        <label>{ar.cr_filter_until}</label>
                        <input type="date" value={draft.until ?? ''} onChange={(e) => setDraft({ ...draft, until: e.target.value || undefined })} />
                    </div>

                    <div style={{ display: 'flex', gap: '.5rem' }}>
                        <button type="submit" className="btn btn-sm" disabled={busy}>{ar.cr_apply}</button>
                        <button type="button" className="btn btn-sm btn-secondary" onClick={onReset} disabled={busy}>{ar.cr_reset}</button>
                    </div>
                </form>
            </section>

            {page === null && <p className="empty">{ar.loading}</p>}
            {page && page.items.length === 0 && <p className="empty">{ar.cr_no_results}</p>}

            {page && page.items.length > 0 && (
                <div className="admin-table-wrap admin-table-wrap--scroll">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.cr_col_when}</th>
                                <th>{ar.cr_col_user}</th>
                                <th>{ar.cr_col_target}</th>
                                <th>{ar.cr_col_alias}</th>
                                <th>{ar.cr_col_status}</th>
                                <th>{ar.cr_col_source}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {page.items.map((row) => (
                                <tr key={row.id}>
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
                                    <td><code>{row.alias_input}</code></td>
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

            {page && page.last_page > 1 && (
                <div style={{ display: 'flex', gap: '.5rem', marginTop: '1rem', alignItems: 'center' }}>
                    <button type="button" className="link-btn"
                            disabled={page.page <= 1 || busy}
                            onClick={() => gotoPage(page.page - 1)}>
                        {ar.pager_prev}
                    </button>
                    <span style={{ color: 'var(--ink-soft)' }}>{ar.pager_page(page.page, page.last_page)}</span>
                    <button type="button" className="link-btn"
                            disabled={page.page >= page.last_page || busy}
                            onClick={() => gotoPage(page.page + 1)}>
                        {ar.pager_next}
                    </button>
                </div>
            )}
        </AppShell>
    );
}
