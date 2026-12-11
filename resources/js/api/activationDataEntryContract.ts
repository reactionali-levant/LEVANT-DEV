/**
 * The «استكمال بيانات التفعيل» payload, and the copy text built from it.
 *
 * Import-free on purpose, like the other contract modules: it can be compiled
 * and run on its own by `npm run test:contract`, with no axios and no DOM.
 *
 * The one rule it holds is the copy text. Those four lines leave this
 * application and are pasted into the provider's own form, so a stray space or
 * a reordered line is not cosmetic there — it is a record created against the
 * wrong thing, noticed weeks later. Building them in one place means there is
 * one thing for a test to pin.
 */

/** The two tabs a page may ask for: the queue, and the history. */
export type ActivationDataEntryStatus = 'pending' | 'completed';

/**
 * Why a history row left the queue without being entered: a newer Starlink
 * reading contradicted it (a stop's line read active, a reactivation's read
 * suspended). Null on every other row.
 */
export type ActivationDataEntrySupersession = {
    at: string | null;
    reason: 'provider_reports_active' | 'provider_reports_suspended' | string;
    /** Who ran the sync that read it. */
    by: string | null;
    /** The sync's own operation id — never a provider payload. */
    sync_operation_id: string | null;
};

export type ActivationDataEntryAccount = {
    id: number;
    /** The canonical operational number: `M1514` for a mini, `1300` otherwise. */
    number: string;
    device_type: string | null;
    classification: string;
    entity: string;
    distribution_place: string;
    activated_at: string | null;
    service_status: string | null;
};

export type ActivationDataEntryOperation =
    | 'new_activation'
    | 'device_stop'
    | 'device_temporary_stop'
    | 'stopped_device_reactivation'
    | 'plan_change';

/**
 * A «تغيير الباقة» item's recorded move, from provider verification or the
 * immutable request snapshot captured at manual completion. Its source says
 * which one; an operator finishing a request is not provider verification.
 */
export type ActivationDataEntryPlanChange = {
    current_package?: string;
    target_package?: string;
    current_plan_id?: number;
    target_plan_id?: number;
    current_plan_name?: string;
    target_plan_name?: string;
    /** Optional for an older API response; never infer a missing source. */
    source?: 'provider_verification' | 'manual_completion';
};

export type ActivationDataEntryTask = {
    id: number;
    /** `superseded` rows appear in the history beside `completed` ones. */
    status: ActivationDataEntryStatus | 'superseded';
    /**
     * Which lifecycle event produced this item.
     *
     * Sent by the server as its own field and never derived here. Stop and
     * temporary stop leave the account at the same service status, so the
     * account cannot say which of the two an item came from.
     */
    operation: ActivationDataEntryOperation;
    /** The request behind the work. Empty on items that predate the column. */
    reference: string;
    account: ActivationDataEntryAccount;
    completed_at: string | null;
    completed_by: string | null;
    superseded: ActivationDataEntrySupersession | null;
    /** Only on a `plan_change` item; null on every other operation. */
    plan_change?: ActivationDataEntryPlanChange | null;
};

export type ActivationDataEntryPage = {
    tasks: ActivationDataEntryTask[];
    status: ActivationDataEntryStatus;
};

/**
 * The four lines that get pasted into the provider's page.
 *
 * The same four the activation workflow already sends to billing: the three
 * hierarchy names, then the operational number, and nothing else. No trailing
 * newline — it is invisible here and becomes an empty field in whatever this is
 * pasted into.
 */
export function copyTextFor(task: ActivationDataEntryTask): string {
    return [
        `التصنيف: ${task.account.classification}`,
        `الجهة: ${task.account.entity}`,
        `الجهة الفرعية: ${task.account.distribution_place}`,
        task.account.number,
    ].join('\n');
}

/**
 * What each operation is called, in the operator's words.
 *
 * Stop and temporary stop keep DISTINCT labels even though their effect on the
 * account is identical — the operator is looking for the request they handled,
 * and two rows both reading "إيقاف" would be indistinguishable on a page whose
 * whole job is telling them apart.
 */
export function operationLabel(operation: ActivationDataEntryOperation): string {
    switch (operation) {
        case 'device_stop':
            return 'إيقاف الجهاز';
        case 'device_temporary_stop':
            return 'إيقاف مؤقت';
        case 'stopped_device_reactivation':
            return 'إعادة تفعيل';
        case 'plan_change':
            return 'تغيير الباقة';
        default:
            return 'تفعيل جديد';
    }
}

/**
 * The badge class, from the existing palette rather than a new one.
 *
 * Stop and temporary stop deliberately SHARE the warning family: their effect
 * on the account is the same, and colouring them apart would suggest a
 * difference the account does not have. The label is what separates them.
 *
 * Reactivation is the success family because it restores service; a new
 * activation is neutral because it is the ordinary case this queue was built
 * for, and making the common row loud leaves nothing for the exceptions.
 */
export function operationBadgeClass(operation: ActivationDataEntryOperation): string {
    switch (operation) {
        case 'device_stop':
        case 'device_temporary_stop':
            return 'badge badge-warn';
        case 'stopped_device_reactivation':
            return 'badge badge-ok';
        default:
            return 'badge badge-soft';
    }
}

/** The intake's words for the two packages — the same two the bot uses. */
function packageLabel(value: string): string | null {
    switch (value) {
        case '100gb':
            return 'باقة 100 GB';
        case 'unlimited':
            return 'الباقة المفتوحة';
        default:
            return null;
    }
}

/**
 * «باقة 100 GB ← الباقة المفتوحة» for a «تغيير الباقة» item, or null.
 *
 * The arrow points the way the Arabic line reads, from the package the line
 * recorded as current to the recorded target: «→» in a right-to-left line would
 * point at the old package. A value LEVANT has no words for is not drawn.
 */
export function planChangeLine(task: ActivationDataEntryTask): string | null {
    if (task.operation !== 'plan_change' || task.plan_change === null || task.plan_change === undefined) return null;
    const selected = task.plan_change;
    if (Number.isSafeInteger(selected.current_plan_id) && Number(selected.current_plan_id) > 0
        && Number.isSafeInteger(selected.target_plan_id) && Number(selected.target_plan_id) > 0
        && selected.current_plan_id !== selected.target_plan_id
        && typeof selected.current_plan_name === 'string' && selected.current_plan_name.trim()
        && typeof selected.target_plan_name === 'string' && selected.target_plan_name.trim()) {
        return `${selected.current_plan_name} ← ${selected.target_plan_name}`;
    }
    const current = packageLabel(task.plan_change.current_package ?? '');
    const target = packageLabel(task.plan_change.target_package ?? '');
    if (current === null || target === null) return null;

    return `${current} ← ${target}`;
}

/** Manual completion must never be presented as a provider-confirmed change. */
export function planChangeSourceLine(task: ActivationDataEntryTask): string | null {
    if (task.operation !== 'plan_change') return null;

    switch (task.plan_change?.source) {
        case 'manual_completion':
            return 'المصدر: إنهاء يدوي للطلب';
        case 'provider_verification':
            return 'المصدر: تحقق من Starlink';
        default:
            return null;
    }
}

/**
 * The history line for a row a newer Starlink reading took out of the queue,
 * or null for any other row. Said as LEVANT's sync, with when and whose.
 */
export function supersededLine(task: ActivationDataEntryTask): string | null {
    if (task.status !== 'superseded' || task.superseded === null) return null;
    const when = task.superseded.at === null ? '' : ` — ${task.superseded.at.slice(0, 16).replace('T', ' ')}`;
    const who = task.superseded.by === null ? '' : ` (${task.superseded.by})`;

    return `تم تجاوزه بسبب مزامنة أحدث من Starlink${when}${who}`;
}
