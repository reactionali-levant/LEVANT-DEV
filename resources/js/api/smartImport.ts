import { api } from './client';
import type { ImportMode } from './accounts';

/**
 * Smart Hierarchy Import.
 *
 * Two things about these types are load-bearing rather than incidental.
 *
 * There is no row array on the batch. Row-level results are fetched a page at a
 * time from `/rows`, because a 10,000-row file must not become a 10,000-element
 * response or a 10,000-element component state. The batch carries counts, the
 * deduplicated hierarchy plan and bounded samples — nothing that grows with the
 * file.
 *
 * `SmartImportCapabilities` is read-only, computed by the server from the actor's
 * own permissions. The UI uses it to decide which controls to render. It is *not*
 * a boundary: the same scope is re-resolved server-side when an apply runs, so a
 * capability the client invents, or one it kept from an earlier session, buys
 * nothing. Nothing here is ever sent back.
 */
export type SmartImportCapabilities = {
    can_apply: boolean;
    can_create_classifications: boolean;
    can_create_entities: boolean;
    can_create_distribution_places: boolean;
    can_write_notes: boolean;
    can_write_sensitive: boolean;
    can_use_destructive_mode: boolean;
    requires_fresh_2fa: boolean;
};

/** A planned hierarchy creation. Names only, with the parent it hangs from. */
export type SmartImportPlannedClassification = { name: string };
export type SmartImportPlannedEntity = {
    name: string;
    classification_id: number | null;
    classification_name: string | null;
};
/**
 * A planned Place, with how many branches it will serve.
 *
 * `entity_count` rather than a branch list, because a depot shared by fifty
 * branches is one Place and fifty links — and printing it fifty times made
 * the plan look like fifty duplicate records about to be created.
 */
export type SmartImportPlannedPlace = {
    name: string;
    classification_id: number | null;
    classification_name: string | null;
    entity_count: number;
};

export type SmartImportPlan = {
    classifications: SmartImportPlannedClassification[];
    entities: SmartImportPlannedEntity[];
    distribution_places: SmartImportPlannedPlace[];
    /** Entity↔Place links to add, including those to Places that exist. */
    assignments: number;
};

export type SmartImportSummary = {
    /** Every non-empty row the file had, including blocked and merged ones. */
    rows: number;
    valid: number;
    unchanged: number;
    blocked: number;
    /** Rows carrying at least one warning. A warning never stops an apply. */
    warnings: number;
    hierarchy_creations: number;
    create: number;
    update: number;
    /** Exact repeats of a row already planned, dropped rather than refused. */
    deduplicated: number;
    /** Distinct account numbers the file names. */
    unique_accounts: number;
    /** Accounts the file describes twice with different values. */
    conflicting_accounts: number;
    hierarchy_plan: SmartImportPlan;
    /**
     * Blocked rows counted per reason, and warned rows counted per reason.
     *
     * Grouped rather than listed. A real file produced a thousand
     * near-identical sentences that an operator had to scroll past to find
     * the four that mattered; the per-row detail is still there, a page at a
     * time, behind the row list's own filter.
     */
    blocked_by: Record<string, number>;
    warned_by: Record<string, number>;
    /** Columns the apply will not write, counted per reason. */
    withheld?: Record<string, number>;
    /**
     * Why rows will not reach the allocation queue, counted per reason.
     *
     * Absent when every row that wanted the queue got there — a key that is
     * always present is one an operator learns to skip. The commonest entry by
     * far is `allocation_not_requested_by_file`: an estate file with no
     * inventory-status column imports perfectly and allocates nothing, and
     * before this there was no sentence anywhere that said so.
     */
    allocation_blocked?: Record<string, number>;
};

export type SmartImportBatch = {
    reference: string;
    mode: ImportMode;
    filename: string;
    status: string;
    summary: SmartImportSummary;
    result?: SmartImportResult | null;
    failure_code?: string | null;
    completed_chunks: number;
    expires_at: string | null;
    completed_at?: string | null;
    created_at?: string | null;
};

export type SmartImportResult = {
    hierarchy: {
        classifications: number;
        entities: number;
        distribution_places: number;
        assignments: number;
    };
    accounts: {
        inserted: number;
        updated: number;
        skipped: number;
        /** Refused at write time — scope, conflict, or a malformed row. */
        blocked: number;
        /**
         * Threw mid-write and rolled back to its own savepoint. Distinct from
         * `blocked`: a blocked row was never attempted, a failed one was and left
         * nothing behind. Collapsing them would hide an error behind a policy
         * decision.
         */
        failed: number;
    };
    status: string;
};

export type SmartImportView = {
    batch: SmartImportBatch;
    capabilities: SmartImportCapabilities;
};

export type SmartImportRow = {
    row: number;
    account_number?: string;
    status: 'ready' | 'needs_hierarchy' | 'blocked' | 'duplicate_merged' | 'detail_truncated';
    action?: 'create' | 'update' | 'unchanged';
    reason?: string;
    warnings?: string[];
    proposes?: string[];
};

export type SmartImportRowPage = {
    rows: SmartImportRow[];
    total: number;
    page: number;
    last_page: number;
};

export async function previewSmartImport(file: File, mode: ImportMode): Promise<SmartImportView> {
    const body = new FormData();
    body.append('file', file);
    body.append('mode', mode);
    const { data } = await api.post('/api/accounts/smart-imports/preview', body);
    return data;
}

export async function showSmartImport(reference: string): Promise<SmartImportView> {
    const { data } = await api.get(`/api/accounts/smart-imports/${reference}`);
    return data;
}

/**
 * One page of rows, optionally narrowed.
 *
 * Page size is the server's choice — asking for more would be ignored, so
 * offering the parameter would only imply otherwise. The filter and the
 * search are sent rather than applied here for the same reason the page is:
 * filtering locally would mean first being sent everything.
 */
export async function smartImportRows(
    reference: string,
    page: number,
    status?: string,
    search?: string,
): Promise<SmartImportRowPage> {
    const { data } = await api.get(`/api/accounts/smart-imports/${reference}/rows`, {
        params: { page, status: status || undefined, search: search || undefined },
    });
    return data;
}

/**
 * Hand the apply to the queue.
 *
 * Returns the batch as it stands, not a result: five thousand rows is a
 * worker's job, so nothing has been written when this resolves. The caller
 * follows it with `showSmartImport` until the status is terminal.
 */
export async function applySmartImport(reference: string): Promise<SmartImportBatch> {
    const { data } = await api.post(`/api/accounts/smart-imports/${reference}/apply`);
    return data.batch;
}

/** Statuses that will not change again without another click. */
export function isFinished(status: string): boolean {
    return status === 'completed' || status === 'partial' || status === 'failed';
}
