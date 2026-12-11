/*
 * What a KPI card does to the filters when it is pressed.
 *
 * A card is a shortcut INTO the rows behind its own number, which makes the
 * rule about the filters it does NOT set as much as the one it does. Pressing
 * «مشاكل تحتاج متابعة» while «بانتظار الدفع» is still applied opens the
 * intersection of two queues — a list that is smaller than the number on the
 * card the operator just pressed, with nothing on screen saying why.
 *
 * There are two such cards. There were four: «غير مطابق» and «اختلاف حساب
 * الفوترة» opened the capture-time `match_state`, which never cleared when the
 * account was created or its mailbox corrected, and a third card opened the
 * union of both with the cycle. The owner asked for one attention concept
 * (2026-10-14); the server decides it, and its card is the only way in.
 *
 * So one press produces the COMPLETE shortcut state, never a patch: every
 * competing selection is cleared by construction rather than by remembering to
 * clear it. Pressing the active card again returns to `NO_SHORTCUT`, so an
 * operator can always get back out of a card they pressed by mistake.
 *
 * The month, the billing mailbox, the search and the operation type are absent
 * from this module on purpose. They are the WORKSPACE — the slice the KPI was
 * computed under — so clearing them would open a list the number never
 * described.
 *
 * Pure functions in their own module because the page imports axios and cannot
 * be loaded by the Node contract runner.
 */

export type SettlementStatus = 'all' | 'unpaid' | 'paid';

/** The filters a KPI card owns. Everything else on the bar is untouched by one. */
export interface ShortcutFilters {
    settlementStatus: SettlementStatus;
    needsReview: boolean;
}

/** Which card was pressed. Exactly one target per card. */
export type KpiShortcut =
    | { settlement: SettlementStatus }
    | { review: boolean };

export const NO_SHORTCUT: ShortcutFilters = {
    settlementStatus: 'all',
    needsReview: false,
};

/** The two cards, defined once so the page and the rule cannot disagree. */
export const KPI_SHORTCUTS = {
    remaining: { settlement: 'unpaid' },
    needsReview: { review: true },
} as const satisfies Record<string, KpiShortcut>;

/** The COMPLETE state pressing this card produces — never a patch over the current one. */
export function shortcutTarget(shortcut: KpiShortcut): ShortcutFilters {
    if ('settlement' in shortcut) return { ...NO_SHORTCUT, settlementStatus: shortcut.settlement };

    return { ...NO_SHORTCUT, needsReview: shortcut.review };
}

/**
 * Is the table showing EXACTLY what this card is a shortcut to?
 *
 * Both fields, not just the one the card owns. Checking only its own field is
 * the defect this replaced: with `needs_review` on AND another drilldown
 * selected, the queue card read as active over a list far smaller than the
 * number printed on it, and nothing on screen said why. A card claims the rows
 * behind its own figure, so it may only look pressed when that is what is
 * underneath it.
 */
export function isShortcutActive(current: ShortcutFilters, shortcut: KpiShortcut): boolean {
    const target = shortcutTarget(shortcut);

    return current.settlementStatus === target.settlementStatus
        && current.needsReview === target.needsReview;
}

/**
 * Press a card.
 *
 * Exactly its own state already → back out to `NO_SHORTCUT`. Anything else —
 * including its own filter sitting under competing drilldowns — NORMALISES to
 * the card's exact target, which is the press an operator means when the list
 * is not yet the one the card describes.
 */
export function toggleKpiShortcut(
    current: ShortcutFilters,
    shortcut: KpiShortcut,
): ShortcutFilters {
    return isShortcutActive(current, shortcut) ? NO_SHORTCUT : shortcutTarget(shortcut);
}
