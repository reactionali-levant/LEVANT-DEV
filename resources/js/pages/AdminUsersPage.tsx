import { FormEvent, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import {
    AdminInvitePayload, AdminUser, Paginated,
    adminDeleteUser, adminDisableUser, adminEnableUser, adminInviteUser, adminListUsers,
    adminUserDeletionImpact, deletionBlockedMessage, deletionBlockedPreview, deletionConfirmText,
} from '../api/auth';
import { friendlyMessage } from '../api/client';
import { useRoleOptions } from '../components/access/useRoleOptions';
import { AppShell } from '../components/AppShell';
import { Avatar } from '../components/Avatar';
import { useAuth } from '../state/AuthContext';
import { Select } from '../components/Select';
import { ar } from '../i18n/ar';

type UserFilter = 'all' | 'active' | 'disabled' | 'no2fa' | 'admin';

export function AdminUsersPage() {
    const { user: me } = useAuth();
    const navigate = useNavigate();

    const [page, setPage] = useState<Paginated<AdminUser> | null>(null);
    const [q, setQ] = useState('');
    const [filter, setFilter] = useState<UserFilter>('all');
    const [busy, setBusy] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [showInvite, setShowInvite] = useState(false);

    async function load(query = q, p = 1) {
        try {
            setPage(await adminListUsers(query, p));
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        }
    }

    useEffect(() => { void load(); /* eslint-disable-next-line react-hooks/exhaustive-deps */ }, []);

    async function onDelete(u: AdminUser) {
        setError(null);
        setBusy(u.id);
        try {
            const impact = await adminUserDeletionImpact(u.id);
            if (!impact.can_delete) {
                setError(deletionBlockedPreview(impact));
                return;
            }
            if (!window.confirm(deletionConfirmText(impact))) return;
            await adminDeleteUser(u.id);
            setPage((prev) => prev
                ? { ...prev, items: prev.items.filter((x) => x.id !== u.id), total: Math.max(0, prev.total - 1) }
                : prev);
        } catch (err) {
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/users' } } });
                return;
            }
            if (status === 422 && code === 'must_disable_first') {
                setError(ar.delete_must_disable);
                return;
            }
            if (status === 409 && code === 'user_delete_blocked') {
                setError(deletionBlockedMessage(err));
                return;
            }
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(null);
        }
    }

    async function onToggleDisabled(u: AdminUser) {
        if (!u.is_disabled && !window.confirm(ar.udt_confirm_disable)) return;
        setError(null);
        setBusy(u.id);
        try {
            const next = u.is_disabled ? await adminEnableUser(u.id) : await adminDisableUser(u.id);
            setPage((prev) => prev
                ? { ...prev, items: prev.items.map((x) => x.id === next.id ? next : x) }
                : prev);
        } catch (err) {
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/users' } } });
                return;
            }
            if (status === 422 && code === 'cannot_self') {
                setError(ar.admin_cannot_self);
                return;
            }
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(null);
        }
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.admin_users_title}</h1>
                    <p className="sub">
                        <Link to="/dashboard" style={{ color: 'var(--teal)' }}>{ar.admin_back}</Link>
                    </p>
                </div>
                <div className="page-actions">
                    <button type="button" className="btn btn-sm" style={{ width: 'auto' }} onClick={() => setShowInvite(true)}>
                        {ar.invite_btn}
                    </button>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            <div style={{ display: 'flex', flexWrap: 'wrap', gap: '.85rem', alignItems: 'center', justifyContent: 'space-between', marginBottom: '.85rem' }}>
                <form onSubmit={(e) => { e.preventDefault(); void load(q, 1); }} style={{ flex: '1 1 280px', maxWidth: 420, margin: 0 }}>
                    <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={ar.admin_search}
                           style={{ width: '100%', padding: '.65rem .85rem', borderRadius: 10, border: '1px solid var(--line)', background: '#fff', font: 'inherit', color: 'var(--ink)' }} />
                </form>
                <div className="chips" role="tablist" aria-label={ar.admin_user_status}>
                    {([
                        ['all',      ar.filter_all],
                        ['active',   ar.filter_active],
                        ['disabled', ar.filter_disabled],
                        ['no2fa',    ar.filter_needs_2fa],
                        ['admin',    ar.filter_admins],
                    ] as Array<[UserFilter, string]>).map(([k, label]) => (
                        <button key={k} type="button" role="tab" aria-selected={filter === k}
                                className={`chip${filter === k ? ' chip--active' : ''}`}
                                onClick={() => setFilter(k)}>{label}</button>
                    ))}
                </div>
            </div>

            {page === null && <p className="empty">{ar.loading}</p>}

            {page && (() => {
                const visible = page.items.filter((u) => {
                    if (filter === 'active')   return !u.is_disabled;
                    if (filter === 'disabled') return u.is_disabled;
                    if (filter === 'no2fa')    return !u.has_two_factor;
                    if (filter === 'admin')    return u.is_admin;
                    return true;
                });
                if (visible.length === 0) return <p className="empty">{ar.admin_no_results}</p>;
                return (
                <div className="admin-table-wrap admin-table-wrap--scroll">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.admin_user_name}</th>
                                <th>{ar.admin_user_status}</th>
                                <th>{ar.admin_user_2fa}</th>
                                <th>{ar.admin_user_last_login}</th>
                                <th>{ar.admin_user_actions}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {visible.map((u) => (
                                <tr key={u.id}>
                                    <td>
                                        <div style={{ display: 'flex', alignItems: 'center', gap: '.65rem', minWidth: 220 }}>
                                            <Avatar name={u.name} email={u.email} />
                                            <div style={{ display: 'flex', flexDirection: 'column', minWidth: 0 }}>
                                                <span style={{ fontWeight: 600, color: 'var(--ink)' }}>{u.name || '—'}</span>
                                                <code style={{ background: 'transparent', padding: 0, color: 'var(--ink-soft)', fontSize: '.82rem' }}>{u.email}</code>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        {u.is_disabled
                                            ? <span className="badge badge-error">{ar.admin_status_disabled}</span>
                                            : <span className="badge badge-ok">{ar.admin_status_active}</span>}
                                        {u.is_admin && <span className="badge badge-warn">{ar.admin_status_admin}</span>}
                                        {u.role === 'billing' && <span className="badge badge-soft">{ar.role_billing}</span>}
                                    </td>
                                    <td>{u.has_two_factor
                                        ? <span className="badge badge-ok">{ar.admin_yes}</span>
                                        : <span className="badge badge-warn">{ar.admin_no}</span>}</td>
                                    <td>{u.last_login_at ? new Date(u.last_login_at).toLocaleString('ar') : '—'}</td>
                                    <td>
                                        <div className="row-actions">
                                            <Link className="link-btn" to={`/admin/users/${u.id}`}>{ar.udt_title}</Link>
                                            <Link className="link-btn" to={`/admin/users/${u.id}/starlink-accounts`}>{ar.sla_action}</Link>
                                            <button type="button" className="link-btn"
                                                    style={{ color: u.is_disabled ? 'var(--success)' : 'var(--danger)' }}
                                                    disabled={busy === u.id || (me?.id === u.id)}
                                                    onClick={() => onToggleDisabled(u)}>
                                                {busy === u.id
                                                    ? (u.is_disabled ? ar.admin_enabling : ar.admin_disabling)
                                                    : (u.is_disabled ? ar.admin_enable : ar.admin_disable)}
                                            </button>
                                            {u.is_disabled && me?.id !== u.id && (
                                                <button type="button" className="link-btn"
                                                        style={{ color: 'var(--danger)' }}
                                                        title={ar.delete_user_warning}
                                                        disabled={busy === u.id}
                                                        onClick={() => onDelete(u)}>
                                                    {busy === u.id ? ar.deleting : ar.delete_user_btn}
                                                </button>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                );
            })()}

            {page && page.last_page > 1 && (
                <div style={{ display: 'flex', gap: '.5rem', marginTop: '1rem', alignItems: 'center' }}>
                    <button type="button" className="link-btn" disabled={page.page <= 1} onClick={() => load(q, page.page - 1)}>
                        {ar.pager_prev}
                    </button>
                    <span style={{ color: 'var(--ink-soft)' }}>{ar.pager_page(page.page, page.last_page)}</span>
                    <button type="button" className="link-btn" disabled={page.page >= page.last_page} onClick={() => load(q, page.page + 1)}>
                        {ar.pager_next}
                    </button>
                </div>
            )}

            {showInvite && <InviteModal onClose={() => setShowInvite(false)} onCreated={() => { /* invite link is shown inside the modal */ }} />}
        </AppShell>
    );
}

function InviteModal({ onClose, onCreated }: { onClose: () => void; onCreated: () => void }) {
    const navigate = useNavigate();
    const [email, setEmail] = useState('');
    const [name, setName]   = useState('');
    const [telegramId, setTelegramId] = useState('');
    const [role, setRole] = useState<string>('employee');
    const roleOptions = useRoleOptions();
    const [busy, setBusy]   = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [done, setDone]   = useState<{ url: string } | null>(null);
    const [copied, setCopied] = useState(false);

    async function onSubmit(e: FormEvent) {
        e.preventDefault();
        setError(null);
        setBusy(true);
        try {
            const payload: AdminInvitePayload = { email, role, ttl_hours: 168 };
            if (name.trim()) payload.name = name.trim();
            if (telegramId.trim()) payload.telegram_chat_id = telegramId.trim();
            const r = await adminInviteUser(payload);
            setDone({ url: r.invite.url });
            onCreated();
        } catch (err) {
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 403 && code === '2fa_fresh_required') {
                navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/users' } } });
                return;
            }
            if (status === 422 && code === 'telegram_id_taken') { setError(ar.tg_taken); return; }
            if (status === 422 && code === 'invalid_telegram_id') { setError(ar.tg_invalid); return; }
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setBusy(false);
        }
    }

    async function copy() {
        if (!done) return;
        try { await navigator.clipboard.writeText(done.url); setCopied(true); }
        catch { /* noop */ }
    }

    return (
        <div className="modal-overlay" onClick={onClose}>
            <div className="modal" onClick={(e) => e.stopPropagation()}>
                <h3>{ar.invite_modal_title}</h3>
                <p className="desc">{ar.invite_intro}</p>

                {error && <div className="alert alert-error">{error}</div>}

                {!done ? (
                    <form onSubmit={onSubmit} noValidate>
                        <div className="field">
                            <label>{ar.invite_field_email}</label>
                            <input type="email" required value={email} onChange={(e) => setEmail(e.target.value)} maxLength={255} autoFocus />
                        </div>
                        <div className="field">
                            <label>{ar.invite_field_name}</label>
                            <input type="text" value={name} onChange={(e) => setName(e.target.value)} maxLength={120} />
                        </div>
                        <div className="field">
                            <label>{ar.invite_field_role}</label>
                            <Select
                                value={role}
                                disabled={roleOptions === null}
                                options={roleOptions ?? [{ value: role, label: ar.loading }]}
                                onChange={(next) => setRole(next)}
                            />
                        </div>
                        <div className="field">
                            <label>{ar.tg_invite_field}</label>
                            <input type="text" value={telegramId} onChange={(e) => setTelegramId(e.target.value.replace(/\D/g, ''))}
                                   placeholder={ar.tg_field_placeholder} maxLength={32} inputMode="numeric" />
                            <div className="hint">{ar.tg_invite_help}</div>
                        </div>

                        <div className="row">
                            <button type="button" className="btn btn-sm btn-secondary" style={{ width: 'auto' }} onClick={onClose}>{ar.invite_close}</button>
                            <button type="submit" className="btn btn-sm" style={{ width: 'auto' }} disabled={busy || email.trim() === ''}>
                                {busy ? ar.invite_creating : ar.invite_send}
                            </button>
                        </div>
                    </form>
                ) : (
                    <>
                        <p className="desc">{ar.invite_done_label}</p>
                        <div style={{
                            background: '#fff', border: '1px solid var(--line)', borderRadius: 8,
                            padding: '.5rem .75rem', wordBreak: 'break-all', fontFamily: 'ui-monospace, monospace'
                        }}>{done.url}</div>
                        <div className="row">
                            <button type="button" className="btn btn-sm btn-secondary" style={{ width: 'auto' }} onClick={onClose}>{ar.invite_close}</button>
                            <button type="button" className="btn btn-sm" style={{ width: 'auto' }} onClick={copy}>
                                {copied ? ar.invite_copied : ar.invite_copy}
                            </button>
                        </div>
                    </>
                )}
            </div>
        </div>
    );
}
