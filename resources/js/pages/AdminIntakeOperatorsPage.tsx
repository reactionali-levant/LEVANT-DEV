import { FormEvent, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import {
    adminListIntakeOperators, adminCreateIntakeOperator,
    adminSetIntakeOperatorActive, adminSetIntakeOperatorRelay, adminDeleteIntakeOperator,
    adminSyncIntakeOperatorClassifications, IntakeOperator,
    IntakeOperatorCandidate, IntakeOperatorCapabilities,
    searchIntakeOperatorCandidates,
} from '../api/intake';
import { assignableUsers, userSelectionNotice } from '../api/userSelection';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { hasNavigationKey } from '../api/workspace';
import { AppShell } from '../components/AppShell';
import { Select } from '../components/Select';
import { useAuth } from '../state/AuthContext';
import { ar } from '../i18n/ar';

/**
 * «مشغّلو الاستقبال»: WHO serves which Classifications, and each Operator's
 * conversation group — where the private conversations of their
 * Classifications' Senders are relayed, one topic per Sender (restored by the
 * owner on 2026-10-22). Requests still go to each Classification's Intake
 * Group. An Operator's own Telegram is its user's chat, shown read-only: this
 * page never types or changes one (2026-10-17). A phone change is a relink on
 * the Users page, and the Operator row follows it.
 */
export function AdminIntakeOperatorsPage() {
    const [rows, setRows] = useState<IntakeOperator[] | null>(null);
    const [available, setAvailable] = useState<{ id: number; name: string }[]>([]);
    // Which operator's branches are being edited, and the pending selection.
    // Held as a Set so toggling is O(1) and the checkbox list has one source of
    // truth — the row's own `classifications` is what was SAVED, never what is
    // currently ticked.
    const [editingId, setEditingId] = useState<number | null>(null);
    const [picked, setPicked] = useState<Set<number>>(new Set());
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    // What this person may do here, as the server decided it. Nothing until
    // the server answers.
    const [caps, setCaps] = useState<IntakeOperatorCapabilities | null>(null);
    const [query, setQuery] = useState('');
    const [matches, setMatches] = useState<IntakeOperatorCandidate[]>([]);
    // The match set the server reports, not the slice we happen to hold. The
    // two used to be conflated and everyone past the first page silently
    // vanished; the selector now answers a bounded slice and says when there
    // is more, so the term can be narrowed.
    const [matchTotal, setMatchTotal] = useState(0);
    const [userId, setUserId] = useState<number | ''>('');
    // A failed first read says so, rather than «جاري التحميل» for ever.
    const [loadFailed, setLoadFailed] = useState(false);
    const navigate = useNavigate();
    const { workspace } = useAuth();
    // The Users page is where a chat is linked; offered as a link only to
    // somebody the workspace lets open it.
    const canOpenUsers = hasNavigationKey(workspace, 'users');

    // Somebody who already has an operator record answers 422 on create, so
    // offering them is offering an error.
    const takenUserIds = (rows ?? []).map((row) => row.user_id).filter((id): id is number => typeof id === 'number');
    const offered = assignableUsers(matches, takenUserIds);
    const notice = userSelectionNotice(matches.length, matchTotal);
    // The server refuses a person with no chat to copy; say so before the click.
    const pickedUnlinked = offered.find((u) => u.id === userId)?.telegram_linked === false;

    function handleError(err: unknown) {
        if (isFresh2faError(err)) {
            navigate('/two-factor', { replace: true, state: { from: { pathname: '/admin/intake/operators' } } });
            return;
        }
        setError(friendlyMessage(err, ar.generic_error));
    }

    async function load() {
        setError(null);
        try {
            const page = await adminListIntakeOperators();
            setRows(page.operators);
            setAvailable(page.availableClassifications);
            setCaps(page.capabilities);
            setLoadFailed(false);
        } catch (err) { setLoadFailed(true); handleError(err); }
    }

    function startEditing(operator: IntakeOperator) {
        setEditingId(operator.id);
        // Seeded from what is saved, including retired branches: cancelling
        // must leave the assignment exactly as it was, and silently dropping a
        // retired one on open would make Save a revocation nobody asked for.
        setPicked(new Set(operator.classifications.map((c) => c.id)));
    }

    function togglePicked(id: number) {
        setPicked((current) => {
            const next = new Set(current);
            if (next.has(id)) next.delete(id); else next.add(id);
            return next;
        });
    }

    async function onSaveClassifications(operator: IntakeOperator) {
        setBusy(true); setError(null);
        try {
            await adminSyncIntakeOperatorClassifications(operator.id, [...picked]);
            setEditingId(null);
            await load();
        } catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    /**
     * The people matching the term, from the Operator selector rather than the
     * platform's user directory: holding the Operator keys is not a reason to
     * read every user, so the server answers a term of two characters or more
     * and only a bounded slice of it.
     */
    async function loadUsers() {
        if (query.trim().length < 2) return;
        setBusy(true); setError(null);
        try {
            const result = await searchIntakeOperatorCandidates(query.trim());
            setMatches(result.users);
            setMatchTotal(result.total);
            // Preselect somebody who can be added; one without a chat stays
            // listed and choosable, so the page can say why it is refused.
            const preferred = result.users.find((u) => u.telegram_linked && !takenUserIds.includes(u.id));
            setUserId(preferred?.id ?? '');
        } catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    useEffect(() => { void load(); /* eslint-disable-next-line */ }, []);

    async function onSearch(e: FormEvent) {
        e.preventDefault();
        await loadUsers();
    }

    async function onAdd(e: FormEvent) {
        e.preventDefault();
        if (userId === '') return;
        setBusy(true); setError(null);
        try {
            await adminCreateIntakeOperator(Number(userId));
            setUserId(''); setQuery(''); setMatches([]); setMatchTotal(0);
            await load();
        } catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    async function onToggle(o: IntakeOperator) {
        setBusy(true);
        try { await adminSetIntakeOperatorActive(o.id, !o.is_active); await load(); }
        catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    // Name or clear the conversation group. Empty clears it; the server
    // decides whether this person may put a chat on duty.
    async function onEditRelay(o: IntakeOperator) {
        const relayChatId = window.prompt(ar.intake_operator_relay_prompt, o.relay_chat_id ?? '');
        if (relayChatId === null) return;
        const relayTitle = window.prompt(ar.intake_operator_relay_title_prompt, o.relay_chat_title ?? '');
        if (relayTitle === null) return;
        setBusy(true); setError(null);
        try {
            await adminSetIntakeOperatorRelay(o.id, {
                relay_chat_id: relayChatId.trim() || null,
                relay_chat_title: relayTitle.trim() || null,
            });
            await load();
        } catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    async function onToggleRelay(o: IntakeOperator) {
        setBusy(true); setError(null);
        try { await adminSetIntakeOperatorRelay(o.id, { relay_enabled: !o.relay_enabled }); await load(); }
        catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    async function onDelete(o: IntakeOperator) {
        if (!window.confirm(ar.intake_operator_delete_confirm)) return;
        setBusy(true);
        try { await adminDeleteIntakeOperator(o.id); await load(); }
        catch (err) { handleError(err); }
        finally { setBusy(false); }
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.intake_operators_title}</h1>
                    <p className="sub">{ar.intake_operators_intro}</p>
                    <p className="sub">{ar.intake_operators_routing_note}</p>
                    <p className="sub">
                        {ar.intake_operators_telegram_note}
                        {canOpenUsers && <> <Link to="/admin/users">{ar.nav_users}</Link></>}
                    </p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            {caps?.can_create && (
                <section className="card" style={{ marginBottom: '1rem' }}>
                    <form onSubmit={onSearch} style={{ display: 'flex', gap: '.5rem', flexWrap: 'wrap', alignItems: 'flex-end', marginBottom: '.75rem' }}>
                        <div className="field" style={{ flex: '2 1 240px', marginBottom: 0, minWidth: 0 }}>
                            <label>{ar.intake_operator_user_search}</label>
                            <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder={ar.intake_operator_user_search_ph} />
                        </div>
                        <button type="submit" className="btn btn-sm btn-secondary" disabled={busy || query.trim().length < 2}>{ar.cr_apply}</button>
                    </form>

                    <form onSubmit={onAdd} style={{ display: 'flex', gap: '.5rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
                        <div className="field" style={{ flex: '2 1 240px', marginBottom: 0, minWidth: 0 }}>
                            <label>{ar.intake_operator_user}</label>
                            <Select
                                value={userId === '' ? '' : String(userId)}
                                placeholder={offered.length ? ar.intake_operator_pick_user : ar.intake_operator_search_first}
                                options={offered.map((u) => ({
                                    value: String(u.id),
                                    label: `${u.name} — ${u.email}${u.telegram_linked ? '' : ` (${ar.intake_operator_candidate_no_tg})`}`,
                                }))}
                                onChange={(next) => setUserId(next ? Number(next) : '')}
                            />
                            {notice !== null && (
                                <p className="desc">
                                    {ar.intake_operator_user_partial
                                        .replace(':loaded', String(notice.loaded))
                                        .replace(':total', String(notice.total))}
                                </p>
                            )}
                        </div>
                        <button type="submit" className="btn btn-sm" disabled={busy || userId === '' || pickedUnlinked}>{ar.intake_operator_add}</button>
                    </form>
                    {pickedUnlinked && <p className="desc" role="status">{ar.intake_operator_pick_unlinked}</p>}
                </section>
            )}

            {rows === null && <p className="empty">{loadFailed ? ar.ic_load_failed : ar.loading}</p>}
            {rows && rows.length === 0 && <p className="empty">{ar.intake_no_operators}</p>}

            {rows && rows.length > 0 && (
                <div className="admin-table-wrap">
                    <table className="admin-table">
                        <thead>
                            <tr>
                                <th>{ar.intake_operator_user}</th>
                                <th>{ar.intake_operator_telegram}</th>
                                <th>{ar.intake_operator_classifications}</th>
                                <th>{ar.intake_operator_relay}</th>
                                <th>{ar.intake_col_status}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((o) => (
                                <tr key={o.id}>
                                    <td>{o.user_name ?? '—'}<br /><span style={{ color: 'var(--ink-soft)', fontSize: '.8rem' }}>{o.user_email}</span></td>
                                    <td className="operator-telegram">
                                        {o.telegram_state === 'linked' && <code>{o.telegram_id}</code>}
                                        {o.telegram_state === 'unlinked' && (
                                            <>
                                                <span className="badge badge-warn">{ar.intake_operator_tg_unlinked}</span>
                                                <p className="desc">{ar.intake_operator_tg_unlinked_hint}</p>
                                            </>
                                        )}
                                        {o.telegram_state === 'drifted' && (
                                            <>
                                                <span className="badge badge-error">{ar.intake_operator_tg_drifted}</span>
                                                <p className="desc">{ar.intake_operator_tg_drifted_hint}</p>
                                            </>
                                        )}
                                    </td>
                                    <td>
                                        {editingId === o.id ? (
                                            <div>
                                                <p className="desc">{ar.intake_operator_classifications_hint}</p>
                                                {available.length === 0 && (
                                                    <p className="empty">{ar.intake_operator_classifications_empty}</p>
                                                )}
                                                <div style={{ display: 'flex', flexDirection: 'column', gap: '.25rem', maxHeight: '12rem', overflowY: 'auto' }}>
                                                    {available.map((c) => (
                                                        <label key={c.id} style={{ display: 'flex', gap: '.4rem', alignItems: 'center' }}>
                                                            <input
                                                                type="checkbox"
                                                                checked={picked.has(c.id)}
                                                                disabled={busy}
                                                                onChange={() => togglePicked(c.id)}
                                                            />
                                                            <span>{c.name}</span>
                                                        </label>
                                                    ))}
                                                </div>
                                                <div style={{ display: 'flex', gap: '.5rem', marginBlockStart: '.5rem' }}>
                                                    <button type="button" className="btn btn-sm" disabled={busy} onClick={() => { void onSaveClassifications(o); }}>
                                                        {ar.intake_operator_classifications_save}
                                                    </button>
                                                    <button type="button" className="btn btn-sm btn-secondary" disabled={busy} onClick={() => setEditingId(null)}>
                                                        {ar.intake_operator_classifications_cancel}
                                                    </button>
                                                </div>
                                            </div>
                                        ) : (
                                            <div>
                                                {o.classifications.length === 0
                                                    ? <span style={{ color: 'var(--ink-soft)' }}>{ar.intake_operator_classifications_none}</span>
                                                    : (
                                                        <div style={{ display: 'flex', gap: '.3rem', flexWrap: 'wrap' }}>
                                                            {o.classifications.map((c) => (
                                                                <span key={c.id} className={c.is_active ? 'badge badge-ok' : 'badge badge-error'}>
                                                                    {c.is_active ? c.name : c.name + ' — ' + ar.intake_operator_classification_retired}
                                                                </span>
                                                            ))}
                                                        </div>
                                                    )}
                                                {caps?.can_edit_classifications && (
                                                    <button
                                                        type="button"
                                                        className="btn btn-sm btn-secondary"
                                                        style={{ marginBlockStart: '.4rem' }}
                                                        disabled={busy}
                                                        onClick={() => startEditing(o)}
                                                    >
                                                        {ar.intake_operator_classifications_edit}
                                                    </button>
                                                )}
                                            </div>
                                        )}
                                    </td>
                                    <td>
                                        <code>{o.relay_chat_id ?? '—'}</code><br />
                                        <span className="muted">{o.relay_chat_title ?? '—'}</span><br />
                                        {o.relay_enabled
                                            ? <span className="badge badge-ok">{ar.intake_operator_relay_on}</span>
                                            : <span className="badge badge-error">{ar.intake_operator_relay_off}</span>}
                                    </td>
                                    <td>
                                        {o.is_active
                                            ? <span className="badge badge-ok">{ar.intake_sender_active}</span>
                                            : <span className="badge badge-error">{ar.intake_sender_inactive}</span>}
                                    </td>
                                    <td>
                                        <div className="row-actions">
                                            {caps?.can_toggle_active && (
                                                <button type="button" className="btn btn-sm btn-secondary" disabled={busy} onClick={() => onToggle(o)}>
                                                    {o.is_active ? ar.intake_sender_disable : ar.intake_sender_enable}
                                                </button>
                                            )}
                                            {caps?.can_edit_relay && (
                                                <button type="button" className="btn btn-sm btn-secondary" disabled={busy} onClick={() => onEditRelay(o)}>
                                                    {ar.intake_operator_relay_edit}
                                                </button>
                                            )}
                                            {caps?.can_toggle_relay && (
                                                <button type="button" className="btn btn-sm btn-secondary" disabled={busy} onClick={() => onToggleRelay(o)}>
                                                    {o.relay_enabled ? ar.intake_operator_relay_disable : ar.intake_operator_relay_enable}
                                                </button>
                                            )}
                                            {caps?.can_delete && (
                                                <button type="button" className="btn btn-sm btn-danger" disabled={busy} onClick={() => onDelete(o)}>
                                                    {ar.intake_sender_delete}
                                                </button>
                                            )}
                                        </div>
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
