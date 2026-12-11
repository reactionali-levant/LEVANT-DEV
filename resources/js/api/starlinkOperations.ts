import { api } from './client';

/**
 * «سجل عمليات Starlink» — read-only.
 *
 * Rows are the server's projection. The page never decides who may read them
 * or which accounts they cover; a reader the server refuses gets 403, and a
 * restricted reader gets only the rows their website scope allows.
 */

export type StarlinkOperation =
    | 'billing_contact_create'
    | 'billing_contact_keep'
    | 'billing_contact_replace'
    | 'billing_contact_access'
    | 'data_sharing_change'
    | 'service_pause'
    | 'service_pause_cancelled'
    | 'service_reactivate'
    | 'service_plan_change'
    | 'subscription_update'
    | 'data_block_change'
    | 'external_service_state_observed'
    | 'external_plan_change_observed'
    | 'service_stop_observed'
    | 'service_billing_suspension_observed'
    | 'service_suspension_unconfirmed_observed';

export type StarlinkOperationSource = 'extension_action' | 'starlink_ui' | 'provider_sync';

export type StarlinkOperationResult = 'success' | 'failure' | 'verification_unknown' | 'observed';

export type OperationPerson = { id: number; name: string };

/**
 * Where `occurred_at` came from: the Extension's own operation time, which
 * LEVANT trusted; LEVANT's time for an event it created; or — when the
 * client's time could not be trusted — only when LEVANT received it.
 */
export type OccurredAtSource = 'client' | 'server' | 'received';

/** Allow-listed technical facts. Anything else never reaches the column. */
export type OperationDetails = {
    replacement_create_accepted?: boolean;
    replacement_delete_accepted?: boolean;
    replacement_readback_verified?: boolean;
    replacement_recovered?: boolean;
    http_status?: number;
    schedule?: boolean;
    is_immediate?: boolean;
    provider_error_codes?: string[];
    verification?: 'verified' | 'failed' | 'not_read';
    sync_operation_id?: string;
    sync_outcome?: string;
    /** When a scheduled effect lands (a pause's stop date), UTC. */
    effective_at?: string;
    reactivation_path?: 'ended_line' | 'standby';
    /** A Priority line's blocks changed on Starlink's own editor: which path, whether for this cycle, the target. */
    change_path?: 'recurring_data' | 'bulk_reserved';
    apply_to_current_month?: boolean;
    data_blocks?: { product_id: string; count: number }[];
};

export type StarlinkOperationEvent = {
    id: number;
    /** When the operation happened: what the page shows, orders and filters by. */
    occurred_at: string;
    occurred_at_source: OccurredAtSource;
    /** When LEVANT received it — later than occurred_at when the Extension had to hold it. */
    received_at: string | null;
    /** What the Extension said, trusted or not; null for LEVANT's own events. */
    client_occurred_at: string | null;
    operation: StarlinkOperation;
    /**
     * Made outside LEVANT, directly in Starlink, and found by a sync. The
     * performer is unknown; `observed_by` only DETECTED it.
     */
    external_change: boolean;
    /**
     * Starlink's state as a live sync READ it (`service_stop_observed`): not
     * a change and nobody's operation. `observed_by` is who read it.
     */
    provider_reading: boolean;
    source: StarlinkOperationSource;
    result: StarlinkOperationResult;
    account_number: string | null;
    account_name: string | null;
    serial_number: string | null;
    service_line_id: string | null;
    acc_number: string | null;
    performed_by: OperationPerson | null;
    observed_by: OperationPerson | null;
    previous_value: string | null;
    new_value: string | null;
    values_hidden: boolean;
    product_id: string | null;
    error_code: string | null;
    extension_version: string | null;
    correlation_id: string | null;
    details: OperationDetails;
};

export type StarlinkOperationFilters = {
    from?: string;
    to?: string;
    account_number?: string;
    serial?: string;
    user_id?: string;
    operation?: string;
    result?: string;
    source?: string;
    page?: number;
    per_page?: number;
};

export type StarlinkOperationPage = {
    items: StarlinkOperationEvent[];
    meta: { page: number; per_page: number; total: number; last_page: number };
    operations: StarlinkOperation[];
    sources: StarlinkOperationSource[];
    results: StarlinkOperationResult[];
};

/** Only the filters somebody actually set; an empty box is not a filter. */
export function activeFilters(filters: StarlinkOperationFilters): StarlinkOperationFilters {
    return Object.fromEntries(
        Object.entries(filters).filter(([, value]) => value !== '' && value !== undefined && value !== null),
    ) as StarlinkOperationFilters;
}

export async function listStarlinkOperations(filters: StarlinkOperationFilters = {}): Promise<StarlinkOperationPage> {
    const { data } = await api.get('/api/accounts/starlink-operations/events', { params: activeFilters(filters) });
    return data;
}

export async function listStarlinkOperationActors(): Promise<OperationPerson[]> {
    const { data } = await api.get('/api/accounts/starlink-operations/actors');
    return data.actors;
}
