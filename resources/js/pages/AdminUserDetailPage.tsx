import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
    AdminUser, AdminUserPatch, ExtensionToken, StarlinkAccountAccess,
    adminDeleteUser, adminDisableUser, adminEnableUser, adminGetUser, deletionBlockedMessage,
    adminUserDeletionImpact, deletionBlockedPreview, deletionConfirmText,
    adminLinkTelegram, adminListStarlinkAccounts, adminListUserTokens,
    adminResetPassword, adminReset2FA, adminRevokeAllTokens,
    adminRevokeStarlinkAccount, adminRevokeToken, adminUnlinkTelegram,
    adminUpdateUser,
} from '../api/auth';
import { friendlyMessage } from '../api/client';
import { useRoleOptions } from '../components/access/useRoleOptions';
import { AppShell } from '../components/AppShell';
import { Avatar } from '../components/Avatar';
import { useAuth } from '../state/AuthContext';
import { Select } from '../components/Select';
import { ar } from '../i18n/ar';

type Tab = 'overview' | 'security' | 'telegram' | 'starlink' | 'devices';

/**
 * Admin user-detail page. Aggregates the user's basics, security state,
 * Starlink account allow-list, and paired devices into one screen, split
 * across tabs for quick navigation. Lifecycle actions (disable/enable,
 * reset password, reset 2FA, revoke a device) live on the security tab,
 * with the irreversible/dangerous ones grouped into a Danger Zone.
 */
export function AdminUserDetailPage() {
    const { userId } = useParams<{ userId: string }>();
    const id = Number(userId);
    const navigate = useNavigate();
    const { user: me } = useAuth();

    const [tab, setTab] = useState<Tab>('overview');
    const [user, setUser] = useState<AdminUser | null>(null);
    // The page renders before the request returns — the header uses `user?.name`
    // rather than waiting — so these lists paint empty first. `length === 0`
    // cannot tell "nothing linked" from "not asked yet", and the two call for
    // opposite reactions from the reader.
    const [loaded, setLoaded] = useState(false);
    const [accounts, setAccounts] = useState<StarlinkAccountAccess[]>([]);
    const [tokens, setTokens] = useState<ExtensionToken[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const [tempPwd, setTempPwd] = useState<string | null>(null);
    const [tgInput, setTgInput] = useState('');
    const [editing, setEditing] = useState(false);
    const [edit, setEdit] = useState<AdminUserPatch>({});
    const [editErrors, setEditErrors] = useState<Record<string, string>>({});
    const [saved, setSaved] = useState(false);
    const roleOptions = useRoleOptions(user?.role);

    async function loadAll() {
        try {
            const [u, sl, tk] = await Promise.all([
                adminGetUser(id),
                adminListStarlinkAccounts(id).then((r) => r.accounts),
                adminListUserTokens(id).then((r) => r.tokens),
            ]);
            setUser(u);
            setAccounts(sl);
            setTokens(tk);
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setLoaded(true);
        }
    }
    useEffect(() => { void loadAll(); /* eslint-disable-next-line */ }, [id]);

    function handle403FreshIfAny(err: unknown): boolean {
        const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
        const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
        if (status === 403 && code === '2fa_fresh_required') {
            navigate('/two-factor', { replace: true, state: { from: { pathname: `/admin/users/${id}` } } });
            return true;
        }
        return false;
    }

    async function onToggleDisabled() {
        if (!user) return;
        if (!user.is_disabled && !window.confirm(ar.udt_confirm_disable)) return;
        setError(null); setBusy('toggle');
        try {
            const next = user.is_disabled ? await adminEnableUser(id) : await adminDisableUser(id);
            setUser(next);
        } catch (err) {
            if (handle403FreshIfAny(err)) return;
            setError(friendlyMessage(err, ar.generic_error));
        } finally { setBusy(null); }
    }

    async function onResetPw() {
        if (!window.confirm(ar.udt_confirm_reset_pw)) return;
        setError(null); setBusy('pw'); setTempPwd(null);
        try {
            const r = await adminResetPassword(id);
            setTempPwd(r.temporary_password);
            await loadAll();
        } catch (err) {
            if (handle403FreshIfAny(err)) return;
            setError(friendlyMessage(err, ar.generic_error));
        } finally { setBusy(null); }
    }

    async function onReset2FA() {
        if (!window.confirm(ar.udt_confirm_reset_2fa)) return;
        setError(null); setBusy('2fa');
        try {
            const next = await adminReset2FA(id);
            setUser(next);
        } catch (err) {
            if (handle403FreshIfAny(err)) return;
            setError(friendlyMessage(err, ar.generic_error));
        } finally { setBusy(null); }
    }

    async function onRevokeToken(t: ExtensionToken) {
        setError(null); setBusy(`tok-${t.id}`);
        try {
            await adminRevokeToken(t.id);
            setTokens((prev) => prev.filter((x) => x.id !== t.id));
        } catch (err) {
            if (handle403FreshIfAny(err)) return;
            setError(friendlyMessage(err, ar.generic_error));
        } finally { setBusy(null); }
    }

    function startEdit() {
        if (!user) return;
        setEditErrors({});
        setSaved(false);
        setEdit({ name: user.name, email: user.email, role: user.role });
        setEditing(true);
    }

    function cancelEdit() {
        setEditing(false);
        setEditErrors({});
    }

    async function onSave() {
        if (!user) return;
        setError(null); setEditErrors({}); setBusy('save');
        try {
            const patch: AdminUserPatch = {};
            if (edit.name !== undefined && edit.name !== user.name)   patch.name  = edit.name;
            if (edit.email !== undefined && edit.email !== user.email) patch.email = edit.email;
            if (edit.role !== undefined && edit.role !== user.role) patch.role = edit.role;

            const next = await adminUpdateUser(user.id, patch);
            setUser(next);
            setEditing(false);
            setSaved(true);
        } catch (err) {
            if (handle403FreshIfAny(err)) return;
            const status = (err as { response?: { status?: number; data?: { code?: string; errors?: Record<string, string[]> } } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            const errors = (err as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data?.errors;
            if (status === 422 && code === 'cannot_self') {
                setError(edit.role !== undefined ? ar.cannot_edit_self_role : ar.cannot_edit_self_email);
                return;
            }
            if (errors) {
                const flat: Record<string, string> = {};
                for (const [k, msgs] of Object.entries(errors)) {
                    flat[k] = k === 'email' ? ar.email_taken : msgs[0];
                }
                setEditErrors(flat);
                return;
            }
            setError(friendlyMessage(err, ar.generic_error));
        } finally { setBusy(null); }
    }

    async function onRevokeAllTokens() {
        if (!user) return;
        if (!window.confirm(ar.revoke_all_confirm)) return;
        setError(null); setBusy('revoke-all');
        try {
            const n = await adminRevokeAllTokens(user.id);
            setTokens([]);
            setSaved(false);
            window.alert(ar.revoke_all_revoked(n));
        } catch (err) {
            if (handle403FreshIfAny(err)) return;
            setError(friendlyMessage(err, ar.generic_error));
        } finally { setBusy(null); }
    }

    async function onLinkTelegram() {
        if (!user) return;
        const trimmed = tgInput.trim();
        if (trimmed === '' || !/^\d+$/.test(trimmed)) {
            setError(ar.tg_invalid);
            return;
        }
        setError(null); setBusy('tg-link');
        try {
            const next = await adminLinkTelegram(user.id, trimmed);
            setUser(next);
            setTgInput('');
        } catch (err) {
            if (handle403FreshIfAny(err)) return;
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 422 && code === 'telegram_id_taken') { setError(ar.tg_taken); return; }
            if (status === 422 && code === 'invalid_telegram_id') { setError(ar.tg_invalid); return; }
            setError(friendlyMessage(err, ar.generic_error));
        } finally { setBusy(null); }
    }

    async function onUnlinkTelegram() {
        if (!user) return;
        setError(null); setBusy('tg-unlink');
        try {
            const next = await adminUnlinkTelegram(user.id);
            setUser(next);
        } catch (err) {
            if (handle403FreshIfAny(err)) return;
            setError(friendlyMessage(err, ar.generic_error));
        } finally { setBusy(null); }
    }

    async function onDeleteUser() {
        if (!user) return;
        setError(null); setBusy('delete');
        try {
            // The server's own answer first: what refuses it, what goes, which
            // identities are retired — never a guess drawn from this page.
            const impact = await adminUserDeletionImpact(user.id);
            if (!impact.can_delete) { setError(deletionBlockedPreview(impact)); return; }
            if (!window.confirm(deletionConfirmText(impact))) return;
            await adminDeleteUser(user.id);
            navigate('/admin/users', { replace: true });
        } catch (err) {
            if (handle403FreshIfAny(err)) return;
            const status = (err as { response?: { status?: number; data?: { code?: string } } })?.response?.status;
            const code   = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
            if (status === 422 && code === 'must_disable_first') { setError(ar.delete_must_disable); return; }
            if (status === 409 && code === 'user_delete_blocked') { setError(deletionBlockedMessage(err)); return; }
            setError(friendlyMessage(err, ar.generic_error));
        } finally { setBusy(null); }
    }

    async function onRevokeStarlink(a: StarlinkAccountAccess) {
        setError(null); setBusy(`sl-${a.id}`);
        try {
            await adminRevokeStarlinkAccount(id, a.id);
            setAccounts((prev) => prev.filter((x) => x.id !== a.id));
        } catch (err) {
            if (handle403FreshIfAny(err)) return;
            setError(friendlyMessage(err, ar.generic_error));
        } finally { setBusy(null); }
    }

    return (
        <AppShell>
            <div className="page-header">
                <div style={{ display: 'flex', alignItems: 'center', gap: '.85rem' }}>
                    {user && <Avatar name={user.name} email={user.email} size="lg" />}
                    <div>
                        <h1>{user?.name || ar.udt_title}</h1>
                        <p className="sub">
                            {user
                                ? <code style={{ background: 'transparent', padding: 0 }}>{user.email}</code>
                                : <Link to="/admin/users" style={{ color: 'var(--teal)' }}>{ar.sla_back_users}</Link>}
                        </p>
                    </div>
                </div>
                {user && (
                    <div className="page-actions">
                        {user.is_disabled
                            ? <span className="badge badge-error">{ar.udt_disabled}</span>
                            : <span className="badge badge-ok">{ar.udt_active}</span>}
                        {user.is_admin && <span className="badge badge-warn">{ar.udt_admin}</span>}
                        {user.role === 'billing' && <span className="badge badge-soft">{ar.role_billing}</span>}
                        <Link to={`/admin/access?user=${user.id}`} className="btn btn-sm btn-secondary">
                            {ar.acc_manage_link}
                        </Link>
                    </div>
                )}
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}
            {!user && !error && <p className="empty">{ar.loading}</p>}

            {user && (
                <>
                    <div className="tabs" role="tablist">
                        {([
                            ['overview', ar.tab_overview],
                            ['security', ar.tab_security],
                            ['telegram', ar.tg_section_title],
                            ['starlink', ar.tab_starlink],
                            ['devices',  ar.tab_devices],
                        ] as Array<[Tab, string]>).map(([k, label]) => (
                            <button key={k} type="button" role="tab" aria-selected={tab === k}
                                    className={`tab${tab === k ? ' tab--active' : ''}`}
                                    onClick={() => setTab(k)}>{label}</button>
                        ))}
                    </div>

                    {tab === 'overview' && (
                        <section className="card">
                            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: '.5rem' }}>
                                <h2 style={{ margin: 0 }}>{ar.udt_section_basics}</h2>
                                {!editing && (
                                    <button type="button" className="btn btn-sm btn-secondary" onClick={startEdit}>
                                        {ar.edit_btn}
                                    </button>
                                )}
                            </div>

                            {saved && !editing && (
                                <div className="alert alert-success" style={{ marginTop: '.75rem' }}>{ar.saved}</div>
                            )}

                            {!editing ? (
                                <dl className="kv" style={{ marginTop: '.5rem' }}>
                                    <dt>{ar.admin_user_email}</dt><dd><code>{user.email}</code></dd>
                                    <dt>{ar.admin_user_name}</dt><dd>{user.name || '—'}</dd>
                                    <dt>{ar.admin_user_status}</dt>
                                    <dd>
                                        {user.is_disabled
                                            ? <span className="badge badge-error">{ar.udt_disabled}</span>
                                            : <span className="badge badge-ok">{ar.udt_active}</span>}
                                        {user.is_admin && <span className="badge badge-warn">{ar.udt_admin}</span>}
                                        {user.role === 'billing' && <span className="badge badge-soft">{ar.role_billing}</span>}
                                    </dd>
                                    <dt>{ar.admin_user_2fa}</dt>
                                    <dd>{user.has_two_factor
                                        ? <span className="badge badge-ok">{ar.udt_2fa_on}</span>
                                        : <span className="badge badge-warn">{ar.udt_2fa_off}</span>}
                                    </dd>
                                    <dt>{ar.admin_user_last_login}</dt>
                                    <dd>{user.last_login_at ? new Date(user.last_login_at).toLocaleString('ar') : '—'}</dd>
                                </dl>
                            ) : (
                                <form onSubmit={(e) => { e.preventDefault(); void onSave(); }} noValidate style={{ marginTop: '.85rem', maxWidth: 520 }}>
                                    <div className="field">
                                        <label>{ar.field_name}</label>
                                        <input type="text" value={edit.name ?? ''} maxLength={120}
                                               onChange={(e) => setEdit({ ...edit, name: e.target.value })} />
                                        {editErrors.name && <div className="err">{editErrors.name}</div>}
                                    </div>
                                    <div className="field">
                                        <label>{ar.field_email}</label>
                                        <input type="email" value={edit.email ?? ''} maxLength={255}
                                               disabled={user.id === me?.id}
                                               onChange={(e) => setEdit({ ...edit, email: e.target.value.toLowerCase() })} />
                                        {user.id === me?.id && <div className="hint">{ar.cannot_edit_self_email}</div>}
                                        {editErrors.email && <div className="err">{editErrors.email}</div>}
                                    </div>
                                    <div className="field">
                                        <label>{ar.field_role}</label>
                                        <Select
                                            value={edit.role ?? user.role}
                                            disabled={user.id === me?.id}
                                            options={roleOptions ?? [{ value: edit.role ?? user.role, label: ar.loading }]}
                                            onChange={(next) => setEdit({ ...edit, role: next })}
                                        />
                                        {user.id === me?.id && <div className="hint">{ar.cannot_edit_self_role}</div>}
                                        {editErrors.role && <div className="err">{editErrors.role}</div>}
                                    </div>
                                    <div className="page-actions">
                                        <button type="submit" className="btn btn-sm" disabled={busy === 'save'}>
                                            {busy === 'save' ? ar.saving : ar.save_btn}
                                        </button>
                                        <button type="button" className="btn btn-sm btn-secondary" onClick={cancelEdit} disabled={busy === 'save'}>
                                            {ar.cancel_btn}
                                        </button>
                                    </div>
                                </form>
                            )}
                        </section>
                    )}

                    {tab === 'telegram' && (
                        <section className="card">
                            <h2>{ar.tg_section_title}</h2>
                            <p className="desc">{ar.tg_intro}</p>
                            {user.telegram_chat_id ? (
                                <>
                                    <dl className="kv">
                                        <dt>{ar.tg_field_label}</dt>
                                        <dd><code>{user.telegram_chat_id}</code></dd>
                                        {user.telegram_linked_at && (
                                            <>
                                                <dt>{ar.tokens_created}</dt>
                                                <dd>{new Date(user.telegram_linked_at).toLocaleString('ar')}</dd>
                                            </>
                                        )}
                                    </dl>
                                    <div style={{ display: 'flex', gap: '.5rem', alignItems: 'flex-end', flexWrap: 'wrap', marginTop: '.85rem' }}>
                                        <div className="field" style={{ marginBottom: 0, flex: '1 1 200px', maxWidth: 280 }}>
                                            <label>{ar.tg_change_btn}</label>
                                            <input type="text" inputMode="numeric" value={tgInput}
                                                   onChange={(e) => setTgInput(e.target.value.replace(/\D/g, ''))}
                                                   placeholder={ar.tg_field_placeholder} maxLength={32} />
                                        </div>
                                        <button type="button" className="btn btn-sm btn-secondary"
                                                onClick={onLinkTelegram} disabled={busy === 'tg-link' || tgInput.trim() === ''}>
                                            {busy === 'tg-link' ? ar.tg_linking : ar.tg_change_btn}
                                        </button>
                                        <button type="button" className="btn btn-sm btn-danger-outline"
                                                onClick={onUnlinkTelegram} disabled={busy === 'tg-unlink'}>
                                            {busy === 'tg-unlink' ? ar.tg_unlinking : ar.tg_unlink_btn}
                                        </button>
                                    </div>
                                </>
                            ) : (
                                <>
                                    <p className="empty" style={{ padding: '.5rem 0' }}>{ar.tg_none}</p>
                                    <div style={{ display: 'flex', gap: '.5rem', alignItems: 'flex-end', flexWrap: 'wrap' }}>
                                        <div className="field" style={{ marginBottom: 0, flex: '1 1 200px', maxWidth: 280 }}>
                                            <label>{ar.tg_field_label}</label>
                                            <input type="text" inputMode="numeric" value={tgInput}
                                                   onChange={(e) => setTgInput(e.target.value.replace(/\D/g, ''))}
                                                   placeholder={ar.tg_field_placeholder} maxLength={32} />
                                        </div>
                                        <button type="button" className="btn btn-sm"
                                                onClick={onLinkTelegram} disabled={busy === 'tg-link' || tgInput.trim() === ''}>
                                            {busy === 'tg-link' ? ar.tg_linking : ar.tg_link_btn}
                                        </button>
                                    </div>
                                </>
                            )}
                        </section>
                    )}

                    {tab === 'security' && (
                        <>
                            <section className="card">
                                <h2>{ar.udt_section_security}</h2>
                                <p className="desc">{ar.danger_zone_intro}</p>

                                {tempPwd && (
                                    <div className="alert" style={{ marginTop: '.5rem', background: 'var(--warn-bg)', borderColor: 'rgba(179,89,0,.4)', color: '#7a4a00' }}>
                                        <strong>{ar.udt_temp_password}</strong>
                                        <p className="desc">{ar.udt_temp_password_note}</p>
                                        <div style={{ background: '#fff', border: '1px solid var(--line)', borderRadius: 8, padding: '.5rem .75rem', fontFamily: 'ui-monospace, monospace', wordBreak: 'break-all' }}>
                                            {tempPwd}
                                        </div>
                                    </div>
                                )}

                                <div className="page-actions" style={{ marginTop: '.75rem' }}>
                                    <button type="button" className="btn btn-sm btn-secondary" style={{ width: 'auto' }}
                                            onClick={onResetPw} disabled={busy === 'pw'}>
                                        {ar.udt_action_reset_pw}
                                    </button>
                                    <button type="button" className="btn btn-sm btn-secondary" style={{ width: 'auto' }}
                                            onClick={onReset2FA} disabled={busy === '2fa' || me?.id === user.id}>
                                        {ar.udt_action_reset_2fa}
                                    </button>
                                    <button type="button" className="btn btn-sm btn-secondary" style={{ width: 'auto' }}
                                            onClick={onRevokeAllTokens} disabled={busy === 'revoke-all' || tokens.length === 0}>
                                        {busy === 'revoke-all' ? ar.tokens_revoking : ar.revoke_all_tokens}
                                    </button>
                                </div>
                            </section>

                            <section className="danger-zone">
                                <h3>{ar.danger_zone_title}</h3>
                                <p className="desc">{ar.danger_zone_intro}</p>
                                <div className="page-actions">
                                    <button type="button" className="btn btn-sm btn-danger-outline"
                                            onClick={onToggleDisabled} disabled={busy === 'toggle' || me?.id === user.id}>
                                        {user.is_disabled ? ar.udt_action_enable : ar.udt_action_disable}
                                    </button>
                                    {user.is_disabled && me?.id !== user.id && (
                                        <button type="button" className="btn btn-sm btn-danger"
                                                onClick={onDeleteUser} disabled={busy === 'delete'}
                                                title={ar.delete_user_warning}>
                                            {busy === 'delete' ? ar.deleting : ar.delete_user_btn}
                                        </button>
                                    )}
                                </div>
                                {!user.is_disabled && (
                                    <p className="footer-note" style={{ marginTop: '.5rem', textAlign: 'start' }}>
                                        {ar.delete_user_warning}
                                    </p>
                                )}
                            </section>
                        </>
                    )}

                    {tab === 'starlink' && (
                        <section className="card">
                            <h2>{ar.udt_section_starlink}</h2>
                            <p className="desc">
                                <Link to={`/admin/users/${user.id}/starlink-accounts`} style={{ color: 'var(--teal)' }}>{ar.sla_action}</Link>
                            </p>
                            {!loaded
                                ? <p className="empty">{ar.loading}</p>
                                : accounts.length === 0
                                ? <p className="empty">{ar.sla_empty}</p>
                                : (
                                    <ul style={{ listStyle: 'none', padding: 0, margin: 0, display: 'grid', gap: '.5rem' }}>
                                        {accounts.map((a) => (
                                            <li key={a.id} className={a.type === 'domain' ? 'sla-row-domain' : undefined}
                                                style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between',
                                                         border: '1px solid var(--line)', borderRadius: 10, padding: '.6rem .85rem', background: '#fff' }}>
                                                <div>
                                                    <code>{a.pattern}</code>
                                                    {a.type === 'domain'   && <span className="badge badge-error">{ar.sla_type_domain}</span>}
                                                    {a.type === 'wildcard' && <span className="badge badge-warn">{ar.sla_type_wildcard}</span>}
                                                    {a.type === 'exact'    && <span className="badge badge-ok">{ar.sla_type_exact}</span>}
                                                </div>
                                                <button type="button" className="link-btn" style={{ color: 'var(--danger)' }}
                                                        onClick={() => onRevokeStarlink(a)} disabled={busy === `sl-${a.id}`}>
                                                    {ar.udt_revoke_one}
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                        </section>
                    )}

                    {tab === 'devices' && (
                        <section className="card">
                            <h2>{ar.udt_section_devices}</h2>
                            {!loaded
                                ? <p className="empty">{ar.loading}</p>
                                : tokens.length === 0
                                ? <p className="empty">{ar.udt_no_devices}</p>
                                : (
                                    <ul style={{ listStyle: 'none', padding: 0, margin: 0, display: 'grid', gap: '.5rem' }}>
                                        {tokens.map((t) => (
                                            <li key={t.id} style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between',
                                                border: '1px solid var(--line)', borderRadius: 10, padding: '.6rem .85rem', background: '#fff' }}>
                                                <div>
                                                    <strong>{t.name}</strong>
                                                    {t.is_legacy  && <span className="badge badge-warn">{ar.tokens_legacy_badge}</span>}
                                                    {t.is_expired && <span className="badge badge-error">{ar.tokens_expired_badge}</span>}
                                                    <div style={{ color: 'var(--ink-soft)', fontSize: '.85rem' }}>
                                                        {ar.tokens_last_used}: {t.last_used_at ?? ar.tokens_never_used}
                                                    </div>
                                                </div>
                                                <button type="button" className="link-btn" style={{ color: 'var(--danger)' }}
                                                        onClick={() => onRevokeToken(t)} disabled={busy === `tok-${t.id}`}>
                                                    {ar.udt_revoke_one}
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                        </section>
                    )}
                </>
            )}
        </AppShell>
    );
}
