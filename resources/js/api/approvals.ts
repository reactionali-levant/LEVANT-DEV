import type { BookNumberProjection } from './bookNumber';
import { api } from './client';

/**
 * The supervisor's request-and-approval workspace.
 *
 * The classification is never sent: the server resolves it from the actor's own
 * assignment, and a request outside it answers as missing. These types describe
 * what comes back and decide nothing.
 */

export type ApprovalStatus = 'pending' | 'approved' | 'rejected';

export interface ApprovalSummary {
    id: number;
    reference: string | null;
    command: string;
    /** Sent back with approve/reject; see `approveRequest`. */
    command_revision: number;
    identifier_type: string;
    identifier_value: string;
    sender_label: string | null;
    approval_status: ApprovalStatus | 'not_required';
    status: string;
    requested_at: string | null;
    created_at: string | null;
}

export interface ApprovalDetail extends ApprovalSummary {
    holder_name: string | null;
    /** «رقم الكتاب», or null where the request was not asked it. */
    book_number: BookNumberProjection | null;
    device_type: string | null;
    entity: string | null;
    distribution_place: string | null;
    package: string | null;
    note: string | null;
    approved_at: string | null;
    rejected_at: string | null;
    rejection_reason: string | null;
    approved_by_supervisor_id: number | null;
    rejected_by_supervisor_id: number | null;
}

export interface ApprovalListResponse {
    submissions: ApprovalSummary[];
    status: ApprovalStatus;
    capabilities: {
        can_view_approvals: boolean;
        /** False when the identity is incomplete — the buttons stay hidden. */
        can_approve: boolean;
        can_reject: boolean;
    };
}

export interface SupervisorIdentityStatus {
    account_active: boolean;
    two_factor_configured: boolean;
    telegram_linked: boolean;
    telegram_chat_id: string | null;
    classification: { id: number; name: string; is_active: boolean } | null;
    assignment_valid: boolean;
    supervisor_record: { id: number; name: string; is_active: boolean } | null;
    supervisor_record_linked: boolean;
    can_decide_requests: boolean;
    /** Named reasons, so a broken setup can be fixed rather than guessed at. */
    problems: string[];
}

export async function listApprovals(status: ApprovalStatus = 'pending'): Promise<ApprovalListResponse> {
    const { data } = await api.get<ApprovalListResponse>('/api/platform/intake/approvals', {
        params: { status },
    });
    return data;
}

export async function getApproval(id: number): Promise<ApprovalDetail> {
    const { data } = await api.get<{ submission: ApprovalDetail }>(`/api/platform/intake/approvals/${id}`);
    return data.submission;
}

export async function approveRequest(id: number, revision: number): Promise<ApprovalSummary> {
    const { data } = await api.post<{ submission: ApprovalSummary }>(
        `/api/platform/intake/approvals/${id}/approve`,
        { revision },
    );
    return data.submission;
}

export async function rejectRequest(id: number, reason: string, revision: number): Promise<ApprovalSummary> {
    const { data } = await api.post<{ submission: ApprovalSummary }>(
        `/api/platform/intake/approvals/${id}/reject`,
        { reason, revision },
    );
    return data.submission;
}

export async function fetchSupervisorIdentity(): Promise<SupervisorIdentityStatus> {
    const { data } = await api.get<{ identity: SupervisorIdentityStatus }>(
        '/api/platform/intake/my-identity',
    );
    return data.identity;
}
