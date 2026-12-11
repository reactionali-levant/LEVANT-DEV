/**
 * The operations dashboard payload, normalized once and defensively.
 *
 * Pure and import-free, so `npm run test:contract` runs it under Node.
 *
 * Two rules decide every line here:
 *
 *   - **A section exists only if the server sent it.** Presence is the
 *     authorisation: `GET /api/platform/dashboard/analytics` omits every
 *     section the caller may not have, so this module never infers one from a
 *     role, and never renders a section the payload did not list in
 *     `sections`.
 *   - **A true zero is 0; a value we cannot read is null.** A malformed count
 *     is not a zero — showing 0 would claim nothing happened. Null renders as
 *     "—", which says "we do not know", and is the honest answer to a payload
 *     from a server newer or older than this client.
 */

export const ANALYTICS_PERIODS = [
    'today',
    'last_7_days',
    'last_30_days',
    'this_month',
    'previous_month',
    'last_90_days',
] as const;

export type AnalyticsPeriodKey = typeof ANALYTICS_PERIODS[number];

export const DEFAULT_ANALYTICS_PERIOD: AnalyticsPeriodKey = 'this_month';

/**
 * The request types the dashboard draws, in a FIXED order.
 *
 * The order is the colour assignment: a type keeps its slot whatever the
 * period holds, so "reactivation is aqua" stays true when a filter empties
 * another series. It is not the server's order, which may change.
 */
export const OPERATION_TYPES = [
    'new_activation',
    'device_stop',
    'device_temporary_stop',
    'stopped_device_reactivation',
    'fault',
    'password_change',
    'plan_change',
    'technical_account_addition',
] as const;

export type OperationType = typeof OPERATION_TYPES[number];

export const SECTION_KEYS = [
    'inventory',
    'operations',
    'requests',
    'approvals',
    'activations',
    'finance',
    'breakdowns',
    'health',
] as const;

export type SectionKey = typeof SECTION_KEYS[number];

export type Count = number | null;

export interface AnalyticsPeriod {
    key: AnalyticsPeriodKey;
    start: string;
    end: string;
    timezone: string;
    days: number;
}

export interface NamedRef {
    id: number;
    name: string;
}

export interface AnalyticsScope {
    kind: 'global' | 'classification' | 'classifications' | 'own' | 'accounts' | 'activations' | 'finance' | 'none';
    classifications: NamedRef[];
}

export interface OperationCount {
    count: Count;
    devices: Count;
}

export interface OperationTrendPoint {
    date: string;
    values: Record<OperationType, number>;
    notDone: number;
}

export interface OperationsSection {
    byType: Record<OperationType, OperationCount>;
    total: Count;
    trend: OperationTrendPoint[];
}

export type StatusKind = 'canonical' | 'legacy' | 'unset' | 'other';

export interface StatusBucket {
    status: string | null;
    kind: StatusKind;
    count: number;
}

export interface InventorySection {
    total: Count;
    activeNow: Count;
    suspendedNow: Count;
    readyNow: Count;
    notYetActivatedNow: Count;
    statuses: StatusBucket[];
    byDeviceType: Record<string, Count>;
    byPackage: Record<string, Count>;
}

export interface DurationSummary {
    count: Count;
    medianHours: Count;
    p90Hours: Count;
    p95Hours: Count;
}

export interface ConversionPair {
    from: string;
    to: string;
    count: number;
}

export interface RequestsSection {
    outcomes: {
        filed: Count;
        done: Count;
        notDone: Count;
        rejected: Count;
        openNow: Count;
        awaitingApprovalNow: Count;
        actionableNow: Count;
    };
    /** By the type each request was FILED as — before any conversion. */
    filedByType: Record<OperationType, Count>;
    /** Converted requests whose history is missing, so their filed type is not known. */
    filedUnknown: Count;
    performance: {
        leadTime: DurationSummary;
        oldestOpenHours: Count;
        overdueNow: Count;
    };
    conversions: {
        total: Count;
        requests: Count;
        pairs: ConversionPair[];
        filed: Count;
        filedConverted: Count;
        /** Present only for somebody holding an Operator assignment. */
        byYou: Count | undefined;
    };
}

export interface ApprovalsSection {
    pendingNow: Count;
    approved: Count;
    rejected: Count;
    oldestPendingHours: Count;
    wait: DurationSummary;
}

export interface ActivationTrendPoint {
    date: string;
    activated: number;
    failed: number;
}

export interface ActivationsSection {
    waitingNow: Record<string, Count>;
    waitingTotal: Count;
    oldestWaitingHours: Count;
    activated: Count;
    failed: Count;
    successRate: Count;
    byPackage: Record<string, Count>;
    byDeviceType: Record<string, Count>;
    processingTime: DurationSummary;
    trend: ActivationTrendPoint[];
}

export interface FinanceDay {
    date: string;
    amountUsd: string;
    entries: number;
}

export interface FinanceSection {
    entryCount: Count;
    totalAmountUsd: string | null;
    remainingAmountUsd: string | null;
    accounts: Count;
    paidDays: Count;
    settledDays: Count;
    needsReviewCount: Count;
    daily: FinanceDay[];
    /** The calendar the days are in — the provider-billing business zone, not the period's. */
    timezone: string | null;
}

export interface BreakdownRow {
    id: number;
    name: string;
    accounts?: Count;
    active?: Count;
    suspended?: Count;
    filed?: Count;
    done?: Count;
    notDone?: Count;
    openNow?: Count;
}

export interface BreakdownsSection {
    byClassification?: BreakdownRow[];
    byEntity?: BreakdownRow[];
}

export type GroupFailure = 'missing' | 'inactive' | 'invalid_chat_id';

export interface HealthSection {
    classificationsActive: Count;
    classificationsWithGroup: Count;
    classificationsWithoutGroup: Count;
    withoutGroup: Array<NamedRef & { reason: GroupFailure }>;
    classificationsWithoutOperator: Count;
    withoutOperator: NamedRef[];
    activationDispatchFailed: Count;
    accountsWithoutClassification: Count;
}

export interface DashboardAnalytics {
    generatedAt: string;
    period: AnalyticsPeriod;
    scope: AnalyticsScope;
    sections: SectionKey[];
    inventory?: InventorySection;
    operations?: OperationsSection;
    requests?: RequestsSection;
    approvals?: ApprovalsSection;
    activations?: ActivationsSection;
    finance?: FinanceSection;
    breakdowns?: BreakdownsSection;
    health?: HealthSection;
}

// ---- primitives -----------------------------------------------------------------------

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/** A non-negative whole number, or null. `"5"`, `-1`, `NaN` and `1.5` are not counts. */
export function count(value: unknown): Count {
    return typeof value === 'number' && Number.isInteger(value) && value >= 0 ? value : null;
}

/** A non-negative finite number (hours, a percentage), or null. */
export function measure(value: unknown): Count {
    return typeof value === 'number' && Number.isFinite(value) && value >= 0 ? value : null;
}

function text(value: unknown): string | null {
    return typeof value === 'string' ? value : null;
}

const DATE = /^\d{4}-\d{2}-\d{2}$/;

const MONEY = /^\d{1,12}(\.\d{1,2})?$/;

function money(value: unknown): string | null {
    return typeof value === 'string' && MONEY.test(value) ? value : null;
}

/**
 * A decimal money string as a number, for a chart's y-position only.
 *
 * Integer cents first, so `"0.10" + "0.20"` never becomes `0.30000000000000004`
 * on the way to an axis. The label a person reads keeps the server's string.
 */
export function moneyToNumber(value: string): number {
    const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(value);
    if (match === null) return 0;
    const cents = Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'));

    return cents / 100;
}

function countMap(raw: unknown, keys: readonly string[]): Record<string, Count> {
    const source = isRecord(raw) ? raw : {};
    const out: Record<string, Count> = {};
    for (const key of keys) out[key] = count(source[key]);
    for (const [key, value] of Object.entries(source)) {
        if (!(key in out)) out[key] = count(value);
    }

    return out;
}

function duration(raw: unknown): DurationSummary {
    const source = isRecord(raw) ? raw : {};

    return {
        count: count(source.count),
        medianHours: measure(source.median_hours),
        p90Hours: measure(source.p90_hours),
        p95Hours: measure(source.p95_hours),
    };
}

function namedRefs(raw: unknown): NamedRef[] {
    if (!Array.isArray(raw)) return [];

    return raw.flatMap((item): NamedRef[] => {
        if (!isRecord(item)) return [];
        const id = count(item.id);
        const name = text(item.name);

        return id === null || name === null ? [] : [{ id, name }];
    });
}

// ---- sections -------------------------------------------------------------------------

function period(raw: unknown): AnalyticsPeriod | null {
    if (!isRecord(raw)) return null;
    const key = raw.key;
    const start = text(raw.start);
    const end = text(raw.end);
    const timezone = text(raw.timezone);
    const days = count(raw.days);
    if (typeof key !== 'string' || !(ANALYTICS_PERIODS as readonly string[]).includes(key)) return null;
    if (start === null || end === null || timezone === null || days === null) return null;

    return { key: key as AnalyticsPeriodKey, start, end, timezone, days };
}

const SCOPE_KINDS: AnalyticsScope['kind'][] = ['global', 'classification', 'classifications', 'own', 'accounts', 'activations', 'finance', 'none'];

function scope(raw: unknown): AnalyticsScope {
    const source = isRecord(raw) ? raw : {};
    const kind = SCOPE_KINDS.includes(source.kind as AnalyticsScope['kind']) ? (source.kind as AnalyticsScope['kind']) : 'none';

    return { kind, classifications: namedRefs(source.classifications) };
}

function operationTypeCounts(raw: unknown): Record<OperationType, OperationCount> {
    const source = isRecord(raw) ? raw : {};
    const out = {} as Record<OperationType, OperationCount>;
    for (const type of OPERATION_TYPES) {
        const item = isRecord(source[type]) ? source[type] as Record<string, unknown> : {};
        out[type] = { count: count(item.count), devices: count(item.devices) };
    }

    return out;
}

/**
 * The daily series, one point per day the server sent, every type present.
 *
 * A malformed point is dropped rather than drawn at zero: a missing day in a
 * line is visible, a false zero is not.
 */
export function operationTrend(raw: unknown): OperationTrendPoint[] {
    if (!Array.isArray(raw)) return [];

    return raw.flatMap((point): OperationTrendPoint[] => {
        if (!isRecord(point) || typeof point.date !== 'string' || !DATE.test(point.date)) return [];
        const values = {} as Record<OperationType, number>;
        for (const type of OPERATION_TYPES) {
            const value = count(point[type]);
            if (value === null) return [];
            values[type] = value;
        }
        const notDone = count(point.not_done);
        if (notDone === null) return [];

        return [{ date: point.date, values, notDone }];
    });
}

function operations(raw: unknown): OperationsSection | null {
    if (!isRecord(raw)) return null;

    return {
        byType: operationTypeCounts(raw.operations),
        total: count(raw.total),
        trend: operationTrend(raw.trend),
    };
}

const STATUS_KINDS: StatusKind[] = ['canonical', 'legacy', 'unset', 'other'];

function statusBuckets(raw: unknown): StatusBucket[] {
    if (!Array.isArray(raw)) return [];

    return raw.flatMap((bucket): StatusBucket[] => {
        if (!isRecord(bucket)) return [];
        const kind = bucket.kind as StatusKind;
        const value = count(bucket.count);
        const status = bucket.status === null ? null : text(bucket.status);
        if (!STATUS_KINDS.includes(kind) || value === null) return [];
        // A canonical or legacy bucket names its status; the other two never do.
        if ((kind === 'canonical' || kind === 'legacy') && status === null) return [];

        return [{ status: kind === 'unset' || kind === 'other' ? null : status, kind, count: value }];
    });
}

function inventory(raw: unknown): InventorySection | null {
    if (!isRecord(raw)) return null;

    return {
        total: count(raw.total),
        activeNow: count(raw.active_now),
        suspendedNow: count(raw.suspended_now),
        readyNow: count(raw.ready_now),
        notYetActivatedNow: count(raw.not_yet_activated_now),
        statuses: statusBuckets(raw.by_service_status),
        byDeviceType: countMap(raw.by_device_type, ['standard', 'mini', 'unknown']),
        byPackage: countMap(raw.by_package, ['100gb', 'unlimited', 'unknown']),
    };
}

function typeCounts(raw: unknown): Record<OperationType, Count> {
    const source = isRecord(raw) ? raw : {};
    const out = {} as Record<OperationType, Count>;
    for (const type of OPERATION_TYPES) out[type] = count(source[type]);

    return out;
}

function pairs(raw: unknown): ConversionPair[] {
    if (!Array.isArray(raw)) return [];

    return raw.flatMap((pair): ConversionPair[] => {
        if (!isRecord(pair)) return [];
        const from = text(pair.from);
        const to = text(pair.to);
        const value = count(pair.count);

        return from === null || to === null || value === null ? [] : [{ from, to, count: value }];
    });
}

function requests(raw: unknown): RequestsSection | null {
    if (!isRecord(raw)) return null;
    const outcomes = isRecord(raw.outcomes) ? raw.outcomes : {};
    const performance = isRecord(raw.performance) ? raw.performance : {};
    const conversions = isRecord(raw.conversions) ? raw.conversions : {};

    return {
        outcomes: {
            filed: count(outcomes.filed),
            done: count(outcomes.done),
            notDone: count(outcomes.not_done),
            rejected: count(outcomes.rejected),
            openNow: count(outcomes.open_now),
            awaitingApprovalNow: count(outcomes.awaiting_approval_now),
            actionableNow: count(outcomes.actionable_now),
        },
        filedByType: typeCounts(raw.filed_by_type),
        filedUnknown: count(isRecord(raw.filed_by_type) ? raw.filed_by_type.unknown : undefined),
        performance: {
            leadTime: duration(performance.lead_time),
            oldestOpenHours: measure(performance.oldest_open_hours),
            overdueNow: count(performance.overdue_now),
        },
        conversions: {
            total: count(conversions.total),
            requests: count(conversions.requests),
            pairs: pairs(conversions.pairs),
            filed: count(conversions.filed),
            filedConverted: count(conversions.filed_converted),
            byYou: conversions.by_you === null || conversions.by_you === undefined ? undefined : count(conversions.by_you),
        },
    };
}

function approvals(raw: unknown): ApprovalsSection | null {
    if (!isRecord(raw)) return null;

    return {
        pendingNow: count(raw.pending_now),
        approved: count(raw.approved),
        rejected: count(raw.rejected),
        oldestPendingHours: measure(raw.oldest_pending_hours),
        wait: duration(raw.wait),
    };
}

function activationTrend(raw: unknown): ActivationTrendPoint[] {
    if (!Array.isArray(raw)) return [];

    return raw.flatMap((point): ActivationTrendPoint[] => {
        if (!isRecord(point) || typeof point.date !== 'string' || !DATE.test(point.date)) return [];
        const activated = count(point.activated);
        const failed = count(point.failed);

        return activated === null || failed === null ? [] : [{ date: point.date, activated, failed }];
    });
}

function activations(raw: unknown): ActivationsSection | null {
    if (!isRecord(raw)) return null;

    return {
        waitingNow: countMap(raw.waiting_now, ['waiting_for_account', 'pending', 'awaiting_failure_reason', 'dispatch_failed']),
        waitingTotal: count(raw.waiting_total),
        oldestWaitingHours: measure(raw.oldest_waiting_hours),
        activated: count(raw.activated),
        failed: count(raw.failed),
        successRate: measure(raw.success_rate),
        byPackage: countMap(raw.by_package, ['100gb', 'unlimited', 'other']),
        byDeviceType: countMap(raw.by_device_type, ['standard', 'mini', 'other']),
        processingTime: duration(raw.processing_time),
        trend: activationTrend(raw.trend),
    };
}

function finance(raw: unknown): FinanceSection | null {
    if (!isRecord(raw)) return null;
    const daily = Array.isArray(raw.daily) ? raw.daily : [];

    return {
        entryCount: count(raw.entry_count),
        totalAmountUsd: money(raw.total_amount_usd),
        remainingAmountUsd: money(raw.remaining_amount_usd),
        accounts: count(raw.accounts),
        paidDays: count(raw.paid_days),
        settledDays: count(raw.settled_days),
        needsReviewCount: count(raw.needs_review_count),
        daily: daily.flatMap((day): FinanceDay[] => {
            if (!isRecord(day) || typeof day.date !== 'string' || !DATE.test(day.date)) return [];
            const amountUsd = money(day.amount_usd);
            const entries = count(day.entries);

            return amountUsd === null || entries === null ? [] : [{ date: day.date, amountUsd, entries }];
        }),
        timezone: text(raw.timezone),
    };
}

const BREAKDOWN_FIELDS: Array<[keyof BreakdownRow, string]> = [
    ['accounts', 'accounts'],
    ['active', 'active'],
    ['suspended', 'suspended'],
    ['filed', 'filed'],
    ['done', 'done'],
    ['notDone', 'not_done'],
    ['openNow', 'open_now'],
];

function breakdownRows(raw: unknown): BreakdownRow[] | undefined {
    if (!Array.isArray(raw)) return undefined;

    return raw.flatMap((row): BreakdownRow[] => {
        if (!isRecord(row)) return [];
        const id = count(row.id);
        const name = text(row.name);
        if (id === null || name === null) return [];
        const out: BreakdownRow = { id, name };
        for (const [field, key] of BREAKDOWN_FIELDS) {
            // Absent means "not a number this person gets" (an Operator has no
            // account counts) and stays absent; present-but-malformed is null.
            if (key in row) (out as unknown as Record<string, Count>)[field] = count(row[key]);
        }

        return [out];
    });
}

function breakdowns(raw: unknown): BreakdownsSection | null {
    if (!isRecord(raw)) return null;
    const out: BreakdownsSection = {};
    const byClassification = breakdownRows(raw.by_classification);
    const byEntity = breakdownRows(raw.by_entity);
    if (byClassification !== undefined) out.byClassification = byClassification;
    if (byEntity !== undefined) out.byEntity = byEntity;

    return out;
}

const GROUP_FAILURES: GroupFailure[] = ['missing', 'inactive', 'invalid_chat_id'];

function health(raw: unknown): HealthSection | null {
    if (!isRecord(raw)) return null;
    const withoutGroup = Array.isArray(raw.classifications_without_group_list) ? raw.classifications_without_group_list : [];

    return {
        classificationsActive: count(raw.classifications_active),
        classificationsWithGroup: count(raw.classifications_with_group),
        classificationsWithoutGroup: count(raw.classifications_without_group),
        withoutGroup: withoutGroup.flatMap((item): Array<NamedRef & { reason: GroupFailure }> => {
            if (!isRecord(item)) return [];
            const [ref] = namedRefs([item]);
            const reason = item.reason as GroupFailure;

            return ref === undefined || !GROUP_FAILURES.includes(reason) ? [] : [{ ...ref, reason }];
        }),
        classificationsWithoutOperator: count(raw.classifications_without_operator),
        withoutOperator: namedRefs(raw.classifications_without_operator_list),
        activationDispatchFailed: count(raw.activation_dispatch_failed),
        accountsWithoutClassification: count(raw.accounts_without_classification),
    };
}

/**
 * The whole payload, or null when it cannot be understood.
 *
 * Null only when the PERIOD is unreadable: without its boundaries no number on
 * the page can be labelled truthfully. A single unreadable section is dropped
 * on its own, and the rest still render.
 */
export function normalizeDashboardAnalytics(raw: unknown): DashboardAnalytics | null {
    if (!isRecord(raw)) return null;
    const parsedPeriod = period(raw.period);
    if (parsedPeriod === null) return null;

    const listed = Array.isArray(raw.sections)
        ? raw.sections.filter((key): key is SectionKey => (SECTION_KEYS as readonly unknown[]).includes(key))
        : [];

    const result: DashboardAnalytics = {
        generatedAt: text(raw.generated_at) ?? '',
        period: parsedPeriod,
        scope: scope(raw.scope),
        sections: [],
    };

    const parsers: { [K in SectionKey]: (value: unknown) => DashboardAnalytics[K] | null } = {
        inventory,
        operations,
        requests,
        approvals,
        activations,
        finance,
        breakdowns,
        health,
    };

    for (const key of SECTION_KEYS) {
        if (!listed.includes(key)) continue;
        const parsed = parsers[key](raw[key]);
        if (parsed === null || parsed === undefined) continue;
        (result as unknown as Record<string, unknown>)[key] = parsed;
        result.sections.push(key);
    }

    return result;
}

// ---- helpers the charts share ----------------------------------------------------------

/** `part` as a percentage of `whole`, one decimal, or null when either is unknown or the whole is 0. */
export function shareOf(part: Count, whole: Count): Count {
    if (part === null || whole === null || whole === 0) return null;

    return Math.round((part / whole) * 1000) / 10;
}

export interface StatusSlice {
    key: string;
    status: string | null;
    kind: StatusKind | 'rest';
    count: number;
}

/**
 * The service-status donut's slices: non-zero buckets, largest first, and the
 * tail past `max` folded into one "rest" slice so a donut never carries more
 * segments than can be told apart. The legend and the table view still list
 * every bucket.
 */
export function statusSlices(buckets: StatusBucket[], max = 5): StatusSlice[] {
    const nonZero = buckets
        .filter((bucket) => bucket.count > 0)
        .map((bucket): StatusSlice => ({
            key: bucket.status ?? bucket.kind,
            status: bucket.status,
            kind: bucket.kind,
            count: bucket.count,
        }))
        .sort((a, b) => b.count - a.count);

    if (nonZero.length <= max) return nonZero;

    const kept = nonZero.slice(0, max - 1);
    const rest = nonZero.slice(max - 1).reduce((sum, slice) => sum + slice.count, 0);

    return [...kept, { key: 'rest', status: null, kind: 'rest', count: rest }];
}

/** Hours for display: under 48 as hours, beyond that as days — both to one decimal. */
export function durationParts(hours: Count): { value: number; unit: 'hours' | 'days' } | null {
    if (hours === null) return null;
    if (hours < 48) return { value: Math.round(hours * 10) / 10, unit: 'hours' };

    return { value: Math.round((hours / 24) * 10) / 10, unit: 'days' };
}

/** Did the period see any operation at all? A chart of zeros is drawn as an empty state instead. */
export function hasActivity(points: OperationTrendPoint[]): boolean {
    return points.some((point) => point.notDone > 0 || OPERATION_TYPES.some((type) => point.values[type] > 0));
}

// ---- the rows behind one operation card -------------------------------------------------
//
// `GET /api/platform/dashboard/operations?type=&period=&page=` — the operations
// section's own query, narrowed to one type, in the caller's own scope. The
// page may name a type and a period and nothing else; the server resolves who
// is looking from the session.

export function isOperationType(value: unknown): value is OperationType {
    return typeof value === 'string' && (OPERATION_TYPES as readonly string[]).includes(value);
}

export function isAnalyticsPeriodKey(value: unknown): value is AnalyticsPeriodKey {
    return typeof value === 'string' && (ANALYTICS_PERIODS as readonly string[]).includes(value);
}

/** Where a card's rows live: the page, carrying the dashboard's period. */
export function operationDrilldownPath(type: OperationType, periodKey: AnalyticsPeriodKey): string {
    return `/dashboard/operations/${type}?period=${periodKey}`;
}

/** The drill-down's file: exactly its rows — one type, one period, the caller's scope. */
export function operationDrilldownExportUrl(type: OperationType, periodKey: AnalyticsPeriodKey): string {
    return `/api/platform/dashboard/operations/export?type=${type}&period=${periodKey}`;
}

/** The dashboard's workbook: the sections this person sees, for one period. */
export function dashboardExportUrl(periodKey: AnalyticsPeriodKey): string {
    return `/api/platform/dashboard/export?period=${periodKey}`;
}

export type ArabicPluralForm = 'zero' | 'one' | 'two' | 'few' | 'many' | 'other';

/**
 * Which Arabic counted form a whole number takes: 0, 1, 2, 3–10, 11–99, and
 * the rest — by the last two digits, so 103 is "few" and 111 is "many", as
 * CLDR's Arabic rules have it. Anything that is not a non-negative integer
 * reads as "other".
 */
export function arabicPluralForm(n: number): ArabicPluralForm {
    if (!Number.isInteger(n) || n < 0) return 'other';
    if (n === 0) return 'zero';
    if (n === 1) return 'one';
    if (n === 2) return 'two';
    const lastTwo = n % 100;
    if (lastTwo >= 3 && lastTwo <= 10) return 'few';
    if (lastTwo >= 11 && lastTwo <= 99) return 'many';

    return 'other';
}

export interface OperationDrilldownRow {
    reference: string | null;
    type: string;
    identifierType: string | null;
    identifierValue: string | null;
    accountNumber: string | null;
    completedAt: string | null;
    /** Absent — `undefined` — when the page shows no executor at all; null when none was recorded. */
    executor: string | null | undefined;
    classification: string | null;
    entity: string | null;
    distributionPlace: string | null;
    hierarchyResolved: boolean;
    finalState: string;
    finalStateTone: string;
}

export interface OperationDrilldown {
    type: OperationType;
    period: AnalyticsPeriod;
    scope: AnalyticsScope;
    total: Count;
    devices: Count;
    showsExecutor: boolean;
    items: OperationDrilldownRow[];
    meta: { page: number; perPage: number; total: number; lastPage: number };
}

function drilldownRow(raw: unknown, showsExecutor: boolean): OperationDrilldownRow | null {
    if (!isRecord(raw)) return null;
    const type = text(raw.type);
    if (type === null) return null;

    return {
        reference: text(raw.reference),
        type,
        identifierType: text(raw.identifier_type),
        identifierValue: text(raw.identifier_value),
        accountNumber: text(raw.account_number),
        completedAt: text(raw.completed_at),
        executor: showsExecutor ? text(raw.executor) : undefined,
        classification: text(raw.classification),
        entity: text(raw.entity),
        distributionPlace: text(raw.distribution_place),
        hierarchyResolved: raw.hierarchy_resolved === true,
        finalState: text(raw.final_state) ?? '',
        finalStateTone: text(raw.final_state_tone) ?? '',
    };
}

/**
 * The drill-down payload, or null when its type or period cannot be read —
 * without them no row on the page can be labelled truthfully. The executor
 * column exists only when the server said so: a Sender's rows name nobody.
 */
export function normalizeOperationDrilldown(raw: unknown): OperationDrilldown | null {
    if (!isRecord(raw) || !isOperationType(raw.type)) return null;
    const parsedPeriod = period(raw.period);
    if (parsedPeriod === null) return null;

    const showsExecutor = raw.shows_executor === true;
    const meta = isRecord(raw.meta) ? raw.meta : {};
    const items = Array.isArray(raw.items)
        ? raw.items.flatMap((item): OperationDrilldownRow[] => {
            const row = drilldownRow(item, showsExecutor);

            return row === null ? [] : [row];
        })
        : [];

    return {
        type: raw.type,
        period: parsedPeriod,
        scope: scope(raw.scope),
        total: count(raw.total),
        devices: count(raw.devices),
        showsExecutor,
        items,
        meta: {
            page: count(meta.page) ?? 1,
            perPage: count(meta.per_page) ?? items.length,
            total: count(meta.total) ?? items.length,
            lastPage: count(meta.last_page) ?? 1,
        },
    };
}
