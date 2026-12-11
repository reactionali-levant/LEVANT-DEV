/**
 * The «جهاتي ومواقعي» payload, and the one place it is normalized.
 *
 * Import-free on purpose, like the other contract modules: it can be compiled
 * and run on its own by `npm run test:contract`, with no axios and no DOM.
 *
 * The rule this module exists to hold: a sender's page renders the branches the
 * server says are theirs, and nothing the client could have influenced. The
 * request form does now send an entity id — it has to, because a Place may
 * serve several branches and the id is the only thing that says which one a
 * request is for — and that id is a *choice among what the server sent*, not a
 * claim the client invents. It is re-authorised against live grants before
 * anything is written, so a tampered one is refused rather than honoured.
 *
 * Everything fails closed. A malformed payload becomes no branches at all,
 * which renders as a setup-error state rather than as somebody else's data or
 * a crash.
 */

/** Exactly six characters from the approved alphabet — `I`, `O`, `0`, `1` excluded. */
const PUBLIC_CODE_PATTERN = /^[A-HJ-NP-Z2-9]{6}$/;

export type SenderPlace = {
    id: number;
    name: string;
    /** Null until the Phase 5 backfill has run, or if the value is malformed. */
    public_code: string | null;
    is_active: boolean;
};

export type SenderEntityPayload = {
    entity: { name: string; is_active: boolean };
    classification: { name: string };
    places: SenderPlace[];
    capabilities: { can_submit_request: boolean };
};

/** One branch a sender may file for, with the places inside it. */
export type SenderBranch = {
    id: number;
    name: string;
    /** The code the bot would accept. Null until the backfill has run. */
    public_code: string | null;
    is_active: boolean;
    /**
     * `asks_book_number`: a New Activation here asks «رقم الكتاب». For drawing
     * the form's control only — the server decides again on submit. `id` is
     * null when the server did not send a usable one; such a branch is never
     * inside a chosen Classification.
     */
    classification: { id: number | null; name: string; asks_book_number: boolean };
    places: SenderPlace[];
};

/** One Classification an Operator files inside. */
export type SenderClassification = { id: number; name: string };

/** Version is an immutable server copy identifier: changing approved text requires a new version. */
export type ActivationNotice = { version: string; text: string; accept_label: string; cancel_label: string };

/** Display the server-approved text verbatim; an unreadable notice grants nothing. */
export function normalizeActivationNotice(raw: unknown): ActivationNotice | null {
    if (!isPlainObject(raw)) return null;
    for (const field of ['version', 'text', 'accept_label', 'cancel_label']) {
        if (typeof raw[field] !== 'string' || raw[field].trim() === '') return null;
    }
    return { version: raw.version as string, text: raw.text as string,
        accept_label: raw.accept_label as string, cancel_label: raw.cancel_label as string };
}

/** The button accepts precisely the notice currently visible, never an old render. */
export function activationNoticeMatches(shown: ActivationNotice | null, current: ActivationNotice | null | undefined): boolean {
    return shown !== null && current != null && shown.version === current.version && shown.text === current.text
        && shown.accept_label === current.accept_label && shown.cancel_label === current.cancel_label;
}

/**
 * Did the server refuse the acknowledgement itself — the page accepted a
 * notice version that is no longer current (or sent none)?
 *
 * Only a page reload fetches the current notice, so this is worded apart from
 * the form's own refusals: the generic 422 sentence («القيمة المختارة غير
 * صالحة.») named no field the person could correct, and every retry showed and
 * accepted the same old notice again.
 */
export function refusesActivationNotice(code: unknown, errors: unknown): boolean {
    return code === 'validation_error' && isPlainObject(errors) && Object.prototype.hasOwnProperty.call(errors, 'activation_notice_version');
}

export type SenderBranchesPayload = {
    activation_notice?: ActivationNotice | null;
    entities: SenderBranch[];
    /**
     * The Classifications an Operator files inside (owner, 2026-10-21), in the
     * bot's order: two or more is a question asked before the branch, one is
     * selected for them. None for a Sender or a Supervisor, whose branch
     * decides the Classification as it always has.
     */
    classifications: SenderClassification[];
    capabilities: { can_submit_request: boolean };
};

/** The three request types the platform has. This adds none. */
/**
 * Every request type a sender may file.
 *
 * The two stops are separate entries and stay separate. They ask the same
 * questions and mean different things — ending a subscription against pausing
 * one — and the person working the queue has to be able to tell them apart.
 */
export const SENDER_REQUEST_TYPES = [
    'new_activation',
    'plan_change',
    'fault',
    'password_change',
    'device_stop',
    'device_temporary_stop',
    'stopped_device_reactivation',
] as const;

/** The types that ask why, and the ones that do not. */
export const STOP_REQUEST_TYPES = ['device_stop', 'device_temporary_stop'] as const;

export function requiresStopReason(type: string): boolean {
    return (STOP_REQUEST_TYPES as readonly string[]).includes(type);
}

/**
 * The types filed against an account that already exists.
 *
 * They choose no destination. The account row holds the Classification, Entity
 * and Distribution Place, and the server reads them off it — so the form must
 * not offer a branch or a place picker for these, and must not send one. A
 * client that can send a destination is a client that can send the wrong one.
 */
export const EXISTING_ACCOUNT_REQUEST_TYPES = [
    'plan_change',
    'fault',
    'password_change',
    'device_stop',
    'device_temporary_stop',
    'stopped_device_reactivation',
] as const;

export function isExistingAccountRequest(type: string): boolean {
    return (EXISTING_ACCOUNT_REQUEST_TYPES as readonly string[]).includes(type);
}

export type SenderRequestType = (typeof SENDER_REQUEST_TYPES)[number];

export function isSenderRequestType(value: unknown): value is SenderRequestType {
    return typeof value === 'string' && (SENDER_REQUEST_TYPES as readonly string[]).includes(value);
}

function isPlainObject(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function asString(value: unknown): string {
    return typeof value === 'string' ? value : '';
}

function asBoolean(value: unknown, fallback: boolean): boolean {
    return typeof value === 'boolean' ? value : fallback;
}

/**
 * A public code, or null.
 *
 * Same rule as the Master Data pages: the client never repairs a code. It is
 * not uppercased and not trimmed, because normalisation belongs at the
 * resolution boundary on the server — showing a malformed value as though it
 * were issued would let a sender copy something that will be refused.
 */
export function normalizeSenderPublicCode(raw: unknown): string | null {
    return typeof raw === 'string' && PUBLIC_CODE_PATTERN.test(raw) ? raw : null;
}

/** Whether a value may be offered for copying. Same rule, named for the caller. */
export function isCopyablePublicCode(raw: unknown): raw is string {
    return normalizeSenderPublicCode(raw) !== null;
}

/**
 * One place row, made total.
 *
 * A row without a usable id is dropped rather than rendered: it cannot be
 * selected in the request form, and an entry that does nothing when clicked is
 * worse than an entry that is not there.
 */
function normalizePlace(raw: unknown): SenderPlace | null {
    if (!isPlainObject(raw)) {
        return null;
    }
    const id = typeof raw.id === 'number' && Number.isFinite(raw.id) ? raw.id : null;
    if (id === null) {
        return null;
    }

    return {
        id,
        name: asString(raw.name),
        public_code: normalizeSenderPublicCode(raw.public_code),
        is_active: asBoolean(raw.is_active, true),
    };
}

/**
 * The whole «جهتي» payload.
 *
 * Note what a malformed payload produces: an entity with no name and no
 * places, and `can_submit_request: false`. Nothing is guessed and no capability
 * is granted by omission.
 */
export function normalizeSenderEntity(raw: unknown): SenderEntityPayload {
    const source = isPlainObject(raw) ? raw : {};
    const entity = isPlainObject(source.entity) ? source.entity : {};
    const classification = isPlainObject(source.classification) ? source.classification : {};
    const capabilities = isPlainObject(source.capabilities) ? source.capabilities : {};

    return {
        entity: {
            name: asString(entity.name),
            is_active: asBoolean(entity.is_active, false),
        },
        classification: { name: asString(classification.name) },
        places: (Array.isArray(source.places) ? source.places : [])
            .map(normalizePlace)
            .filter((place): place is SenderPlace => place !== null),
        capabilities: {
            // A capability the server did not send is denied, not granted.
            can_submit_request: asBoolean(capabilities.can_submit_request, false),
        },
    };
}

/** True when the payload describes an entity the page can actually draw. */
export function hasUsableEntity(payload: SenderEntityPayload): boolean {
    return payload.entity.name !== '';
}

/**
 * The places a sender may pick when filing.
 *
 * Active, and carrying a code. A place with no code yet cannot be named by
 * code, and offering it would produce a refusal the sender cannot act on.
 */
export function selectablePlaces(payload: SenderEntityPayload): SenderPlace[] {
    return payload.places.filter((place) => place.is_active && place.public_code !== null);
}

/**
 * One branch, made total.
 *
 * Dropped without an id, like a place: the request form sends the id, and a
 * branch that cannot be sent is a branch that does nothing when chosen.
 */
function normalizeBranch(raw: unknown): SenderBranch | null {
    if (!isPlainObject(raw)) {
        return null;
    }
    const id = typeof raw.id === 'number' && Number.isFinite(raw.id) ? raw.id : null;
    if (id === null) {
        return null;
    }
    const classification = isPlainObject(raw.classification) ? raw.classification : {};

    return {
        id,
        name: asString(raw.name),
        public_code: normalizeSenderPublicCode(raw.public_code),
        is_active: asBoolean(raw.is_active, true),
        classification: {
            id: typeof classification.id === 'number' && Number.isInteger(classification.id) ? classification.id : null,
            name: asString(classification.name),
            asks_book_number: asBoolean(classification.asks_book_number, false),
        },
        places: (Array.isArray(raw.places) ? raw.places : [])
            .map(normalizePlace)
            .filter((place): place is SenderPlace => place !== null),
    };
}

/** One Classification choice, made total — dropped without an id, like a branch. */
function normalizeClassification(raw: unknown): SenderClassification | null {
    if (!isPlainObject(raw) || typeof raw.id !== 'number' || !Number.isInteger(raw.id)) {
        return null;
    }

    return { id: raw.id, name: asString(raw.name) };
}

/**
 * The whole «جهاتي ومواقعي» payload.
 *
 * A malformed one produces no branches and `can_submit_request: false`.
 * Nothing is guessed and no capability is granted by omission.
 */
export function normalizeSenderBranches(raw: unknown): SenderBranchesPayload {
    const source = isPlainObject(raw) ? raw : {};
    const capabilities = isPlainObject(source.capabilities) ? source.capabilities : {};

    return {
        activation_notice: normalizeActivationNotice(source.activation_notice),
        entities: (Array.isArray(source.entities) ? source.entities : [])
            .map(normalizeBranch)
            .filter((branch): branch is SenderBranch => branch !== null),
        classifications: (Array.isArray(source.classifications) ? source.classifications : [])
            .map(normalizeClassification)
            .filter((classification): classification is SenderClassification => classification !== null),
        capabilities: {
            can_submit_request: asBoolean(capabilities.can_submit_request, false),
        },
    };
}

/**
 * The branches a sender may actually file against: every active one.
 *
 * Places do not decide it (owner, 2026-10-20). A branch with no «الجهة
 * الفرعية» used to be left out here, which hid it from the form — a New
 * Activation for it, and with the form gone every other request too. The
 * branch is the destination; its places are offered when it has some, and a
 * request for a branch with none is filed without one.
 *
 * The listing page does *not* use this — it shows everything, inactive
 * branches included, because they are what somebody needs to see to
 * understand why a request was refused.
 */
export function selectableBranches(payload: SenderBranchesPayload): SenderBranch[] {
    return payload.entities.filter((branch) => branch.is_active);
}

/**
 * Whether the form asks which Classification before which branch.
 *
 * The server decides who is asked — an Operator who serves more than one
 * Classification (owner, 2026-10-21) — by sending two or more; the form only
 * follows. Everybody else is asked nothing: an Operator of one has it
 * selected (`selectedClassification`), and for a Sender or a Supervisor the
 * branch decides, exactly as before.
 */
export function asksClassification(payload: SenderBranchesPayload): boolean {
    return payload.classifications.length > 1;
}

/**
 * Whether this person files inside a Classification fixed before the branch —
 * an Operator — and so sends it with a New Activation, as the bot does.
 */
export function filesInsideClassification(payload: SenderBranchesPayload): boolean {
    return payload.classifications.length > 0;
}

/** The Classification selected without asking: an Operator's only one, or none. */
export function selectedClassification(payload: SenderBranchesPayload): number | '' {
    return payload.classifications.length === 1 ? payload.classifications[0].id : '';
}

/**
 * The branches offered for this answer to the Classification question.
 *
 * Narrowed to the chosen Classification, and to nothing while none is chosen:
 * a branch list that spans Classifications is the thing the question exists
 * to prevent. A person who is not asked gets every selectable branch.
 */
export function branchesFor(payload: SenderBranchesPayload, classificationId: number | ''): SenderBranch[] {
    const branches = selectableBranches(payload);
    if (!asksClassification(payload)) {
        return branches;
    }

    return classificationId === '' ? [] : branches.filter((branch) => branch.classification.id === classificationId);
}

/**
 * How long an Operator's branch list is before the form offers to search it —
 * one page of the bot's buttons. Below it the list itself is the search.
 */
export const BRANCH_SEARCH_THRESHOLD = 8;

/** Composed, trimmed, inner whitespace collapsed, case folded. */
function canonical(text: string): string {
    return text.normalize('NFC').trim().replace(/\s+/gu, ' ').toLocaleLowerCase();
}

/** The looser form a partial name is compared in, as the bot compares it. */
function folded(text: string): string {
    return canonical(text)
        .replace(/[\u064B-\u065F\u0670\u0640]/gu, '')
        .replace(/[أإآٱ]/gu, 'ا')
        .replace(/ة/gu, 'ه')
        .replace(/ى/gu, 'ي');
}

/**
 * The branches a typed search narrows a list to: the one whose public code it
 * is, exactly, and every one whose name contains it. Empty text leaves the
 * list as it is.
 *
 * It narrows what is drawn and decides nothing: the list it is given is
 * already the chosen Classification's (`branchesFor`), nothing outside it can
 * be found, and the person still chooses from what is left — the form never
 * picks the only match for them. The server authorises whatever is sent.
 */
export function searchBranches(branches: SenderBranch[], query: string): SenderBranch[] {
    const needle = folded(query);
    if (needle === '') {
        return branches;
    }
    const code = query.trim().toUpperCase();

    return branches.filter((branch) => branch.public_code === code || folded(branch.name).includes(needle));
}

/** The places inside one branch that can be named by code. */
export function placesOf(branch: SenderBranch): SenderPlace[] {
    return branch.places.filter((place) => place.is_active && place.public_code !== null);
}

/** The `ar` sentences a filing refusal can be told with. */
export type FilingRefusalKey =
    | 'new_request_place_denied'
    | 'new_request_unavailable'
    | 'new_request_duplicate_open'
    | 'new_request_account_unavailable'
    | 'new_request_serial_invalid'
    | 'new_request_serial_not_eligible_status'
    | 'activation_result_serial_not_eligible'
    | 'activation_result_serial_foreign'
    | 'activation_result_serial_duplicate'
    | 'activation_result_serial_in_flight'
    | 'new_request_stop_reason_required'
    | 'new_request_type_unavailable'
    | 'new_request_plan_unknown'
    | 'new_request_plan_changed'
    | 'new_request_plan_unavailable'
    | 'new_request_book_number_required'
    | 'new_request_book_number_invalid'
    | 'new_request_book_number_not_accepted'
    | 'new_request_already_active'
    | 'new_request_already_in_state';

/**
 * Which sentence tells a Sender why their request was not filed, by the
 * server's code — null for a code the page words by its kind instead.
 *
 * Only `place_unavailable` and `entity_bound_*` had one; a duplicate open
 * request, an unusable account and each serial decision read
 * «راجع الحقول المحدّدة» with nothing highlighted (FE-08). The serial refusals
 * reuse the approval's sentences: filing asks the same decision table.
 * `serial_not_eligible` names the device's service status when the server
 * sends it. The server sends nothing else: an account's notes are internal and
 * never reach a requester, so `refusal` carries no `notes` to show.
 */
export function filingRefusalKey(code: string | null | undefined, serviceStatus?: string | null): FilingRefusalKey | null {
    switch (code) {
        case 'place_unavailable': return 'new_request_place_denied';
        case 'entity_bound_not_ready':
        case 'entity_bound_disabled': return 'new_request_unavailable';
        case 'duplicate_open_request': return 'new_request_duplicate_open';
        case 'account_unavailable': return 'new_request_account_unavailable';
        case 'invalid_serial_number': return 'new_request_serial_invalid';
        case 'serial_not_eligible':
            return typeof serviceStatus === 'string' && serviceStatus.trim() !== ''
                ? 'new_request_serial_not_eligible_status'
                : 'activation_result_serial_not_eligible';
        case 'serial_foreign': return 'activation_result_serial_foreign';
        case 'serial_duplicate': return 'activation_result_serial_duplicate';
        case 'serial_in_flight': return 'activation_result_serial_in_flight';
        case 'stop_reason_required': return 'new_request_stop_reason_required';
        case 'invalid_request_type': return 'new_request_type_unavailable';
        case 'plan_change_package_unknown': return 'new_request_plan_unknown';
        case 'plan_change_intent_changed': return 'new_request_plan_changed';
        case 'commercial_plan_unavailable': return 'new_request_plan_unavailable';
        case 'book_number_required': return 'new_request_book_number_required';
        case 'invalid_book_number': return 'new_request_book_number_invalid';
        case 'book_number_not_accepted': return 'new_request_book_number_not_accepted';
        // The device already holds what the request asks for. «فعال» has its
        // own sentence (a reactivation it does not need); any other state is
        // named as the server sent it.
        case 'device_already_in_requested_state':
            return serviceStatus?.trim() === 'فعال' ? 'new_request_already_active' : 'new_request_already_in_state';
        default: return null;
    }
}
