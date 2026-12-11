import type { ActivationPackage } from './activationPackage';
import { api } from './client';
import {
    normalizeSenderBranches,
    normalizeSenderEntity,
    type SenderBranchesPayload,
    type SenderEntityPayload,
    type SenderRequestType,
} from './senderWorkspaceContract';

/**
 * The sender's own endpoints.
 *
 * Note what none of them sends: no user id. The server derives who the caller
 * is from the session, so there is nothing here that could be changed to *see*
 * somebody else's branch. The one Classification id the request call may carry
 * is the answer an Operator of several gave to the server's own question, and
 * it can only narrow.
 *
 * The request call does send an entity id, and that is a real change. It has to:
 * a Place may serve several branches, so the place alone no longer says where a
 * request is going. It is a choice among what the server just sent, and it is
 * re-authorised against live grants before the write — so tampering with it
 * produces a refusal, not somebody else's branch.
 */
export {
    activationNoticeMatches,
    asksClassification,
    BRANCH_SEARCH_THRESHOLD,
    branchesFor,
    filesInsideClassification,
    filingRefusalKey,
    hasUsableEntity,
    isCopyablePublicCode,
    isExistingAccountRequest,
    isSenderRequestType,
    normalizeSenderBranches,
    normalizeSenderEntity,
    normalizeSenderPublicCode,
    placesOf,
    refusesActivationNotice,
    requiresStopReason,
    searchBranches,
    selectableBranches,
    selectablePlaces,
    selectedClassification,
    SENDER_REQUEST_TYPES,
} from './senderWorkspaceContract';
export type {
    ActivationNotice,
    SenderBranch,
    SenderBranchesPayload,
    SenderClassification,
    SenderEntityPayload,
    SenderPlace,
    SenderRequestType,
} from './senderWorkspaceContract';

/**
 * Every branch this sender may file for.
 *
 * Plural, and the singular call below is kept only for the pages that have not
 * been rebuilt against it — it reports the first authorised branch, which is
 * wrong for anybody covering several.
 */
export async function fetchMyBranches(): Promise<SenderBranchesPayload> {
    const { data } = await api.get('/api/platform/intake/my-entities');

    return normalizeSenderBranches(data);
}

/** @deprecated Use `fetchMyBranches`. Reports one branch of possibly several. */
export async function fetchMyEntity(): Promise<SenderEntityPayload> {
    const { data } = await api.get('/api/platform/intake/my-entity');

    return normalizeSenderEntity(data);
}

/**
 * What the request form may send.
 *
 * `public_code` is the only place reference the form uses. The id form exists
 * on the server for other callers, and either way both are re-resolved and
 * re-authorised — but sending the code keeps the client honest about what a
 * sender actually chose from.
 */
export type SenderRequestPayload = {
    activation_notice_version?: string;
    type: SenderRequestType;
    /**
     * Which branch. Required in substance whenever the sender holds more than
     * one — a shared place cannot say which of them a request was for.
     */
    entity_id?: number;
    /**
     * The Classification an Operator files inside — chosen, or their only one
     * (`filesInsideClassification`); never sent by a Sender or a Supervisor. A
     * narrowing: the branch must be in it, or the request is refused like any
     * unusable destination.
     */
    classification_id?: number;
    public_code?: string;
    identifier_value: string;
    holder_name?: string | null;
    /**
     * «رقم الكتاب», New Activation only and only where the branch's
     * Classification asks it: `provided` with the reference, or `none` for
     * «لا يوجد كتاب». Omitted where it is not asked — the server refuses an
     * answer there, and refuses a missing one where it is.
     */
    book_number_status?: 'none' | 'provided';
    book_number?: string | null;
    package?: string | null;
    commercial_plan_id?: number;
    commercial_price_id?: number;
    /** A data-block choice: the configuration and the token of the price shown — never a price. */
    commercial_configuration_id?: number;
    commercial_pricing_token?: string;
    plan_change_timing?: 'immediate' | 'next_cycle';
    priority?: string | null;
    problem?: string | null;
    /** Why a stop was asked for. Required for the two stop types, refused for reactivation. */
    stop_reason?: string | null;
    note?: string | null;
};

export type CommercialPlanOffer = {
    plan: { id: number; key: string; name_ar: string; description: string | null; data_allowance_gb: number | null; is_unlimited: boolean };
    price: { id: number; currency: string; minor_unit_exponent: number; sell_price_minor: number; billing_cycle: string; effective_from: string };
    timing_options: Array<'immediate' | 'next_cycle'>;
};

/** A published data-block configuration at its FINAL price, priced by the server now. */
export type ConfigurationOffer = {
    plan: { id: number; key: string; name_ar: string; description: string | null };
    configuration: { id: number; name_ar: string; label: string; total_data_gb: number; blocks: Array<{ block_size_gb: number; quantity: number }> };
    price: { currency: string; minor_unit_exponent: number; sell_price_minor: number; pricing_token: string };
    timing_options: Array<'immediate' | 'next_cycle'>;
};

export async function fetchCommercialPlanOffers(direction: 'new_activation' | 'plan_change', identifier?: string): Promise<{ enabled: boolean; offers: CommercialPlanOffer[]; configurations: ConfigurationOffer[] }> {
    const { data } = await api.get(`/api/platform/intake/commercial-plans/${direction}`, {
        params: direction === 'plan_change' && identifier ? { identifier_value: identifier } : undefined,
    });
    return {
        enabled: data.enabled === true,
        offers: Array.isArray(data.offers) ? data.offers : [],
        configurations: Array.isArray(data.configurations) ? data.configurations : [],
    };
}

export type CreatedRequest = {
    id: number;
    reference: string | null;
    type: string;
    status: string;
    approval_status: string;
    command_revision?: number;
    created_at?: string | null;
    /**
     * A Supervisor's or Operator's own New Activation waits for THEIR package
     * decision — the web half of the bot's package keyboard. Nothing else
     * approves it and no card goes to anybody.
     */
    awaits_package_decision?: boolean;
};

export async function submitSenderRequest(payload: SenderRequestPayload): Promise<CreatedRequest> {
    const { data } = await api.post('/api/platform/intake/my-requests', payload);

    return data.request as CreatedRequest;
}

/**
 * Commit your own New Activation with the package you chose. The server runs
 * the same trusted commit the bot's package keyboard does, and answers a
 * result: `approved`, or a recoverable refusal (no stock yet, the serial's own
 * status) after which the request stays pending and can be tried again.
 */
export async function commitActivationPackage(
    id: number,
    revision: number,
    activationPackage: ActivationPackage,
): Promise<{ result: string; request: CreatedRequest | null }> {
    const { data } = await api.post(`/api/platform/intake/my-requests/${id}/activation-package`, {
        package: activationPackage,
        revision,
    });

    return { result: String(data?.result ?? ''), request: (data?.request ?? null) as CreatedRequest | null };
}
