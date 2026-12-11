/**
 * The Master Data detail contract, and the one place it is normalized.
 *
 * This module is deliberately free of runtime imports. It holds the types the
 * hierarchy pages consume and the pure functions that turn whatever the server
 * actually sent into a total, predictable shape — so components can render it
 * without a single defensive `?.`, and so the normalizer can be unit-tested
 * without pulling in axios or a DOM.
 *
 * Why this exists: `show()` used to answer `users: []` for a caller who could
 * not administer scope grants. PHP serialises an empty list as a JSON array, so
 * `users.direct` was `undefined`, and `users.direct.length` threw
 * `TypeError: Cannot read properties of undefined (reading 'length')` on all
 * three detail pages. The server now always sends the map; this normalizer is
 * the second line of defence, and the one that keeps a stale bundle or a
 * partially rolled-out backend from reintroducing the same class of crash.
 *
 * It imports nothing at all — not even a type — so it can be compiled and run
 * on its own by `npm run test:contract`.
 */

/** Route segment for each hierarchy level. */
export type MasterDataLevel = 'classifications' | 'entities' | 'distribution-places';

export type MasterDataCapabilities = {
    can_create_classification: boolean;
    can_update_classification: boolean;
    can_deactivate_classification: boolean;
    can_create_entity: boolean;
    can_update_entity: boolean;
    can_deactivate_entity: boolean;
    can_create_distribution_place: boolean;
    can_update_distribution_place: boolean;
    can_deactivate_distribution_place: boolean;
    can_manage_user_grants: boolean;
    /**
     * Deciding which Places an Entity may route to. Place administration, not a
     * permission of its own — the server reuses the same rule.
     */
    can_manage_place_assignments: boolean;
    /**
     * Telegram intake administration. A separate responsibility from the account
     * hierarchy: an entities/places manager does not inherit it, and holding it
     * does not confer scope-grant administration.
     */
    can_manage_group: boolean;
    can_manage_senders: boolean;
    can_manage_supervisors: boolean;
    can_manage_operators: boolean;
    can_view_history: boolean;
};

/** Every capability key, so a missing one defaults to denied rather than undefined. */
const CAPABILITY_KEYS: ReadonlyArray<keyof MasterDataCapabilities> = [
    'can_create_classification',
    'can_update_classification',
    'can_deactivate_classification',
    'can_create_entity',
    'can_update_entity',
    'can_deactivate_entity',
    'can_create_distribution_place',
    'can_update_distribution_place',
    'can_deactivate_distribution_place',
    'can_manage_user_grants',
    'can_manage_place_assignments',
    'can_manage_group',
    'can_manage_senders',
    'can_manage_supervisors',
    'can_manage_operators',
    'can_view_history',
];

/** The Telegram group a classification's requests route to. */
export type IntakeGroupConfig = {
    id: number;
    name: string;
    telegram_chat_id: string;
    thread_new_activation: number | null;
    thread_fault: number | null;
    thread_password_change: number | null;
    thread_violations: number | null;
    is_active: boolean;
};

export type IntakeSenderRow = { id: number; telegram_id: string; label: string | null; is_active: boolean };
/**
 * `is_user_backed` means the name and Telegram id are the linked platform
 * user's, so neither may be edited here — the server refuses it. Only legacy
 * rows with no user keep the manual editor.
 */
export type IntakeSupervisorRow = {
    id: number;
    name: string;
    telegram_id: string;
    is_active: boolean;
    is_user_backed?: boolean;
};
export type IntakeOperatorRow = { id: number; telegram_id: string; name: string | null; is_active: boolean };

/**
 * Everything a classification owns on the Telegram side. This replaced the
 * separate Intake Parties page — the same records, managed where they belong.
 */
export type ClassificationIntakeConfig = {
    group: IntakeGroupConfig | null;
    senders: IntakeSenderRow[];
    supervisors: IntakeSupervisorRow[];
    operators: IntakeOperatorRow[];
    /** Active classification with a group: a request sent now would be routed. */
    routing_ready: boolean;
};

/**
 * One hierarchy record. The optional fields are populated per level:
 * classifications carry entity counts, entities carry their classification,
 * places carry both ancestors.
 */
export type MasterDataRecord = {
    id: number;
    name: string;
    short_name: string | null;
    /** The legacy operator-typed label. Optional, editable, any 32 characters. */
    code: string | null;
    /**
     * The server-issued public identifier. Distribution Places only, and null
     * on a place that has not been backfilled yet.
     *
     * Never sent by the client and never editable — no form writes it, and the
     * server would ignore it if one tried.
     */
    public_code?: string | null;
    is_active: boolean;
    created_by: string | null;
    created_at: string | null;
    accounts_count: number;
    users_count: number;
    entities_count?: number;
    distribution_places_count?: number;
    /**
     * Whether this Classification's branches may be named in Telegram.
     *
     * Classifications only — the key is absent on Entities and Distribution
     * Places, because they have no such setting and an always-false flag would
     * read like one somebody could turn on.
     */
    telegram_show_entity_names?: boolean;
    /** Classifications only: whether New Activation asks «رقم الكتاب» (default off). */
    new_activation_book_number_enabled?: boolean;
    classification_id?: number | null;
    classification_name?: string | null;
    classification_is_active?: boolean | null;
    entity_id?: number | null;
    entity_name?: string | null;
    entity_is_active?: boolean | null;
    /** Current and retired Entity-to-Place relationships. Never inferred from legacy entity_id. */
    assigned_entities?: AssignedEntity[];
};

export type AssignedEntity = {
    id: number;
    name: string;
    is_active: boolean;
    assignment_is_active: boolean;
};

export type MasterDataChild = {
    id: number;
    name: string;
    is_active: boolean;
    accounts_count: number;
    distribution_places_count?: number;
    /** Distribution Place children only; null until backfilled. */
    public_code?: string | null;
    /**
     * Whether this Entity may currently route to the Place — which is not the
     * same fact as `is_active`, the Place's own state.
     *
     * Retiring one branch's use of a shared depot leaves the depot active for
     * everybody else. A page showing only one of the two booleans cannot say
     * which of those happened.
     *
     * Absent from an older backend, where the relationship did not exist and
     * every listed child was one this Entity used.
     */
    assignment_is_active?: boolean;
    /** True when more than one Entity currently routes to this Place. */
    is_shared?: boolean;
};

/** An Entity this Place is not linked to yet, for the picker on the Place's page. */
export type LinkableEntity = {
    id: number;
    name: string;
    /** Whose branch it is: a global manager may link across Classifications. */
    classification_name: string;
};

/** A Place this Entity does not use yet, for the share picker. */
export type ShareablePlace = {
    id: number;
    name: string;
    /** The Entity it was created under, so a shared depot is recognisable. */
    entity_name: string;
};

export type AssignedUser = {
    grant_id: number;
    user_id: number;
    name: string | null;
    email: string | null;
    is_disabled: boolean;
    granted_by: string | null;
    granted_at: string | null;
    source: 'direct' | 'classification' | 'entity';
};

/** Always a map with both lists — never an array, never null. */
export type AssignedUsers = { direct: AssignedUser[]; inherited: AssignedUser[] };

export type MasterDataDetail = {
    record: MasterDataRecord;
    children: MasterDataChild[];
    /**
     * Always a list. Empty means "nothing left to share", which the page words
     * differently from "you may not share" — that one is the capability.
     */
    shareable_places: ShareablePlace[];
    /**
     * The same relationship from the Place's end — Entities this Place could be
     * given. Always a list, and dropped without the capability like
     * `shareable_places`.
     */
    linkable_entities: LinkableEntity[];
    users: AssignedUsers;
    /**
     * True when the caller may not inspect scope-grant holders at all. An empty
     * `users` with this false means the record genuinely has no assignments —
     * a different fact, and one the page words differently.
     */
    users_withheld: boolean;
    /**
     * Classifications only, and only for a caller who may administer intake —
     * it carries Telegram chat and topic ids. null otherwise.
     */
    intake: ClassificationIntakeConfig | null;
    /**
     * True only for a classification whose intake configuration is hidden for
     * permission reasons. An entity or place has no intake configuration at
     * all, so its `intake: null` arrives with this false and the section is not
     * rendered.
     */
    intake_withheld: boolean;
    capabilities: MasterDataCapabilities;
};

/** Thrown when the payload is missing the record itself — a page cannot be drawn from it. */
export const INVALID_DETAIL_PAYLOAD = 'invalid_master_data_detail';

// ---------------------------------------------------------------------------
// Normalizers
// ---------------------------------------------------------------------------

function isPlainObject(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function asArray<T>(value: unknown): T[] {
    return Array.isArray(value) ? (value as T[]) : [];
}

function asBoolean(value: unknown, fallback: boolean): boolean {
    return typeof value === 'boolean' ? value : fallback;
}

/** Exactly six characters from the approved alphabet — `I`, `O`, `0`, `1` excluded. */
const PUBLIC_CODE_PATTERN = /^[A-HJ-NP-Z2-9]{6}$/;

/**
 * A public code, or null.
 *
 * Null for every unusable input: absent (a legacy or partially deployed
 * payload), null, an empty string, a number, an object, and — importantly — a
 * malformed string. A six-character value the server should never have sent is
 * not rendered as though it were an identifier somebody can quote; it reads as
 * "no code yet", which is the safe direction to fail in.
 *
 * This does *not* uppercase or trim. Normalisation belongs at the resolution
 * boundary on the server, where it decides what a person typed. Here the value
 * has already been issued, so anything non-canonical is a defect to surface,
 * not damage to paper over — the display would otherwise disagree with what
 * `places:verify-public-codes` says about the same row.
 */
export function normalizePublicCode(raw: unknown): string | null {
    return typeof raw === 'string' && PUBLIC_CODE_PATTERN.test(raw) ? raw : null;
}

/** Whether a value may be offered for copying. Same rule, named for the caller. */
export function isDisplayablePublicCode(raw: unknown): raw is string {
    return normalizePublicCode(raw) !== null;
}

/**
 * A capability the server did not send is denied, not granted.
 *
 * These flags only decide whether a control is drawn; the server refuses the
 * call regardless. Defaulting them to false means an unexpected payload hides
 * buttons rather than offering ones that would 403.
 */
export function normalizeCapabilities(raw: unknown): MasterDataCapabilities {
    const source = isPlainObject(raw) ? raw : {};
    const capabilities = {} as MasterDataCapabilities;
    for (const key of CAPABILITY_KEYS) {
        capabilities[key] = asBoolean(source[key], false);
    }

    return capabilities;
}

/**
 * The users map, whatever arrived.
 *
 * `[]`, `null`, `undefined` and a malformed object all collapse to the same
 * empty map. An array is explicitly not a valid map — that is the exact input
 * that produced the production crash.
 */
export function normalizeAssignedUsers(raw: unknown): AssignedUsers {
    if (!isPlainObject(raw)) {
        return { direct: [], inherited: [] };
    }

    return {
        direct: asArray<AssignedUser>(raw.direct),
        inherited: asArray<AssignedUser>(raw.inherited),
    };
}

/**
 * One record, with its public code made total.
 *
 * Everything else is passed through unchanged — this is not the place to start
 * validating the whole hierarchy shape, and widening it would change what every
 * existing page receives. Only the newly added field is normalized, so a
 * payload from a backend that predates it reads as `public_code: null` rather
 * than `undefined`.
 *
 * The key is added for Entities and Distribution Places. Both identifiers are
 * canonical server-issued routing codes; Classifications do not carry one.
 */
export function normalizeRecord(raw: unknown, level: MasterDataLevel): MasterDataRecord {
    const record = (isPlainObject(raw) ? raw : {}) as unknown as MasterDataRecord;
    if (!['entities', 'distribution-places'].includes(level)) {
        return record;
    }

    return {
        ...record,
        public_code: normalizePublicCode((record as { public_code?: unknown }).public_code),
        ...(level === 'distribution-places'
            ? { assigned_entities: asArray<AssignedEntity>((record as { assigned_entities?: unknown }).assigned_entities) }
            : {}),
    };
}

/** Compact, assignment-backed preview for the Distribution Places list. */
export function summarizeAssignedEntities(assignments: AssignedEntity[], total?: number, limit = 3): {
    names: string[];
    total: number;
    remaining: number;
} {
    const current = assignments.filter((assignment) => assignment.assignment_is_active);
    const names = current.slice(0, limit).map((assignment) => assignment.name);
    const authoritativeTotal = typeof total === 'number' && total >= 0 ? total : current.length;

    return {
        names,
        total: authoritativeTotal,
        remaining: Math.max(0, authoritativeTotal - names.length),
    };
}

/**
 * The same rule applies to child rows: Classification children are Entities,
 * and Entity children are Distribution Places, so both levels carry codes.
 */
function normalizeChild(raw: MasterDataChild, level: MasterDataLevel): MasterDataChild {
    if (!['classifications', 'entities'].includes(level)) {
        return raw;
    }

    return { ...raw, public_code: normalizePublicCode((raw as { public_code?: unknown }).public_code) };
}

/** The intake block, with each of its collections made total. */
export function normalizeIntake(raw: unknown): ClassificationIntakeConfig | null {
    if (!isPlainObject(raw)) {
        return null;
    }

    return {
        group: isPlainObject(raw.group) ? (raw.group as IntakeGroupConfig) : null,
        senders: asArray<IntakeSenderRow>(raw.senders),
        supervisors: asArray<IntakeSupervisorRow>(raw.supervisors),
        operators: asArray<IntakeOperatorRow>(raw.operators),
        routing_ready: asBoolean(raw.routing_ready, false),
    };
}

/**
 * Turns a raw detail payload into a total `MasterDataDetail`.
 *
 * Two behaviours are worth calling out.
 *
 * The withheld flags fall back to the server's own rule when they are absent,
 * which is what a bundle newer than its backend sees during a rolling deploy:
 * `users_withheld` becomes "the caller cannot manage grants", and
 * `intake_withheld` becomes "this is a classification, intake is missing, and
 * the caller cannot manage it". So an older backend still renders correctly
 * instead of claiming a section is empty when it was filtered.
 *
 * And a contradictory payload fails closed: if the server says a section is
 * withheld, its contents are dropped here even if some were sent. Withheld
 * means the viewer does not see it, whatever else the payload claims.
 */
export function normalizeMasterDataDetail(raw: unknown, level: MasterDataLevel): MasterDataDetail {
    if (!isPlainObject(raw) || !isPlainObject(raw.record)) {
        throw new Error(INVALID_DETAIL_PAYLOAD);
    }

    const capabilities = normalizeCapabilities(raw.capabilities);
    const intake = normalizeIntake(raw.intake);

    const usersWithheld = asBoolean(raw.users_withheld, !capabilities.can_manage_user_grants);
    const intakeWithheld = asBoolean(
        raw.intake_withheld,
        level === 'classifications' && intake === null && !capabilities.can_manage_group,
    );

    return {
        record: normalizeRecord(raw.record, level),
        children: asArray<MasterDataChild>(raw.children).map((child) => normalizeChild(child, level)),
        // Fails closed with the capability, like the two withheld flags above:
        // a payload that offers options to somebody who may not act on them is
        // contradictory, and the safe reading is the one that shows less.
        shareable_places: capabilities.can_manage_place_assignments
            ? asArray<ShareablePlace>(raw.shareable_places)
            : [],
        linkable_entities: capabilities.can_manage_place_assignments
            ? asArray<LinkableEntity>(raw.linkable_entities)
            : [],
        users: usersWithheld ? { direct: [], inherited: [] } : normalizeAssignedUsers(raw.users),
        users_withheld: usersWithheld,
        intake: intakeWithheld ? null : intake,
        intake_withheld: intakeWithheld,
        capabilities,
    };
}
