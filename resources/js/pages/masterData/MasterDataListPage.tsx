import { FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import { Link, Navigate } from 'react-router-dom';
import {
    createMasterDataRecord,
    listMasterData,
    setMasterDataStatus,
    summarizeAssignedEntities,
    updateMasterDataRecord,
    type MasterDataCapabilities,
    type MasterDataFilters,
    type MasterDataLevel,
    type MasterDataListPage as ListPayload,
    type MasterDataRecord,
} from '../../api/masterData';
import {
    listClassificationOptions,
    listEntityOptions,
    type HierarchyOption,
} from '../../api/accounts';
import { friendlyMessage } from '../../api/client';
import { AppShell } from '../../components/AppShell';
import {
    ActiveBadge,
    LEVEL_PATH,
    MasterDataFormDrawer,
    PublicCodeCell,
    levelLabel,
    type MasterDataFormValues,
} from '../../components/masterData/MasterDataShared';
import { Select } from '../../components/Select';
import { ar } from '../../i18n/ar';

const EMPTY_CAPS: MasterDataCapabilities = {
    can_create_classification: false, can_update_classification: false, can_deactivate_classification: false,
    can_create_entity: false, can_update_entity: false, can_deactivate_entity: false,
    can_create_distribution_place: false, can_update_distribution_place: false, can_deactivate_distribution_place: false,
    can_manage_user_grants: false, can_manage_place_assignments: false,
    can_manage_group: false, can_manage_senders: false,
    can_manage_supervisors: false, can_manage_operators: false,
    can_view_history: false,
};

/**
 * One list page serving all three hierarchy levels.
 *
 * The levels differ only in their parent filters and their columns, so they are
 * configuration here rather than three files that drift apart.
 */
/**
 * The three levels, in the order they nest.
 *
 * `/hierarchy` is the classifications list rather than a fourth path, so the
 * sidebar entry lands on the top of the tree — which is where somebody looking
 * for "where do accounts hang from" expects to arrive.
 */
const LEVEL_LINKS: Array<{ to: string; level: MasterDataLevel }> = [
    { to: '/hierarchy', level: 'classifications' },
    { to: '/hierarchy/entities', level: 'entities' },
    { to: '/hierarchy/distribution-places', level: 'distribution-places' },
];

function AssignedEntitiesPreview({ record }: { record: MasterDataRecord }) {
    const summary = summarizeAssignedEntities(record.assigned_entities ?? [], record.entities_count);
    if (summary.total === 0) {
        return <span className="muted">{ar.md_no_linked_entities}</span>;
    }

    return (
        <span title={`${ar.md_linked_entities}: ${summary.total.toLocaleString('ar')}`}>
            {summary.names.join('، ')}
            {summary.remaining > 0 && ` +${summary.remaining.toLocaleString('ar')}`}
        </span>
    );
}

export function MasterDataListPage({ level }: { level: MasterDataLevel }) {
    const [page, setPage] = useState<ListPayload | null>(null);
    const [draft, setDraft] = useState<MasterDataFilters>({});
    const [active, setActive] = useState<MasterDataFilters>({});
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    /** The code the server issued to the place just created, if this level has one. */
    const [createdCode, setCreatedCode] = useState<string | null>(null);
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<MasterDataRecord | null>(null);
    const [formBusy, setFormBusy] = useState(false);
    const [formError, setFormError] = useState<string | null>(null);

    const [classifications, setClassifications] = useState<HierarchyOption[]>([]);
    const [entities, setEntities] = useState<HierarchyOption[]>([]);
    const [formClassification, setFormClassification] = useState<number | ''>('');
    const [formEntity, setFormEntity] = useState<number | ''>('');

    const seq = useRef(0);
    const capabilities = page?.capabilities ?? EMPTY_CAPS;

    /**
     * Whether the classifications level is worth offering to this viewer.
     *
     * A classification supervisor is scoped to one classification — they *are*
     * a classification, as the owner put it — so the tab showed them a list of
     * exactly one row that they cannot act on. That is not a view, it is a
     * restatement of who they are.
     *
     * Keyed on the ability to administer classifications rather than on the
     * role name, so it stays right when a role is added. In practice: an
     * administrator sees three levels, a supervisor sees the two it works in.
     */
    const showsClassifications = capabilities.can_create_classification
        || capabilities.can_update_classification
        || capabilities.can_deactivate_classification;

    /*
     * Whether this viewer belongs on this level at all.
     *
     * Computed here and ACTED ON in the render below, never as an early return.
     * The first version returned `<Navigate>` from this position and React threw
     * error #300 — "rendered fewer hooks than expected" — because three hooks
     * are declared after this point and a return skips them. It turned a
     * cosmetic tab fix into a white page, which is worse than the problem it
     * was solving.
     */
    const redirectAway = page !== null && level === 'classifications' && ! showsClassifications;

    const load = useCallback(async (filters: MasterDataFilters) => {
        const current = ++seq.current;
        setLoading(true);
        setError(null);
        try {
            const result = await listMasterData(level, filters);
            if (current === seq.current) setPage(result);
        } catch (err) {
            if (current === seq.current) setError(friendlyMessage(err, ar.generic_error));
        } finally {
            if (current === seq.current) setLoading(false);
        }
    }, [level]);

    useEffect(() => {
        setDraft({});
        setActive({});
        void load({});
        if (level !== 'classifications') {
            /*
             * A failure here is said out loud rather than swallowed.
             *
             * This used to `.catch(() => setClassifications([]))`, which turned
             * a 403 or a dropped request into an empty parent dropdown — the
             * same thing the viewer sees when there genuinely are no
             * classifications. One of those is the administrator's problem to
             * fix and the other is not, and the interface owes them the
             * difference.
             */
            void listClassificationOptions()
                .then(setClassifications)
                .catch((err) => {
                    setClassifications([]);
                    setError(friendlyMessage(err, ar.generic_error));
                });
        }
    }, [level, load]);

    // Parent options for the create form and the place filter cascade.
    useEffect(() => {
        if (formClassification === '') {
            setEntities([]);
            return;
        }
        void listEntityOptions(Number(formClassification)).then(setEntities).catch(() => setEntities([]));
    }, [formClassification]);

    const applyFilters = (event: FormEvent) => {
        event.preventDefault();
        setActive(draft);
        void load(draft);
    };

    const reset = () => {
        setDraft({});
        setActive({});
        void load({});
    };

    const gotoPage = (next: number) => {
        const filters = { ...active, page: next };
        setActive(filters);
        void load(filters);
    };

    const canCreate = level === 'classifications'
        ? capabilities.can_create_classification
        : level === 'entities' ? capabilities.can_create_entity : capabilities.can_create_distribution_place;
    const canUpdate = level === 'classifications'
        ? capabilities.can_update_classification
        : level === 'entities' ? capabilities.can_update_entity : capabilities.can_update_distribution_place;
    const canDeactivate = level === 'classifications'
        ? capabilities.can_deactivate_classification
        : level === 'entities' ? capabilities.can_deactivate_entity : capabilities.can_deactivate_distribution_place;

    const submitForm = async (values: MasterDataFormValues) => {
        setFormBusy(true);
        setFormError(null);
        try {
            if (editing !== null) {
                await updateMasterDataRecord(level, editing.id, values);
                setNotice(ar.md_saved);
                // An edit cannot have produced a code — nothing here can.
                setCreatedCode(null);
            } else {
                const payload = {
                    ...values,
                    ...(level === 'entities' ? { classification_id: Number(formClassification) } : {}),
                    ...(level === 'distribution-places'
                        ? { classification_id: Number(formClassification), entity_id: Number(formEntity) }
                        : {}),
                };
                const created = await createMasterDataRecord(level, payload);
                // A place is issued its code at creation, so the operator who
                // just created it can read and copy it without hunting for the
                // row they made. Any other level just gets the plain notice.
                setNotice(ar.md_created);
                setCreatedCode(created.public_code ?? null);
            }
            setCreating(false);
            setEditing(null);
            setFormClassification('');
            setFormEntity('');
            void load(active);
        } catch (err) {
            const code = (err as { response?: { data?: { code?: string } } }).response?.data?.code;
            setFormError(code ? ((ar[`err_${code}` as keyof typeof ar] as string | undefined) ?? friendlyMessage(err, ar.generic_error)) : friendlyMessage(err, ar.generic_error));
        } finally {
            setFormBusy(false);
        }
    };

    const toggleStatus = async (record: MasterDataRecord) => {
        const next = !record.is_active;
        if (!next && !window.confirm(ar.md_deactivate_confirm.replace(':name', record.name))) return;
        setError(null);
        try {
            await setMasterDataStatus(level, record.id, next);
            setNotice(next ? ar.md_activated : ar.md_deactivated);
            setCreatedCode(null);
            void load(active);
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        }
    };

    if (redirectAway) {
        return <Navigate to="/hierarchy/entities" replace />;
    }

    return (
        <AppShell>
            <div className="page-header">
                <div>
                    <h1>{levelLabel(level)}</h1>
                    {/*
                      * How you reach the other two levels. There was no way at
                      * all before this: `/hierarchy` rendered one level and the
                      * others existed only if you typed the URL — so the page
                      * looked like it was about entities and the hierarchy
                      * looked like it had one level.
                      */}
                    <nav className="md-levels" aria-label={ar.md_levels_aria}>
                        {LEVEL_LINKS.filter(({ level: target }) => target !== 'classifications' || showsClassifications).map(({ to, level: target }) => (
                            <Link
                                key={target}
                                to={to}
                                className={`md-levels__tab${target === level ? ' is-active' : ''}`}
                                aria-current={target === level ? 'page' : undefined}
                            >
                                {levelLabel(target)}
                            </Link>
                        ))}
                    </nav>
                    <p className="sub">{levelIntro(level)}</p>
                </div>
                <div className="page-header__actions">
                    {page && <span className="badge badge-soft">{page.meta.total.toLocaleString('ar')}</span>}
                    {canCreate && (
                        <button type="button" className="btn btn-sm" onClick={() => { setCreating(true); setFormError(null); }}>
                            {ar.md_create}
                        </button>
                    )}
                </div>
            </div>
            <div className="gold-rule" />

            {error && <div className="alert alert-error">{error}</div>}
            {notice && (
                <div className="alert alert-success">
                    {createdCode === null ? notice : (
                        <>
                            {ar.md_public_code_created} <PublicCodeCell code={createdCode} />
                        </>
                    )}
                </div>
            )}

            <section className="card accounts-filters">
                <form onSubmit={applyFilters}>
                    <div className="accounts-filters__row">
                        <div className="field accounts-filters__search">
                            <label htmlFor="md-search">{ar.accounts_search}</label>
                            <input
                                id="md-search"
                                type="search"
                                value={draft.search ?? ''}
                                onChange={(e) => setDraft({ ...draft, search: e.target.value })}
                            />
                            {level !== 'classifications' && (
                                <p className="muted">{ar.md_public_code_search_hint}</p>
                            )}
                        </div>

                        {level !== 'classifications' && (
                            <div className="field">
                                <label htmlFor="md-filter-classification">{ar.accounts_classification}</label>
                                <Select
                                    id="md-filter-classification"
                                    value={draft.classification_id === undefined ? '' : String(draft.classification_id)}
                                    placeholder={ar.accounts_all}
                                    options={classifications.map((option) => ({
                                        value: String(option.id), label: option.name,
                                    }))}
                                    onChange={(next) => setDraft({
                                        ...draft,
                                        classification_id: next === '' ? undefined : Number(next),
                                        entity_id: undefined,
                                    })}
                                />
                            </div>
                        )}

                        <div className="field">
                            <label htmlFor="md-filter-active">{ar.md_status}</label>
                            <Select
                                id="md-filter-active"
                                value={draft.is_active === undefined ? '' : draft.is_active ? '1' : '0'}
                                placeholder={ar.accounts_all}
                                options={[
                                    { value: '1', label: ar.md_active },
                                    { value: '0', label: ar.md_inactive },
                                ]}
                                onChange={(next) => setDraft({
                                    ...draft,
                                    is_active: next === '' ? undefined : next === '1',
                                })}
                            />
                        </div>

                        <button type="submit" className="btn btn-sm">{ar.accounts_apply_filters}</button>
                        <button type="button" className="btn btn-sm btn-secondary" onClick={reset}>{ar.accounts_reset_filters}</button>
                    </div>
                </form>
            </section>

            {loading && <section className="card accounts-state">{ar.loading}</section>}

            {!loading && page !== null && page.items.length === 0 && (
                <section className="card accounts-state">
                    <h2>{ar.md_empty_title}</h2>
                    <p className="desc">{ar.md_empty_body}</p>
                </section>
            )}

            {!loading && page !== null && page.items.length > 0 && (
                <section className="card">
                    <div className="admin-table-wrap admin-table-wrap--scroll">
                        <table className="admin-table">
                            <thead>
                                <tr>
                                    <th>{ar.md_name}</th>
                                    {level !== 'classifications' && <th>{ar.md_public_code}</th>}
                                    {level === 'entities' && <th>{ar.accounts_classification}</th>}
                                    {level === 'distribution-places' && <th>{ar.md_linked_entities}</th>}
                                    <th>{ar.md_status}</th>
                                    {level === 'classifications' && <th>{ar.md_entities_count}</th>}
                                    {level !== 'distribution-places' && <th>{ar.md_places_count}</th>}
                                    <th>{ar.md_users_count}</th>
                                    <th>{ar.md_accounts_count}</th>
                                    <th>{ar.md_created}</th>
                                    <th>{ar.accounts_actions}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {page.items.map((record) => (
                                    <tr key={record.id} className={record.is_active ? undefined : 'is-archived'}>
                                        <td>
                                            <Link to={`${LEVEL_PATH[level]}/${record.id}`}><strong>{record.name}</strong></Link>
                                            {record.short_name && <div className="muted">{record.short_name}</div>}
                                        </td>
                                        {level !== 'classifications' && (
                                            <td><PublicCodeCell code={record.public_code} /></td>
                                        )}
                                        {level === 'entities' && <td>{record.classification_name ?? '—'}</td>}
                                        {level === 'distribution-places' && <td><AssignedEntitiesPreview record={record} /></td>}
                                        <td><ActiveBadge isActive={record.is_active} /></td>
                                        {level === 'classifications' && <td>{(record.entities_count ?? 0).toLocaleString('ar')}</td>}
                                        {level !== 'distribution-places' && <td>{(record.distribution_places_count ?? 0).toLocaleString('ar')}</td>}
                                        <td>{record.users_count.toLocaleString('ar')}</td>
                                        <td>{record.accounts_count.toLocaleString('ar')}</td>
                                        <td>{record.created_at ? new Date(record.created_at).toLocaleDateString('ar') : '—'}</td>
                                        <td>
                                            <div className="row-actions">
                                                <Link className="btn btn-sm btn-ghost" to={`${LEVEL_PATH[level]}/${record.id}`}>
                                                    {ar.md_open}
                                                </Link>
                                                {canUpdate && (
                                                    <button
                                                        type="button"
                                                        className="btn btn-sm btn-ghost"
                                                        onClick={() => { setEditing(record); setFormError(null); }}
                                                    >
                                                        {ar.edit}
                                                    </button>
                                                )}
                                                {canDeactivate && (
                                                    <button
                                                        type="button"
                                                        className={record.is_active ? 'btn btn-sm btn-danger-outline' : 'btn btn-sm btn-ghost'}
                                                        onClick={() => void toggleStatus(record)}
                                                    >
                                                        {record.is_active ? ar.md_deactivate : ar.md_activate}
                                                    </button>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {page.meta.last_page > 1 && (
                        <div className="accounts-pagination">
                            <button type="button" className="link-btn" disabled={page.meta.page <= 1} onClick={() => gotoPage(page.meta.page - 1)}>
                                {ar.previous}
                            </button>
                            <span className="muted">{ar.page} {page.meta.page.toLocaleString('ar')} / {page.meta.last_page.toLocaleString('ar')}</span>
                            <button type="button" className="link-btn" disabled={page.meta.page >= page.meta.last_page} onClick={() => gotoPage(page.meta.page + 1)}>
                                {ar.next}
                            </button>
                        </div>
                    )}
                </section>
            )}

            {(creating || editing !== null) && (
                <MasterDataFormDrawer
                    title={editing !== null ? `${ar.edit} — ${editing.name}` : `${ar.md_create} — ${levelLabel(level)}`}
                    initial={editing !== null
                        ? {
                            name: editing.name,
                            short_name: editing.short_name,
                            code: editing.code,
                            telegram_show_entity_names: editing.telegram_show_entity_names ?? false,
                            new_activation_book_number_enabled: editing.new_activation_book_number_enabled ?? false,
                        }
                        : undefined}
                    // Classifications own the setting; the other two levels have
                    // no such column and the server ignores the key for them.
                    withTelegramEntityNames={level === 'classifications'}
                    withBookNumberSetting={level === 'classifications' && editing !== null}
                    busy={formBusy}
                    error={formError}
                    onClose={() => { setCreating(false); setEditing(null); }}
                    onSubmit={submitForm}
                    parentFields={editing === null && level !== 'classifications' ? (
                        <>
                            <div className="field">
                                <label htmlFor="md-form-classification">{ar.accounts_classification}</label>
                                <Select
                                    id="md-form-classification"
                                    value={formClassification === '' ? '' : String(formClassification)}
                                    placeholder={ar.accounts_pick_classification}
                                    options={classifications.map((option) => ({
                                        value: String(option.id), label: option.name,
                                    }))}
                                    onChange={(next) => {
                                        setFormClassification(next === '' ? '' : Number(next));
                                        setFormEntity('');
                                    }}
                                />
                            </div>
                            {level === 'distribution-places' && (
                                <div className="field">
                                    <label htmlFor="md-form-entity">{ar.accounts_entity}</label>
                                    <Select
                                        id="md-form-entity"
                                        value={formEntity === '' ? '' : String(formEntity)}
                                        disabled={formClassification === ''}
                                        placeholder={formClassification === '' ? ar.accounts_pick_classification_first : ar.accounts_pick_entity}
                                        options={entities.map((option) => ({
                                            value: String(option.id), label: option.name,
                                        }))}
                                        onChange={(next) => setFormEntity(next === '' ? '' : Number(next))}
                                    />
                                </div>
                            )}
                        </>
                    ) : undefined}
                />
            )}
        </AppShell>
    );
}

function levelIntro(level: MasterDataLevel): string {
    if (level === 'classifications') return ar.md_classifications_intro;
    if (level === 'entities') return ar.md_entities_intro;
    return ar.md_places_intro;
}
