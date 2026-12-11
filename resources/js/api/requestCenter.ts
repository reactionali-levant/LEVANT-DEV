import type { ActivationPackage } from './activationPackage';
import { api } from './client';
import {
    EMPTY_REQUEST_CENTER,
    normalizeRequestCenter,
    normalizeSupplierTask,
    normalizeSupplierTasks,
    type RequestCenterPayload,
    type RequestRow,
    type SupplierTask,
    type SupplierTaskPage,
} from './requestCenterContract';

/**
 * The Request Center API.
 *
 * The classification, the operator id and the billing queue are never sent —
 * the server resolves all three from the actor. The only thing the client may
 * name is a view, and only one the server already offered.
 */

export interface RequestCenterFilters {
    view?: string;
    type?: string;
    status?: string;
    reference?: string;
    from?: string;
    to?: string;
    page?: number;
}

export async function fetchRequestCenter(filters: RequestCenterFilters = {}): Promise<RequestCenterPayload> {
    const { data } = await api.get('/api/platform/requests', { params: filters });
    return normalizeRequestCenter(data);
}

/** Used by the page to render a denial rather than throwing into a blank shell. */
export function emptyRequestCenter(): RequestCenterPayload {
    return EMPTY_REQUEST_CENTER;
}

/** What an approval answered: the row as it now is, and the result to word. */
export type ApprovalDecision = { request: RequestRow | null; result: string | null };

/*
 * `revision` is the row's `command_revision`, sent back so the decision is
 * about the request the Supervisor read. An Operator may convert it between
 * the page loading and the press; the server then answers `stale_action`
 * and changes nothing.
 *
 * `activationPackage` is sent for a New Activation, whose approval IS choosing
 * it — and never guessed: the server refuses one without it.
 */
export async function approveRequest(
    id: number,
    revision: number,
    activationPackage?: ActivationPackage,
): Promise<ApprovalDecision> {
    const { data } = await api.post(`/api/platform/requests/${id}/approve`, {
        revision,
        ...(activationPackage === undefined ? {} : { package: activationPackage }),
    });
    return {
        request: (data?.request ?? null) as RequestRow | null,
        result: typeof data?.result === 'string' ? data.result : null,
    };
}

/**
 * The decision's `result` is kept, as for an approval: rejecting an Operator's
 * conversion answers `conversion_rejected` — the request was restored, not
 * refused — and the page's notice for it never showed while this returned
 * the row alone (FE-11).
 */
export async function rejectRequest(id: number, reason: string, revision: number): Promise<ApprovalDecision> {
    const { data } = await api.post(`/api/platform/requests/${id}/reject`, { reason, revision });
    return {
        request: (data?.request ?? null) as RequestRow | null,
        result: typeof data?.result === 'string' ? data.result : null,
    };
}

/**
 * «📌 حجز الطلب»: claim an unowned request of a Classification this Operator
 * serves. The first claimant wins; a second is refused `request_already_claimed`.
 */
export async function claimRequest(id: number): Promise<RequestRow | null> {
    const { data } = await api.post(`/api/platform/requests/${id}/claim`);
    return (data?.request ?? null) as RequestRow | null;
}

export async function updateAssignedRequest(
    id: number,
    patch: { status?: string; note?: string },
): Promise<RequestRow | null> {
    const { data } = await api.post(`/api/platform/requests/${id}/assigned`, patch);
    return (data?.request ?? null) as RequestRow | null;
}

/**
 * «إحالة للمورد»: the Operator hands their pending request to the supplier.
 * `revision` is the command revision the row showed, so a request converted
 * since is refused (`stale_action`) rather than handed off unseen.
 */
export async function handOffToSupplier(
    id: number,
    body: { reason: 'payment_due' | 'other'; reason_text?: string; revision: number },
): Promise<RequestRow | null> {
    const { data } = await api.post(`/api/platform/requests/${id}/supplier-handoff`, body);
    return (data?.request ?? null) as RequestRow | null;
}

/**
 * «إلغاء الإحالة للمورد»: the Operator ends the supplier sub-task. The request
 * itself is untouched and actionable again. `handoff_id` is the handoff the
 * row showed, so one answered or replaced since is refused, never another
 * withdrawn in its place.
 */
export async function withdrawSupplierHandoff(
    id: number,
    body: { handoff_id: number; revision: number },
): Promise<RequestRow | null> {
    const { data } = await api.post(`/api/platform/requests/${id}/supplier-handoff/withdraw`, body);
    return (data?.request ?? null) as RequestRow | null;
}

/** «طلبات المورد»: the tasks of the Classifications this Operator holds, newest first. */
export async function fetchSupplierTasks(page = 1): Promise<SupplierTaskPage> {
    const { data } = await api.get('/api/platform/requests/supplier-tasks', { params: { page } });
    return normalizeSupplierTasks(data);
}

/**
 * Ask the supplier to pay an account, or to add a card to it. The device is
 * whatever the Operator typed — number, serial, KIT, UT or ACC; the server
 * resolves it inside their Classifications. Never a card number.
 */
export async function createSupplierTask(body: { identifier: string; type: SupplierTask['type']; note?: string }): Promise<SupplierTask | null> {
    const { data } = await api.post('/api/platform/requests/supplier-tasks', body);
    return normalizeSupplierTask(data?.task);
}

/**
 * «سحب الطلب»: end an open supplier task without the supplier. Nobody is
 * notified; the account can be asked about again.
 */
export async function withdrawSupplierTask(id: string): Promise<SupplierTask | null> {
    const { data } = await api.post(`/api/platform/requests/supplier-tasks/${encodeURIComponent(id)}/withdraw`);
    return normalizeSupplierTask(data?.task);
}

export async function completeActivation(jobId: number): Promise<RequestRow | null> {
    const { data } = await api.post(`/api/platform/requests/activations/${jobId}/complete`);
    return (data?.request ?? null) as RequestRow | null;
}

export async function failActivation(jobId: number, reason: string): Promise<RequestRow | null> {
    const { data } = await api.post(`/api/platform/requests/activations/${jobId}/fail`, { reason });
    return (data?.request ?? null) as RequestRow | null;
}

export type { ActivationHold, PendingConversion, PlanChangePair, RequestAction, TechnicalAccount, RequestCenterPayload, RequestRow, RequestCenterMode, RequestCenterView, SupplierHandoff } from './requestCenterContract';
export { EMPTY_SUPPLIER_TASKS, type SupplierTask, type SupplierTaskPage } from './requestCenterContract';
export { activeSupplierHandoff, approvalNoticeKey, can, rowCan, hasView, rowActions, rowActivationHold, rowPendingConversion, rowPlanChange, rowRejectionReason, rowRevision, rowSelectsPackage, rowSupplierHandoffs, rowTechnicalAccount } from './requestCenterContract';
