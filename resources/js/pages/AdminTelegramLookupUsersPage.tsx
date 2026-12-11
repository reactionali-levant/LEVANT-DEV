import { FormEvent, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    LookupUser, LookupUserFilters, LookupUserPage,
    linkLookupChat, listLookupUsers, unlinkLookupChat,
} from '../api/telegramLookup';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { AppShell } from '../components/AppShell';
import { ar } from '../i18n/ar';

const PATH = '/admin/telegram-lookup/users';

/**
 * Who can use the account-lookup bot, and from which chat.
 *
 * Chat ids are shown here and only here: this page is admin-only, and knowing
 * which employee answers from which chat is the point of it. Every capability
 * shown is a boolean the server computed — no permission strings cross the wire.
 */
export function AdminTelegramLookupUsersPage() {
    const [page, setPage] = useState<LookupUserPage | null>(null);
    const [filters, setFilters] = useState<LookupUserFilters>({});
    const [draft, setDraft] = useState({ search: '', only_linked: false });
    const [editing, setEditing] = useState<number | null>(null);
    const [chatDraft, setChatDraft] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const navigate = useNavigate();

    function handleError(err: unknown) {
        // Linking needs fresh 2FA; an expired challenge sends the admin back to
        // re-prove it rather than showing an opaque 403.
        if (isFresh2faError(err)) {
            navigate('/two-factor', { replace: true, state: { from: { pathname: PATH } } });
            return;
        }
        setError(friendlyMessage(err, ar.generic_error));
    }

    async function load(next: LookupUserFilters = filters) {
        setBusy(true); setError(null);
        try {
            setPage(await listLookupUsers(next));
        } catch (err) {
            handleError(err);
        } finally {
            setBusy(false);
        }
    }

    useEffect(() => { void load({}); /* eslint-disable-next-line */ }, []);

    function submitFilters(e: FormEvent) {
        e.preventDefault();
        const next: LookupUserFilters = { page: 1 };
        if (draft.search.trim() !== '') next.search = draft.search.trim();
        if (draft.only_linked) next.only_linked = true;
        setFilters(next);
        void load(next);
    }

    async function saveLink(user: LookupUser) {
        setBusy(true); setError(null);
        try {
            await linkLookupChat(user.id, chatDraft.trim());
            setEditing(null); setChatDraft('');
            await load();
        } catch (err) {
            handleError(err);
        } finally {
            setBusy(false);
        }
    }

    async function removeLink(user: LookupUser) {
        if (!window.confirm(ar.tl_unlink_confirm.replace(':name', user.name))) return;
        setBusy(true); setError(null);
        try {
            await unlinkLookupChat(user.id);
            await load();
        } catch (err) {
            handleError(err);
        } finally {
            setBusy(false);
        }
    }

    function scopeLabel(user: LookupUser): string {
        if (user.scope.kind === 'all') return ar.tl_scope_all;
        if (user.scope.kind === 'none') return ar.tl_scope_none;
        return user.scope.names.join(' · ');
    }

    return <AppShell>
        <div className="page-header">
            <div>
                <h1>{ar.tl_users_title}</h1>
                <p className="sub">{ar.tl_users_intro}</p>
            </div>
        </div>
        <div className="gold-rule"></div>
        {error && <div className="alert alert-error">{error}</div>}

        <section className="card" style={{ marginBottom: '1rem' }}>
            <form onSubmit={submitFilters} style={{ display: 'flex', gap: '.65rem', flexWrap: 'wrap', alignItems: 'end' }}>
                <div className="field" style={{ flex: '2 1 260px', marginBottom: 0 }}>
                    <label>{ar.search}</label>
                    <input value={draft.search} onChange={(e) => setDraft({ ...draft, search: e.target.value })} />
                </div>
                <label style={{ display: 'flex', gap: '.4rem', alignItems: 'center' }}>
                    <input
                        type="checkbox"
                        checked={draft.only_linked}
                        onChange={(e) => setDraft({ ...draft, only_linked: e.target.checked })}
                    />
                    {ar.tl_only_linked}
                </label>
                <button className="btn btn-sm" disabled={busy}>{ar.apply}</button>
            </form>
        </section>

        {!page && !error && <p className="empty">{ar.loading}</p>}
        {page && page.items.length === 0 && <p className="empty">{ar.analytics_no_data}</p>}

        {page && page.items.length > 0 && <div className="admin-table-wrap admin-table-wrap--scroll">
            <table className="admin-table">
                <thead><tr>
                    <th>{ar.tl_col_user}</th>
                    <th>{ar.tl_col_chat}</th>
                    <th>{ar.tl_col_state}</th>
                    <th>{ar.tl_col_scope}</th>
                    <th>{ar.tl_col_last_lookup}</th>
                    <th></th>
                </tr></thead>
                <tbody>{page.items.map((user) => <tr key={user.id}>
                    <td>
                        {user.name}
                        <br /><small className="muted">{user.email}</small>
                    </td>
                    <td>
                        {editing === user.id
                            ? <div style={{ display: 'flex', gap: '.4rem', flexWrap: 'wrap' }}>
                                <input
                                    value={chatDraft}
                                    inputMode="numeric"
                                    placeholder={ar.tl_chat_placeholder}
                                    onChange={(e) => setChatDraft(e.target.value)}
                                    style={{ maxWidth: '12rem' }}
                                />
                                <button className="btn btn-sm" disabled={busy || chatDraft.trim() === ''} onClick={() => void saveLink(user)}>{ar.save}</button>
                                <button className="btn btn-sm btn-secondary" disabled={busy} onClick={() => { setEditing(null); setChatDraft(''); }}>{ar.cancel}</button>
                            </div>
                            : user.telegram_chat_id
                                ? <code>{user.telegram_chat_id}</code>
                                : <span className="muted">{ar.tl_not_linked}</span>}
                    </td>
                    <td>
                        <div style={{ display: 'flex', gap: '.3rem', flexWrap: 'wrap' }}>
                            {user.is_disabled && <span className="badge badge-error">{ar.tl_disabled}</span>}
                            {!user.can_use_lookup && <span className="badge badge-warn">{ar.tl_no_lookup_permission}</span>}
                            {!user.can_view_accounts && <span className="badge badge-warn">{ar.tl_no_account_view}</span>}
                            {user.can_view_sensitive && <span className="badge badge-soft">{ar.tl_sees_sensitive}</span>}
                            {!user.is_disabled && user.can_use_lookup && user.can_view_accounts
                                && <span className="badge badge-ok">{ar.tl_can_use}</span>}
                        </div>
                    </td>
                    <td>{scopeLabel(user)}</td>
                    <td>{user.last_lookup_at ? new Date(user.last_lookup_at).toLocaleString('ar') : '—'}</td>
                    <td>
                        <div className="actions">
                            <button
                                className="btn btn-sm"
                                disabled={busy || editing === user.id}
                                onClick={() => { setEditing(user.id); setChatDraft(user.telegram_chat_id ?? ''); }}
                            >{user.telegram_chat_id ? ar.tl_change_link : ar.tl_add_link}</button>
                            {user.telegram_chat_id && <button
                                className="btn btn-sm btn-danger"
                                disabled={busy}
                                onClick={() => void removeLink(user)}
                            >{ar.tl_remove_link}</button>}
                        </div>
                    </td>
                </tr>)}</tbody>
            </table>
        </div>}

        {page && page.meta.last_page > 1 && <div className="pagination">
            <button className="link-btn" disabled={page.meta.page <= 1 || busy} onClick={() => void load({ ...filters, page: page.meta.page - 1 })}>{ar.previous}</button>
            <span>{page.meta.page} / {page.meta.last_page}</span>
            <button className="link-btn" disabled={page.meta.page >= page.meta.last_page || busy} onClick={() => void load({ ...filters, page: page.meta.page + 1 })}>{ar.next}</button>
        </div>}

        <p className="sub" style={{ marginTop: '1rem' }}>{ar.tl_users_note}</p>
    </AppShell>;
}
