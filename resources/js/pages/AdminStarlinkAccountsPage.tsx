import { FormEvent, useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
    StarlinkAccountAccess, StarlinkAccountListing,
    adminGrantStarlinkAccount, adminListStarlinkAccounts, adminRevokeStarlinkAccount,
} from '../api/auth';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { ar } from '../i18n/ar';

/**
 * Admin: per-user Starlink account access list. Routed at
 * /admin/users/:id/starlink-accounts and linked from the Users page.
 *
 * Plain RTL layout consistent with other admin tools — text input + add
 * button on top, table of granted patterns below, single revoke button
 * per row. Validation is server-driven; on 422 we surface the Arabic
 * "invalid pattern" message inline.
 */
export function AdminStarlinkAccountsPage() {
    const { userId } = useParams<{ userId: string }>();
    const navigate = useNavigate();

    const [data, setData] = useState<StarlinkAccountListing | null>(null);
    const [pattern, setPattern] = useState('');
    const [busy, setBusy] = useState(false);
    const [revoking, setRevoking] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);

    async function load() {
        try {
            setData(await adminListStarlinkAccounts(Number(userId)));
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        }
    }
    useEffect(() => { void load(); /* eslint-disable-next-line */ }, [userId]);

    async function onAdd(e: FormEvent) {
        e.preventDefault();
        setError(null);
        const trimmed = pattern.trim();

        // Domain-wide grants are powerful — confirm out of an abundance
        // of caution. Users typing a normal email or a prefix wildcard
        // skip this dialog entirely.
        if (trimmed.startsWith('@')) {
            const ok = window.confirm(`${ar.sla_domain_warning}\n\n${trimmed}`);
            if (!ok) return;
        }

        setBusy(true);
        try {
            await adminGrantStarlinkAccount(Number(userId), trimmed);
            setPattern('');
            await load();
        } catch (err) {
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;

            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: `/admin/users/${userId}/starlink-accounts` } } });
                return;
            }
            if (status === 422) {
                setError(ar.sla_invalid_pattern);
                return;
            }
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(false);
        }
    }

    async function onRevoke(row: StarlinkAccountAccess) {
        setError(null);
        setRevoking(row.id);
        try {
            await adminRevokeStarlinkAccount(Number(userId), row.id);
            await load();
        } catch (err) {
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: `/admin/users/${userId}/starlink-accounts` } } });
                return;
            }
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setRevoking(null);
        }
    }

    return (
        <AppShell>
            <h1>{ar.sla_title}</h1>
            <p style={{ color: 'var(--ink-soft)' }}>
                <Link to="/admin/users" style={{ color: 'var(--teal)' }}>{ar.sla_back_users}</Link>
            </p>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            {data === null && <p className="empty">{ar.loading}</p>}

            {data && (
                <>
                    <p style={{ color: 'var(--ink-soft)' }}>{ar.sla_subtitle(data.user.email)}</p>

                    {data.user.is_admin
                        ? <div className="alert" style={{ background: '#fff4e5', borderColor: 'rgba(179,89,0,.3)', color: '#7a4a00' }}>
                            {ar.sla_admin_note}
                          </div>
                        : (
                            <>
                                <form onSubmit={onAdd} noValidate style={{ display: 'flex', gap: '.5rem', maxWidth: 540 }}>
                                    <input
                                        type="text"
                                        value={pattern}
                                        onChange={(e) => setPattern(e.target.value)}
                                        placeholder={ar.sla_pattern_placeholder}
                                        style={{ flex: 1 }}
                                        maxLength={200}
                                    />
                                    <button type="submit" className="btn" style={{ width: 'auto' }} disabled={busy || pattern.trim() === ''}>
                                        {busy ? ar.sla_adding : ar.sla_add}
                                    </button>
                                </form>
                                <p className="footer-note" style={{ marginTop: '.35rem' }}>{ar.sla_help_examples}</p>
                                {pattern.trim().startsWith('@') && (
                                    <div className="alert" style={{ marginTop: '.5rem', background: '#fff4e5', borderColor: 'rgba(179,89,0,.4)', color: '#7a4a00' }}>
                                        {ar.sla_domain_warning}
                                    </div>
                                )}
                            </>
                        )}

                    {data.accounts.length === 0
                        ? <p className="empty" style={{ marginTop: '1rem' }}>{ar.sla_empty}</p>
                        : (
                            <div className="admin-table-wrap" style={{ marginTop: '1rem' }}>
                                <table className="admin-table">
                                    <thead>
                                        <tr>
                                            <th>{ar.sla_pattern}</th>
                                            <th>{ar.sla_added}</th>
                                            <th>{ar.admin_user_actions}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.accounts.map((a) => (
                                            <tr key={a.id} className={a.type === 'domain' ? 'sla-row-domain' : undefined}>
                                                <td>
                                                    <code>{a.pattern}</code>
                                                    {a.type === 'domain'   && <span className="badge badge-error">{ar.sla_type_domain}</span>}
                                                    {a.type === 'wildcard' && <span className="badge badge-warn">{ar.sla_type_wildcard}</span>}
                                                    {a.type === 'exact'    && <span className="badge badge-ok">{ar.sla_type_exact}</span>}
                                                </td>
                                                <td>{a.created_at ? new Date(a.created_at).toLocaleString('ar') : '—'}</td>
                                                <td>
                                                    <button type="button" className="link-btn" style={{ color: 'var(--danger)' }}
                                                            onClick={() => onRevoke(a)} disabled={revoking === a.id}>
                                                        {revoking === a.id ? ar.admin_disabling : ar.sla_revoke}
                                                    </button>
                                                </td>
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
