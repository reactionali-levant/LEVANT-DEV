import { FormEvent, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    assignSupervisorClassification,
    deleteSupervisor,
    getSupervisorDeletionImpact,
    inviteSupervisor,
    linkSupervisorTelegram,
    linkSupervisorUser,
    listSupervisorIdentities,
    setSupervisorActive,
    unlinkSupervisorTelegram,
    type SupervisorIdentityRecord,
    type SupervisorIdentityListResponse,
} from '../api/senders';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { AdminTable } from '../components/AdminTable';
import { AppShell } from '../components/AppShell';
import { RowOperationsMenu, type RowOperation } from '../components/RowOperationsMenu';
import { Select } from '../components/Select';
import { ar } from '../i18n/ar';

/**
 * Which supervisor records have a platform user, and which do not.
 *
 * The minimum an administrator needs while the estate is being migrated: see
 * what is unresolved, invite a supervisor for one classification, and attach an
 * existing user to the record it belongs to. The supervisor's own workspace is
 * a later phase.
 *
 * Linking attaches; it never replaces. Every approval a record granted names
 * its primary key, so a new row for the same person would quietly detach all
 * of them.
 */
export function AdminSupervisorIdentitiesPage() {
    const [data, setData] = useState<SupervisorIdentityListResponse | null>(null);
    const [classifications, setClassifications] = useState<Array<{ id: number; name: string }>>([]);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [acceptUrl, setAcceptUrl] = useState<string | null>(null);
    const [search, setSearch] = useState('');
    const [activeFilter, setActiveFilter] = useState<'all' | 'active' | 'disabled'>('all');

    const [email, setEmail] = useState('');
    const [name, setName] = useState('');
    const [classificationId, setClassificationId] = useState<number | ''>('');
    const [chatId, setChatId] = useState('');
    const [adoptId, setAdoptId] = useState<number | ''>('');

    const navigate = useNavigate();

    function handleError(err: unknown) {
        if (isFresh2faError(err)) {
            navigate('/two-factor', {
                replace: true,
                state: { from: { pathname: '/admin/intake/supervisor-identities' } },
            });
            return;
        }
        setError(friendlyMessage(err, ar.generic_error));
    }

    async function load() {
        setError(null);
        try {
            const list = await listSupervisorIdentities();
            setData(list);
            setClassifications(Array.isArray(list.available_classifications) ? list.available_classifications : []);
        } catch (err) {
            handleError(err);
        }
    }

    useEffect(() => {
        void load();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    async function onInvite(e: FormEvent) {
        e.preventDefault();
        if (classificationId === '') return;
        setBusy(true);
        setError(null);
        setAcceptUrl(null);
        try {
            const result = await inviteSupervisor({
                email: email.trim(),
                name: name.trim() || null,
                classification_id: Number(classificationId),
                telegram_chat_id: chatId.trim() || null,
                intake_party_supervisor_id: adoptId === '' ? null : Number(adoptId),
            });
            setAcceptUrl(result.accept_url);
            setEmail('');
            setName('');
            setChatId('');
            setAdoptId('');
            await load();
        } catch (err) {
            handleError(err);
        } finally {
            setBusy(false);
        }
    }

    async function onLink(supervisorId: number, raw: string) {
        const userId = Number(raw);
        if (!Number.isInteger(userId) || userId <= 0) return;
        setBusy(true);
        setError(null);
        try {
            await linkSupervisorUser(supervisorId, userId);
            await load();
        } catch (err) {
            handleError(err);
        } finally {
            setBusy(false);
        }
    }

    async function run(work: () => Promise<unknown>) {
        setBusy(true);
        setError(null);
        try {
            await work();
            await load();
        } catch (err) {
            handleError(err);
        } finally {
            setBusy(false);
        }
    }

    async function onDelete(supervisor: SupervisorIdentityRecord) {
        await run(async () => {
            const impact = await getSupervisorDeletionImpact(supervisor.id);
            if (!impact.can_hard_delete) {
                const details = impact.blockers.map((blocker) => `${deletionBlockerLabel(blocker.type)}: ${blocker.count}`).join('\n');
                window.alert(`${ar.senders_delete_blocked}\n${details}`);
                return;
            }
            const person = `${impact.person.name}${impact.person.email ? ` (${impact.person.email})` : ''}`;
            const removes = impact.removes.map(deletionRemovalLabel).join('، ');
            if (window.confirm(`${ar.senders_delete_confirm}: ${person}\n${ar.senders_delete_removes}\n${removes}`)) {
                await deleteSupervisor(supervisor.id);
            }
        });
    }

    const unresolved = data?.supervisors.filter((s) => !s.is_resolved) ?? [];
    const visible = (data?.supervisors ?? []).filter((supervisor) => {
        const needle = search.trim().toLocaleLowerCase();
        return (needle === ''
                || supervisor.name.toLocaleLowerCase().includes(needle)
                || (supervisor.user?.email ?? '').toLocaleLowerCase().includes(needle))
            && (activeFilter === 'all'
                || (activeFilter === 'active' ? supervisor.is_active : !supervisor.is_active));
    });

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.supervisor_identities_title}</h1>
                    <p className="sub">{ar.supervisor_identities_intro}</p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}

            {data?.capabilities.can_invite && (
                <section className="card" style={{ marginBottom: '1rem' }}>
                    <h2 className="card-title">{ar.supervisor_invite_title}</h2>
                    <form
                        onSubmit={onInvite}
                        style={{ display: 'flex', gap: '.5rem', flexWrap: 'wrap', alignItems: 'flex-end' }}
                    >
                        <div className="field" style={{ flex: '1 1 180px', marginBottom: 0 }}>
                            <label>{ar.senders_invite_classification}</label>
                            <Select
                                value={classificationId === '' ? '' : String(classificationId)}
                                placeholder="—"
                                options={classifications.map((c) => ({ value: String(c.id), label: c.name }))}
                                onChange={(next) => setClassificationId(next ? Number(next) : '')}
                            />
                        </div>
                        <div className="field" style={{ flex: '1 1 160px', marginBottom: 0 }}>
                            <label>{ar.senders_invite_name}</label>
                            <input value={name} onChange={(e) => setName(e.target.value)} />
                        </div>
                        <div className="field" style={{ flex: '2 1 200px', marginBottom: 0 }}>
                            <label>{ar.senders_invite_email}</label>
                            <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} required />
                        </div>
                        {/* Naming a chat binds it, which is its own permission. */}
                        {data.capabilities.can_link_telegram && (
                            <div className="field" style={{ flex: '1 1 160px', marginBottom: 0 }}>
                                <label>{ar.senders_invite_telegram}</label>
                                <input value={chatId} inputMode="numeric" onChange={(e) => setChatId(e.target.value)} />
                            </div>
                        )}
                        <div className="field" style={{ flex: '1 1 200px', marginBottom: 0 }}>
                            <label>{ar.supervisor_invite_adopt}</label>
                            <Select
                                value={adoptId === '' ? '' : String(adoptId)}
                                placeholder={ar.supervisor_invite_adopt_none}
                                options={unresolved.map((s) => ({ value: String(s.id), label: `#${s.id} — ${s.name}` }))}
                                onChange={(next) => setAdoptId(next ? Number(next) : '')}
                            />
                        </div>
                        <button type="submit" className="btn btn-sm" disabled={busy}>
                            {ar.senders_invite_submit}
                        </button>
                    </form>

                    {acceptUrl && (
                        <div className="alert alert-success" style={{ marginTop: '.75rem' }}>
                            <p>{ar.senders_invite_sent}</p>
                            <code style={{ wordBreak: 'break-all' }}>{acceptUrl}</code>
                        </div>
                    )}
                </section>
            )}

            <section className="card">
                <div className="accounts-filters__row">
                    <div className="field">
                        <label htmlFor="supervisor-search">{ar.accounts_search}</label>
                        <input id="supervisor-search" type="search" value={search} onChange={(e) => setSearch(e.target.value)} />
                    </div>
                    <Select
                        label={ar.senders_col_status}
                        value={activeFilter}
                        options={[
                            { value: 'all', label: ar.accounts_all },
                            { value: 'active', label: ar.senders_status_active },
                            { value: 'disabled', label: ar.senders_status_disabled },
                        ]}
                        onChange={(value) => setActiveFilter((value || 'all') as typeof activeFilter)}
                    />
                </div>
                {data === null && <p className="empty">{ar.loading}</p>}
                {data && visible.length === 0 && (
                    <p className="empty">{ar.supervisor_identities_none}</p>
                )}
                {data && visible.length > 0 && (
                    <AdminTable flush className="admin-table--wide" aria-label={ar.supervisor_identities_title}>
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>{ar.senders_col_name}</th>
                                <th>{ar.senders_col_classification}</th>
                                <th>{ar.senders_col_email}</th>
                                <th>{ar.senders_col_telegram}</th>
                                <th>{ar.senders_col_status}</th>
                                <th>{ar.senders_col_last_activity}</th>
                                <th>{ar.senders_col_actions}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {visible.map((s) => (
                                <tr key={s.id}>
                                    <td>{s.id}</td>
                                    <td>{s.name}</td>
                                    <td>{s.classification?.name ?? '—'}</td>
                                    <td>{s.user?.email ?? <span className="muted">—</span>}</td>
                                    {/* Badges rather than bare words, matching the
                                        senders table beside it: these two columns
                                        are the ones an operator scans, and a
                                        column of identical-length Arabic words is
                                        the hardest thing on the page to read. */}
                                    <td>
                                        {s.telegram_linked
                                            ? <span className="badge badge-ok">{ar.senders_telegram_linked}</span>
                                            : <span className="badge badge-soft">{ar.senders_telegram_unlinked}</span>}
                                    </td>
                                    <td>
                                        {s.is_active
                                            ? <span className="badge badge-ok">{ar.senders_status_active}</span>
                                            : <span className="badge badge-error">{ar.senders_status_disabled}</span>}
                                    </td>
                                    <td>{s.user?.last_login_at ? new Date(s.user.last_login_at).toLocaleString('ar') : '—'}</td>
                                    <td>
                                        {!s.is_resolved && data.capabilities.can_link_user && (
                                            <LinkUserControl
                                                busy={busy}
                                                onSubmit={(value) => void onLink(s.id, value)}
                                            />
                                        )}
                                        <SupervisorActions
                                            supervisor={s}
                                            capabilities={data.capabilities}
                                            classifications={classifications}
                                            busy={busy}
                                            onRun={run}
                                            onDelete={() => void onDelete(s)}
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </AdminTable>
                )}
            </section>
        </AppShell>
    );
}

function deletionBlockerLabel(type: string): string {
    return ({
        submissions: ar.deletion_blocker_submissions,
        approval_decisions: ar.deletion_blocker_approval_decisions,
        code_requests: ar.deletion_blocker_code_requests,
    } as Record<string, string>)[type] ?? type;
}

function deletionRemovalLabel(type: string): string {
    return ({
        sender_profile: ar.deletion_remove_sender_profile,
        supervisor_profile: ar.deletion_remove_supervisor_profile,
        entity_grants: ar.deletion_remove_entity_grants,
        classification_grant: ar.deletion_remove_classification_grant,
        telegram_link: ar.deletion_remove_telegram_link,
        explicit_permissions: ar.deletion_remove_explicit_permissions,
        dedicated_platform_user: ar.deletion_remove_dedicated_platform_user,
    } as Record<string, string>)[type] ?? type;
}

/**
 * One frequent action beside a menu, the same shape the senders row uses.
 *
 * This cell held six controls in a row — details, classification, telegram,
 * stop, delete and sometimes a link form — which wrapped onto three lines and
 * made the row three times the height of its data. Every one of them survives;
 * the rare and the destructive ones moved into `RowOperationsMenu`, which is
 * also where the senders table puts them, and which renders destructive items
 * after a separator so they cannot be hit while aiming at the item above.
 */
function SupervisorActions({
    supervisor,
    capabilities,
    classifications,
    busy,
    onRun,
    onDelete,
}: {
    supervisor: SupervisorIdentityRecord;
    capabilities: SupervisorIdentityListResponse['capabilities'];
    classifications: Array<{ id: number; name: string }>;
    busy: boolean;
    onRun: (work: () => Promise<unknown>) => Promise<void>;
    onDelete: () => void;
}) {
    const [chatId, setChatId] = useState('');
    const [editingClassification, setEditingClassification] = useState(false);

    const operations: RowOperation[] = [
        {
            key: 'view-details',
            label: ar.senders_view_details,
            onSelect: () => window.alert(
                `${supervisor.name}
${supervisor.user?.email ?? ''}
${supervisor.classification?.name ?? ''}`,
            ),
        },
    ];
    if (capabilities.can_edit_classification) {
        operations.push({
            key: 'edit-classification',
            label: ar.supervisor_edit_classification,
            onSelect: () => setEditingClassification((value) => !value),
        });
    }
    if (supervisor.telegram_linked && capabilities.can_unlink_telegram) {
        operations.push({
            key: 'unlink-telegram',
            label: ar.senders_unlink_telegram,
            danger: true,
            onSelect: () => {
                if (window.confirm(ar.senders_unlink_confirm)) {
                    void onRun(() => unlinkSupervisorTelegram(supervisor.id));
                }
            },
        });
    }
    if (capabilities.can_delete) {
        operations.push({
            key: 'delete',
            label: ar.senders_delete,
            danger: true,
            onSelect: onDelete,
        });
    }
    const canToggle = supervisor.is_active ? capabilities.can_disable : capabilities.can_reactivate;

    return (
        <>
            <span className="row-actions">
                {/* The one frequent action stays visible: stopping or
                    reactivating is what this page is opened to do. */}
                {canToggle && (
                    <button
                        type="button"
                        className={`btn btn-sm${supervisor.is_active ? ' btn-secondary' : ''}`}
                        disabled={busy}
                        onClick={() => {
                            if (!supervisor.is_active || window.confirm(ar.senders_disable_confirm)) {
                                void onRun(() => setSupervisorActive(supervisor.id, !supervisor.is_active));
                            }
                        }}
                    >
                        {supervisor.is_active ? ar.senders_disable : ar.senders_reactivate}
                    </button>
                )}
                {/* Named per row: a screen reader moving down the table would
                    otherwise announce the same unnamed menu once per supervisor. */}
                <RowOperationsMenu label={supervisor.name} operations={operations} busy={busy} />
            </span>

            {editingClassification && capabilities.can_edit_classification && (
                <Select
                    value={supervisor.classification === null ? '' : String(supervisor.classification.id)}
                    options={classifications.map((classification) => ({
                        value: String(classification.id),
                        label: classification.name,
                    }))}
                    onChange={(value) => {
                        if (value) void onRun(() => assignSupervisorClassification(supervisor.id, Number(value)));
                        setEditingClassification(false);
                    }}
                />
            )}

            {/* Linking a chat is a form, not a menu item: it needs somewhere to
                type. It appears only while the record has a user and no chat. */}
            {!supervisor.telegram_linked && supervisor.is_resolved && capabilities.can_link_telegram && (
                <span className="row-inline">
                    <input
                        value={chatId}
                        inputMode="numeric"
                        placeholder={ar.senders_link_telegram_ph}
                        onChange={(event) => setChatId(event.target.value)}
                    />
                    <button
                        type="button"
                        className="btn btn-sm"
                        disabled={busy || chatId.trim() === ''}
                        onClick={() => void onRun(() => linkSupervisorTelegram(supervisor.id, chatId.trim()))}
                    >
                        {ar.senders_link_telegram}
                    </button>
                </span>
            )}
        </>
    );
}

function LinkUserControl({ busy, onSubmit }: { busy: boolean; onSubmit: (value: string) => void }) {
    const [value, setValue] = useState('');

    return (
        <span style={{ display: 'inline-flex', gap: '.25rem' }}>
            <input
                value={value}
                inputMode="numeric"
                placeholder={ar.senders_link_user_ph}
                onChange={(e) => setValue(e.target.value)}
            />
            <button
                type="button"
                className="btn btn-sm"
                disabled={busy || value.trim() === ''}
                onClick={() => onSubmit(value.trim())}
            >
                {ar.senders_link_user}
            </button>
        </span>
    );
}
