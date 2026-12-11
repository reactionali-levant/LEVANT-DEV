import { FormEvent, useEffect, useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
    addSenderEntity,
    deleteSender,
    getSenderDeletionImpact,
    getSenderHierarchy,
    inviteSender,
    addSenderFromUser,
    searchEligibleSenderUsers,
    type EligibleUser,
    linkSenderTelegram,
    listSenders,
    resendSenderInvite,
    removeSenderEntity,
    setSenderActive,
    syncSenderEntities,
    unlinkSenderTelegram,
    type SenderHierarchy,
    type SenderListResponse,
    type SenderRecord,
    type SenderStatus,
} from '../api/senders';
import {
    canLinkTelegram,
    entitiesForClassification,
    fixedClassificationId,
    retainEntitiesForClassification,
} from '../api/senderContract';
import { friendlyMessage, isFresh2faError } from '../api/client';
import { senderAlias } from '../api/senderContract';
import { AdminTable } from '../components/AdminTable';
import { AppShell } from '../components/AppShell';
import { MultiSelect } from '../components/MultiSelect';
import { RowOperationsMenu, type RowOperation } from '../components/RowOperationsMenu';
import { SearchField } from '../components/SearchField';
import { Select } from '../components/Select';
import { ar } from '../i18n/ar';

const STATUS_LABEL: Record<SenderStatus, string> = {
    unlinked: ar.senders_status_unlinked,
    disabled: ar.senders_status_disabled,
    awaiting_entity: ar.senders_status_awaiting_entity,
    invited: ar.senders_status_invited,
    bot_only: ar.senders_status_bot_only,
    no_access: ar.senders_status_no_access,
    awaiting_two_factor: ar.senders_status_awaiting_two_factor,
    active: ar.senders_status_active,
};

/**
 * The tone each status reads in, and only the tone — the label is unchanged and
 * nothing here decides what may be done to a sender.
 *
 * Eight statuses in one column of similar Arabic words is hard to scan; the
 * operational ones and `disabled` are what an operator looks for, so those are
 * the ones that carry colour. The rest are waypoints and stay quiet.
 *
 * `bot_only` is coloured as an operational state deliberately. It is a sender
 * who works — through Telegram, with no web access configured — and colouring
 * it as a waypoint would repeat the mistake this state was added to fix.
 */
const STATUS_TONE: Record<SenderStatus, string> = {
    unlinked: 'badge-soft',
    disabled: 'badge-error',
    awaiting_entity: 'badge-warn',
    invited: 'badge-soft',
    // Operational, so it reads like the other operational state rather than
    // like a step that has not happened yet.
    bot_only: 'badge-ok',
    no_access: 'badge-warn',
    awaiting_two_factor: 'badge-warn',
    active: 'badge-ok',
};

/**
 * `المرسلون` — the sender workspace.
 *
 * An admin or employee picks a classification, then an entity inside it. A
 * supervisor's classification is fixed by the server and shown read-only, and
 * the entity list it receives contains only that classification's entities —
 * not the whole tree with the rest disabled, which would still tell it what
 * else exists.
 *
 * None of that is enforced here. The page hides what the server said this
 * actor cannot do, and the server refuses it again on every call: a tampered
 * form posting somebody else's entity id gets a refusal, not a sender.
 */
export function SendersPage() {
    const [data, setData] = useState<SenderListResponse | null>(null);
    const [hierarchy, setHierarchy] = useState<SenderHierarchy | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState<'all' | 'active' | 'disabled'>('all');
    const [telegramFilter, setTelegramFilter] = useState<'all' | 'linked' | 'unlinked'>('all');

    /*
     * One card, two ways in.
     *
     * «مستخدم جديد» invites somebody who has no account; «إضافة من المستخدمين
     * الحاليين» extends an account that exists. The branch pickers are shared
     * on purpose — the destination is the same question either way, and two
     * separate forms would eventually ask it two different ways.
     */
    const [addMode, setAddMode] = useState<'new' | 'existing'>('new');
    const [userQuery, setUserQuery] = useState('');
    const [candidates, setCandidates] = useState<EligibleUser[]>([]);
    const [selectedUserId, setSelectedUserId] = useState<number | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    // Invite form.
    const [classificationId, setClassificationId] = useState<number | ''>('');
    const [entityIds, setEntityIds] = useState<number[]>([]);
    const [name, setName] = useState('');
    const [email, setEmail] = useState('');
    const [chatId, setChatId] = useState('');
    // Shown once, then gone — the server will not produce it again.
    const [acceptUrl, setAcceptUrl] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);

    const navigate = useNavigate();

    function handleError(err: unknown) {
        if (isFresh2faError(err)) {
            navigate('/two-factor', { replace: true, state: { from: { pathname: '/senders' } } });
            return;
        }
        setError(friendlyMessage(err, ar.generic_error));
    }

    async function load() {
        setError(null);
        try {
            const [list, tree] = await Promise.all([
                listSenders(search.trim() ? { search: search.trim() } : {}),
                getSenderHierarchy(),
            ]);
            setData(list);
            setHierarchy(tree);
            // A supervisor has exactly one classification and no choice to make.
            const fixed = fixedClassificationId(tree);
            if (fixed !== null) {
                setClassificationId(fixed);
            }
        } catch (err) {
            handleError(err);
        }
    }

    useEffect(() => {
        void load();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const entityOptions = useMemo(
        () =>
            entitiesForClassification(
                hierarchy?.entities ?? [],
                classificationId === '' ? null : Number(classificationId),
            ),
        [hierarchy, classificationId],
    );

    async function onInvite(e: FormEvent) {
        e.preventDefault();
        if (email.trim() === '' || entityIds.length === 0) return;
        setBusy(true);
        setError(null);
        setAcceptUrl(null);
        setCopied(false);
        try {
            const result = await inviteSender({
                email: email.trim(),
                name: name.trim() || null,
                entity_ids: entityIds,
                classification_id: classificationId === '' ? null : Number(classificationId),
                telegram_chat_id: chatId.trim() || null,
            });
            setAcceptUrl(result.accept_url);
            setName('');
            setEmail('');
            setChatId('');
            setEntityIds([]);
            await load();
        } catch (err) {
            handleError(err);
        } finally {
            setBusy(false);
        }
    }

    /**
     * Add somebody who already has an account.
     *
     * The same destination the invitation names, minus the credential: no
     * invite, no password, no role change. A user whose role would have to
     * change is not in the list and is refused by the server if one is forged.
     */
    async function onAddExisting(e: FormEvent) {
        e.preventDefault();
        if (selectedUserId === null || entityIds.length === 0) return;
        setBusy(true);
        setError(null);
        setNotice(null);
        try {
            const result = await addSenderFromUser({
                user_id: selectedUserId,
                entity_ids: entityIds,
                classification_id: classificationId === '' ? null : Number(classificationId),
            });
            setNotice(result.already_present ? ar.senders_existing_present : ar.senders_existing_added);
            setSelectedUserId(null);
            setUserQuery('');
            setCandidates([]);
            setEntityIds([]);
            await load();
        } catch (err) {
            handleError(err);
        } finally {
            setBusy(false);
        }
    }

    /** Server-side search: the page never holds a copy of the user table. */
    async function onSearchUsers(term: string) {
        setUserQuery(term);
        setSelectedUserId(null);
        if (term.trim().length < 2) {
            setCandidates([]);
            return;
        }
        try {
            setCandidates(await searchEligibleSenderUsers(term.trim()));
        } catch (err) {
            handleError(err);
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

    async function onDeleteSender(sender: SenderRecord) {
        await run(async () => {
            const impact = await getSenderDeletionImpact(sender.id);
            if (!impact.can_hard_delete) {
                const details = impact.blockers.map((blocker) => `${deletionBlockerLabel(blocker.type)}: ${blocker.count}`).join('\n');
                window.alert(`${ar.senders_delete_blocked}\n${details}`);
                return;
            }
            const person = `${impact.person.name}${impact.person.email ? ` (${impact.person.email})` : ''}`;
            const removes = impact.removes.map(deletionRemovalLabel).join('، ');
            if (window.confirm(`${ar.senders_delete_confirm}: ${person}\n${ar.senders_delete_removes}\n${removes}`)) {
                await deleteSender(sender.id);
            }
        });
    }

    const caps = data?.capabilities;
    const visibleSenders = (data?.senders ?? []).filter((sender) => {
        const statusMatches = statusFilter === 'all'
            || (statusFilter === 'active' ? sender.is_active : !sender.is_active);
        const telegramMatches = telegramFilter === 'all'
            || (telegramFilter === 'linked' ? sender.telegram_linked : !sender.telegram_linked);
        return statusMatches && telegramMatches;
    });

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{ar.senders_title}</h1>
                    <p className="sub">{ar.senders_intro}</p>
                </div>
            </div>
            <div className="gold-rule"></div>

            {error && <div className="alert alert-error">{error}</div>}
            {data?.scope.is_fixed && <p className="footer-note">{ar.senders_scope_fixed}</p>}

            {caps?.can_invite && (
                <section className="card" style={{ marginBottom: '1rem' }}>
                    <h2 className="card-title">{ar.senders_add_title}</h2>
                    {/*
                      * Two entry points, one card. The branch pickers below are
                      * shared, so switching mode never asks the destination
                      * question a second, slightly different way.
                      */}
                    {/* Wraps: two long labels did not fit a phone and widened the whole page. */}
                    <div className="row-actions" style={{ marginBottom: '.75rem', flexWrap: 'wrap' }}>
                        {([['new', ar.senders_add_mode_new], ['existing', ar.senders_add_mode_existing]] as const).map(
                            ([mode, label]) => (
                                <button
                                    key={mode}
                                    type="button"
                                    className={`btn btn-sm ${addMode === mode ? 'btn-primary' : 'btn-secondary'}`}
                                    aria-pressed={addMode === mode}
                                    onClick={() => { setAddMode(mode); setNotice(null); setError(null); }}
                                >
                                    {label}
                                </button>
                            ),
                        )}
                    </div>
                    {notice && <div className="alert alert-success">{notice}</div>}
                    <form onSubmit={addMode === 'new' ? onInvite : onAddExisting} className="form-row">
                        <div style={{ flex: '1 1 180px' }}>
                            <Select
                                label={ar.senders_invite_classification}
                                value={classificationId === '' ? '' : String(classificationId)}
                                disabled={!caps.can_choose_classification}
                                placeholder="—"
                                options={(hierarchy?.classifications ?? []).map((c) => ({
                                    value: String(c.id), label: c.name,
                                }))}
                                onChange={(next) => {
                                    const nextClassificationId = next ? Number(next) : null;
                                    setClassificationId(nextClassificationId ?? '');
                                    setEntityIds((current) => retainEntitiesForClassification(
                                        hierarchy?.entities ?? [],
                                        nextClassificationId,
                                        current,
                                    ));
                                }}
                            />
                        </div>
                        <div style={{ flex: '1 1 240px' }}>
                            {/*
                              * A popover, not a list on the page.
                              *
                              * Every branch in the classification used to render
                              * here permanently. Seventeen is tolerable and the
                              * real hierarchy is hundreds: choosing a
                              * classification pushed this form's own Submit
                              * button most of a screen below the fold.
                              */}
                            {/*
                              * The "choose a classification first" line is the
                              * control's own placeholder now, not a sentence
                              * under it. It used to be a `.footer-note`, which
                              * is centred page-footer text with a .8rem top
                              * margin — under a start-aligned RTL field it read
                              * as a stray sentence rather than as this field's
                              * help. `Combobox` already had `disabledHint` for
                              * exactly this; `MultiSelect` now does too, so a
                              * disabled control explains itself where somebody
                              * is already looking.
                              */}
                            <MultiSelect
                                label={ar.senders_invite_entity}
                                placeholder={ar.senders_pick_entities}
                                disabledHint={ar.senders_invite_entity_first}
                                disabled={classificationId === ''}
                                values={entityIds.map(String)}
                                options={entityOptions.map((entity) => ({
                                    value: String(entity.id),
                                    label: entity.name,
                                }))}
                                onChange={(next) => setEntityIds(next.map(Number))}
                            />
                            <ChosenEntities
                                ids={entityIds}
                                options={entityOptions}
                                onRemove={(id) => setEntityIds((current) => current.filter((held) => held !== id))}
                            />
                            {/* The one that is genuinely help rather than a
                                placeholder: the field is usable and still
                                needs an answer before the form will submit. */}
                            {classificationId !== '' && entityIds.length === 0 && (
                                <p className="field-help">{ar.senders_entity_required}</p>
                            )}
                        </div>
                        {/*
                          * `htmlFor`/`id` on every one of these.
                          *
                          * The labels were already here and already read
                          * correctly — they simply were not attached to
                          * anything, so a screen reader announced three
                          * unnamed text boxes and clicking a label did not
                          * focus its field. Reported by the axe pass; there is
                          * no visual symptom at all.
                          */}
                        {addMode === 'new' ? (<>
                        <div className="field" style={{ flex: '1 1 160px', marginBottom: 0 }}>
                            <label htmlFor="sender-invite-name">{ar.senders_invite_name}</label>
                            <input id="sender-invite-name" value={name} onChange={(e) => setName(e.target.value)} />
                        </div>
                        <div className="field" style={{ flex: '2 1 200px', marginBottom: 0 }}>
                            <label htmlFor="sender-invite-email">{ar.senders_invite_email}</label>
                            <input
                                id="sender-invite-email"
                                type="email"
                                value={email}
                                onChange={(e) => setEmail(e.target.value)}
                                required
                            />
                        </div>
                        {/* Naming a chat binds it — its own permission, so
                            the field is offered only to somebody who may. */}
                        {caps.can_link_telegram && (
                            <div className="field" style={{ flex: '1 1 160px', marginBottom: 0 }}>
                                <label htmlFor="sender-invite-telegram">{ar.senders_invite_telegram}</label>
                                <input
                                    id="sender-invite-telegram"
                                    value={chatId}
                                    inputMode="numeric"
                                    onChange={(e) => setChatId(e.target.value)}
                                />
                            </div>
                        )}
                        {/*
                          * The submit reserves a label it does not show, so it
                          * sits on the line the inputs sit on without a
                          * hard-coded offset that would drift the moment the
                          * label's size changed.
                          */}
                        </>) : (
                            <div className="field" style={{ flex: '2 1 260px', marginBottom: 0 }}>
                                <label htmlFor="sender-existing-search">{ar.senders_existing_search}</label>
                                <input
                                    id="sender-existing-search"
                                    value={userQuery}
                                    onChange={(e) => void onSearchUsers(e.target.value)}
                                />
                                {userQuery.trim().length < 2 ? (
                                    <p className="field-help">{ar.senders_existing_hint}</p>
                                ) : candidates.length === 0 ? (
                                    <p className="field-help">{ar.senders_existing_none}</p>
                                ) : (
                                    <Select
                                        label={ar.senders_existing_pick}
                                        value={selectedUserId === null ? '' : String(selectedUserId)}
                                        placeholder="—"
                                        options={candidates.map((candidate) => ({
                                            value: String(candidate.id),
                                            // Enough to tell two people apart and
                                            // nothing more: no role, no chat id.
                                            label: candidate.already_sender
                                                ? `${candidate.name} — ${candidate.email} (${ar.senders_existing_already})`
                                                : `${candidate.name} — ${candidate.email}`,
                                        }))}
                                        onChange={(next) => setSelectedUserId(next ? Number(next) : null)}
                                    />
                                )}
                                <p className="field-help">{ar.senders_existing_only_note}</p>
                            </div>
                        )}
                        <div className="field">
                            <label className="form-row__spacer" aria-hidden="true">.</label>
                            <button
                                type="submit"
                                className="btn btn-sm"
                                disabled={
                                    busy
                                    || entityIds.length === 0
                                    || (addMode === 'existing' && selectedUserId === null)
                                }
                            >
                                {addMode === 'new' ? ar.senders_invite_submit : ar.senders_existing_submit}
                            </button>
                        </div>
                    </form>

                    {acceptUrl && (
                        <div className="alert alert-success" style={{ marginTop: '.75rem' }}>
                            <p>{ar.senders_invite_sent}</p>
                            <code style={{ wordBreak: 'break-all' }}>{acceptUrl}</code>{' '}
                            <button
                                type="button"
                                className="btn btn-sm"
                                onClick={() => {
                                    void navigator.clipboard?.writeText(acceptUrl);
                                    setCopied(true);
                                }}
                            >
                                {copied ? ar.senders_invite_copied : ar.senders_invite_copy}
                            </button>
                        </div>
                    )}
                </section>
            )}

            <section className="card" style={{ marginBottom: '1rem' }}>
                <h2 className="card-title">{ar.senders_pending_title}</h2>
                {(data?.pending_invitations.length ?? 0) === 0 && (
                    <p className="empty">{ar.senders_pending_none}</p>
                )}
                {(data?.pending_invitations ?? []).map((inv) => (
                    <div
                        key={inv.invite_id}
                        style={{ display: 'flex', gap: '.5rem', alignItems: 'center', flexWrap: 'wrap' }}
                    >
                        <span>{inv.email}</span>
                        <span className="muted">{inv.entities.map((entity) => entity.name).join('، ') || inv.entity?.name || '—'}</span>
                        {inv.is_expired && <span className="badge badge-warn">{ar.senders_pending_expired}</span>}
                        {caps?.can_resend_invite && (
                            <button
                                type="button"
                                className="btn btn-sm"
                                disabled={busy}
                                onClick={() =>
                                    void run(async () => {
                                        const result = await resendSenderInvite(inv.invite_id);
                                        setAcceptUrl(result.accept_url);
                                        setCopied(false);
                                    })
                                }
                            >
                                {ar.senders_pending_resend}
                            </button>
                        )}
                    </div>
                ))}
            </section>

            <section className="card">
                <div className="senders-search">
                    <SearchField
                        value={search}
                        placeholder={ar.senders_search_ph}
                        onChange={setSearch}
                        onSubmit={() => void load()}
                    />
                    <Select
                        label={ar.senders_col_status}
                        value={statusFilter}
                        options={[
                            { value: 'all', label: ar.accounts_all },
                            { value: 'active', label: ar.senders_status_active },
                            { value: 'disabled', label: ar.senders_status_disabled },
                        ]}
                        onChange={(value) => setStatusFilter((value || 'all') as typeof statusFilter)}
                    />
                    <Select
                        label={ar.senders_col_telegram}
                        value={telegramFilter}
                        options={[
                            { value: 'all', label: ar.accounts_all },
                            { value: 'linked', label: ar.senders_telegram_linked },
                            { value: 'unlinked', label: ar.senders_telegram_unlinked },
                        ]}
                        onChange={(value) => setTelegramFilter((value || 'all') as typeof telegramFilter)}
                    />
                </div>

                {data === null && <p className="empty">{ar.loading}</p>}
                {data && visibleSenders.length === 0 && <p className="empty">{ar.senders_none}</p>}

                {data && visibleSenders.length > 0 && (
                    <AdminTable flush className="admin-table--wide" aria-label={ar.senders_title}>
                        <thead>
                            <tr>
                                <th>{ar.senders_col_name}</th>
                                <th>{ar.senders_col_email}</th>
                                <th>{ar.senders_col_classification}</th>
                                <th>{ar.senders_col_entities}</th>
                                <th>{ar.senders_col_telegram}</th>
                                <th>{ar.senders_col_status}</th>
                                <th>{ar.senders_col_last_activity}</th>
                                <th>{ar.senders_col_actions}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {visibleSenders.map((s) => (
                                <SenderRow
                                    key={s.id}
                                    sender={s}
                                    entities={hierarchy?.entities ?? []}
                                    capabilities={data.capabilities}
                                    busy={busy}
                                    onAddEntity={(id) => void run(() => addSenderEntity(s.id, id))}
                                    onRemoveEntity={(id) => void run(() => removeSenderEntity(s.id, id))}
                                    onSyncEntities={(ids) => void run(() => syncSenderEntities(s.id, ids))}
                                    onLinkTelegram={(chat) => void run(() => linkSenderTelegram(s.id, chat))}
                                    onUnlinkTelegram={() => void run(() => unlinkSenderTelegram(s.id))}
                                    onSetActive={(active) => void run(() => setSenderActive(s.id, active))}
                                    onDelete={() => void onDeleteSender(s)}
                                />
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
 * What has been chosen, outside the popover that chose it.
 *
 * The trigger can only show the first name and a count, and "who is this
 * sender for" is the one question this form exists to answer — so the answer
 * stays on the page, and each chip carries the way to undo itself.
 */
function ChosenEntities({
    ids,
    options,
    onRemove,
}: {
    ids: number[];
    options: SenderHierarchy['entities'];
    onRemove: (entityId: number) => void;
}) {
    if (ids.length === 0) return null;

    return (
        <div className="token-list token-list--chosen">
            {ids.map((id) => {
                const name = options.find((entity) => entity.id === id)?.name ?? String(id);

                return (
                    <span key={id} className="token">
                        <span>{name}</span>
                        <button
                            type="button"
                            className="token-remove"
                            aria-label={`${ar.senders_remove_entity}: ${name}`}
                            onClick={() => onRemove(id)}
                        >
                            ×
                        </button>
                    </span>
                );
            })}
        </div>
    );
}

function SenderRow({
    sender,
    entities,
    capabilities,
    busy,
    onAddEntity,
    onRemoveEntity,
    onSyncEntities,
    onLinkTelegram,
    onUnlinkTelegram,
    onSetActive,
    onDelete,
}: {
    sender: SenderRecord;
    entities: SenderHierarchy['entities'];
    capabilities: SenderListResponse['capabilities'];
    busy: boolean;
    onAddEntity: (entityId: number) => void;
    onRemoveEntity: (entityId: number) => void;
    onSyncEntities: (entityIds: number[]) => void;
    onLinkTelegram: (chatId: string) => void;
    onUnlinkTelegram: () => void;
    onSetActive: (active: boolean) => void;
    onDelete: () => void;
}) {
    const [entityDraft, setEntityDraft] = useState<number | ''>('');
    const [chatDraft, setChatDraft] = useState('');
    const [editingAssignments, setEditingAssignments] = useState(false);
    const [assignmentDraft, setAssignmentDraft] = useState<number[]>(sender.entities.map((entity) => entity.id));

    /*
     * Only branches they do not already hold.
     *
     * Offering one they have would produce a control whose only outcome is
     * "nothing changed" — the server is idempotent there, so the click would
     * succeed and the row would look identical, which reads as a bug.
     */
    const eligibleEntities = entities.filter(
        (entity) => entity.classification_id === sender.classification?.id,
    );
    const held = new Set(sender.entities.map((e) => e.id));
    const addable = eligibleEntities.filter((e) => !held.has(e.id));

    /*
     * Everything that is not the row's one frequent action.
     *
     * Destructive items carry `danger`, which the menu renders after a
     * separator — so unlinking a chat cannot be hit while aiming for the item
     * above it.
     */
    const operations: RowOperation[] = [];
    if (capabilities.can_view_details) {
        operations.push({
            key: 'view-details',
            label: ar.senders_view_details,
            onSelect: () => window.alert([
                sender.user?.name ?? sender.label,
                sender.user?.email ?? '',
                sender.classification?.name ?? '',
                sender.entities.map((entity) => entity.name).join('، '),
            ].filter(Boolean).join('\n')),
        });
    }
    if (capabilities.can_sync_entities) {
        operations.push({
            key: 'edit-assignments',
            label: ar.senders_assign_entity,
            onSelect: () => {
                setAssignmentDraft(sender.entities.map((entity) => entity.id));
                setEditingAssignments(true);
            },
        });
    }
    if (sender.telegram_linked && capabilities.can_unlink_telegram) {
        operations.push({
            key: 'unlink-telegram',
            label: ar.senders_unlink_telegram,
            danger: true,
            onSelect: () => {
                if (window.confirm(ar.senders_unlink_confirm)) onUnlinkTelegram();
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

    return (
        <tr>
            <td>
                {sender.user?.name ?? sender.label}
                {/*
                  * The row's own name, when it is not the one displayed.
                  *
                  * The server searches the label as well as the account name,
                  * so a row can match a string this cell never showed. During
                  * an identity mix-up that read as a ghost: searching somebody
                  * who no longer owned the account still returned it, with
                  * nothing on screen to explain the match. Showing the alias
                  * costs one line and makes the search honest.
                  */}
                {senderAlias(sender.label, sender.user?.name) !== null && (
                    <span className="muted" style={{ marginInlineStart: '.4rem' }}>
                        ({ar.senders_alias}: {senderAlias(sender.label, sender.user?.name)})
                    </span>
                )}
            </td>
            <td>{sender.user?.email ?? <span className="muted">{ar.senders_no_platform_user}</span>}</td>
            <td>{sender.classification?.name ?? '—'}</td>
            <td>
                {/*
                  * A list, because a sender may cover several branches.
                  *
                  * This cell used to be one dropdown, which could only ever
                  * express "this sender's branch is X" — using it to add a
                  * second silently revoked the first. Adding and removing
                  * compose into a move, so nothing was lost by dropping the
                  * replacing control.
                  */}
                {/*
                  * The chips and the control that adds to them sit on one line.
                  *
                  * They used to stack, which made every senders row 110px for a
                  * single line of data — over the density rule the table is
                  * held to. That rule had never been enforced here: it looks
                  * for `.admin-table tbody tr`, and this page rendered
                  * `<table class="table">`, so the check found no rows and
                  * skipped while reporting a pass.
                  */}
                <div className="cell-inline">
                <div className="token-list">
                    {sender.entities.length === 0 && (
                        <span className="muted">{ar.senders_no_entities}</span>
                    )}
                    {sender.entities.map((e) => (
                        <span key={e.id} className={`token${e.is_active ? '' : ' token-muted'}`}>
                            <span>{e.name}{e.classification ? ` · ${e.classification.name}` : ''}</span>
                            {/* A grant on a deactivated branch is shown, not
                              * hidden: it explains why the bot offers less than
                              * the page seems to promise. */}
                            {!e.is_active && <span className="muted">{ar.senders_entity_inactive}</span>}
                            {capabilities.can_remove_entity && (
                                <button
                                    type="button"
                                    className="token-remove"
                                    disabled={busy}
                                    aria-label={`${ar.senders_remove_entity}: ${e.name}`}
                                    onClick={() => {
                                        if (window.confirm(ar.senders_remove_entity_confirm)) {
                                            onRemoveEntity(e.id);
                                        }
                                    }}
                                >
                                    ×
                                </button>
                            )}
                        </span>
                    ))}
                </div>
                {editingAssignments && (
                    <div className="card" style={{ marginTop: '.5rem' }}>
                        <Select
                            label={ar.senders_invite_classification}
                            value={sender.classification ? String(sender.classification.id) : ''}
                            onChange={() => undefined}
                            disabled
                            options={sender.classification ? [{
                                value: String(sender.classification.id),
                                label: sender.classification.name,
                            }] : []}
                        />
                        <MultiSelect
                            label={ar.senders_invite_entity}
                            placeholder={ar.senders_pick_entities}
                            values={assignmentDraft.map(String)}
                            options={eligibleEntities.map((entity) => ({
                                value: String(entity.id),
                                label: entity.name,
                            }))}
                            onChange={(next) => setAssignmentDraft(next.map(Number))}
                        />
                        <ChosenEntities
                            ids={assignmentDraft}
                            options={eligibleEntities}
                            onRemove={(id) => setAssignmentDraft((current) => current.filter((held) => held !== id))}
                        />
                        {assignmentDraft.length === 0 && (
                            <p className="footer-note">{ar.senders_entity_required}</p>
                        )}
                        <span className="row-actions">
                            <button
                                type="button"
                                className="btn btn-sm"
                                disabled={busy || (sender.is_active && assignmentDraft.length === 0)}
                                onClick={() => {
                                    onSyncEntities(assignmentDraft);
                                    setEditingAssignments(false);
                                }}
                            >
                                {ar.senders_assign_entity_save}
                            </button>
                            <button
                                type="button"
                                className="btn btn-sm btn-secondary"
                                onClick={() => setEditingAssignments(false)}
                            >
                                {ar.cancel}
                            </button>
                        </span>
                    </div>
                )}
                {/*
                  * The add control appears only when there is something to
                  * add. A picker with no options is a control that cannot do
                  * anything, and one per row would be eleven of them.
                  */}
                {capabilities.can_add_entity && addable.length > 0 && (
                    <span className="row-inline">
                        {/*
                          * Named per row, not per column. A column header is
                          * not an accessible name — a screen reader moving
                          * down the table announces "combobox" eleven times
                          * with no way to tell which sender each belongs to.
                          */}
                        <Select
                            aria-label={`${ar.senders_add_entity}: ${sender.user?.name ?? sender.label}`}
                            value={entityDraft === '' ? '' : String(entityDraft)}
                            placeholder={ar.senders_add_entity_ph}
                            options={addable.map((e) => ({ value: String(e.id), label: e.name }))}
                            onChange={(next) => setEntityDraft(next ? Number(next) : '')}
                        />
                        {/*
                          * Only once something is chosen.
                          *
                          * A permanently-present button beside a dropdown is a
                          * button that is disabled almost all of the time, and
                          * it was one of the three that turned this row into a
                          * toolbar. Its absence is also the clearer signal: the
                          * button appearing IS the "you have an unsaved change"
                          * message.
                          */}
                        {entityDraft !== '' && (
                            <button
                                type="button"
                                className="btn btn-sm"
                                disabled={busy}
                                onClick={() => {
                                    onAddEntity(Number(entityDraft));
                                    setEntityDraft('');
                                }}
                            >
                                {ar.senders_add_entity}
                            </button>
                        )}
                    </span>
                )}
                </div>
            </td>
            <td>
                {/*
                  * Linked is a state, not an action. Unlinking moved into the
                  * operations menu: it is destructive, it is rare, and having
                  * it sit in the cell meant a 44px button beside one word of
                  * text in every single row.
                  */}
                {sender.telegram_linked ? (
                    <span className="badge badge-ok">{ar.senders_telegram_linked}</span>
                ) : canLinkTelegram(sender, capabilities) ? (
                    <span className="row-inline">
                        <input
                            className="control"
                            value={chatDraft}
                            inputMode="numeric"
                            placeholder={ar.senders_link_telegram_ph}
                            aria-label={ar.senders_link_telegram}
                            onChange={(e) => setChatDraft(e.target.value)}
                        />
                        {chatDraft.trim() !== '' && (
                            <button
                                type="button"
                                className="btn btn-sm"
                                disabled={busy}
                                onClick={() => onLinkTelegram(chatDraft.trim())}
                            >
                                {ar.senders_link_telegram}
                            </button>
                        )}
                    </span>
                ) : (
                    <span className="muted">{ar.senders_telegram_unlinked}</span>
                )}
            </td>
            <td>
                <span className={`badge ${STATUS_TONE[sender.status]}`}>{STATUS_LABEL[sender.status]}</span>
            </td>
            <td>{sender.user?.last_login_at ? new Date(sender.user.last_login_at).toLocaleString('ar') : '—'}</td>
            <td>
                {/*
                  * One visible action, the rest behind the menu.
                  *
                  * This cell used to render up to three 44px buttons side by
                  * side — enable, disconnect Telegram, save — which made the
                  * row taller than the data in it and gave every row a
                  * different width. The supervising engineer's rule: keep the
                  * single most-used action visible, put anything destructive
                  * in the menu behind a confirmation.
                  */}
                <span className="row-actions">
                    {sender.is_active
                        ? capabilities.can_disable && (
                            <button
                                type="button"
                                className="btn btn-sm btn-secondary"
                                disabled={busy}
                                onClick={() => {
                                    if (window.confirm(ar.senders_disable_confirm)) onSetActive(false);
                                }}
                            >
                                {ar.senders_disable}
                            </button>
                        )
                        : capabilities.can_reactivate && (
                            <button
                                type="button"
                                className="btn btn-sm"
                                disabled={busy}
                                onClick={() => onSetActive(true)}
                            >
                                {ar.senders_reactivate}
                            </button>
                        )}

                    {operations.length > 0 && (
                        <RowOperationsMenu
                            label={sender.user?.name ?? sender.label}
                            operations={operations}
                            busy={busy}
                        />
                    )}
                </span>
            </td>
        </tr>
    );
}
