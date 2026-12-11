import { api } from './client';
import {
    normalizeAssignedUsers,
    normalizeCapabilities,
    normalizeIntake,
    normalizeMasterDataDetail,
    normalizeRecord,
    type AssignedUsers,
    type ClassificationIntakeConfig,
    type IntakeOperatorRow,
    type IntakeSenderRow,
    type MasterDataCapabilities,
    type MasterDataDetail,
    type MasterDataLevel,
    type MasterDataRecord,
} from './masterDataContract';
import type { PaginationMeta } from './accounts';

/**
 * Hierarchy administration API.
 *
 * Every response that reaches React goes through a normalizer from
 * ./masterDataContract first, so components receive a total shape and no
 * component has to defend itself with optional chaining. The types live there
 * too and are re-exported here, so existing imports keep working.
 */
export {
    normalizeAssignedUsers,
    normalizeCapabilities,
    normalizeIntake,
    normalizeMasterDataDetail,
    normalizePublicCode,
    normalizeRecord,
    summarizeAssignedEntities,
    isDisplayablePublicCode,
    INVALID_DETAIL_PAYLOAD,
} from './masterDataContract';
export type {
    AssignedEntity,
    AssignedUser,
    AssignedUsers,
    ClassificationIntakeConfig,
    IntakeGroupConfig,
    IntakeOperatorRow,
    IntakeSenderRow,
    IntakeSupervisorRow,
    MasterDataCapabilities,
    MasterDataChild,
    MasterDataDetail,
    MasterDataLevel,
    MasterDataRecord,
} from './masterDataContract';

/**
 * The list endpoint's page. It stays here rather than in the contract module
 * because it needs the shared pagination shape, and the contract module is
 * kept import-free so it can be compiled and run on its own by the normalizer
 * tests.
 */
export type MasterDataListPage = {
    items: MasterDataRecord[];
    meta: PaginationMeta;
    capabilities: MasterDataCapabilities;
};

export type MasterDataFilters = {
    search?: string;
    is_active?: boolean;
    classification_id?: number;
    entity_id?: number;
    page?: number;
    per_page?: number;
};

export type MasterDataWritePayload = {
    name: string;
    short_name?: string | null;
    code?: string | null;
    classification_id?: number;
    entity_id?: number;
    /**
     * Classifications only. The server ignores it at the other two levels
     * rather than storing a setting they do not have.
     */
    telegram_show_entity_names?: boolean;
    /** Classifications only, and on edit: whether New Activation asks «رقم الكتاب». */
    new_activation_book_number_enabled?: boolean;
};

const BASE = '/api/accounts/master-data/admin';

export async function listMasterData(level: MasterDataLevel, filters: MasterDataFilters = {}): Promise<MasterDataListPage> {
    const { data } = await api.get(`${BASE}/${level}`, { params: filters });

    return {
        items: (Array.isArray(data?.items) ? (data.items as MasterDataRecord[]) : [])
            .map((item) => normalizeRecord(item, level)),
        meta: data?.meta,
        capabilities: normalizeCapabilities(data?.capabilities),
    };
}

export async function getMasterDataRecord(level: MasterDataLevel, id: number): Promise<MasterDataDetail> {
    const { data } = await api.get(`${BASE}/${level}/${id}`);

    return normalizeMasterDataDetail(data, level);
}

/**
 * Note what the payload cannot carry: there is no `public_code` field on
 * `MasterDataWritePayload`, so no form can offer one and no caller can send
 * one. The server issues it and returns it here.
 */
export async function createMasterDataRecord(level: MasterDataLevel, payload: MasterDataWritePayload): Promise<MasterDataRecord> {
    const { data } = await api.post(`${BASE}/${level}`, payload);
    return normalizeRecord(data?.record, level);
}

export async function updateMasterDataRecord(
    level: MasterDataLevel,
    id: number,
    payload: Partial<MasterDataWritePayload>,
): Promise<MasterDataRecord> {
    const { data } = await api.patch(`${BASE}/${level}/${id}`, payload);
    return normalizeRecord(data?.record, level);
}

export async function setMasterDataStatus(level: MasterDataLevel, id: number, isActive: boolean): Promise<MasterDataRecord> {
    const { data } = await api.post(`${BASE}/${level}/${id}/status`, { is_active: isActive });
    return normalizeRecord(data?.record, level);
}

export async function assignUserToRecord(level: MasterDataLevel, id: number, userId: number): Promise<AssignedUsers> {
    const { data } = await api.post(`${BASE}/${level}/${id}/users`, { user_id: userId });

    return normalizeAssignedUsers(data?.users);
}

export async function revokeUserFromRecord(level: MasterDataLevel, id: number, userId: number): Promise<AssignedUsers> {
    const { data } = await api.delete(`${BASE}/${level}/${id}/users`, { data: { user_id: userId } });

    return normalizeAssignedUsers(data?.users);
}

/**
 * Let this Entity route to a Place, or bring back a link it retired.
 *
 * Returns nothing useful: the caller reloads the record, because the change
 * moves both the children list and the share picker and rebuilding either from
 * a single row here is how the two drift apart.
 */
export async function linkPlaceToEntity(entityId: number, placeId: number): Promise<void> {
    await api.post(`${BASE}/entities/${entityId}/places`, { distribution_place_id: placeId });
}

/** Stop this Entity routing to a Place. The Place itself is untouched. */
export async function unlinkPlaceFromEntity(entityId: number, placeId: number): Promise<void> {
    await api.delete(`${BASE}/entities/${entityId}/places/${placeId}`);
}

export type AssignableUser = { id: number; name: string; email: string; role: string };

export async function listAssignableUsers(search = ''): Promise<AssignableUser[]> {
    const { data } = await api.get(`${BASE}/users/options`, { params: { search } });

    return Array.isArray(data?.options) ? (data.options as AssignableUser[]) : [];
}

// ---------------------------------------------------------------------------
// Telegram intake configuration owned by a classification.
//
// These are the only endpoints the client uses for it. Each answers with the
// whole refreshed configuration, so a caller never has to reconcile state by
// hand after a change.
// ---------------------------------------------------------------------------

const INTAKE = `${BASE}/classifications`;

type ClassificationIntakeConfigResult = ClassificationIntakeConfig;

/**
 * Intake writes always answer with the refreshed configuration, so normalize it
 * once here rather than in each caller.
 *
 * A successful write that answers without a configuration is a contract break,
 * not an empty section — it surfaces as an error instead of silently blanking
 * the panel the operator was just editing.
 */
async function intakeResult(promise: Promise<{ data: unknown }>): Promise<ClassificationIntakeConfigResult> {
    const { data } = await promise;
    const intake = normalizeIntake((data as { intake?: unknown } | null)?.intake);
    if (intake === null) {
        throw new Error('invalid_intake_payload');
    }

    return intake;
}

export async function setClassificationIntakeGroup(id: number, groupId: number | null): Promise<ClassificationIntakeConfigResult> {
    return intakeResult(api.post(`${INTAKE}/${id}/intake-group`, { intake_group_id: groupId }));
}

export async function attachClassificationSender(id: number, senderId: number): Promise<ClassificationIntakeConfigResult> {
    return intakeResult(api.post(`${INTAKE}/${id}/senders`, { sender_id: senderId }));
}

export async function detachClassificationSender(id: number, senderId: number): Promise<ClassificationIntakeConfigResult> {
    return intakeResult(api.delete(`${INTAKE}/${id}/senders/${senderId}`));
}

/**
 * `user_id` names somebody the platform already knows and the server derives
 * the name and Telegram id from that account. The typed pair is the deprecated
 * shape, kept for the retired party endpoint.
 */
export async function addClassificationSupervisor(
    id: number,
    payload: { user_id: number } | { name: string; telegram_id: string },
): Promise<ClassificationIntakeConfigResult> {
    return intakeResult(api.post(`${INTAKE}/${id}/supervisors`, payload));
}

export async function updateClassificationSupervisor(
    id: number,
    supervisorId: number,
    payload: { name?: string; telegram_id?: string; is_active?: boolean },
): Promise<ClassificationIntakeConfigResult> {
    return intakeResult(api.patch(`${INTAKE}/${id}/supervisors/${supervisorId}`, payload));
}

export async function disableClassificationSupervisor(id: number, supervisorId: number): Promise<ClassificationIntakeConfigResult> {
    return intakeResult(api.delete(`${INTAKE}/${id}/supervisors/${supervisorId}`));
}

export async function attachClassificationOperator(id: number, operatorId: number): Promise<ClassificationIntakeConfigResult> {
    return intakeResult(api.post(`${INTAKE}/${id}/operators`, { operator_id: operatorId }));
}

export async function detachClassificationOperator(id: number, operatorId: number): Promise<ClassificationIntakeConfigResult> {
    return intakeResult(api.delete(`${INTAKE}/${id}/operators/${operatorId}`));
}

/**
 * Options for the pickers: groups, unassigned senders, internal operators, and
 * the platform users who could become a supervisor here.
 *
 * `assignable_users` is complete — the server excludes only disabled accounts
 * and people who already hold a supervisor record, both of which the write
 * would refuse anyway.
 */
export type IntakeOptions = {
    groups: Array<{ id: number; name: string; telegram_chat_id: string; is_active: boolean }>;
    senders: IntakeSenderRow[];
    operators: IntakeOperatorRow[];
    assignable_users: Array<{ id: number; name: string; email: string; telegram_chat_id: string | null }>;
    /** Active people holding another role, who this page cannot convert. */
    ineligible_user_count: number;
    ineligible_reason: string | null;
};

export async function getClassificationIntakeOptions(id: number): Promise<IntakeOptions> {
    const { data } = await api.get(`${INTAKE}/${id}/intake-options`);
    const options = (data as { options?: Record<string, unknown> } | null)?.options ?? {};

    return {
        groups: Array.isArray(options.groups) ? (options.groups as IntakeOptions['groups']) : [],
        senders: Array.isArray(options.senders) ? (options.senders as IntakeOptions['senders']) : [],
        operators: Array.isArray(options.operators) ? (options.operators as IntakeOptions['operators']) : [],
        assignable_users: Array.isArray(options.assignable_users)
            ? (options.assignable_users as IntakeOptions['assignable_users'])
            : [],
        ineligible_user_count: typeof options.ineligible_user_count === 'number'
            ? options.ineligible_user_count
            : 0,
        ineligible_reason: typeof options.ineligible_reason === 'string' ? options.ineligible_reason : null,
    };
}

/**
 * The classification a retired intake-party id maps to, or null when no
 * deterministic mapping exists.
 */
export async function resolveLegacyIntakePartyTarget(partyId: number): Promise<number | null> {
    const { data } = await api.get(`${BASE}/intake-parties/${partyId}/classification`);
    return data.classification_id ?? null;
}
