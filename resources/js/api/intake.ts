import type { BookNumberProjection } from './bookNumber';
import { api } from './client';
import type { HierarchySnapshot } from '../components/HierarchyTrail';

/** A branch an operator serves, as the admin screen shows it. */
export interface IntakeOperatorClassification {
    id: number;
    name: string;
    /**
     * Retired branches are listed and flagged rather than hidden: an assignment
     * that no longer authorises anything is exactly what an administrator needs
     * to see in order to clear it.
     */
    is_active: boolean;
}

/**
 * Whether an Operator's row answers on its user's chat: `linked`; the user
 * has none (`unlinked`); or the row's chat is not its user's — written before
 * the rows followed their user — so the bot does not answer it (`drifted`).
 */
export type IntakeOperatorTelegramState = 'linked' | 'unlinked' | 'drifted';

export interface IntakeOperator {
    id: number;
    user_id: number;
    user_name: string | null;
    user_email: string | null;
    /**
     * Read-only: the user's chat as the row mirrors it, null when there is
     * none. Changed only by relinking the user on the Users page.
     */
    telegram_id: string | null;
    telegram_state: IntakeOperatorTelegramState;
    /**
     * The group this Operator's Classifications' Senders' private
     * conversations are relayed into, one topic per Sender, and whether that
     * relay is on (restored 2026-10-22).
     */
    relay_chat_id: string | null;
    relay_chat_title: string | null;
    relay_enabled: boolean;
    is_active: boolean;
    /** Every classification this operator serves. An operator may hold several. */
    classifications: IntakeOperatorClassification[];
    created_at: string | null;
}

/**
 * What this person may do on the operators screen, decided by the server.
 * The page renders from these and never from a role; every write is decided
 * again on the server regardless.
 */
export interface IntakeOperatorCapabilities {
    can_create: boolean;
    can_toggle_active: boolean;
    /** Switch the relay on or off. */
    can_toggle_relay: boolean;
    /** Name or clear the relay group — Telegram authority as well. */
    can_edit_relay: boolean;
    can_delete: boolean;
    can_edit_classifications: boolean;
}

/** What the operators screen needs: the rows, plus what may be assigned to them. */
export interface IntakeOperatorsPage {
    operators: IntakeOperator[];
    availableClassifications: { id: number; name: string }[];
    capabilities: IntakeOperatorCapabilities;
}

/** One person the Operator-create selector offers. */
export interface IntakeOperatorCandidate {
    id: number;
    name: string;
    email: string;
    /** Has a Telegram chat for the Operator row to copy; one without is refused. */
    telegram_linked: boolean;
}

/** Nothing until the server says otherwise. */
const NO_OPERATOR_CAPABILITIES: IntakeOperatorCapabilities = {
    can_create: false,
    can_toggle_active: false,
    can_toggle_relay: false,
    can_edit_relay: false,
    can_delete: false,
    can_edit_classifications: false,
};

export interface IntakeGroup {
    id: number;
    name: string;
    telegram_chat_id: string;
    thread_new_activation: number | null;
    thread_fault: number | null;
    thread_password_change: number | null;
    thread_violations: number | null;
    is_active: boolean;
    created_at: string | null;
    updated_at: string | null;
}

export interface IntakePartyOperator {
    id: number;
    name: string | null;
    telegram_id: string;
    is_active: boolean;
}

export interface IntakePartySupervisor {
    id: number;
    party_id: number;
    party_name: string | null;
    name: string;
    telegram_id: string;
    is_active: boolean;
    created_at: string | null;
    updated_at: string | null;
}

export type IntakePartySupervisorPayload = {
    party_id: number;
    name: string;
    telegram_id: string;
    is_active?: boolean;
};

export interface IntakeParty {
    id: number;
    name: string;
    group_id: number | null;
    group_name: string | null;
    operator_id: number | null;
    operator_name: string | null;
    operator_ids: number[];
    operators: IntakePartyOperator[];
    // Optional link narrowing this party's senders to one classification.
    classification_id: number | null;
    classification_name: string | null;
    is_active: boolean;
    senders_count?: number;
    created_at: string | null;
    updated_at: string | null;
}

export type IntakeStatus = 'pending' | 'done' | 'not_done';
export type IntakeApprovalStatus = 'not_required' | 'pending' | 'approved' | 'rejected';

export interface IntakeSubmission {
    id: number;
    reference: string | null;
    command: string;
    identifier_type: 'ut' | 'serial' | 'device';
    identifier_value: string;
    holder_name: string | null;
    /** «رقم الكتاب», or null where the request was not asked it. */
    book_number: BookNumberProjection | null;
    customer_party: string | null;
    device_type: 'mini' | 'standard' | null;
    sender_telegram_id: string;
    sender_label: string | null;
    owner_name: string | null;
    status: IntakeStatus;
    approval_status: IntakeApprovalStatus;
    priority: 'critical' | 'urgent' | 'high' | 'normal' | 'low' | null;
    priority_label: string;
    // Canonical hierarchy names, or historical text with `resolved: false`.
    hierarchy: HierarchySnapshot;
    approval_requested_at: string | null;
    approved_at: string | null;
    approved_by_operator_id: number | null;
    approved_by_operator_name: string | null;
    approved_by_supervisor_id: number | null;
    approved_by_supervisor_name: string | null;
    rejected_at: string | null;
    rejected_by_operator_id: number | null;
    rejected_by_operator_name: string | null;
    rejected_by_supervisor_id: number | null;
    rejected_by_supervisor_name: string | null;
    rejection_reason: string | null;
    note: string | null;
    payload: Record<string, unknown> | null;
    status_updated_at: string | null;
    created_at: string | null;
}

export interface SubmissionPage {
    items: IntakeSubmission[];
    page: number;
    last_page: number;
    total: number;
}

export interface SubmissionFilter {
    status?: string;
    approval_status?: string;
    type?: string;
    sender?: string;
    since?: string;
    until?: string;
    page?: number;
}

export interface IntakeBotAdmin {
    id: number;
    telegram_id: string;
    name: string | null;
    is_active: boolean;
    can_receive_unauthorized: boolean;
    can_receive_operational_alerts: boolean;
    can_manage_senders: boolean;
    can_manage_operators: boolean;
    can_manage_parties: boolean;
    can_manage_groups: boolean;
    created_at: string | null;
}

export type IntakeBotAdminPayload = Omit<IntakeBotAdmin, 'id' | 'created_at'>;

export interface IntakeActivationDestinations {
    activation_group_chat_id: string | null;
    activation_group_topic_id: number | null;
    billing_group_chat_id: string | null;
    billing_group_topic_id: number | null;
    data_entry_group_topic_id: number | null;
}

export type IntakeAnnouncementRecipientType = 'sender' | 'supervisor' | 'operator';

/** Who an announcement is for; resolved afresh by every send. `classification_ids: null` = every one the sender may address. */
export interface IntakeAnnouncementAudience {
    classification_ids: number[] | null;
    recipient_types: IntakeAnnouncementRecipientType[];
    user_ids: number[];
}

export type IntakeAnnouncementRunStatus = 'sending' | 'sent' | 'partial_failed' | 'failed';

/** One send of an announcement: its own text, recipients and counts. */
export interface IntakeAnnouncementRun {
    id: number;
    kind: 'test' | 'send';
    status: IntakeAnnouncementRunStatus;
    started_by_name: string | null;
    recipient_count: number;
    sent_count: number;
    failed_count: number;
    skipped_count: number;
    started_at: string | null;
    finished_at: string | null;
}

export interface IntakeAnnouncement {
    id: number;
    created_by_user_id: number;
    created_by_name: string | null;
    text: string;
    audience: IntakeAnnouncementAudience;
    named_users: { id: number; name: string }[];
    runs_count: number;
    last_send: IntakeAnnouncementRun | null;
    created_at: string | null;
}

/** Which recipient and what happened; no chat, and no Telegram error text — `error_code` is worded by the page. */
export interface IntakeAnnouncementDelivery {
    id: number;
    run_id: number | null;
    recipient_type: string;
    recipient_id: number | null;
    status: 'pending' | 'sent' | 'failed' | 'skipped';
    error_code: string | null;
    attempted_at: string | null;
}

export interface IntakeAnnouncementPage {
    items: IntakeAnnouncement[];
    page: number;
    last_page: number;
    total: number;
    audience_options: { classifications: { id: number; name: string; is_active: boolean }[] };
}

export interface IntakeAnnouncementDeliveryPage {
    announcement: IntakeAnnouncement;
    run: IntakeAnnouncementRun;
    items: IntakeAnnouncementDelivery[];
    page: number;
    last_page: number;
    total: number;
}

/** Counts only: no name, chat or account. */
export interface IntakeAnnouncementPreview {
    total: number;
    by_type: Partial<Record<IntakeAnnouncementRecipientType | 'user', number>>;
    skipped: number;
}

export interface IntakeOperationsSummary {
    generated_at: string;
    sla_hours: Record<string, number>;
    summary: {
        pending: number;
        overdue: number;
        resolved: number;
        avg_resolution_hours: number | null;
    };
    overdue: Array<{
        id: number;
        reference: string | null;
        command: string;
        priority: 'critical' | 'urgent' | 'high' | 'normal' | 'low' | null;
        priority_label: string;
        identifier_value: string;
        sender_label: string | null;
        party_name: string | null;
        group_name: string | null;
        owner_name: string | null;
        created_at: string | null;
        age_hours: number | null;
        sla_hours: number;
    }>;
    pending_by_operator: Array<{
        operator_id: number | null;
        operator_name: string | null;
        pending: number;
        overdue: number;
    }>;
    pending_by_party: Array<{
        party_id: number | null;
        party_name: string | null;
        group_name: string | null;
        pending: number;
        overdue: number;
        assigned_operators_count: number;
    }>;
    operator_stats: Array<{
        operator_id: number;
        operator_name: string | null;
        pending: number;
        overdue: number;
        resolved: number;
        avg_resolution_hours: number | null;
    }>;
}

// --- groups ---------------------------------------------------------------

export type IntakeGroupPayload = {
    name: string;
    telegram_chat_id: string;
    thread_new_activation?: number | null;
    thread_fault?: number | null;
    thread_password_change?: number | null;
    thread_violations?: number | null;
    is_active?: boolean;
};

export async function adminListIntakeGroups(): Promise<IntakeGroup[]> {
    const { data } = await api.get('/api/platform/admin/intake/groups');
    return data.groups;
}

export async function adminCreateIntakeGroup(payload: IntakeGroupPayload): Promise<IntakeGroup> {
    const { data } = await api.post('/api/platform/admin/intake/groups', payload);
    return data.group;
}

export async function adminUpdateIntakeGroup(id: number, patch: Partial<IntakeGroupPayload>): Promise<IntakeGroup> {
    const { data } = await api.patch(`/api/platform/admin/intake/groups/${id}`, patch);
    return data.group;
}

export async function adminDisableIntakeGroup(id: number): Promise<IntakeGroup> {
    const { data } = await api.delete(`/api/platform/admin/intake/groups/${id}`);
    return data.group;
}

// --- operators -------------------------------------------------------------

export async function adminListIntakeOperators(): Promise<IntakeOperatorsPage> {
    const { data } = await api.get('/api/platform/admin/intake/operators');

    // Defaulted rather than trusted. An operator with no branches yet answers
    // with an empty array, and a component that has to guard for `undefined`
    // reads as though the absence meant something.
    return {
        operators: (Array.isArray(data?.operators) ? data.operators : []).map(
            (row: IntakeOperator): IntakeOperator => ({
                ...row,
                classifications: Array.isArray(row?.classifications) ? row.classifications : [],
            }),
        ),
        availableClassifications: Array.isArray(data?.available_classifications)
            ? data.available_classifications
            : [],
        capabilities: { ...NO_OPERATOR_CAPABILITIES, ...(data?.capabilities ?? {}) },
    };
}

/**
 * The people who could become an Operator, for a search term of two characters
 * or more. At most a handful, with the match count beside them so the page can
 * say when the term should be narrowed — a selector, never the user directory.
 */
export async function searchIntakeOperatorCandidates(
    search: string,
): Promise<{ users: IntakeOperatorCandidate[]; total: number }> {
    const { data } = await api.get('/api/platform/admin/intake/operators/eligible-users', { params: { search } });
    return {
        users: Array.isArray(data?.users) ? data.users : [],
        total: typeof data?.total === 'number' ? data.total : 0,
    };
}

/**
 * Replace the whole set of classifications an operator serves.
 *
 * The body is the resulting set, not a delta — assigning five branches is one
 * request, and there is no half-applied state to reconcile if it fails.
 */
export async function adminSyncIntakeOperatorClassifications(
    id: number,
    classificationIds: number[],
): Promise<IntakeOperator> {
    const { data } = await api.put(`/api/platform/admin/intake/operators/${id}/classifications`, {
        classification_ids: classificationIds,
    });
    return data.operator;
}

/**
 * Make a Platform User an Operator. Only the user is named: the server copies
 * the chat their account already holds (`intake_operator_user_unlinked` when
 * there is none).
 */
export async function adminCreateIntakeOperator(userId: number): Promise<IntakeOperator> {
    const { data } = await api.post('/api/platform/admin/intake/operators', { user_id: userId });
    return data.operator;
}

/** On the rota or off it — the record's only switch. */
export async function adminSetIntakeOperatorActive(id: number, isActive: boolean): Promise<IntakeOperator> {
    const { data } = await api.patch(`/api/platform/admin/intake/operators/${id}`, { is_active: isActive });
    return data.operator;
}

/** The Operator's relay group: name or clear it, or switch it on or off. */
export async function adminSetIntakeOperatorRelay(
    id: number,
    patch: { relay_chat_id?: string | null; relay_chat_title?: string | null; relay_enabled?: boolean },
): Promise<IntakeOperator> {
    const { data } = await api.patch(`/api/platform/admin/intake/operators/${id}`, patch);
    return data.operator;
}

export async function adminDeleteIntakeOperator(id: number): Promise<void> {
    await api.delete(`/api/platform/admin/intake/operators/${id}`);
}

// --- classifications (stable internal/API name: parties) ------------------

export async function adminListIntakeParties(): Promise<IntakeParty[]> {
    const { data } = await api.get('/api/platform/admin/intake/parties');
    return data.parties;
}

export type IntakePartyPayload = {
    name?: string;
    group_id?: number | null;
    classification_id?: number | null;
    operator_id?: number | null;
    operator_ids?: number[];
    is_active?: boolean;
};

export async function adminCreateIntakeParty(name: string, operatorIds: number[] = [], groupId: number | null = null): Promise<IntakeParty> {
    const { data } = await api.post('/api/platform/admin/intake/parties', {
        name, group_id: groupId, operator_ids: operatorIds,
    });
    return data.party;
}

export async function adminUpdateIntakeParty(
    id: number,
    patch: IntakePartyPayload,
): Promise<IntakeParty> {
    const { data } = await api.patch(`/api/platform/admin/intake/parties/${id}`, patch);
    return data.party;
}

export async function adminDeleteIntakeParty(id: number): Promise<void> {
    await api.delete(`/api/platform/admin/intake/parties/${id}`);
}

export async function adminRemoveIntakePartyOperator(partyId: number, operatorId: number): Promise<IntakeParty> {
    const { data } = await api.delete(`/api/platform/admin/intake/parties/${partyId}/operators/${operatorId}`);
    return data.party;
}

// --- classification supervisors (stable API name: party supervisors) ------

export async function adminListIntakePartySupervisors(): Promise<IntakePartySupervisor[]> {
    const { data } = await api.get('/api/platform/admin/intake/party-supervisors');
    return data.supervisors;
}

export async function adminCreateIntakePartySupervisor(payload: IntakePartySupervisorPayload): Promise<IntakePartySupervisor> {
    const { data } = await api.post('/api/platform/admin/intake/party-supervisors', payload);
    return data.supervisor;
}

export async function adminUpdateIntakePartySupervisor(
    id: number,
    patch: Partial<IntakePartySupervisorPayload>,
): Promise<IntakePartySupervisor> {
    const { data } = await api.patch(`/api/platform/admin/intake/party-supervisors/${id}`, patch);
    return data.supervisor;
}

export async function adminDisableIntakePartySupervisor(id: number): Promise<void> {
    await api.delete(`/api/platform/admin/intake/party-supervisors/${id}`);
}

export async function adminListIntakeSubmissions(filter: SubmissionFilter): Promise<SubmissionPage> {
    const { data } = await api.get('/api/platform/admin/intake/submissions', { params: filter });
    return data;
}

export async function adminIntakeOperations(): Promise<IntakeOperationsSummary> {
    const { data } = await api.get('/api/platform/admin/intake/operations');
    return data;
}

export async function adminUpdateIntakeSubmission(
    id: number,
    patch: { status?: string; note?: string | null },
): Promise<IntakeSubmission> {
    const { data } = await api.patch(`/api/platform/admin/intake/submissions/${id}`, patch);
    return data.submission;
}

export async function adminDeleteIntakeSubmission(id: number): Promise<void> {
    await api.delete(`/api/platform/admin/intake/submissions/${id}`);
}

export async function adminListIntakeBotAdmins(): Promise<IntakeBotAdmin[]> {
    const { data } = await api.get('/api/platform/admin/intake/bot-settings/admins');
    return data.admins;
}

export async function adminCreateIntakeBotAdmin(payload: IntakeBotAdminPayload): Promise<IntakeBotAdmin> {
    const { data } = await api.post('/api/platform/admin/intake/bot-settings/admins', payload);
    return data.admin;
}

export async function adminUpdateIntakeBotAdmin(id: number, patch: Partial<IntakeBotAdminPayload>): Promise<IntakeBotAdmin> {
    const { data } = await api.patch(`/api/platform/admin/intake/bot-settings/admins/${id}`, patch);
    return data.admin;
}

export async function adminDisableIntakeBotAdmin(id: number): Promise<IntakeBotAdmin> {
    const { data } = await api.delete(`/api/platform/admin/intake/bot-settings/admins/${id}`);
    return data.admin;
}

export async function adminGetIntakeActivationDestinations(): Promise<IntakeActivationDestinations> {
    const { data } = await api.get('/api/platform/admin/intake/bot-settings/destinations');
    return data.destinations;
}

export async function adminUpdateIntakeActivationDestinations(payload: IntakeActivationDestinations): Promise<IntakeActivationDestinations> {
    const { data } = await api.put('/api/platform/admin/intake/bot-settings/destinations', payload);
    return data.destinations;
}

export async function adminListIntakeAnnouncements(): Promise<IntakeAnnouncementPage> {
    const { data } = await api.get('/api/platform/admin/intake/announcements');
    return data;
}

export async function adminCreateIntakeAnnouncement(text: string, audience: IntakeAnnouncementAudience): Promise<IntakeAnnouncement> {
    const { data } = await api.post('/api/platform/admin/intake/announcements', { text, audience });
    return data.announcement;
}

export async function adminUpdateIntakeAnnouncement(id: number, changes: { text?: string; audience?: IntakeAnnouncementAudience }): Promise<IntakeAnnouncement> {
    const { data } = await api.patch(`/api/platform/admin/intake/announcements/${id}`, changes);
    return data.announcement;
}

export async function adminPreviewIntakeAnnouncementAudience(audience: IntakeAnnouncementAudience): Promise<IntakeAnnouncementPreview> {
    const { data } = await api.post('/api/platform/admin/intake/announcements/audience-preview', { audience });
    return data.preview;
}

export async function adminSearchIntakeAnnouncementUsers(search: string): Promise<{ users: { id: number; name: string; email: string }[]; total: number }> {
    const { data } = await api.get('/api/platform/admin/intake/announcements/eligible-users', { params: { search } });
    return data;
}

export async function adminSendIntakeAnnouncementTest(id: number): Promise<IntakeAnnouncementRun> {
    const { data } = await api.post(`/api/platform/admin/intake/announcements/${id}/test`);
    return data.run;
}

/** Send, or send again: a new run to the saved audience as it resolves now. */
export async function adminStartIntakeAnnouncementRun(id: number): Promise<IntakeAnnouncementRun> {
    const { data } = await api.post(`/api/platform/admin/intake/announcements/${id}/runs`);
    return data.run;
}

export async function adminListIntakeAnnouncementRuns(id: number): Promise<{ announcement: IntakeAnnouncement; runs: IntakeAnnouncementRun[] }> {
    const { data } = await api.get(`/api/platform/admin/intake/announcements/${id}/runs`);
    return data;
}

/** One run's deliveries (the latest run when none is named); `problemsOnly` keeps the failed and skipped ones. */
export async function adminListIntakeAnnouncementDeliveries(id: number, runId?: number, problemsOnly = false): Promise<IntakeAnnouncementDeliveryPage> {
    const params = { ...(runId === undefined ? {} : { run_id: runId }), ...(problemsOnly ? { problems_only: 1 } : {}) };
    const { data } = await api.get(`/api/platform/admin/intake/announcements/${id}/deliveries`, { params });
    return data;
}

export type ActivationOperationRow = {
    id: number; reference: string | null; classification: string; entity: string; distribution_place: string;
    device_type: string; package: string; account_number: string | null; allocation_status: string | null;
    status: string; activation_delivery_status: string | null; billing_delivery_status: string | null;
    submission_status: string | null; processed_at: string | null; updated_at: string | null;
    attempt_number: number; failure_reason_code: string | null; hold_code: string | null;
    // Resolved from the job's hierarchy links; `resolved: false` means the
    // strings above are a historical snapshot, not a link to a managed record.
    hierarchy: HierarchySnapshot;
};

export type ActivationOperationsPage = {
    items: ActivationOperationRow[];
    meta: { page: number; per_page: number; total: number; last_page: number };
};

export type ActivationAttempt = {
    id: number; attempt_number: number; status: string; account_number: string | null;
    account_service_status: string | null; failure_reason_code: string | null; hold_code: string | null;
    processed_by: string | null; processed_at: string | null; created_at: string | null;
};

export type ActivationOperationDetail = {
    job: ActivationOperationRow;
    snapshot: Record<string, string>;
    failure_reason: string | null;
    failure_reason_visible: boolean;
    deliveries: Array<{ id: number; destination: string; status: string; chat_id: string; topic_id: number | null; message_id: number | null; attempt_count: number; last_attempt_at: string | null; error_code: string | null }>;
    completion_deliveries: Array<{ id: number; event: string; status: string; attempt_count: number; last_attempt_at: string | null; error_code: string | null; chat_id: string; topic_id: number | null }>;
    prompts: Array<{ id: number; status: string; expires_at: string; billing_user: string | null }>;
    actions: Array<{ action: string; state: string; claimed_by: string | null; claimed_at: string | null; consumed_at: string | null }>;
    timeline: Array<{ action: string; result: string; actor: string | null; occurred_at: string }>;
    attempts: ActivationAttempt[];
    hold: { code: string; reason_code: string; account_number: string | null; serial: string; held_at: string | null; held_by: string | null; active: boolean } | null;
    operator_notices: Array<{ operator: string | null; kind: string; status: string; attempt_count: number; last_attempt_at: string | null; error_code: string | null }>;
    reconciliations: Array<{ decision: string; previous_status: string; evidence_note: string; actor: string | null; reconciled_at: string }>;
    capabilities: { recover: boolean; view_failure_reason: boolean };
};

export async function adminListActivationOperations(params: Record<string, string | number | undefined>): Promise<ActivationOperationsPage> {
    const { data } = await api.get('/api/platform/admin/intake/activations', { params });
    return data;
}

export async function adminGetActivationInventoryReadiness(): Promise<{ buckets: Array<Record<string, string | number | null>>; anomalies: Record<string, number> }> {
    const { data } = await api.get('/api/platform/admin/intake/inventory-readiness');
    return data;
}

export async function adminGetActivationOperation(id: number): Promise<ActivationOperationDetail> {
    const { data } = await api.get(`/api/platform/admin/intake/activations/${id}`);
    return data;
}

export async function adminRecoverActivation(id: number, action: string, payload: Record<string, unknown> = {}): Promise<{ status: string }> {
    const { data } = await api.post(`/api/platform/admin/intake/activations/${id}/${action}`, payload);
    return data;
}
