import { pendingServiceSchedule } from '../api/providerServiceSchedule';
import { FormEvent, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    accountExportUrl,
    deleteAccount,
    getAccountFilterOptions,
    listAccounts,
    listPendingHierarchy,
    resolvePendingHierarchy,
    updateNotes,
    updateServiceStatus,
    type AccountCapabilities,
    type AccountFilterOptions,
    type AccountFilters,
    type AccountsPage as AccountsPagePayload,
    type HierarchyLevel,
    type PendingHierarchyValue,
    type UnifiedAccount,
    type BulkResult,
    readBulkSelection,
} from '../api/accounts';
import {
    EMPTY_SELECTION,
    atLimit,
    clickRow,
    escapeAction,
    isSelected,
    markAvailability,
    offeredOperations,
    pageState,
    refreshFromPage,
    remove as removeFromSelection,
    removeUnavailable,
    selectedIds,
    selectionAfterBulk,
    togglePage,
    type BulkOperation,
    type SelectedAccount,
    type Selection,
    type SelectionResult,
} from '../api/accountSelection';
import { friendlyMessage } from '../api/client';
import { AccountBulkDialog, BULK_OPERATION_LABEL } from '../components/AccountBulkDialog';
import { AccountSelectionBar } from '../components/AccountSelectionBar';
import { AccountFormDrawer } from '../components/AccountFormDrawer';
import { SmartImportPanel } from '../components/SmartImportPanel';
import { AppShell } from '../components/AppShell';
import { EmptyState } from '../components/EmptyState';
import { Select as UiSelect } from '../components/Select';
import { HierarchyPicker, type HierarchySelection } from '../components/HierarchyPicker';
import { PendingHierarchyPanel } from '../components/PendingHierarchyPanel';
import { RowOperationsMenu, type RowOperation } from '../components/RowOperationsMenu';
import { ACCOUNT_COLUMNS } from '../components/accountColumns';
import { serviceStatusOptions } from '../api/serviceStatusContract';
import { statusCellStyle } from '../api/serviceStatusColors';
import { ar } from '../i18n/ar';

const EMPTY_FILTERS: AccountFilters = { per_page: 25 };

/**
 * Is anything actually narrowing the list?
 *
 * `per_page` is excluded on purpose — it is a display preference, not a
 * filter, and counting it would make every list look filtered and the
 * distinction below meaningless.
 */
function isFiltered(filters: AccountFilters): boolean {
    return Object.entries(filters).some(([key, value]) => {
        if (key === 'per_page' || key === 'page') return false;

        return Array.isArray(value) ? value.length > 0 : value !== undefined && value !== null && value !== '';
    });
}

const EMPTY_CAPABILITIES: AccountCapabilities = {
    can_create: false, can_update: false, can_update_location: false,
    can_update_availability: false, can_update_service_status: false,
    can_update_notes: false, can_delete: false,
    can_view_sensitive: false, can_view_all: false,
    can_manage_classifications: false, can_manage_entities: false,
    can_manage_distribution_places: false, can_manage_pending_mappings: false,
    can_import: false, can_export: false,
};

/**
 * Every authorised column is shown by default: the point of the Levant Link
 * parity work is that an employee sees the row they already know, in the order
 * they know it. The visibility control is for narrowing a wide table by choice,
 * not a way to avoid implementing columns.
 */

/**
 * The unified accounts workspace — one page over one table.
 *
 * Inventory and operational data live in the same row, so they live in the same
 * grid here too, grouped by column rather than split across tabs.
 */
export function StarlinkAccountsPage() {
    const [page, setPage] = useState<AccountsPagePayload | null>(null);
    const [options, setOptions] = useState<AccountFilterOptions | null>(null);
    const [draft, setDraft] = useState<AccountFilters>(EMPTY_FILTERS);
    const [active, setActive] = useState<AccountFilters>(EMPTY_FILTERS);
    const [hierarchyFilter, setHierarchyFilter] = useState<HierarchySelection>({
        classification_id: null, entity_id: null, distribution_place_id: null,
    });
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [editing, setEditing] = useState<UnifiedAccount | null>(null);
    const [viewing, setViewing] = useState<UnifiedAccount | null>(null);
    const [pendingPanelOpen, setPendingPanelOpen] = useState(false);
    const [creating, setCreating] = useState(false);
    const [hiddenColumns, setHiddenColumns] = useState<string[]>([]);
    const [columnsOpen, setColumnsOpen] = useState(false);
    const [notesFor, setNotesFor] = useState<UnifiedAccount | null>(null);
    const [notesDraft, setNotesDraft] = useState('');
    const [statusFor, setStatusFor] = useState<UnifiedAccount | null>(null);
    const [statusDraft, setStatusDraft] = useState('');
    const [pending, setPending] = useState<Record<HierarchyLevel, PendingHierarchyValue[]>>({
        classification: [], entity: [], distribution_place: [],
    });
    /*
     * Focus mode: the table on the whole screen, inside the app rather than
     * the browser's Fullscreen API — so it survives a dialog, keeps the
     * page's state, and Escape is ours to define. Toggling it changes layout
     * only: filters, sort, page, hidden columns and the selection all stay.
     */
    const [focus, setFocus] = useState(false);
    const [focusFiltersOpen, setFocusFiltersOpen] = useState(false);
    const [selection, setSelection] = useState<Selection>(EMPTY_SELECTION);
    // What the bar says about the last selection change it refused, or about accounts gone.
    const [selectionNotice, setSelectionNotice] = useState<string | null>(null);
    const [bulkOperation, setBulkOperation] = useState<BulkOperation | null>(null);

    const listSeq = useRef(0);

    const capabilities = options?.capabilities ?? EMPTY_CAPABILITIES;

    const load = useCallback(async (filters: AccountFilters, initial = false) => {
        const seq = ++listSeq.current;
        if (initial) setLoading(true); else setRefreshing(true);
        setError(null);
        try {
            const result = await listAccounts(filters);
            if (seq === listSeq.current) setPage(result);
        } catch (err) {
            if (seq === listSeq.current) setError(friendlyMessage(err, ar.generic_error));
        } finally {
            if (seq === listSeq.current) { setLoading(false); setRefreshing(false); }
        }
    }, []);

    const loadPending = useCallback(async (caps: AccountCapabilities) => {
        if (!caps.can_manage_pending_mappings) return;
        const [classification, entity, distribution_place] = await Promise.all([
            listPendingHierarchy('classification'),
            listPendingHierarchy('entity'),
            listPendingHierarchy('distribution_place'),
        ]);
        setPending({ classification, entity, distribution_place });
    }, []);

    useEffect(() => {
        void (async () => {
            try {
                const opts = await getAccountFilterOptions();
                setOptions(opts);
                void loadPending(opts.capabilities);
            } catch (err) {
                setError(friendlyMessage(err, ar.generic_error));
            }
            void load(EMPTY_FILTERS, true);
        })();
    }, [load, loadPending]);

    const applyFilters = (event: FormEvent) => {
        event.preventDefault();
        const next = clean({
            ...draft,
            classification_id: hierarchyFilter.classification_id ?? undefined,
            entity_id: hierarchyFilter.entity_id ?? undefined,
            distribution_place_id: hierarchyFilter.distribution_place_id ?? undefined,
            page: 1,
        });
        setActive(next);
        void load(next);
    };

    const resetFilters = () => {
        setDraft(EMPTY_FILTERS);
        setHierarchyFilter({ classification_id: null, entity_id: null, distribution_place_id: null });
        setActive(EMPTY_FILTERS);
        void load(EMPTY_FILTERS);
    };

    const gotoPage = (next: number) => {
        const filters = clean({ ...active, page: next });
        setActive(filters);
        void load(filters);
    };

    const refresh = () => void load(active);

    const replaceRow = (updated: UnifiedAccount) => {
        setPage((prev) => prev === null ? prev : {
            ...prev,
            items: prev.items.map((row) => row.id === updated.id ? updated : row),
        });
    };

    const runRowAction = async (action: () => Promise<UnifiedAccount>, successText: string) => {
        setNotice(null);
        setError(null);
        try {
            replaceRow(await action());
            setNotice(successText);
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        }
    };

    const removeAccount = async (account: UnifiedAccount) => {
        if (!window.confirm(ar.accounts_delete_confirm.replace(':number', account.account_number))) return;
        setNotice(null);
        setError(null);
        try {
            const outcome = await deleteAccount(account.id);
            setNotice(outcome === 'deleted' ? ar.accounts_deleted : ar.accounts_archived);
            refresh();
        } catch (err) {
            setError(friendlyMessage(err, ar.generic_error));
        }
    };

    const saveNotes = async () => {
        if (notesFor === null) return;
        await runRowAction(() => updateNotes(notesFor.id, notesDraft.trim() === '' ? null : notesDraft), ar.accounts_saved);
        setNotesFor(null);
    };

    const saveServiceStatus = async () => {
        if (statusFor === null) return;
        // Operational status only — inventory_service_status is owned by the
        // activation workflow and is never touched from here.
        await runRowAction(
            () => updateServiceStatus(statusFor.id, statusDraft.trim() === '' ? null : statusDraft),
            ar.accounts_saved,
        );
        setStatusFor(null);
    };

    const resolvePending = async (level: HierarchyLevel, hash: string, targetId: number) => {
        const updated = await resolvePendingHierarchy(level, hash, targetId);
        setNotice(ar.accounts_pending_resolved.replace(':count', String(updated)));
        await loadPending(capabilities);
        refresh();
    };

    const summary = useMemo(() => {
        if (page === null) return '—';
        return `${page.meta.total.toLocaleString('ar')} ${ar.accounts_records}`;
    }, [page]);

    // The server decides which columns exist and in what order; the client only
    // decides which of them this user has chosen to fold away.
    const serverColumns = options?.column_order ?? [];

    /**
     * Did the server offer this column to this viewer?
     *
     * The single question behind both the table and its filters, so the two
     * cannot disagree — which they did: a scoped role was given filters for
     * four columns it is not shown.
     */
    // The server's own list of filters this person may supply; it refuses any other.
    const mayFilter = (key: string): boolean => (options?.filters ?? []).includes(key);
    const mandatoryColumns = options?.mandatory_columns ?? ['account_number', 'operations'];
    // Historical API sorting still addresses legacy money, not this display projection.
    const sortableColumns = (options?.sortable_columns ?? []).filter((column) => column !== 'financial_value');

    const dataColumns = useMemo(
        () => serverColumns.filter((column) => column !== 'account_number' && !hiddenColumns.includes(column)),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [options?.column_order, hiddenColumns],
    );

    const hideableColumns = serverColumns.filter((column) => !mandatoryColumns.includes(column));

    function toggleColumn(column: string) {
        if (mandatoryColumns.includes(column)) return;
        setHiddenColumns((prev) => prev.includes(column)
            ? prev.filter((c) => c !== column)
            : [...prev, column]);
    }

    function sortBy(column: string) {
        if (!sortableColumns.includes(column)) return;
        const sameColumn = active.sort === column;
        const direction: 'asc' | 'desc' = sameColumn && active.direction !== 'desc' ? 'desc' : 'asc';
        const next: AccountFilters = { ...active, sort: column, direction, page: 1 };
        setActive(next);
        void load(next);
    }

    function sortIndicator(column: string): string {
        if (active.sort !== column) return '';
        return active.direction === 'desc' ? ' ↓' : ' ↑';
    }

    /**
     * The operations this actor may perform on this row.
     *
     * Built from the server's capability booleans plus the row's own state. An
     * action absent here is absent from the DOM — and is still re-authorised
     * server-side, because a hidden menu item is not an access control.
     */
    function operationsFor(account: UnifiedAccount): RowOperation[] {
        const operations: RowOperation[] = [
            { key: 'view', label: ar.accounts_op_view, onSelect: () => setViewing(account) },
            {
                key: 'copy-number',
                label: ar.accounts_op_copy_number,
                onSelect: () => { void navigator.clipboard?.writeText(account.account_number); },
            },
        ];

        if (capabilities.can_update) {
            operations.push({ key: 'edit', label: ar.accounts_op_edit, onSelect: () => setEditing(account) });
        }
        if (capabilities.can_update_location) {
            operations.push({ key: 'hierarchy', label: ar.accounts_op_hierarchy, onSelect: () => setEditing(account) });
        }
        /*
         * No availability toggle. `PATCH /availability` still exists and still
         * writes, but nothing reads the field: marking a جاهز للتفعيل device
         * «موقوف» never took it out of the activation pool. Offering the switch
         * from the row taught operators it did.
         */
        // The allocation-queue row action retired with the queue itself:
        // Activation V2 draws stock from `service_status = جاهز للتفعيل`, so
        // "add to the pool" is the ordinary status editor below.
        if (capabilities.can_update_service_status) {
            operations.push({
                key: 'service-status',
                label: ar.accounts_op_service_status,
                onSelect: () => { setStatusFor(account); setStatusDraft(account.service_status ?? ''); },
            });
        }
        if (capabilities.can_update_notes) {
            operations.push({
                key: 'notes',
                label: ar.accounts_op_notes,
                onSelect: () => { setNotesFor(account); setNotesDraft(account.notes ?? ''); },
            });
        }
        if (capabilities.can_manage_pending_mappings && account.has_unresolved_hierarchy) {
            operations.push({
                key: 'pending',
                label: ar.accounts_op_resolve_pending,
                onSelect: () => setPendingPanelOpen(true),
            });
        }
        if (capabilities.can_delete) {
            // One control, two outcomes: the server archives a row with
            // activation history and deletes one without. The label says so
            // rather than promising a deletion that may not happen.
            operations.push({
                key: 'delete',
                label: account.is_active ? ar.accounts_op_archive_or_delete : ar.accounts_op_delete,
                danger: true,
                onSelect: () => removeAccount(account),
            });
        }

        return operations;
    }

    // ---- selection and bulk edit --------------------------------------------

    // What the server offers this person; none means no checkbox at all.
    const bulkOperations = offeredOperations(options?.bulk_operations);
    const selectable = bulkOperations.length > 0;
    const maxBulkRows = options?.bulk_max_rows ?? 100;
    const pageRows = useMemo<SelectedAccount[]>(
        () => page?.items.map((row) => ({ id: row.id, account_number: row.account_number, account_name: row.account_name ?? null })) ?? [],
        [page],
    );
    const pageIds = useMemo(() => pageRows.map((row) => row.id), [pageRows]);
    const pageSelection = pageState(selection, pageIds);
    const full = atLimit(selection, maxBulkRows);
    const limitText = ar.accounts_selection_limit.replace(':max', maxBulkRows.toLocaleString('ar'));
    /** One change to the selection, and the bar says when the limit refused it. */
    const changeSelection = (result: SelectionResult): void => {
        setSelection(result.selection);
        setSelectionNotice(result.limited ? limitText : null);
    };
    /** One selection decision per click on a row's box or its label, with that click's own Shift. */
    const selectRow = (accountId: number, shift: boolean): void =>
        changeSelection(clickRow(selection, pageRows, accountId, shift, maxBulkRows));

    /*
     * A selection is kept across searches, filters, sorting and pages
     * (accountSelection.ts): the owner gathers accounts one search at a time.
     * It used to be cleared whenever the list changed and pruned to the page on
     * every refresh. A page now only brings its rows' current names.
     */
    // One counter for every piece of evidence about a chosen account — a page
    // load or an availability answer — so an answer that arrives late cannot
    // overrule something newer (markAvailability()).
    const evidenceClock = useRef(0);
    const nextMoment = (): number => {
        evidenceClock.current += 1;
        return evidenceClock.current;
    };
    useEffect(() => {
        const at = nextMoment();
        setSelection((current) => refreshFromPage(current, pageRows, at));
    }, [pageRows]);

    /**
     * Which chosen accounts the server would still take. A selection kept this
     * long can outlive a row (deleted, or moved out of scope); the preview then
     * refuses it whole without saying which, and this says which — marked,
     * never removed. Its own failure is said and changes nothing.
     */
    const checkAvailability = async (): Promise<number> => {
        const ids = selectedIds(selection);
        if (ids.length === 0) return 0;
        const at = nextMoment();
        try {
            const answer = await readBulkSelection(ids);
            setSelection((current) => markAvailability(current, answer, { asked: ids, at }));
            return answer.unavailable.length;
        } catch (err) {
            setSelectionNotice(friendlyMessage(err, ar.generic_error));
            return 0;
        }
    };

    const simpleModalOpen = viewing !== null || notesFor !== null || statusFor !== null;
    const drawerOpen = editing !== null || creating;

    /*
     * Escape: a dialog first, and only then focus mode. The account drawer is
     * left to itself — it may hold unsaved edits — and Escape does nothing
     * else while it is open. An Escape a list inside the dialog already used
     * (it marks the key handled) is not the dialog's: it closed the whole bulk
     * dialog, preview and all, when somebody meant only its dropdown.
     */
    useEffect(() => {
        const onKey = (event: KeyboardEvent): void => {
            if (event.key !== 'Escape' || drawerOpen || event.defaultPrevented) return;
            const action = escapeAction(bulkOperation !== null || simpleModalOpen, focus);
            if (action === 'close-dialog') {
                setBulkOperation(null);
                setViewing(null); setNotesFor(null); setStatusFor(null);
            } else if (action === 'exit-focus') {
                setFocus(false);
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [bulkOperation, simpleModalOpen, drawerOpen, focus]);

    const onBulkApplied = (result: BulkResult) => {
        setBulkOperation(null);
        setSelection((current) => selectionAfterBulk(current, true));
        setSelectionNotice(null);
        setError(null);
        setNotice((result.already_applied ?? 0) > 0
            ? ar.accounts_bulk_already_applied.replace(':count', (result.already_applied ?? 0).toLocaleString('ar'))
            : ar.accounts_bulk_done.replace(':count', result.changed.toLocaleString('ar'))
                + (result.unchanged > 0 ? ar.accounts_bulk_done_unchanged.replace(':count', result.unchanged.toLocaleString('ar')) : ''));
        refresh();
    };


    const noScope = !loading && page !== null && page.meta.total === 0
        && Object.keys(active).length <= 1 && !capabilities.can_view_all
        && !capabilities.can_create;

    // The column chooser, shown in the filter card — or under the focus
    // toolbar, where the filter card is folded away.
    const columnsPanel = columnsOpen && hideableColumns.length > 0 ? (
        <div className="accounts-filters__columns">
            <p className="sub">{ar.accounts_columns_hint}</p>
            <div className="chips">
                {hideableColumns.map((column) => (
                    <button
                        key={column}
                        type="button"
                        className={`chip${hiddenColumns.includes(column) ? '' : ' chip--active'}`}
                        aria-pressed={!hiddenColumns.includes(column)}
                        onClick={() => toggleColumn(column)}
                    >
                        {ACCOUNT_COLUMNS[column]?.label ?? column}
                    </button>
                ))}
            </div>
            {hiddenColumns.length > 0 && (
                <button type="button" className="link-btn" onClick={() => setHiddenColumns([])}>
                    {ar.accounts_columns_show_all}
                </button>
            )}
        </div>
    ) : null;

    return (
        <AppShell focus={focus}>
            <div className={`accounts-workspace${focus ? ' accounts-workspace--focus' : ''}`}>
            {focus ? (
                /*
                 * What a person working the table needs, and nothing else: the
                 * way back first — on a phone too — then the count, a search,
                 * the filters and the columns. Selection and bulk actions sit
                 * on the table itself, right under this.
                 */
                <div className="accounts-focusbar" role="toolbar" aria-label={ar.accounts_title}>
                    <button type="button" className="btn btn-sm" onClick={() => setFocus(false)} aria-keyshortcuts="Escape">
                        {ar.accounts_focus_exit}
                    </button>
                    <span className="badge badge-soft">{summary}</span>
                    <form className="accounts-focusbar__search" role="search" onSubmit={applyFilters} noValidate>
                        <input
                            type="search"
                            className="control"
                            aria-label={ar.accounts_search}
                            value={draft.search ?? ''}
                            onChange={(e) => setDraft({ ...draft, search: e.target.value })}
                            placeholder={ar.accounts_search_placeholder}
                        />
                        <button type="submit" className="btn btn-sm btn-secondary" disabled={refreshing}>{ar.accounts_focus_search}</button>
                    </form>
                    <button
                        type="button"
                        className={`btn btn-sm btn-ghost${focusFiltersOpen ? ' is-active' : ''}`}
                        aria-expanded={focusFiltersOpen}
                        onClick={() => setFocusFiltersOpen((open) => !open)}
                    >
                        {ar.accounts_focus_filters}{isFiltered(active) ? ' •' : ''}
                    </button>
                    {hideableColumns.length > 0 && (
                        <button type="button" className="btn btn-sm btn-ghost" aria-expanded={columnsOpen} onClick={() => setColumnsOpen((v) => !v)}>
                            {ar.accounts_columns}
                        </button>
                    )}
                </div>
            ) : (
                <>
                    <div className="page-header">
                        <div>
                            <h1>{ar.accounts_title}</h1>
                            <p className="sub">{ar.accounts_subtitle}</p>
                        </div>
                        <div className="page-header__actions">
                            <span className="badge badge-soft">{summary}</span>
                            <button type="button" className="btn btn-sm btn-secondary" onClick={() => setFocus(true)}>
                                {ar.accounts_focus_enter}
                            </button>
                            {capabilities.can_create && (
                                <button type="button" className="btn btn-sm" onClick={() => setCreating(true)}>
                                    {ar.accounts_create}
                                </button>
                            )}
                            {capabilities.can_export && <ExportButtons
                                filters={active}
                                total={page?.meta.total ?? 0}
                                limits={options?.export_limits ?? { csv: 0, xlsx: 0 }}
                            />}
                        </div>
                    </div>
                    <div className="gold-rule" />
                </>
            )}

            {focus && columnsPanel !== null && <section className="card accounts-focus-columns">{columnsPanel}</section>}

            {error && <div className="alert alert-error">{error}</div>}
            {notice && <div className="alert alert-success">{notice}</div>}


            {!focus && capabilities.can_manage_pending_mappings && mayFilter('has_unresolved_hierarchy') && (
                <PendingHierarchyPanel
                    key={pendingPanelOpen ? 'open' : 'default'}
                    pending={pending}
                    capabilities={capabilities}
                    onResolve={resolvePending}
                    onShowAccounts={() => {
                        const next = clean({ ...EMPTY_FILTERS, has_unresolved_hierarchy: true });
                        setDraft(next);
                        setActive(next);
                        void load(next);
                    }}
                />
            )}

            {/*
              * One import panel. There were three stacked here — the classic
              * importer, Smart Import, and the inventory importer — each with its
              * own file format, its own permission and its own idea of what an
              * import does. An operator with a file had to know which one to use,
              * and the page gave them no way to find out.
              */}
            {!focus && capabilities.can_import && (
                <SmartImportPanel capabilities={capabilities} onImported={() => { refresh(); void loadPending(capabilities); }} />
            )}

            {/* Folded away in focus mode until asked for; kept mounted, so nothing typed is lost. */}
            <section className="card accounts-filters" hidden={focus && !focusFiltersOpen}>
                <form onSubmit={applyFilters} noValidate>
                    <div className="accounts-filters__row">
                        {/* In focus mode the search lives in the toolbar; one field, not two. */}
                        {!focus && (
                            <div className="field accounts-filters__search">
                                <label htmlFor="accounts-search">{ar.accounts_search}</label>
                                <input
                                    id="accounts-search"
                                    type="search"
                                    value={draft.search ?? ''}
                                    onChange={(e) => setDraft({ ...draft, search: e.target.value })}
                                    placeholder={ar.accounts_search_placeholder}
                                />
                            </div>
                        )}

                        {/*
                          * Each filter is gated on the server's own list of the
                          * filters this person may supply (`options.filters`). A
                          * classification supervisor was once shown filters for
                          * allocation status, availability, service status and
                          * device type — columns their rows do not carry. Filtering
                          * by something you cannot see discloses it, so the server
                          * refuses such a filter by name; the page draws only what
                          * it accepts. Keyed on that list rather than on a role
                          * check, so it cannot drift from the server's decision.
                          */}
                        {/*
                          * No allocation-status filter: the column retired with
                          * the FIFO queue, and filtering a table by a value
                          * every current account shares is a control that
                          * cannot narrow anything. حالة الخدمة below is the
                          * filter that answers the same question now.
                          */}
                        {mayFilter('commercial_plan_id') && (
                            <div className="field">
                                <label htmlFor="accounts-plan">{ar.accounts_package}</label>
                                <select id="accounts-plan" value={draft.commercial_plan_id ?? ''}
                                    onChange={(e) => setDraft({ ...draft, commercial_plan_id: e.target.value ? Number(e.target.value) : undefined })}>
                                    <option value="">{ar.all}</option>
                                    {(options?.commercial_plans ?? []).map((plan) => (
                                        <option key={plan.id} value={plan.id}>{plan.name_ar}</option>
                                    ))}
                                </select>
                            </div>
                        )}
                        {mayFilter('service_status') && (
                            <Select
                                label={ar.accounts_service_status}
                                value={draft.service_status}
                                options={options?.service_statuses ?? []}
                                onChange={(v) => setDraft({ ...draft, service_status: v })}
                            />
                        )}
                        {mayFilter('device_type') && (
                            <Select
                                label={ar.accounts_device_type}
                                value={draft.device_type}
                                options={options?.device_types ?? []}
                                onChange={(v) => setDraft({ ...draft, device_type: v })}
                            />
                        )}
                        {mayFilter('financial_status') && (
                            <Select
                                label={ar.accounts_financial_status}
                                value={draft.financial_status}
                                options={options?.financial_statuses ?? []}
                                onChange={(v) => setDraft({ ...draft, financial_status: v })}
                            />
                        )}
                        {/*
                          * The server always accepted these three; the page never
                          * offered them. The export takes the same filter list as
                          * the table, so a narrowed table downloads the same rows.
                          */}
                        {mayFilter('ownership_type') && (
                            <Select
                                label={ar.accounts_ownership}
                                value={draft.ownership_type}
                                options={options?.ownership_types ?? []}
                                onChange={(v) => setDraft({ ...draft, ownership_type: v })}
                            />
                        )}
                        {mayFilter('payment_due_date') && (
                            <Select
                                label={ar.accounts_payment_due}
                                value={draft.payment_due_date}
                                options={options?.payment_due_dates ?? []}
                                onChange={(v) => setDraft({ ...draft, payment_due_date: v })}
                            />
                        )}
                        {mayFilter('payment_date') && (
                            <Select
                                label={ar.accounts_payment_date}
                                value={draft.payment_date}
                                options={options?.payment_dates ?? []}
                                onChange={(v) => setDraft({ ...draft, payment_date: v })}
                            />
                        )}
                    </div>

                    <HierarchyPicker
                        value={hierarchyFilter}
                        onChange={setHierarchyFilter}
                        capabilities={{ ...capabilities, can_manage_classifications: false, can_manage_entities: false, can_manage_distribution_places: false }}
                        variant="filter"
                    />

                    <div className="accounts-filters__row accounts-filters__row--toggles">
                        {mayFilter('has_unresolved_hierarchy') && (
                            <Toggle
                                label={ar.accounts_only_unresolved}
                                checked={draft.has_unresolved_hierarchy === true}
                                onChange={(v) => setDraft({ ...draft, has_unresolved_hierarchy: v ? true : undefined })}
                            />
                        )}
                        {mayFilter('is_active') && (
                            <Toggle
                                label={ar.accounts_only_inactive}
                                checked={draft.is_active === false}
                                onChange={(v) => setDraft({ ...draft, is_active: v ? false : undefined })}
                            />
                        )}
                        {mayFilter('has_notes') && (
                            <Toggle
                                label={ar.accounts_only_with_notes}
                                checked={draft.has_notes === true}
                                onChange={(v) => setDraft({ ...draft, has_notes: v ? true : undefined })}
                            />
                        )}

                        <div className="accounts-filters__spacer" />

                        <button type="submit" className="btn btn-sm" disabled={refreshing}>{ar.accounts_apply_filters}</button>
                        <button type="button" className="btn btn-sm btn-secondary" onClick={resetFilters}>{ar.accounts_reset_filters}</button>
                        {!focus && hideableColumns.length > 0 && (
                            <button type="button" className="btn btn-sm btn-ghost" aria-expanded={columnsOpen} onClick={() => setColumnsOpen((v) => !v)}>
                                {ar.accounts_columns}
                            </button>
                        )}
                    </div>

                    {!focus && columnsPanel}
                </form>
            </section>

            {loading && <section className="card accounts-state">{ar.loading}</section>}

            {!loading && noScope && (
                <section className="card accounts-state">
                    {/* The third kind of empty, and the only one the person
                        looking at it cannot fix themselves — so it names who
                        can. */}
                    <EmptyState
                        icon="shield"
                        title={ar.accounts_no_scope_title}
                        body={ar.accounts_no_scope_body}
                    />
                </section>
            )}

            {/* Right above the results, never inside them: a search that finds
                none of the chosen accounts, or nothing at all, still shows them. */}
            {selectable && selection.accounts.length > 0 && (
                <AccountSelectionBar
                    selection={selection}
                    pageIds={pageIds}
                    max={maxBulkRows}
                    operations={bulkOperations}
                    operationLabel={BULK_OPERATION_LABEL}
                    notice={selectionNotice}
                    onOperation={(operation) => { setSelectionNotice(null); setBulkOperation(operation); }}
                    onRemove={(id) => { setSelection((current) => removeFromSelection(current, id)); setSelectionNotice(null); }}
                    onRemoveUnavailable={() => { setSelection(removeUnavailable); setSelectionNotice(null); }}
                    onClear={() => { setSelection(EMPTY_SELECTION); setSelectionNotice(null); }}
                    onReview={() => void checkAvailability()}
                />
            )}

            {/*
              * Two different empty states, because they call for opposite
              * reactions. "No accounts" means import some; "no matches" means
              * the filters are too narrow and the data is fine. Showing the
              * first while a filter is active is simply untrue — there are
              * accounts, just none the operator asked for — and it sends them
              * to the importer to solve a problem the reset button solves.
              */}
            {!loading && !noScope && page !== null && page.items.length === 0 && (
                <section className="card accounts-state">
                    {isFiltered(active) ? (
                        <EmptyState
                            icon="filter"
                            title={ar.accounts_no_results_title}
                            body={ar.accounts_no_results_body}
                            action={(
                                <button type="button" className="btn btn-secondary" onClick={resetFilters}>
                                    {ar.accounts_reset_filters}
                                </button>
                            )}
                        />
                    ) : (
                        <EmptyState
                            icon="database"
                            title={ar.accounts_empty_title}
                            body={ar.accounts_empty_body}
                        />
                    )}
                </section>
            )}

            {!loading && page !== null && page.items.length > 0 && (
                <section className="card accounts-table-card">
                    <div className={`admin-table-wrap admin-table-wrap--scroll${refreshing ? ' is-refreshing' : ''}`}>
                        <table className="admin-table accounts-table">
                            <thead>
                                <tr>
                                    {/* Identity first and sticky, as in Levant Link. */}
                                    <th
                                        className="accounts-table__sticky accounts-col--identity"
                                        aria-sort={active.sort === 'account_number' ? (active.direction === 'desc' ? 'descending' : 'ascending') : undefined}
                                    >
                                        <span className="accounts-table__identity-head">
                                            {selectable && (
                                                // The box stays small; the label around it is what a
                                                // pointer aims at. Beside the sort button, never around it.
                                                <label className="accounts-select-target">
                                                    <input
                                                        type="checkbox"
                                                        className="accounts-select"
                                                        aria-label={ar.accounts_select_page}
                                                        title={ar.accounts_selection_hint}
                                                        checked={pageSelection === 'all'}
                                                        ref={(el) => { if (el) el.indeterminate = pageSelection === 'some'; }}
                                                        onChange={() => changeSelection(togglePage(selection, pageRows, maxBulkRows))}
                                                    />
                                                </label>
                                            )}
                                            <SortableHeader
                                                label={ar.accounts_account_number}
                                                column="account_number"
                                                sortable={sortableColumns.includes('account_number')}
                                                indicator={sortIndicator('account_number')}
                                                onSort={sortBy}
                                            />
                                        </span>
                                    </th>
                                    {dataColumns.map((column) => {
                                        const definition = ACCOUNT_COLUMNS[column];
                                        if (definition === undefined) return null;
                                        return (
                                            <th
                                                key={column}
                                                className={definition.className}
                                                aria-sort={active.sort === column ? (active.direction === 'desc' ? 'descending' : 'ascending') : undefined}
                                            >
                                                <SortableHeader
                                                    label={definition.label}
                                                    column={column}
                                                    sortable={sortableColumns.includes(column)}
                                                    indicator={sortIndicator(column)}
                                                    onSort={sortBy}
                                                />
                                            </th>
                                        );
                                    })}
                                    <th className="accounts-table__sticky-end accounts-col--ops">{ar.accounts_actions}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {page.items.map((account) => {
                                    const selected = isSelected(selection, account.id);
                                    const serviceEnd = pendingServiceSchedule(account.service_end_schedule);
                                    return (
                                        <tr
                                            key={account.id}
                                            className={[account.is_active ? '' : 'is-archived', selected ? 'is-selected' : ''].filter(Boolean).join(' ') || undefined}
                                            aria-selected={selectable ? selected : undefined}
                                        >
                                            <td
                                                className="accounts-table__sticky accounts-col--identity"
                                                // Two colour systems share this cell on purpose. The operator's
                                                // row_color stays the side bar + tint it always was (stored colours
                                                // only — nobody sets one by hand since 2026-11-14); the owner's
                                                // status fill paints the background from canonical service_status.
                                                // They are different concepts and neither reads the other.
                                                style={{
                                                    ...(account.row_color ? { '--row-color': account.row_color } as React.CSSProperties : undefined),
                                                    ...statusCellStyle(account.service_status, 'accountCell'),
                                                }}
                                                data-colored={account.row_color ? 'true' : undefined}
                                            >
                                                <span className="accounts-table__number">
                                                    {selectable && (
                                                        // The box stays small; the label is the target. A click on
                                                        // the label's own padding is decided here, from the click
                                                        // the person made: the browser forwards it to the box
                                                        // WITHOUT Shift, so preventDefault() stops that forwarded
                                                        // click and the box's onClick decides only a click on the
                                                        // box itself — one decision per click, with its real Shift.
                                                        <label
                                                            className="accounts-select-target"
                                                            onClick={(event) => {
                                                                if (event.target !== event.currentTarget) return;
                                                                event.preventDefault();
                                                                selectRow(account.id, event.shiftKey);
                                                            }}
                                                        >
                                                            <input
                                                                type="checkbox"
                                                                className="accounts-select"
                                                                aria-label={ar.accounts_select_row.replace(':number', account.account_number)}
                                                                checked={selected}
                                                                // At the limit an unchosen row cannot be added; said in the bar.
                                                                disabled={!selected && full}
                                                                title={!selected && full ? limitText : undefined}
                                                                // onClick, not onChange: only the click carries Shift.
                                                                onChange={() => undefined}
                                                                onClick={(event) => selectRow(account.id, event.shiftKey)}
                                                            />
                                                        </label>
                                                    )}
                                                    <bdi className="accounts-mono">{account.account_number}</bdi>
                                                </span>
                                                {serviceEnd && (
                                                    <div className="badge badge-warn" style={{ whiteSpace: 'normal', display: 'block', marginTop: '0.35rem' }}>
                                                        {serviceEnd.state === 'due_unverified' ? ar.accounts_service_end_due : ar.accounts_service_end_scheduled}
                                                        <br />
                                                        {serviceEnd.date ? <bdi dir="ltr">{serviceEnd.date}</bdi> : ar.accounts_service_end_date_unknown}
                                                    </div>
                                                )}
                                                {!account.is_active && <span className="badge badge-soft">{ar.accounts_archived_badge}</span>}
                                            </td>
                                            {dataColumns.map((column) => {
                                                const definition = ACCOUNT_COLUMNS[column];
                                                if (definition === undefined) return null;
                                                return <td key={column} className={definition.className} style={definition.cellStyle?.(account)}>{definition.cell(account)}</td>;
                                            })}
                                            <td className="accounts-table__sticky-end accounts-col--ops">
                                                <RowOperationsMenu
                                                    label={account.account_number}
                                                    operations={operationsFor(account)}
                                                    busy={refreshing}
                                                />
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>

                    {page.meta.last_page > 1 && (
                        <div className="accounts-pagination">
                            <button type="button" className="link-btn" disabled={page.meta.page <= 1 || refreshing} onClick={() => gotoPage(page.meta.page - 1)}>
                                {ar.previous}
                            </button>
                            <span className="muted">
                                {ar.page} {page.meta.page.toLocaleString('ar')} / {page.meta.last_page.toLocaleString('ar')}
                            </span>
                            <button type="button" className="link-btn" disabled={page.meta.page >= page.meta.last_page || refreshing} onClick={() => gotoPage(page.meta.page + 1)}>
                                {ar.next}
                            </button>
                        </div>
                    )}
                </section>
            )}

            </div>

            {viewing !== null && (
                <div className="modal-overlay" role="dialog" aria-modal="true" aria-label={ar.accounts_detail_title}>
                    <div className="modal modal--wide">
                        <h3>{ar.accounts_detail_title} — <bdi className="accounts-mono">{viewing.account_number}</bdi></h3>
                        <div className="detail-grid">
                            {/* Driven by the same server column order and the same
                                cell renderers as the table, so a field cannot show
                                one way in the grid and another way here. */}
                            {serverColumns.filter((column) => column !== 'account_number').map((column) => {
                                const definition = ACCOUNT_COLUMNS[column];
                                if (definition === undefined) return null;
                                return (
                                    <div key={column}>
                                        <span className="muted">{definition.label}</span>
                                        <div>{definition.cell(viewing)}</div>
                                    </div>
                                );
                            })}
                        </div>
                        <div className="row">
                            <button type="button" className="btn btn-secondary" onClick={() => setViewing(null)}>{ar.accounts_close}</button>
                            {capabilities.can_update && (
                                <button
                                    type="button"
                                    className="btn"
                                    onClick={() => { const account = viewing; setViewing(null); setEditing(account); }}
                                >{ar.accounts_op_edit}</button>
                            )}
                        </div>
                    </div>
                </div>
            )}

            {(creating || editing !== null) && options !== null && (
                <AccountFormDrawer
                    account={editing}
                    capabilities={capabilities}
                    financialStatusSuggestions={options?.financial_statuses ?? []}
                    onClose={() => { setCreating(false); setEditing(null); }}
                    onSaved={() => {
                        setCreating(false);
                        setEditing(null);
                        setNotice(ar.accounts_saved);
                        refresh();
                    }}
                    onPlanChanged={refresh}
                />
            )}

            {notesFor !== null && (
                <div className="modal-overlay" role="dialog" aria-modal="true" aria-label={ar.accounts_notes}>
                    <div className="modal">
                        <h3>{ar.accounts_notes} — {notesFor.account_number}</h3>
                        <div className="field">
                            <label htmlFor="account-notes">{ar.accounts_notes}</label>
                            <textarea id="account-notes" rows={5} value={notesDraft} onChange={(e) => setNotesDraft(e.target.value)} />
                        </div>
                        <div className="row">
                            <button type="button" className="btn btn-secondary" onClick={() => setNotesFor(null)}>{ar.cancel}</button>
                            <button type="button" className="btn" onClick={() => void saveNotes()}>{ar.save}</button>
                        </div>
                    </div>
                </div>
            )}

            {statusFor !== null && (
                <div className="modal-overlay" role="dialog" aria-modal="true" aria-label={ar.accounts_service_status}>
                    <div className="modal">
                        <h3>{ar.accounts_service_status} — {statusFor.account_number}</h3>
                        <div className="field">
                            <label htmlFor="account-service-status">{ar.accounts_service_status}</label>
                            {/* The approved seven, plus this row's own value
                                when it predates them — the same closed list the
                                account form uses. The old datalist was fed by
                                the table's distinct values, which is right for a
                                filter and wrong for an editor: it offered
                                exactly the legacy strings the server refuses. */}
                            <UiSelect
                                id="account-service-status"
                                value={statusDraft}
                                options={serviceStatusOptions(statusFor.service_status)}
                                placeholder="—"
                                onChange={(next) => setStatusDraft(next ?? '')}
                            />
                        </div>
                        <div className="row">
                            <button type="button" className="btn btn-secondary" onClick={() => setStatusFor(null)}>{ar.cancel}</button>
                            <button type="button" className="btn" onClick={() => void saveServiceStatus()}>{ar.save}</button>
                        </div>
                    </div>
                </div>
            )}

            {bulkOperation !== null && (
                <AccountBulkDialog
                    operation={bulkOperation}
                    ids={selectedIds(selection)}
                    unavailable={selection.accounts.filter((account) => selection.unavailable.includes(account.id))}
                    onCheckAvailability={checkAvailability}
                    onRemoveUnavailable={() => setSelection(removeUnavailable)}
                    capabilities={capabilities}
                    ownershipTypes={options?.ownership_types ?? []}
                    accountTypes={options?.types ?? []}
                    financialStatuses={options?.financial_statuses ?? []}
                    planOptions={options?.bulk_plan_options ?? []}
                    onClose={() => setBulkOperation(null)}
                    onApplied={onBulkApplied}
                />
            )}
        </AppShell>
    );
}

/**
 * The page's filter dropdown.
 *
 * Kept as a local wrapper because a filter's empty value is `undefined`, not
 * the empty string — the difference between "no filter" and "filter on blank",
 * which the query builder treats differently. `Select` speaks strings, so the
 * translation belongs here rather than in every call.
 */
function Select({ label, value, options, onChange }: {
    label: string;
    value: string | undefined;
    options: string[];
    onChange: (value: string | undefined) => void;
}) {
    return (
        <UiSelect
            label={label}
            value={value ?? ''}
            options={options}
            placeholder={ar.accounts_all}
            onChange={(next) => onChange(next === '' ? undefined : next)}
        />
    );
}

function Toggle({ label, checked, onChange }: { label: string; checked: boolean; onChange: (v: boolean) => void }) {
    return (
        <label className="accounts-toggle">
            <input type="checkbox" checked={checked} onChange={(e) => onChange(e.target.checked)} />
            <span>{label}</span>
        </label>
    );
}




/**
 * A column header that sorts when the server says that column is sortable.
 *
 * Rendered as a button only in that case: a header that looks clickable and does
 * nothing is worse than a plain one.
 */
function SortableHeader({
    label,
    column,
    sortable,
    indicator,
    onSort,
}: {
    label: string;
    column: string;
    sortable: boolean;
    indicator: string;
    onSort: (column: string) => void;
}) {
    if (!sortable) return <>{label}</>;

    return (
        <button type="button" className="accounts-sort" onClick={() => onSort(column)}>
            {label}<span aria-hidden="true">{indicator}</span>
        </button>
    );
}

function clean(input: AccountFilters): AccountFilters {
    return Object.fromEntries(
        Object.entries(input).filter(([, value]) => value !== '' && value !== undefined && value !== null),
    ) as AccountFilters;
}

/**
 * Export controls that refuse before the download rather than after it.
 *
 * The two formats have different ceilings — both stream a row at a time, and an
 * XLSX row costs more to write than a CSV one — so a single button hiding that
 * difference produces the worst outcome available: a download that begins, runs
 * for several seconds, and fails.
 *
 * Both limits come from the server. Hard-coding them here would drift the moment
 * either is retuned, and the symptom would be exactly the failure this component
 * exists to prevent.
 *
 * A blocked format is rendered as disabled with the reason attached rather than
 * hidden. A missing button reads as a bug; a disabled one that says "XLSX is
 * limited to 7,500 rows, use CSV" tells the operator what to do next.
 */
function ExportButtons({ filters, total, limits }: {
    filters: AccountFilters;
    total: number;
    limits: { csv: number; xlsx: number };
}) {
    // Zero means the server did not state a limit; treat that as permitted rather
    // than blocking the UI on a missing field.
    const allowed = (limit: number) => limit <= 0 || total <= limit;

    const reason = (limit: number, format: string) =>
        ar.accounts_export_too_many
            .replace(':total', total.toLocaleString('ar'))
            .replace(':format', format)
            .replace(':limit', limit.toLocaleString('ar'));

    return (
        <>
            {allowed(limits.csv) ? (
                <a
                    className="btn btn-sm btn-secondary"
                    href={accountExportUrl(filters, 'csv')}
                    title={ar.accounts_export_limit_hint
                        .replace(':csv', String(limits.csv))
                        .replace(':xlsx', String(limits.xlsx))}
                >
                    {ar.accounts_export_csv}
                </a>
            ) : (
                <span className="btn btn-sm btn-secondary is-disabled" title={reason(limits.csv, 'CSV')}>
                    {ar.accounts_export_csv}
                </span>
            )}

            {allowed(limits.xlsx) ? (
                <a
                    className="btn btn-sm btn-secondary"
                    href={accountExportUrl(filters, 'xlsx')}
                    title={ar.accounts_export_limit_hint
                        .replace(':csv', String(limits.csv))
                        .replace(':xlsx', String(limits.xlsx))}
                >
                    {ar.accounts_export_xlsx}
                </a>
            ) : (
                <span
                    className="btn btn-sm btn-secondary is-disabled"
                    title={ar.accounts_export_xlsx_too_many.replace(':limit', limits.xlsx.toLocaleString('ar'))}
                >
                    {ar.accounts_export_xlsx}
                </span>
            )}
        </>
    );
}
