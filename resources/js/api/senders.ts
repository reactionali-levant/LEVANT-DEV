import { api } from './client';
import type { UserRole } from './client';

/**
 * The sender workspace (`المرسلون`).
 *
 * Deliberately separate from `intake.ts`, which drives the admin allow-list
 * screen. That page edits Telegram rows; this one manages people — a platform
 * user, the entity they file from, and the chat they answer to, which the
 * server keeps in agreement.
 *
 * Nothing here decides anything. The scope, the capabilities and every refusal
 * come from the server: a supervisor's classification is fixed there, a forged
 * entity is rejected there, and these types only describe what comes back.
 */

export type SenderStatus =
    | 'unlinked'
    | 'disabled'
    | 'awaiting_entity'
    | 'invited'
    | 'bot_only'
    | 'no_access'
    | 'awaiting_two_factor'
    | 'active';

export interface SenderHierarchyRef {
    id: number;
    name: string;
}

export interface SenderPlatformUser {
    id: number;
    name: string;
    email: string;
    role: UserRole;
    is_disabled: boolean;
    /** Whether a password has been set — never the password or its hash. */
    has_password: boolean;
    /** Whether TOTP is enrolled — never the secret or a recovery code. */
    has_two_factor: boolean;
    /**
     * Whether an invitation is genuinely outstanding for this address.
     *
     * Stated by the server rather than inferred from `has_password`. Reading a
     * missing password as a pending invitation is what labelled bot-only
     * senders «دعوة مُرسَلة» — a link nobody had sent them.
     */
    has_pending_invite: boolean;
    last_login_at: string | null;
}

export interface SenderRecord {
    id: number;
    label: string;
    is_active: boolean;
    telegram_linked: boolean;
    /** Null while no chat is bound; the server never sends its placeholder. */
    telegram_id: string | null;
    classification: SenderHierarchyRef | null;
    /**
     * The single entity the Telegram row itself names.
     *
     * One of `entities`, not the whole answer. Kept because the readiness
     * verifier and the older screens still read it.
     */
    entity: SenderHierarchyRef | null;
    /**
     * Every branch this sender may file for.
     *
     * A sender may cover several. Rendering only `entity` would tell an
     * administrator there is one while the bot is about to offer two — and
     * would make an addition look like it did nothing.
     */
    entities: SenderEntityRef[];
    user: SenderPlatformUser | null;
    status: SenderStatus;
}

export interface SenderEntityRef extends SenderHierarchyRef {
    /**
     * A grant on a deactivated branch is listed rather than hidden. It is a
     * state an administrator has to be able to see and undo, not one to
     * discover when the bot stops offering anything.
     */
    is_active: boolean;
    classification: SenderHierarchyRef | null;
}

export interface PendingSenderInvitation {
    invite_id: number;
    email: string;
    name: string | null;
    expires_at: string | null;
    is_expired: boolean;
    classification: SenderHierarchyRef | null;
    entity: SenderHierarchyRef | null;
    entities: SenderHierarchyRef[];
}

/**
 * Server-computed booleans, not permission names.
 *
 * The page renders buttons from these and never learns which rule produced
 * them. Hiding a button is a courtesy; the server refuses the call regardless.
 */
export interface SenderCapabilities {
    can_invite: boolean;
    can_assign_entity: boolean;
    can_link_user: boolean;
    can_link_telegram: boolean;
    can_unlink_telegram: boolean;
    can_disable: boolean;
    can_reactivate: boolean;
    can_resend_invite: boolean;
    can_choose_classification: boolean;
    can_add_entity: boolean;
    can_remove_entity: boolean;
    can_sync_entities: boolean;
    can_view_details: boolean;
    can_delete: boolean;
}

export interface SenderListResponse {
    senders: SenderRecord[];
    pending_invitations: PendingSenderInvitation[];
    capabilities: SenderCapabilities;
    scope: {
        classification_id: number | null;
        /** True for a supervisor: its classification is decided server-side. */
        is_fixed: boolean;
    };
}

export interface SenderHierarchy {
    classifications: SenderHierarchyRef[];
    entities: Array<SenderHierarchyRef & { classification_id: number }>;
    is_fixed: boolean;
}

export interface SenderInvitePayload {
    email: string;
    name?: string | null;
    entity_ids: number[];
    /** Sent by an admin or employee; ignored for a supervisor. */
    classification_id?: number | null;
    telegram_chat_id?: string | null;
}

export interface SenderInviteResult {
    invite: { id: number; email: string; expires_at: string | null };
    /** Shown once, to the inviter. Never listed and never stored here. */
    accept_url: string;
}

export async function listSenders(params: {
    search?: string;
    classification_id?: number;
    entity_id?: number;
    is_active?: boolean;
} = {}): Promise<SenderListResponse> {
    const { data } = await api.get<SenderListResponse>('/api/platform/intake/senders', { params });
    return data;
}

export async function getSenderHierarchy(): Promise<SenderHierarchy> {
    const { data } = await api.get<SenderHierarchy>('/api/platform/intake/senders/hierarchy');
    return data;
}

export async function inviteSender(payload: SenderInvitePayload): Promise<SenderInviteResult> {
    const { data } = await api.post<SenderInviteResult>('/api/platform/intake/senders/invite', payload);
    return data;
}

/** Somebody who already has an account and could be given a branch. */
export type EligibleUser = {
    id: number;
    name: string;
    email: string;
    already_sender: boolean;
    entity_count: number;
};

/**
 * The existing-user selector.
 *
 * Server-side search on purpose: the endpoint answers only users who could
 * actually be added, only for a term, and only 25 of them. The page never holds
 * a copy of the user table.
 */
export async function searchEligibleSenderUsers(search: string): Promise<EligibleUser[]> {
    const { data } = await api.get<{ users: EligibleUser[] }>(
        '/api/platform/intake/senders/eligible-users',
        { params: { search } },
    );
    return data.users;
}

export type AddExistingSenderResult = {
    sender: SenderRecord;
    added_entity_ids: number[];
    already_present: boolean;
};

/** Give an existing account access to one or more branches, without inviting. */
export async function addSenderFromUser(payload: {
    user_id: number;
    entity_ids: number[];
    classification_id: number | null;
}): Promise<AddExistingSenderResult> {
    const { data } = await api.post<AddExistingSenderResult>(
        '/api/platform/intake/senders/from-user',
        payload,
    );
    return data;
}

export async function resendSenderInvite(inviteId: number): Promise<SenderInviteResult> {
    const { data } = await api.post<SenderInviteResult>(
        `/api/platform/intake/senders/invites/${inviteId}/resend`,
    );
    return data;
}

/**
 * Set the sender's branches to exactly this one.
 *
 * Destructive: every other grant is deleted. Correct for moving somebody who
 * covers one branch to a different one, wrong for adding a second — use
 * `addSenderEntity` for that.
 */
export async function assignSenderEntity(senderId: number, entityId: number): Promise<SenderRecord> {
    const { data } = await api.post<{ sender: SenderRecord }>(
        `/api/platform/intake/senders/${senderId}/entity`,
        { entity_id: entityId },
    );
    return data.sender;
}

/** Add one branch, leaving the ones they already hold. */
export async function addSenderEntity(senderId: number, entityId: number): Promise<SenderRecord> {
    const { data } = await api.post<{ sender: SenderRecord }>(
        `/api/platform/intake/senders/${senderId}/entities`,
        { entity_id: entityId },
    );
    return data.sender;
}

/** Take one branch away, leaving the rest. Effective on the next message. */
export async function removeSenderEntity(senderId: number, entityId: number): Promise<SenderRecord> {
    const { data } = await api.delete<{ sender: SenderRecord }>(
        `/api/platform/intake/senders/${senderId}/entities/${entityId}`,
    );
    return data.sender;
}

export async function syncSenderEntities(senderId: number, entityIds: number[]): Promise<SenderRecord> {
    const { data } = await api.put<{ sender: SenderRecord }>(
        `/api/platform/intake/senders/${senderId}/entities`,
        { entity_ids: entityIds },
    );
    return data.sender;
}

export async function linkSenderUser(senderId: number, userId: number): Promise<SenderRecord> {
    const { data } = await api.post<{ sender: SenderRecord }>(
        `/api/platform/intake/senders/${senderId}/link-user`,
        { user_id: userId },
    );
    return data.sender;
}

export async function linkSenderTelegram(senderId: number, chatId: string): Promise<SenderRecord> {
    const { data } = await api.post<{ sender: SenderRecord }>(
        `/api/platform/intake/senders/${senderId}/telegram`,
        { telegram_chat_id: chatId },
    );
    return data.sender;
}

export async function unlinkSenderTelegram(senderId: number): Promise<SenderRecord> {
    const { data } = await api.delete<{ sender: SenderRecord }>(
        `/api/platform/intake/senders/${senderId}/telegram`,
    );
    return data.sender;
}

export async function setSenderActive(senderId: number, isActive: boolean): Promise<SenderRecord> {
    const { data } = await api.post<{ sender: SenderRecord }>(
        `/api/platform/intake/senders/${senderId}/active`,
        { is_active: isActive },
    );
    return data.sender;
}

export interface DeletionImpact {
    person: { id: number; name: string; email: string | null };
    can_hard_delete: boolean;
    blockers: Array<{ type: string; count: number }>;
    removes: string[];
}

export async function getSenderDeletionImpact(senderId: number): Promise<DeletionImpact> {
    const { data } = await api.get<{ impact: DeletionImpact }>(
        `/api/platform/intake/senders/${senderId}/deletion-impact`,
    );
    return data.impact;
}

export async function deleteSender(senderId: number): Promise<void> {
    await api.delete(`/api/platform/intake/senders/${senderId}`);
}

/* ---- supervisor identities (delegable by permission) ------------------------ */

export interface SupervisorIdentityRecord {
    id: number;
    name: string;
    is_active: boolean;
    telegram_id: string | null;
    telegram_linked: boolean;
    classification: SenderHierarchyRef | null;
    user: SenderPlatformUser | null;
    /** Whether this record has been matched to a platform user yet. */
    is_resolved: boolean;
}

export interface SupervisorIdentityListResponse {
    supervisors: SupervisorIdentityRecord[];
    pending_invitations: Array<{
        invite_id: number;
        email: string;
        name: string | null;
        expires_at: string | null;
        classification: SenderHierarchyRef | null;
    }>;
    /**
     * The Classifications this person may choose for a Supervisor — empty
     * unless they may choose one. Served with the page because the master-data
     * option list is bounded by the reader's account scope, which is a
     * different question.
     */
    available_classifications: SenderHierarchyRef[];
    capabilities: {
        can_invite: boolean;
        can_link_user: boolean;
        can_resend_invite: boolean;
        can_link_telegram: boolean;
        can_unlink_telegram: boolean;
        can_disable: boolean;
        can_reactivate: boolean;
        can_edit_classification: boolean;
        can_view_details: boolean;
        can_delete: boolean;
    };
}

export async function listSupervisorIdentities(): Promise<SupervisorIdentityListResponse> {
    const { data } = await api.get<SupervisorIdentityListResponse>(
        '/api/platform/admin/intake/supervisor-identities',
    );
    return data;
}

export async function inviteSupervisor(payload: {
    email: string;
    name?: string | null;
    classification_id: number;
    telegram_chat_id?: string | null;
    intake_party_supervisor_id?: number | null;
}): Promise<SenderInviteResult> {
    const { data } = await api.post<SenderInviteResult>(
        '/api/platform/admin/intake/supervisor-identities/invite',
        payload,
    );
    return data;
}

export async function linkSupervisorUser(supervisorId: number, userId: number): Promise<void> {
    await api.post(
        `/api/platform/admin/intake/supervisor-identities/${supervisorId}/link-user`,
        { user_id: userId },
    );
}

export async function linkSupervisorTelegram(supervisorId: number, chatId: string): Promise<void> {
    await api.post(`/api/platform/admin/intake/supervisor-identities/${supervisorId}/telegram`, {
        telegram_chat_id: chatId,
    });
}

export async function unlinkSupervisorTelegram(supervisorId: number): Promise<void> {
    await api.delete(`/api/platform/admin/intake/supervisor-identities/${supervisorId}/telegram`);
}

export async function setSupervisorActive(supervisorId: number, isActive: boolean): Promise<void> {
    await api.post(`/api/platform/admin/intake/supervisor-identities/${supervisorId}/active`, {
        is_active: isActive,
    });
}

export async function assignSupervisorClassification(supervisorId: number, classificationId: number): Promise<void> {
    await api.put(`/api/platform/admin/intake/supervisor-identities/${supervisorId}/classification`, {
        classification_id: classificationId,
    });
}

export async function getSupervisorDeletionImpact(supervisorId: number): Promise<DeletionImpact> {
    const { data } = await api.get<{ impact: DeletionImpact }>(
        `/api/platform/admin/intake/supervisor-identities/${supervisorId}/deletion-impact`,
    );
    return data.impact;
}

export async function deleteSupervisor(supervisorId: number): Promise<void> {
    await api.delete(`/api/platform/admin/intake/supervisor-identities/${supervisorId}`);
}
