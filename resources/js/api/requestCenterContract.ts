/**
 * The Request Center payload, normalized once and defensively.
 *
 * Pure: no React, no axios, no side effects, so `npm run test:contract` runs it
 * directly. That matters here because this module decides what buttons a person
 * is shown next to work that changes account state — and the interesting cases
 * are the malformed ones.
 *
 * **Everything fails closed.** An unreadable payload yields an empty view with
 * no capabilities rather than a guess. A row that cannot be understood is
 * dropped rather than half-rendered. A capability that did not arrive as
 * exactly `true` is false.
 *
 * None of it is an authorisation boundary. Hiding a button is a courtesy; the
 * server refuses the call either way, and every action re-derives the actor's
 * authority. What this prevents is offering somebody an action that will fail.
 */

export type RequestCenterMode = 'sender' | 'admin_overview' | 'supervisor' | 'assigned' | 'billing';

/**
 * Every view the server can answer with — `RequestCenterService::VIEW_*`.
 *
 * `sender` («طلباتي») was missing from this list from the day the server
 * started sending it (2026-07-29) until 2026-10-09, so every Sender's page was
 * the empty centre: the normalizer refused the mode it did not know, exactly as
 * it is meant to. `requestCenterContract.test.ts` now reads the PHP constants
 * and fails when the two lists differ, which is the check that was missing.
 */
export const REQUEST_CENTER_MODES: readonly RequestCenterMode[] = [
    'sender',
    'admin_overview',
    'supervisor',
    'assigned',
    'billing',
];

const MODES: readonly string[] = REQUEST_CENTER_MODES;

export interface RequestCenterView {
    key: RequestCenterMode;
    /** An i18n key, resolved against the Arabic strings — never display text. */
    label: string;
}

/** One thing this row's actor may do to it, already named by the server. */
export interface RequestAction {
    key: string;
    label: string;
    tone: string;
}

export interface RequestRow {
    /** Submissions are keyed by id; billing rows by job_id. One of the two. */
    id: number | null;
    job_id: number | null;
    reference: string | null;
    type: string;
    capabilities: Record<string, boolean>;
    /*
     * What the request's state is CALLED, decided server-side.
     *
     * The page used to translate `status` itself, which is how «منجز» and
     * «مكتمل» ended up describing the same row on two screens: the word came
     * from whichever field the projection happened to carry. Absent on billing
     * rows, which are activation jobs rather than submissions and keep their own
     * `job_status`.
     */
    display_status?: string;
    display_status_tone?: string;
    available_actions?: RequestAction[];
    [field: string]: unknown;
}

/**
 * The notice an approval earns when it is not a New Activation's (FE-11).
 *
 * Every approval — a stop, a reactivation, an Operator's conversion — said
 * «تمت الموافقة على طلب التفعيل.», the activation's own words. Null here means
 * the result's own sentence applies (`activationResultMessage`): a New
 * Activation, a refusal the approval answered, a rejected conversion.
 */
export function approvalNoticeKey(result: string | null | undefined, type: string | null | undefined): 'request_center_approved' | null {
    return result === 'approved' && type !== 'new_activation' ? 'request_center_approved' : null;
}

/** The actions the server offered for this row, or none. */
/**
 * The request revision a Supervisor's decision is bound to, or null when the
 * row carries none — in which case the page offers no decision rather than
 * guessing one the server would refuse.
 */
export function rowRevision(row: RequestRow): number | null {
    const revision = row.command_revision;

    return typeof revision === 'number' && Number.isInteger(revision) && revision >= 0 ? revision : null;
}

/**
 * Whether approving this row means choosing a package (New Activation). Only
 * an explicit `true` counts: a row that does not say is approved as it always
 * was, and the server refuses a New Activation that arrives without one.
 */
export function rowSelectsPackage(row: RequestRow): boolean {
    return row.approval_selects_package === true;
}

/** An Operator's type change awaiting its Classification Supervisor. */
export interface PendingConversion {
    from: string;
    to: string;
    reason: string;
    convertedBy: string | null;
}

/**
 * The type change this row's approval is about, or null. The decision buttons
 * say «approve the CONVERSION» when there is one, so a Supervisor never reads
 * it as approving the request as filed. Anything malformed is null: the row
 * then reads as an ordinary approval, which the server words the same way.
 */
export function rowPendingConversion(row: RequestRow): PendingConversion | null {
    const raw = row.pending_conversion;
    if (raw === null || typeof raw !== 'object' || Array.isArray(raw)) return null;
    const value = raw as Record<string, unknown>;
    if (typeof value.from !== 'string' || typeof value.to !== 'string' || typeof value.reason !== 'string') return null;

    return {
        from: value.from,
        to: value.to,
        reason: value.reason,
        convertedBy: typeof value.converted_by === 'string' && value.converted_by !== '' ? value.converted_by : null,
    };
}

/**
 * Why a Supervisor rejected this request, or null.
 *
 * The requester is entitled to it — it is a decision about their request —
 * and `/استعلام` has always shown it as «السبب». Only on a rejected row, and
 * only real text: a conversion the Supervisor refused is never written here,
 * and an empty or non-string value draws nothing.
 */
export function rowRejectionReason(row: RequestRow): string | null {
    if (row.approval_status !== 'rejected') return null;
    const reason = row.rejection_reason;

    return typeof reason === 'string' && reason.trim() !== '' ? reason.trim() : null;
}

/** A plan change's package pair, as the server derived it. */
export type PlanChangePair = {
    current: PlanPackage;
    target: PlanPackage;
} | { current: null; target: null; currentPlanId: number; targetPlanId: number; currentLabel: string; targetLabel: string };

export type PlanPackage = '100gb' | 'unlimited';

const PLAN_PACKAGES: readonly string[] = ['100gb', 'unlimited'];

/**
 * «تغيير الباقة»: from which package to which, or null. Only the two known
 * packages, and only a real change — anything else is not drawn rather than
 * drawn wrong.
 */
export function rowPlanChange(row: RequestRow): PlanChangePair | null {
    const raw = row.plan_change;
    if (raw === null || typeof raw !== 'object' || Array.isArray(raw)) return null;
    const value = raw as Record<string, unknown>;
    if (Number.isSafeInteger(value.current_plan_id) && Number(value.current_plan_id) > 0
        && Number.isSafeInteger(value.target_plan_id) && Number(value.target_plan_id) > 0
        && value.current_plan_id !== value.target_plan_id
        && typeof value.current_plan_name === 'string' && value.current_plan_name.trim()
        && typeof value.target_plan_name === 'string' && value.target_plan_name.trim()) {
        return { current: null, target: null, currentPlanId: Number(value.current_plan_id), targetPlanId: Number(value.target_plan_id),
            currentLabel: value.current_plan_name, targetLabel: value.target_plan_name };
    }
    const current = value.current_package;
    const target = value.target_package;
    if (typeof current !== 'string' || typeof target !== 'string') return null;
    if (!PLAN_PACKAGES.includes(current) || !PLAN_PACKAGES.includes(target) || current === target) return null;

    return { current: current as PlanPackage, target: target as PlanPackage };
}

/** «إضافة حساب تقني»: the two answers the Operator works from. */
export interface TechnicalAccount {
    email: string;
    number: string;
}

/**
 * The e-mail and «الرقم» of a «إضافة حساب تقني» request, or null. Only the
 * Operator's row carries them; both must be non-empty strings, and the number
 * stays a string — its leading zeros are part of it.
 */
export function rowTechnicalAccount(row: RequestRow): TechnicalAccount | null {
    const raw = row.technical_account;
    if (raw === null || typeof raw !== 'object' || Array.isArray(raw)) return null;
    const value = raw as Record<string, unknown>;
    const email = value.technical_email;
    const number = value.technical_number;
    if (typeof email !== 'string' || typeof number !== 'string' || email.trim() === '' || number.trim() === '') return null;

    return { email, number };
}

/** A live activation attempt held for internal handling. */
export interface ActivationHold {
    accountNumber: string | null;
}

/**
 * «الايميل مستخدم» on the attempt's own serial: the request is alive and
 * waiting on people, not on Billing. Operator, Supervisor and admin rows carry
 * `activation_hold`; a Billing row carries `hold_code`. The Sender's row never
 * carries either — they are not told. Only the one known code counts.
 */
export function rowActivationHold(row: RequestRow): ActivationHold | null {
    const raw = row.activation_hold;
    if (raw !== null && typeof raw === 'object' && !Array.isArray(raw)) {
        const value = raw as Record<string, unknown>;
        if (value.code !== 'email_used_known_serial') return null;
        return { accountNumber: typeof value.account_number === 'string' && value.account_number !== '' ? value.account_number : null };
    }
    return row.hold_code === 'email_used_known_serial' ? { accountNumber: null } : null;
}

/** «إحالة للمورد»: one question put to the supplier about this request. */
export interface SupplierHandoff {
    id: number;
    /** `cancelled`: the Operator withdrew it — then `decidedBy` is that Operator. */
    status: 'active' | 'resolved' | 'unresolved' | 'cancelled';
    reasonCode: 'payment_due' | 'other';
    reasonText: string | null;
    outcomeNote: string | null;
    requestedBy: string | null;
    requestedAt: string | null;
    decidedBy: string | null;
    decidedAt: string | null;
    /** Whether the supplier's card reached Telegram: pending, sent, failed, uncertain… */
    supplierDelivery: string | null;
    /**
     * What a «✅» did to the request: `request_completed` finished it; a
     * returned outcome left it with the Operator, saying why. Null for every
     * other answer, and for an outcome this client does not know.
     */
    completionOutcome: HandoffCompletionOutcome | null;
}

export type HandoffCompletionOutcome = 'request_completed' | 'account_not_matched' | 'draft_staged' | 'not_actionable' | 'request_not_open';

const HANDOFF_STATUSES = ['active', 'resolved', 'unresolved', 'cancelled'];
const HANDOFF_REASONS = ['payment_due', 'other'];
const HANDOFF_COMPLETION_OUTCOMES: readonly string[] = ['request_completed', 'account_not_matched', 'draft_staged', 'not_actionable', 'request_not_open'];

function optionalText(value: unknown): string | null {
    return typeof value === 'string' && value !== '' ? value : null;
}

/**
 * The Operator row's handoffs, newest first. Only the Operator's projection
 * carries them; any other row — and anything malformed — is none. A row whose
 * status or reason is not one this client knows is dropped rather than drawn
 * as something it may not be.
 */
export function rowSupplierHandoffs(row: RequestRow): SupplierHandoff[] {
    const raw = row.supplier_handoffs;
    if (!Array.isArray(raw)) return [];

    return raw.flatMap((item): SupplierHandoff[] => {
        if (item === null || typeof item !== 'object' || Array.isArray(item)) return [];
        const value = item as Record<string, unknown>;
        if (typeof value.id !== 'number' || !HANDOFF_STATUSES.includes(value.status as string) || !HANDOFF_REASONS.includes(value.reason_code as string)) return [];

        return [{
            id: value.id,
            status: value.status as SupplierHandoff['status'],
            reasonCode: value.reason_code as SupplierHandoff['reasonCode'],
            reasonText: optionalText(value.reason_text),
            outcomeNote: optionalText(value.outcome_note),
            requestedBy: optionalText(value.requested_by),
            requestedAt: optionalText(value.requested_at),
            decidedBy: optionalText(value.decided_by),
            decidedAt: optionalText(value.decided_at),
            supplierDelivery: optionalText(value.supplier_delivery),
            completionOutcome: HANDOFF_COMPLETION_OUTCOMES.includes(value.completion_outcome as string)
                ? value.completion_outcome as HandoffCompletionOutcome
                : null,
        }];
    });
}

/** The handoff waiting on the supplier right now, or null. */
export function activeSupplierHandoff(row: RequestRow): SupplierHandoff | null {
    return rowSupplierHandoffs(row).find((handoff) => handoff.status === 'active') ?? null;
}

export function rowActions(row: RequestRow): RequestAction[] {
    const actions = row.available_actions;
    if (!Array.isArray(actions)) return [];

    return actions.filter(
        (action): action is RequestAction =>
            typeof action?.key === 'string' && typeof action?.label === 'string',
    );
}

export interface RequestCenterMeta {
    total: number;
    page: number;
    last_page: number;
    per_page: number;
}

export interface RequestCenterPayload {
    mode: RequestCenterMode | null;
    title: string;
    views: RequestCenterView[];
    filters: Record<string, string[]>;
    capabilities: Record<string, boolean>;
    items: RequestRow[];
    meta: RequestCenterMeta;
    notice: string | null;
}

/**
 * What the page falls back to when the server cannot be understood.
 *
 * No mode, no views, no capabilities, no rows. A Request Center that does not
 * know what it is showing must not offer to act on it.
 */
export const EMPTY_REQUEST_CENTER: RequestCenterPayload = {
    mode: null,
    title: 'request_center_title',
    views: [],
    filters: {},
    capabilities: {},
    items: [],
    meta: { total: 0, page: 1, last_page: 1, per_page: 25 },
    notice: null,
};

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/** Only real booleans survive. A truthy string is not permission to do anything. */
export function normalizeCapabilities(raw: unknown): Record<string, boolean> {
    if (!isRecord(raw)) return {};

    const out: Record<string, boolean> = {};
    for (const [key, value] of Object.entries(raw)) {
        if (typeof value === 'boolean') out[key] = value;
    }
    return out;
}

/** A row, or null if it is not one we can act on safely. */
function normalizeRow(raw: unknown): RequestRow | null {
    if (!isRecord(raw)) return null;

    const id = typeof raw.id === 'number' ? raw.id : null;
    const jobId = typeof raw.job_id === 'number' ? raw.job_id : null;
    // Without an identifier there is nothing to act on and nothing to key by.
    if (id === null && jobId === null) return null;
    if (typeof raw.type !== 'string' || raw.type === '') return null;

    return {
        ...raw,
        id,
        job_id: jobId,
        reference: typeof raw.reference === 'string' ? raw.reference : null,
        type: raw.type,
        capabilities: normalizeCapabilities(raw.capabilities),
    };
}

function normalizeViews(raw: unknown): RequestCenterView[] {
    if (!Array.isArray(raw)) return [];

    return raw.flatMap((entry): RequestCenterView[] => {
        if (!isRecord(entry)) return [];
        const key = entry.key;
        const label = entry.label;
        // An unknown mode means this client is older than the server. Rendering
        // a tab it cannot interpret would be worse than omitting it.
        if (typeof key !== 'string' || !MODES.includes(key)) return [];
        if (typeof label !== 'string' || label === '') return [];

        return [{ key: key as RequestCenterMode, label }];
    });
}

/** Filter options: a map of field to string choices, or nothing. */
function normalizeFilters(raw: unknown): Record<string, string[]> {
    if (!isRecord(raw)) return {};

    const out: Record<string, string[]> = {};
    for (const [field, choices] of Object.entries(raw)) {
        if (!Array.isArray(choices)) continue;
        const values = choices.filter((c): c is string => typeof c === 'string' && c !== '');
        if (values.length > 0) out[field] = values;
    }
    return out;
}

function normalizeMeta(raw: unknown): RequestCenterMeta {
    const fallback = EMPTY_REQUEST_CENTER.meta;
    if (!isRecord(raw)) return fallback;

    const num = (value: unknown, or: number): number =>
        typeof value === 'number' && Number.isFinite(value) && value >= 0 ? value : or;

    return {
        total: num(raw.total, 0),
        page: num(raw.page, 1),
        last_page: num(raw.last_page, 1),
        per_page: num(raw.per_page, fallback.per_page),
    };
}

export function normalizeRequestCenter(raw: unknown): RequestCenterPayload {
    if (!isRecord(raw)) return EMPTY_REQUEST_CENTER;

    const mode = raw.mode;
    if (typeof mode !== 'string' || !MODES.includes(mode)) {
        // An unrecognised mode means the page cannot know which projection it
        // is looking at, and therefore cannot know which actions are safe.
        return EMPTY_REQUEST_CENTER;
    }

    const items = Array.isArray(raw.items)
        ? raw.items.map(normalizeRow).filter((row): row is RequestRow => row !== null)
        : [];

    return {
        mode: mode as RequestCenterMode,
        title: typeof raw.title === 'string' && raw.title !== '' ? raw.title : EMPTY_REQUEST_CENTER.title,
        views: normalizeViews(raw.views),
        filters: normalizeFilters(raw.filters),
        capabilities: normalizeCapabilities(raw.capabilities),
        items,
        meta: normalizeMeta(raw.meta),
        notice: typeof raw.notice === 'string' && raw.notice !== '' ? raw.notice : null,
    };
}

/** A page-level capability, false unless it arrived as exactly true. */
export function can(payload: RequestCenterPayload | null, capability: string): boolean {
    return payload?.capabilities?.[capability] === true;
}

/** A row-level capability. Same rule, per request. */
export function rowCan(row: RequestRow | null, capability: string): boolean {
    return row?.capabilities?.[capability] === true;
}

/**
 * Whether a mode may be requested.
 *
 * Only from the list the server sent. Asking for anything else would be
 * ignored server-side anyway; not asking keeps the page honest about what it
 * believes it is entitled to.
 */
export function hasView(payload: RequestCenterPayload | null, mode: string): boolean {
    return (payload?.views ?? []).some((view) => view.key === mode);
}

// -- «طلبات المورد» ---------------------------------------------------------------------

/**
 * One supplier task — an Operator asked the supplier to pay an account
 * (`payment`) or to put a payment card on it (`add_card`). Never an intake
 * request: it has no requester and moves nothing.
 */
export interface SupplierTask {
    id: string;
    type: 'payment' | 'add_card';
    status: 'open' | 'done' | 'not_done' | 'cancelled';
    accountNumber: string;
    note: string | null;
    /** The supplier's reason for a «❌». */
    outcomeNote: string | null;
    requestedBy: string | null;
    requestedAt: string | null;
    decidedBy: string | null;
    decidedAt: string | null;
    /** Whether the supplier's card reached Telegram: pending, sent, failed, uncertain… */
    supplierDelivery: string | null;
    /** «سحب الطلب» may be offered; the server decides again. */
    canWithdraw: boolean;
}

export interface SupplierTaskPage {
    items: SupplierTask[];
    page: number;
    lastPage: number;
    total: number;
    /** False while no supplier group is configured: nothing could be sent. */
    canCreate: boolean;
}

export const EMPTY_SUPPLIER_TASKS: SupplierTaskPage = { items: [], page: 1, lastPage: 1, total: 0, canCreate: false };

const SUPPLIER_TASK_TYPES: readonly string[] = ['payment', 'add_card'];
const SUPPLIER_TASK_STATUSES: readonly string[] = ['open', 'done', 'not_done', 'cancelled'];

/** One task as the page may draw it, or null for anything it does not recognise. */
export function normalizeSupplierTask(value: unknown): SupplierTask | null {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) return null;
    const raw = value as Record<string, unknown>;
    if (typeof raw.id !== 'string' || raw.id === '' || typeof raw.account_number !== 'string'
        || !SUPPLIER_TASK_TYPES.includes(raw.type as string) || !SUPPLIER_TASK_STATUSES.includes(raw.status as string)) {
        return null;
    }

    return {
        id: raw.id,
        type: raw.type as SupplierTask['type'],
        status: raw.status as SupplierTask['status'],
        accountNumber: raw.account_number,
        note: optionalText(raw.note),
        outcomeNote: optionalText(raw.outcome_note),
        requestedBy: optionalText(raw.requested_by),
        requestedAt: optionalText(raw.requested_at),
        decidedBy: optionalText(raw.decided_by),
        decidedAt: optionalText(raw.decided_at),
        supplierDelivery: optionalText(raw.supplier_delivery),
        canWithdraw: raw.status === 'open' && raw.can_withdraw === true,
    };
}

export function normalizeSupplierTasks(data: unknown): SupplierTaskPage {
    if (data === null || typeof data !== 'object' || Array.isArray(data)) return EMPTY_SUPPLIER_TASKS;
    const raw = data as Record<string, unknown>;
    const items = Array.isArray(raw.items)
        ? raw.items.flatMap((item): SupplierTask[] => {
            const task = normalizeSupplierTask(item);
            return task === null ? [] : [task];
        })
        : [];
    const meta = (raw.meta !== null && typeof raw.meta === 'object' ? raw.meta : {}) as Record<string, unknown>;
    const capabilities = (raw.capabilities !== null && typeof raw.capabilities === 'object' ? raw.capabilities : {}) as Record<string, unknown>;
    const whole = (n: unknown, fallback: number): number => (typeof n === 'number' && Number.isInteger(n) && n >= 0 ? n : fallback);

    return {
        items,
        page: whole(meta.page, 1),
        lastPage: whole(meta.last_page, 1),
        total: whole(meta.total, items.length),
        // A hint only; the server refuses again.
        canCreate: capabilities.can_create === true,
    };
}
