import { api } from './client';
import type { ActivationDataEntryPage, ActivationDataEntryStatus } from './activationDataEntryContract';

/**
 * «استكمال بيانات التفعيل» — the queue of accounts waiting for provider details.
 *
 * One read and one write, and the write is only «مكتمل»: it closes a work item
 * and carries no provider data. There is still deliberately no form for the
 * block itself — the work comes back as a structured Telegram message, and two
 * ways to enter the same block would be two parsers, of which the one used less
 * would drift.
 *
 * Note what the payload does not contain: no email, and nothing else about the
 * customer. That is enforced by the API resource, not by this file — a field the
 * server sends is in the browser whatever the page does with it.
 *
 * The shapes and the copy text live in `activationDataEntryContract`, which
 * imports nothing and is therefore testable on its own.
 */

export { copyTextFor, operationBadgeClass, operationLabel, planChangeLine, planChangeSourceLine, supersededLine } from './activationDataEntryContract';
export type {
    ActivationDataEntryAccount,
    ActivationDataEntryPage,
    ActivationDataEntryStatus,
    ActivationDataEntryOperation,
    ActivationDataEntryTask,
} from './activationDataEntryContract';

export async function fetchActivationDataEntry(
    status: ActivationDataEntryStatus = 'pending',
): Promise<ActivationDataEntryPage> {
    const { data } = await api.get<ActivationDataEntryPage>('/api/accounts/activation-data-entry', {
        params: { status },
    });

    return {
        tasks: Array.isArray(data?.tasks) ? data.tasks : [],
        status: data?.status ?? status,
    };
}

/**
 * Close one item — «مكتمل».
 *
 * Returns nothing the caller should render. The page refetches the list it is
 * showing instead of splicing the row out locally, because a locally-removed
 * row is the client's own guess about server state and a refresh is what
 * contradicts it. Safe to send twice: the server answers the second one
 * `already_completed` without changing anything.
 */
export async function completeActivationDataEntry(taskId: number): Promise<void> {
    await api.post(`/api/accounts/activation-data-entry/${taskId}/complete`);
}
