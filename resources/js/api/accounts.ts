import type { ProviderServiceSchedule } from './providerServiceSchedule';
import { api } from './client';
import { filterParams } from './accountFilterParams';
import type { CommercialPlanChangePreview, CommercialPlanOption } from './planChangeWarnings';

/* -------------------------------------------------------------------------
 * Unified account
 * ---------------------------------------------------------------------- */

/**
 * One row of the unified starlink_accounts table.
 *
 * The sensitive block (financial_status, financial_value_amount,
 * billing_account, ameen_code) is absent
 * — not null — when the viewer lacks the permission, so `in` checks and
 * `capabilities.can_view_sensitive` are the only correct ways to branch.
 */
export type UnifiedAccount = {
    id: number;

    account_number: string;
    account_name: string | null;
    type: string | null;
    device_type: string | null;
    serial_number: string | null;
    kit_number: string | null;
    ut_number: string | null;
    acc_number: string | null;

    classification_id: number | null;
    classification_name: string | null;
    classification_is_active: boolean | null;
    entity_id: number | null;
    entity_name: string | null;
    entity_is_active: boolean | null;
    distribution_place_id: number | null;
    distribution_place_name: string | null;
    distribution_place_is_active: boolean | null;

    pending_classification_name: string | null;
    pending_classification_hash: string | null;
    pending_entity_name: string | null;
    pending_entity_hash: string | null;
    pending_distribution_place_name: string | null;
    pending_distribution_place_hash: string | null;
    has_unresolved_hierarchy: boolean;

    intake_party_id: number | null;
    intake_party_name: string | null;
    allocation_status: string;
    allocation_order: number | null;
    inventory_service_status: string | null;
    reserved_at: string | null;
    activated_at: string | null;
    /**
     * The raw stored plan — `100gb`, `unlimited`, or null for an account
     * activated before the workflow recorded one.
     *
     * The API ships the raw value and the table renders it, so a client
     * exporting or filtering sees a stable key rather than Arabic. Never
     * inferred from financial status, billing or a price.
     */
    package: string | null;
    package_label?: string | null;
    commercial_plan?: { id: number; key: string; name_ar: string } | null;
    active_activation: { job_id: number; reference: string | null; status: string } | null;

    availability_status: string | null;
    service_status: string | null;
    service_end_schedule?: ProviderServiceSchedule | null;
    ownership_type: string | null;
    is_active: boolean;
    origin: string | null;

    notes: string | null;
    has_notes: boolean;
    row_color: string | null;

    payment_due_date: string | null;
    payment_date: string | null;

    created_at: string | null;
    updated_at: string | null;

    financial_status?: string | null;
    /**
     * The price — one plain number, rendered as one cell.
     *
     * Sent as a number rather than a formatted string so the client can sort it,
     * and so no locale decision is baked into the API. Absent for a viewer
     * without sensitive-view, like the line above.
     *
     * It was a PAIR until the 2026-09-18 currency drop — amount plus
     * `financial_value_currency`, which had to travel together. There is no
     * currency on the account price any more and nothing defaults one.
     */
    financial_value_amount?: string | null;
    /** Frozen linked selling price, sensitive and read-only; never an edit/import value. */
    plan_sell_price?: { amount: string; currency: string } | null;
    billing_account?: string | null;
    /**
     * رمز الأمين — the account's code in Finance's external accounting
     * program. A free-form identifier, always a string: `00012345` is not
     * `12345`, and a code past fifteen digits does not survive a Number.
     */
    ameen_code?: string | null;
};

export type AccountCapabilities = {
    can_create: boolean;
    can_update: boolean;
    can_update_location: boolean;
    can_update_availability: boolean;
    can_update_service_status: boolean;
    can_update_notes: boolean;
    can_delete: boolean;
    can_view_sensitive: boolean;
    can_view_all: boolean;
    can_manage_classifications: boolean;
    can_manage_entities: boolean;
    can_manage_distribution_places: boolean;
    can_manage_pending_mappings: boolean;
    can_import: boolean;
    can_export: boolean;
    /** May change an account's plan from the edit form (the server asks again on every write). */
    can_change_commercial_plan?: boolean;
};

export type AccountFilters = {
    commercial_plan_id?: number;
    search?: string;
    classification_id?: number;
    entity_id?: number;
    distribution_place_id?: number;
    allocation_status?: string;
    availability_status?: string;
    device_type?: string;
    service_status?: string;
    financial_status?: string;
    type?: string;
    intake_party_id?: number;
    origin?: string;
    is_active?: boolean;
    has_unresolved_hierarchy?: boolean;
    has_notes?: boolean;
    has_row_color?: boolean;
    ownership_type?: string;
    /** `Y-m-d`, one of `payment_due_dates`. */
    payment_due_date?: string;
    /** The billing day as stored (`'18'`), one of `payment_dates`. */
    payment_date?: string;
    sort?: string;
    direction?: 'asc' | 'desc';
    page?: number;
    per_page?: number;
};

export type PaginationMeta = {
    page: number;
    per_page: number;
    total: number;
    last_page: number;
};

export type AccountsPage = {
    items: UnifiedAccount[];
    meta: PaginationMeta;
};

export type AccountFilterOptions = {
    commercial_plans?: { id: number; name_ar: string }[];
    /** The plans a bulk plan change may set, at their current USD price — only for somebody offered it. */
    bulk_plan_options?: CommercialPlanOption[];
    capabilities: AccountCapabilities;
    /**
     * What each export format can deliver, measured server-side.
     *
     * Sent rather than hard-coded because these are operational ceilings that get
     * retuned — a copy in the frontend would drift the moment either changes, and
     * the symptom would be a download that starts and then fails.
     */
    export_limits: { csv: number; xlsx: number };
    visible_columns: string[];
    /**
     * The table's column sequence, decided by the server. Position 1 is the
     * account number and position 2 is رمز الأمين; positions 3-18 reproduce the
     * Levant Link operational table in its own order, and HELPER-only columns
     * follow. Sensitive columns are absent for viewers without the permission,
     * so they cannot be rendered at all.
     */
    column_order: string[];
    /** Columns the visibility control must never let the user hide. */
    mandatory_columns: string[];
    /** Sort keys this viewer may request. */
    sortable_columns: string[];
    service_statuses: string[];
    types: string[];
    origins: string[];
    ownership_types: string[];
    payment_due_dates: string[];
    payment_dates: string[];
    device_types: string[];
    allocation_statuses: string[];
    availability_statuses: string[];
    financial_statuses: string[];
    /**
     * The bulk edits this person may start (`accountSelection.BULK_OPERATIONS`
     * order). Empty: the table draws no row selection at all. A hint for the
     * page; every preview and apply is decided again on the server.
     */
    bulk_operations: string[];
    /** How many rows one bulk edit may name. */
    bulk_max_rows: number;
    /**
     * The filter keys this person may supply. Any other is refused by the
     * server (`validation_error`), so a control outside this list is not drawn.
     */
    filters: string[];
};

export type AccountWritePayload = {
    account_number?: string;
    device_type?: string;
    account_name?: string | null;
    type?: string | null;
    serial_number?: string | null;
    kit_number?: string | null;
    ut_number?: string | null;
    acc_number?: string | null;
    /*
     * Present together or absent together, and `null` is a value: three nulls
     * is how an edit says "detach this account". Absent says nothing at all and
     * leaves whatever the row carries — which is what keeps a historically
     * incomplete hierarchy from blocking an unrelated edit.
     */
    classification_id?: number | null;
    entity_id?: number | null;
    distribution_place_id?: number | null;
    service_status?: string | null;
    ownership_type?: string | null;
    payment_due_date?: string | null;
    payment_date?: string | null;
    financial_status?: string | null;
    billing_account?: string | null;
    ameen_code?: string | null;
};

const BASE = '/api/accounts/starlink-accounts';

export async function listAccounts(filters: AccountFilters = {}): Promise<AccountsPage> {
    const { data } = await api.get(BASE, { params: filterParams(filters) });
    return data;
}

export async function getAccountFilterOptions(): Promise<AccountFilterOptions> {
    const { data } = await api.get(`${BASE}/filters`);
    return data;
}

export async function getAccount(id: number): Promise<UnifiedAccount> {
    const { data } = await api.get(`${BASE}/${id}`);
    return data.account;
}

export async function createAccount(payload: AccountWritePayload): Promise<UnifiedAccount> {
    const { data } = await api.post(BASE, payload);
    return data.account;
}

export async function updateAccount(id: number, payload: AccountWritePayload): Promise<UnifiedAccount> {
    const { data } = await api.patch(`${BASE}/${id}`, payload);
    return data.account;
}

export type { CommercialPlanChangePreview, CommercialPlanOption } from './planChangeWarnings';

export async function listCommercialPlanOptions(accountId: number): Promise<CommercialPlanOption[]> {
    const { data } = await api.get(`${BASE}/${accountId}/commercial-plan/options`);
    return data.options;
}

export async function previewCommercialPlanChange(accountId: number, planId: number): Promise<CommercialPlanChangePreview> {
    const { data } = await api.get(`${BASE}/${accountId}/commercial-plan/preview`, { params: { commercial_plan_id: planId } });
    return data.preview;
}

/**
 * Apply the change the warning described: the target and the price it showed,
 * and the plan fields it was drawn from, so a plan or price that moved since is
 * refused instead of overwritten. When the change takes effect is the
 * server's to decide — it is never sent.
 */
export async function changeCommercialPlan(preview: CommercialPlanChangePreview): Promise<void> {
    await api.put(`${BASE}/${preview.account.id}/commercial-plan`, {
        commercial_plan_id: preview.target.plan_id,
        commercial_plan_price_id: preview.target.price_id,
        expected_commercial_plan_id: preview.expected.commercial_plan_id,
        expected_commercial_plan_price_id: preview.expected.commercial_plan_price_id,
        expected_commercial_price_quote_id: preview.expected.commercial_price_quote_id,
    });
}

/**
 * Join or leave the allocation queue.
 *
 * The boolean is the whole payload. `allocation_status` and `allocation_order`
 * are the server's to decide — the order is a position in a shared sequence,
 * and a client that could name it could collide with another client.
 */

export async function updateAvailability(id: number, availability_status: string): Promise<UnifiedAccount> {
    const { data } = await api.patch(`${BASE}/${id}/availability`, { availability_status });
    return data.account;
}

export async function updateServiceStatus(id: number, service_status: string | null): Promise<UnifiedAccount> {
    const { data } = await api.patch(`${BASE}/${id}/service-status`, { service_status });
    return data.account;
}

export async function updateNotes(id: number, notes: string | null): Promise<UnifiedAccount> {
    const { data } = await api.patch(`${BASE}/${id}/notes`, { notes });
    return data.account;
}

export async function deleteAccount(id: number): Promise<'deleted' | 'archived'> {
    const { data } = await api.delete(`${BASE}/${id}`);
    return data.outcome;
}

/* -------------------------------------------------------------------------
 * Master data
 * ---------------------------------------------------------------------- */

// --- bulk edit -----------------------------------------------------------------

/** `distribution_place_id: null` files the rows at the Entity as a whole; the key is always sent. */
export type BulkLocation = { classification_id: number; entity_id: number; distribution_place_id: number | null };

/** Notes: a line appended under what is there, a replacement, or a clear (which carries no text). */
export type BulkNotes = { mode: 'append' | 'replace'; text: string } | { mode: 'clear' };

/** One change to the selected rows. */
export type BulkEditRequest =
    | { operation: 'service_status'; value: string }
    | { operation: 'location'; value: BulkLocation }
    | { operation: 'ownership_type'; value: string | null }
    | { operation: 'account_type'; value: string | null }
    | { operation: 'financial_status'; value: string | null }
    | { operation: 'notes'; value: BulkNotes }
    | { operation: 'due_date'; value: string }
    | { operation: 'billing_account'; value: string }
    | { operation: 'plan'; value: number };

export type BulkNamed = { id: number; name: string } | null;

/** One group of what the selected rows hold now. `other` folds the long tail into one count. */
export type BulkBeforeGroup = {
    count: number;
    value?: string | null;
    classification?: string | null;
    entity?: string | null;
    distribution_place?: string | null;
    /** Notes are counted as written or empty, never quoted. */
    notes?: 'written' | 'empty';
    /** A due date's group also names the billing day it sits on. */
    payment_day?: string | null;
    other?: boolean;
};

/** A due date set in bulk: what follows from it (AccountBulkEffects::dueDate()). */
export type BulkDueDateEffect = {
    date: string;
    payment_day: number;
    /** What the daily refresh makes it: the billing day in the current month. */
    this_month: string | null;
    moves_at_refresh: boolean;
    short_months: boolean;
    billing_day_changes: number;
    /**
     * Counted from the billing account, a sensitive column: present only for
     * a person holding the sensitive-field key, omitted for anybody else.
     */
    billing_review?: { other_day_mailbox: number; no_mailbox: number };
    timezone: string;
};

/** A billing account set in bulk: the mailbox, and its count when this person may see it. */
export type BulkBillingAccountEffect = {
    mailbox: string;
    mailbox_day: number;
    joining: number;
    capacity: number;
    other_day: number;
    count_visible: boolean;
    current?: number;
    resulting?: number;
    over_capacity?: boolean;
};

export type BulkPlanOutcome = 'matches_target' | 'differs_from_target' | 'reading_unmatched' | 'no_reading' | 'provider_change_pending';

/** A plan set in bulk: the target, and what Starlink last read for each row it changes. */
export type BulkPlanEffect = {
    target: CommercialPlanOption;
    sync_mode: string | null;
    outcomes: Record<BulkPlanOutcome, number>;
    rows: { account_id: number; account_number: string; current_plan: string | null; outcome: BulkPlanOutcome; read_plan_name: string | null; observed_at: string | null }[];
    billing: { ledger_visible: boolean; business_month?: string | null; issued_payments?: number; unissued_payments?: number };
};

export type BulkBlockedRow = { account_id: number; account_number: string; code: string };

/** What applying would do now — counts, never the rows. Not an authorization. */
export type BulkPreview = {
    operation: string;
    selected: number;
    changes: number;
    unchanged: number;
    target: Record<string, unknown>;
    /** The selected rows' current values, grouped, most frequent first; at most eight entries. */
    before: BulkBeforeGroup[];
    blocked: BulkBlockedRow[];
    can_apply: boolean;
    /**
     * A financial status only: how many changed rows become «مجاني» and how
     * many stop being it — the one value the invoice reads.
     */
    billing?: { becomes_free: number; stops_free: number };
    due_date?: BulkDueDateEffect;
    billing_account?: BulkBillingAccountEffect;
    plan?: BulkPlanEffect;
    /**
     * A notes append or a plan: what each row was when this preview read it,
     * and the operation's identity, signed by the server. Apply sends it back,
     * so a retry after a lost answer writes nothing twice.
     */
    preview_token?: string;
};

export type BulkResult = {
    operation: string;
    selected: number;
    changed: number;
    unchanged: number;
    /** A retried append whose first answer was lost: every row already carried it, and nothing was written. */
    already_applied?: number;
};

/** Which chosen accounts a bulk edit would take now, named; the rest (deleted or out of scope) by id only. */
export type BulkSelectionAnswer = {
    accounts: { id: number; account_number: string; account_name: string | null }[];
    unavailable: number[];
};

/**
 * A selection kept across searches and pages, read back: reads only. The
 * preview refuses a selection holding a gone account without saying which;
 * this says which, so the employee removes it by hand.
 */
export async function readBulkSelection(ids: number[]): Promise<BulkSelectionAnswer> {
    const { data } = await api.post(`${BASE}/bulk/selection`, { ids });
    return data;
}

export async function previewAccountBulkEdit(ids: number[], change: BulkEditRequest): Promise<BulkPreview> {
    const { data } = await api.post(`${BASE}/bulk/preview`, { ids, ...change });
    return data;
}

/**
 * All of it or none of it. A refusal is `bulk_rows_refused` with `rows`, or the
 * one-row edit's own code. An append carries its preview's token, and only
 * then; the server refuses one sent anywhere else.
 */
export async function applyAccountBulkEdit(ids: number[], change: BulkEditRequest, previewToken?: string): Promise<BulkResult> {
    const { data } = await api.post(`${BASE}/bulk/apply`, { ids, ...change, ...(previewToken === undefined ? {} : { preview_token: previewToken }) });
    return data;
}

export type HierarchyOption = {
    id: number;
    name: string;
    /**
     * Entity options only: this reader holds a Place of the Entity, not the
     * Entity itself, so an account here must name one of their Places. The
     * server refuses the empty Place for them (`distribution_place_required`);
     * this lets the form say so first.
     */
    requires_place?: boolean;
};

export type HierarchyLevel = 'classification' | 'entity' | 'distribution_place';

const MASTER = '/api/accounts/master-data';

export async function listClassificationOptions(search = ''): Promise<HierarchyOption[]> {
    const { data } = await api.get(`${MASTER}/classifications/options`, { params: { search } });
    return data.options;
}

export async function listEntityOptions(classificationId: number, search = ''): Promise<HierarchyOption[]> {
    const { data } = await api.get(`${MASTER}/entities/options`, {
        params: { classification_id: classificationId, search },
    });
    return data.options;
}

export async function listDistributionPlaceOptions(entityId: number, search = ''): Promise<HierarchyOption[]> {
    const { data } = await api.get(`${MASTER}/distribution-places/options`, {
        params: { entity_id: entityId, search },
    });
    return data.options;
}

export async function createClassification(name: string): Promise<HierarchyOption> {
    const { data } = await api.post(`${MASTER}/classifications`, { name });
    return data.option;
}

export async function createEntity(classificationId: number, name: string): Promise<HierarchyOption> {
    const { data } = await api.post(`${MASTER}/entities`, { classification_id: classificationId, name });
    return data.option;
}

export async function createDistributionPlace(entityId: number, name: string): Promise<HierarchyOption> {
    const { data } = await api.post(`${MASTER}/distribution-places`, { entity_id: entityId, name });
    return data.option;
}

/* -------------------------------------------------------------------------
 * Unified account import / export
 * ---------------------------------------------------------------------- */

// Replace All was a third mode. It has been removed — see
// AccountImportBatch::MODE_REPLACE_ALL. Narrowing the union means a component
// offering it no longer compiles.
export type ImportMode = 'insert_only' | 'upsert';

export type ImportSummary = {
    total: number;
    valid: number;
    invalid: number;
    duplicate: number;
    with_unresolved_hierarchy: number;
    insert: number;
    update: number;
    skip_existing: number;
    skip_locked: number;
    archive: number;
    delete: number;
    protected_notes: number;
    protected_colors: number;
};

export type ImportBatch = {
    reference: string;
    mode: ImportMode;
    filename: string;
    status: string;
    summary: ImportSummary;
    result?: Record<string, number> | null;
    failure_code?: string | null;
    expires_at: string | null;
    completed_at?: string | null;
    rollback_available?: boolean;
    rollback_expires_at?: string | null;
    rolled_back_at?: string | null;
    created_at?: string | null;
};

export type ImportRowError = { row: number; code: string; account_number: string | null };

export type ImportUnresolved = Record<
    'classification' | 'entity' | 'distribution_place',
    Array<{ hash: string; name: string; count: number }>
>;

export type ImportPlan = {
    locked_examples: string[];
    archive_examples: Array<{ account_number: string; reason: string }>;
    delete_examples: string[];
};

export type ImportPreview = {
    batch: ImportBatch;
    errors: ImportRowError[];
    unresolved: ImportUnresolved;
    plan: ImportPlan;
};

export async function previewAccountImport(file: File, mode: ImportMode): Promise<ImportPreview> {
    const body = new FormData();
    body.append('file', file);
    body.append('mode', mode);
    const { data } = await api.post('/api/accounts/imports/preview', body);
    return data;
}

export async function confirmAccountImport(reference: string): Promise<Record<string, number>> {
    const { data } = await api.post(`/api/accounts/imports/${reference}/confirm`);
    return data.result;
}

export async function rollbackAccountImport(reference: string): Promise<Record<string, number>> {
    const { data } = await api.post(`/api/accounts/imports/${reference}/rollback`);
    return data.result;
}

export async function listAccountImports(): Promise<ImportBatch[]> {
    const { data } = await api.get('/api/accounts/imports');
    return data.items;
}

/** Triggers a browser download for the current filter set. */
export function accountExportUrl(filters: AccountFilters, format: 'xlsx' | 'csv'): string {
    const params = new URLSearchParams({ format });
    Object.entries(filterParams(filters)).forEach(([key, value]) => {
        if (key === 'page' || key === 'per_page' || key === 'sort' || key === 'direction') return;
        params.set(key, String(value));
    });
    return `/api/accounts/starlink-accounts-export?${params.toString()}`;
}

export type PendingClassification = {
    key: string;
    name: string;
    account_count: number;
};

export async function listPendingClassifications(page = 1): Promise<{
    items: PendingClassification[];
    meta: PaginationMeta;
}> {
    const { data } = await api.get('/api/platform/admin/accounts/pending-classifications', {
        params: { page, per_page: 50 },
    });
    return data;
}

export async function mapPendingClassification(pendingKey: string, intakePartyId: number): Promise<Record<string, number>> {
    const { data } = await api.post('/api/platform/admin/accounts/pending-classifications/map', {
        pending_key: pendingKey,
        intake_party_id: intakePartyId,
    });
    return data.result;
}

export type PendingHierarchyValue = {
    hash: string;
    name: string;
    account_count: number;
};

export async function listPendingHierarchy(level: HierarchyLevel): Promise<PendingHierarchyValue[]> {
    const { data } = await api.get(`${MASTER}/pending`, { params: { level } });
    return data.items;
}

export async function resolvePendingHierarchy(
    level: HierarchyLevel,
    hash: string,
    targetId: number,
): Promise<number> {
    const { data } = await api.post(`${MASTER}/pending/resolve`, {
        level,
        hash,
        target_id: targetId,
    });
    return data.accounts_updated;
}
