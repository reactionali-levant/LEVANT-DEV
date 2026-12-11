import { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { ExtensionToken, listExtensionTokens, revokeExtensionToken } from '../api/auth';
import { friendlyMessage } from '../api/client';
import { AppShell } from '../components/AppShell';
import { Icon } from '../components/Icon';
import { ar } from '../i18n/ar';

export function TokensPage() {
    const navigate = useNavigate();

    const [tokens, setTokens] = useState<ExtensionToken[] | null>(null);
    const [limit, setLimit] = useState<number>(5);
    const [busy, setBusy] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);

    async function load() {
        try {
            const r = await listExtensionTokens();
            setTokens(r.tokens);
            setLimit(r.limit);
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
            setTokens([]);
        }
    }

    useEffect(() => { void load(); }, []);

    async function onRevoke(t: ExtensionToken) {
        setError(null);
        setBusy(t.id);
        try {
            await revokeExtensionToken(t.id);
            setTokens((prev) => (prev ?? []).filter((x) => x.id !== t.id));
        } catch (err) {
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/tokens' } } });
                return;
            }
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(null);
        }
    }

    const usable = (tokens ?? []).filter((t) => !t.is_legacy && !t.is_expired).length;

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.tokens_title}</h1>
                    <p className="sub">{ar.tokens_intro}</p>
                </div>
                <div className="page-actions">
                    {tokens && (
                        <span className="badge badge-soft">{ar.tokens_limit_label(usable, limit)}</span>
                    )}
                    <Link to="/pair" className="btn btn-sm">{ar.pair_title}</Link>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            {tokens === null && <p className="empty">{ar.loading}</p>}

            {tokens && tokens.length === 0 && (
                <section className="card">
                    <p className="empty" style={{ padding: '1rem 0' }}>{ar.tokens_empty}</p>
                </section>
            )}

            {tokens && tokens.length > 0 && (
                <div className="admin-table-wrap">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.admin_user_name}</th>
                                <th>{ar.admin_user_status}</th>
                                <th>{ar.tokens_last_used}</th>
                                <th>{ar.tokens_expires}</th>
                                <th>{ar.admin_user_actions}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {tokens.map((t) => (
                                <tr key={t.id}>
                                    <td>
                                        <div style={{ display: 'flex', alignItems: 'center', gap: '.65rem' }}>
                                            <span className="quick-action__icon"><Icon name="link" size={16} /></span>
                                            <strong style={{ color: 'var(--ink)' }}>{t.name}</strong>
                                        </div>
                                    </td>
                                    <td>
                                        {t.is_expired
                                            ? <span className="badge badge-error">{ar.tokens_expired_badge}</span>
                                            : t.is_legacy
                                                ? <span className="badge badge-warn">{ar.tokens_legacy_badge}</span>
                                                : <span className="badge badge-ok">{ar.tokens_active_label}</span>}
                                    </td>
                                    <td>{t.last_used_at
                                        ? new Date(t.last_used_at).toLocaleString('ar')
                                        : <span style={{ color: 'var(--ink-soft)' }}>{ar.tokens_never_used}</span>}</td>
                                    <td>{t.expires_at ? new Date(t.expires_at).toLocaleDateString('ar') : '—'}</td>
                                    <td>
                                        <button type="button" className="link-btn" style={{ color: 'var(--danger)' }}
                                                onClick={() => onRevoke(t)} disabled={busy === t.id}>
                                            {busy === t.id ? ar.tokens_revoking : ar.tokens_revoke}
                                        </button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </AppShell>
    );
}
