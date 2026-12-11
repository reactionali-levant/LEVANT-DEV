import { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import {
    createMasterDataRecord,
    getMasterDataRecord,
    linkPlaceToEntity,
    setMasterDataStatus,
    unlinkPlaceFromEntity,
    type AssignedUsers,
    type ClassificationIntakeConfig,
    type MasterDataDetail,
    type MasterDataLevel,
} from '../../api/masterData';
import { errorStatus, friendlyMessage } from '../../api/client';
import { AppShell } from '../../components/AppShell';
import { Select } from '../../components/Select';
import {
    ActiveBadge,
    AssignedUsersManager,
    CountCard,
    HierarchyBreadcrumb,
    LEVEL_PATH,
    MasterDataDetailSkeleton,
    MasterDataFormDrawer,
    MasterDataPageState,
    PublicCodeCell,
    levelLabel,
} from '../../components/masterData/MasterDataShared';
import { ClassificationIntakeSection } from '../../components/masterData/ClassificationIntakeSection';
import { ar } from '../../i18n/ar';
import type { LinkableEntity, ShareablePlace } from '../../api/masterDataContract';

/**
 * Detail for one hierarchy record: its ancestors, its children, the users who
 * can reach it, and the action that adds the next level down — so an operator
 * can build a whole branch without leaving the page.
 */
export function MasterDataDetailPage({ level }: { level: MasterDataLevel }) {
    const params = useParams();
    const id = Number(params.id);

    /** How the page failed, when it did. Drives which terminal state is shown. */
    type LoadFailure = 'forbidden' | 'not_found' | 'error';

    const [detail, setDetail] = useState<MasterDataDetail | null>(null);
    const [loading, setLoading] = useState(true);
    const [failure, setFailure] = useState<LoadFailure | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [addingChild, setAddingChild] = useState(false);
    const [formBusy, setFormBusy] = useState(false);
    const [formError, setFormError] = useState<string | null>(null);

    const load = useCallback(async () => {
        setLoading(true);
        setFailure(null);
        setError(null);
        try {
            setDetail(await getMasterDataRecord(level, id));
        } catch (err) {
            // Status first: 403 and 404 are answers, not faults, and each has
            // its own wording. Anything else is a retryable failure.
            const status = errorStatus(err);
            setDetail(null);
            setFailure(status === 401 || status === 403 ? 'forbidden' : status === 404 ? 'not_found' : 'error');
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setLoading(false);
        }
    }, [level, id]);

    useEffect(() => { void load(); }, [load]);

    if (loading) {
        return <AppShell><MasterDataDetailSkeleton /></AppShell>;
    }
    if (detail === null) {
        // Every branch offers a way out; only the retryable one offers a retry,
        // because re-requesting a 403 just produces another 403.
        return (
            <AppShell>
                {failure === 'forbidden' ? (
                    <MasterDataPageState
                        title={ar.md_forbidden}
                        description={ar.md_forbidden_note}
                        backTo={LEVEL_PATH[level]}
                    />
                ) : failure === 'not_found' ? (
                    <MasterDataPageState
                        title={ar.md_not_found}
                        description={ar.md_not_found_note}
                        backTo={LEVEL_PATH[level]}
                    />
                ) : (
                    <MasterDataPageState
                        title={ar.md_load_failed}
                        description={ar.md_load_failed_note}
                        onRetry={() => void load()}
                        backTo={LEVEL_PATH[level]}
                    />
                )}
            </AppShell>
        );
    }

    const {
        record, children, users, capabilities, intake,
        shareable_places: shareablePlaces, linkable_entities: linkableEntities,
    } = detail;
    // The Place's page manages the same Entity ↔ Place relationship the
    // Entity's page does, through the same Entity routes — one write path, two
    // ends. The server decides every link again; this only shows the controls.
    const canManageLinks = level === 'distribution-places' && capabilities.can_manage_place_assignments;
    const childLevel: MasterDataLevel | null = level === 'classifications'
        ? 'entities'
        : level === 'entities' ? 'distribution-places' : null;

    const canAddChild = childLevel === 'entities'
        ? capabilities.can_create_entity
        : childLevel === 'distribution-places' ? capabilities.can_create_distribution_place : false;
    const canDeactivate = level === 'classifications'
        ? capabilities.can_deactivate_classification
        : level === 'entities' ? capabilities.can_deactivate_entity : capabilities.can_deactivate_distribution_place;

    /*
     * Both place-relationship writes reload the record rather than patching a
     * row in place.
     *
     * The change moves two things at once — the children list and the share
     * picker — and rebuilding either from a single response is how the two
     * drift apart. A reload is one extra request on an action nobody performs
     * in a loop.
     */
    const changeRelationship = async (work: () => Promise<void>) => {
        setFormBusy(true);
        setError(null);
        try {
            await work();
            await load();
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        } finally {
            setFormBusy(false);
        }
    };

    const addChild = async (values: { name: string; short_name: string | null; code: string | null }) => {
        if (childLevel === null) return;
        setFormBusy(true);
        setFormError(null);
        try {
            await createMasterDataRecord(childLevel, {
                ...values,
                ...(childLevel === 'entities' ? { classification_id: record.id } : { entity_id: record.id }),
            });
            setAddingChild(false);
            setNotice(ar.md_created);
            void load();
        } catch (err) {
            const code = (err as { response?: { data?: { code?: string } } }).response?.data?.code;
            setFormError(code ? ((ar[`err_${code}` as keyof typeof ar] as string | undefined) ?? friendlyMessage(err, ar.generic_error)) : friendlyMessage(err, ar.generic_error));
        } finally {
            setFormBusy(false);
        }
    };

    const toggleStatus = async () => {
        const next = !record.is_active;
        if (!next && !window.confirm(ar.md_deactivate_confirm.replace(':name', record.name))) return;
        try {
            await setMasterDataStatus(level, record.id, next);
            setNotice(next ? ar.md_activated : ar.md_deactivated);
            void load();
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        }
    };

    const onUsersChanged = (next: AssignedUsers) => {
        setDetail({ ...detail, users: next });
    };

    const onIntakeChanged = (next: ClassificationIntakeConfig) => {
        setDetail({ ...detail, intake: next });
    };

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <HierarchyBreadcrumb record={record} level={level} />
                    <h1>{record.name} <ActiveBadge isActive={record.is_active} /></h1>
                    <p className="sub">{levelLabel(level)}{record.code ? ` — ${record.code}` : ''}</p>
                </div>
                <div className="page-header__actions">
                    <Link className="btn btn-sm btn-secondary" to={LEVEL_PATH[level]}>{ar.md_back_to_list}</Link>
                    {canDeactivate && (
                        <button
                            type="button"
                            className={record.is_active ? 'btn btn-sm btn-danger-outline' : 'btn btn-sm'}
                            onClick={() => void toggleStatus()}
                        >
                            {record.is_active ? ar.md_deactivate : ar.md_activate}
                        </button>
                    )}
                </div>
            </div>
            <div className="gold-rule" />

            {error && <div className="alert alert-error">{error}</div>}
            {notice && <div className="alert alert-success">{notice}</div>}

            <section className="card">
                <div className="md-counts">
                    {level === 'classifications' && <CountCard label={ar.md_entities_count} value={record.entities_count ?? 0} />}
                    {level === 'distribution-places' && <CountCard label={ar.md_linked_entities} value={record.entities_count ?? 0} />}
                    {level !== 'distribution-places' && <CountCard label={ar.md_places_count} value={record.distribution_places_count ?? 0} />}
                    <CountCard label={ar.md_users_count} value={record.users_count} />
                    <CountCard label={ar.md_accounts_count} value={record.accounts_count} />
                </div>
                {level !== 'classifications' && (
                    // Read-only by construction: there is no control here, and
                    // the edit drawer has no field for it either. The note says
                    // so in words, because an operator who cannot find the edit
                    // button will otherwise assume the page is broken.
                    <p className="sub">
                        <strong>{ar.md_public_code}:</strong>{' '}
                        <PublicCodeCell code={record.public_code} />
                        <span className="muted"> — {ar.md_public_code_note}</span>
                    </p>
                )}
                {record.created_by && <p className="muted">{ar.md_created_by}: {record.created_by}</p>}
            </section>

            {level === 'distribution-places' && (
                <section className="card">
                    <div className="accounts-pending__head">
                        <div>
                            <h2>{ar.md_linked_entities}</h2>
                            <p className="sub">{ar.md_linked_entities_intro}</p>
                            {canManageLinks && <p className="muted">{ar.md_entity_links_note}</p>}
                        </div>
                        {canManageLinks && linkableEntities.length > 0 && (
                            <div className="row-actions">
                                <LinkEntityControl
                                    entities={linkableEntities}
                                    busy={formBusy}
                                    onLink={(entityId) => void changeRelationship(
                                        () => linkPlaceToEntity(entityId, record.id),
                                    )}
                                />
                            </div>
                        )}
                    </div>
                    {(record.assigned_entities ?? []).length === 0 ? (
                        <p className="desc">{ar.md_no_linked_entities}</p>
                    ) : (
                        <div className="admin-table-wrap admin-table-wrap--scroll">
                            <table className="admin-table">
                                <thead>
                                    <tr>
                                        <th>{ar.md_name}</th>
                                        <th>{ar.md_status}</th>
                                        {canManageLinks && <th>{ar.accounts_actions}</th>}
                                    </tr>
                                </thead>
                                <tbody>
                                    {(record.assigned_entities ?? []).map((entity) => (
                                        <tr key={entity.id} className={entity.is_active && entity.assignment_is_active ? undefined : 'is-archived'}>
                                            <td><Link to={`${LEVEL_PATH.entities}/${entity.id}`}>{entity.name}</Link></td>
                                            <td>
                                                <ActiveBadge isActive={entity.is_active} />
                                                {!entity.assignment_is_active && (
                                                    <span className="badge badge-warn">{ar.md_assignment_retired}</span>
                                                )}
                                            </td>
                                            {canManageLinks && (
                                                <td>
                                                    <button
                                                        type="button"
                                                        className={entity.assignment_is_active ? 'btn btn-sm btn-danger-outline' : 'btn btn-sm'}
                                                        disabled={formBusy}
                                                        onClick={() => {
                                                            if (entity.assignment_is_active && !window.confirm(ar.md_entity_unlink_confirm)) return;
                                                            void changeRelationship(() => (entity.assignment_is_active
                                                                ? unlinkPlaceFromEntity(entity.id, record.id)
                                                                : linkPlaceToEntity(entity.id, record.id)));
                                                        }}
                                                    >
                                                        {entity.assignment_is_active ? ar.md_place_unlink : ar.md_place_relink}
                                                    </button>
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            )}

            {childLevel !== null && (
                <section className="card">
                    <div className="accounts-pending__head">
                        <div>
                            <h2>{levelLabel(childLevel)}</h2>
                            <p className="sub">{childLevel === 'entities' ? ar.md_children_entities : ar.md_children_places}</p>
                        </div>
                        <div className="row-actions">
                            {/*
                              * Sharing an existing Place and creating a new one
                              * are different acts and sit side by side rather
                              * than behind one button. An administrator who
                              * wanted the depot the next branch already uses and
                              * found only "add" would create a second record
                              * with the same name — which is the duplicate this
                              * whole relationship exists to stop.
                              */}
                            {childLevel === 'distribution-places'
                                && capabilities.can_manage_place_assignments
                                && shareablePlaces.length > 0 && (
                                <SharePlaceControl
                                    places={shareablePlaces}
                                    busy={formBusy}
                                    onShare={(placeId) => void changeRelationship(
                                        () => linkPlaceToEntity(record.id, placeId),
                                    )}
                                />
                            )}
                            {canAddChild && (
                                <button type="button" className="btn btn-sm" onClick={() => { setAddingChild(true); setFormError(null); }}>
                                    {childLevel === 'entities' ? ar.md_add_entity : ar.md_add_place}
                                </button>
                            )}
                        </div>
                    </div>

                    {children.length === 0 ? (
                        <p className="desc">{ar.md_no_children}</p>
                    ) : (
                        <div className="admin-table-wrap admin-table-wrap--scroll">
                            <table className="admin-table">
                                <thead>
                                    <tr>
                                        <th>{ar.md_name}</th>
                                        {childLevel !== null && <th>{ar.md_public_code}</th>}
                                        <th>{ar.md_status}</th>
                                        {childLevel === 'entities' && <th>{ar.md_places_count}</th>}
                                        <th>{ar.md_accounts_count}</th>
                                        <th>{ar.accounts_actions}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {children.map((child) => {
                                        // The relationship, not the record. A
                                        // Place retired from this Entity is
                                        // still an active Place elsewhere, and
                                        // the row has to say which of the two
                                        // it is describing.
                                        const linked = child.assignment_is_active !== false;

                                        return (
                                        <tr
                                            key={child.id}
                                            className={child.is_active && linked ? undefined : 'is-archived'}
                                        >
                                            <td>
                                                <Link to={`${LEVEL_PATH[childLevel]}/${child.id}`}>{child.name}</Link>
                                                {child.is_shared && (
                                                    <span className="badge badge-soft">{ar.md_place_shared}</span>
                                                )}
                                            </td>
                                            {childLevel !== null && (
                                                <td><PublicCodeCell code={child.public_code} /></td>
                                            )}
                                            <td>
                                                <ActiveBadge isActive={child.is_active} />
                                                {/* Only when the two disagree.
                                                  * Saying "in use" beside every
                                                  * row would make the badge
                                                  * furniture nobody reads. */}
                                                {!linked && (
                                                    <span className="badge badge-warn">{ar.md_place_retired}</span>
                                                )}
                                            </td>
                                            {childLevel === 'entities' && <td>{(child.distribution_places_count ?? 0).toLocaleString('ar')}</td>}
                                            <td>{child.accounts_count.toLocaleString('ar')}</td>
                                            <td>
                                                <span className="row-actions">
                                                    <Link className="btn btn-sm btn-ghost" to={`${LEVEL_PATH[childLevel]}/${child.id}`}>
                                                        {ar.md_open}
                                                    </Link>
                                                    {childLevel === 'distribution-places'
                                                        && capabilities.can_manage_place_assignments && (
                                                        <button
                                                            type="button"
                                                            className={linked ? 'btn btn-sm btn-danger-outline' : 'btn btn-sm'}
                                                            disabled={formBusy}
                                                            onClick={() => {
                                                                if (linked && !window.confirm(ar.md_place_unlink_confirm)) return;
                                                                void changeRelationship(() => (linked
                                                                    ? unlinkPlaceFromEntity(record.id, child.id)
                                                                    : linkPlaceToEntity(record.id, child.id)));
                                                            }}
                                                        >
                                                            {linked ? ar.md_place_unlink : ar.md_place_relink}
                                                        </button>
                                                    )}
                                                </span>
                                            </td>
                                        </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            )}

            <AssignedUsersManager
                level={level}
                recordId={record.id}
                users={users}
                canManage={capabilities.can_manage_user_grants}
                withheld={detail.users_withheld}
                onChanged={onUsersChanged}
            />

            {level === 'classifications' && intake !== null && (
                <ClassificationIntakeSection
                    classificationId={record.id}
                    isActive={record.is_active}
                    config={intake}
                    can={{
                        group: capabilities.can_manage_group,
                        senders: capabilities.can_manage_senders,
                        supervisors: capabilities.can_manage_supervisors,
                        operators: capabilities.can_manage_operators,
                    }}
                    onChanged={onIntakeChanged}
                />
            )}

            {/* Withheld, not empty: the section carries Telegram chat and topic
                ids, so a caller without intake administration is told why
                rather than shown a blank. An entity or a place has no intake
                configuration at all, so `intake_withheld` is false there and
                nothing is rendered — an absent section, not a refused one. */}
            {detail.intake_withheld && (
                <section className="card">
                    <h2>{ar.md_intake_section}</h2>
                    <p className="desc">{ar.md_intake_no_permission}</p>
                    <p className="muted">{ar.md_intake_withheld_note}</p>
                </section>
            )}

            {level === 'classifications' && capabilities.can_view_history && (
                <section className="card">
                    <div className="accounts-pending__head">
                        <div>
                            <h2>{ar.md_history}</h2>
                            <p className="sub">{ar.md_history_note}</p>
                        </div>
                    </div>
                    {/* Deep links rather than embedded lists: each destination
                        already applies its own row-level scope, so nothing here
                        can widen what the viewer is allowed to see. */}
                    <div className="md-intake-actions">
                        <Link className="btn btn-sm btn-ghost" to={`/accounts?classification_id=${record.id}`}>
                            {ar.md_history_open_accounts}
                        </Link>
                        <Link className="btn btn-sm btn-ghost" to={`/admin/intake/operations?classification_id=${record.id}`}>
                            {ar.md_history_open_submissions}
                        </Link>
                        <Link className="btn btn-sm btn-ghost" to={`/admin/intake/activations?classification_id=${record.id}`}>
                            {ar.md_history_open_jobs}
                        </Link>
                        <Link className="btn btn-sm btn-ghost" to={`/admin/audit?module=accounts&search=${record.id}`}>
                            {ar.md_history_open_audit}
                        </Link>
                    </div>
                </section>
            )}

            {addingChild && childLevel !== null && (
                <MasterDataFormDrawer
                    title={childLevel === 'entities' ? ar.md_add_entity : ar.md_add_place}
                    busy={formBusy}
                    error={formError}
                    onClose={() => setAddingChild(false)}
                    onSubmit={addChild}
                />
            )}
        </AppShell>
    );
}

/**
 * Give this Place to another Entity — the Place page's half of the share
 * control below. Each option names the Entity's Classification, because a
 * global manager may link across companies and branch names repeat.
 */
function LinkEntityControl({
    entities,
    busy,
    onLink,
}: {
    entities: LinkableEntity[];
    busy: boolean;
    onLink: (entityId: number) => void;
}) {
    const [draft, setDraft] = useState<number | ''>('');

    return (
        <span className="row-inline">
            <Select
                aria-label={ar.md_entity_link}
                value={draft === '' ? '' : String(draft)}
                placeholder={ar.md_entity_link_ph}
                options={entities.map((entity) => ({
                    value: String(entity.id),
                    label: entity.classification_name === ''
                        ? entity.name
                        : `${entity.name} — ${entity.classification_name}`,
                }))}
                onChange={(next) => setDraft(next ? Number(next) : '')}
            />
            {draft !== '' && (
                <button
                    type="button"
                    className="btn btn-sm"
                    disabled={busy}
                    onClick={() => { onLink(Number(draft)); setDraft(''); }}
                >
                    {ar.md_entity_link}
                </button>
            )}
        </span>
    );
}

/**
 * Give this Entity a Place that already exists.
 *
 * A picker rather than a search: the candidates are the Places in this
 * Classification the Entity does not already use, which on any real branch is a
 * short list. Each option carries the Entity the Place was created under,
 * because a shared depot is recognised by whose it is, not by its name — two
 * branches often name their handover point the same thing.
 *
 * The confirm button appears only once something is chosen. A permanently
 * present one beside a dropdown is disabled almost all the time, and its
 * appearance is the clearer signal that there is now something to do.
 */
function SharePlaceControl({
    places,
    busy,
    onShare,
}: {
    places: ShareablePlace[];
    busy: boolean;
    onShare: (placeId: number) => void;
}) {
    const [draft, setDraft] = useState<number | ''>('');

    return (
        <span className="row-inline">
            <Select
                aria-label={ar.md_place_share}
                value={draft === '' ? '' : String(draft)}
                placeholder={ar.md_place_share_ph}
                options={places.map((place) => ({
                    value: String(place.id),
                    label: place.entity_name === ''
                        ? place.name
                        : `${place.name} — ${place.entity_name}`,
                }))}
                onChange={(next) => setDraft(next ? Number(next) : '')}
            />
            {draft !== '' && (
                <button
                    type="button"
                    className="btn btn-sm"
                    disabled={busy}
                    onClick={() => { onShare(Number(draft)); setDraft(''); }}
                >
                    {ar.md_place_share}
                </button>
            )}
        </span>
    );
}
