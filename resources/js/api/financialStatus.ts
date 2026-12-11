/**
 * «مجاني» — the one free-account signal, mirrored for the client.
 *
 * The free-account determination has a SINGLE home: a device is free when, and
 * only when, `starlink_accounts.financial_status` — after trimming surrounding
 * unicode whitespace and bidi marks and collapsing internal runs of whitespace
 * to one space — is exactly «مجاني». This is the server's
 * `InvoicePopulation::isFree()`, and the two MUST agree, so the literal and the
 * normalization here are kept identical to it. The UI never adds a second field
 * or a second rule for the same meaning: it writes exactly this value, and
 * reads this same rule to decide whether the "free" control is on. No value is
 * converted or guessed — any other financial status is free text, kept verbatim.
 */
export const FREE_FINANCIAL_STATUS = 'مجاني';

/** The unicode whitespace and bidi marks the server trims from the ends. */
const EDGE = /^[\s ‎‏﻿]+|[\s ‎‏﻿]+$/gu;

/** Internal runs of whitespace the server collapses to a single space. */
const INNER = /[\s ]+/gu;

export function isFreeFinancialStatus(value: string | null | undefined): boolean {
    if (value === null || value === undefined) {
        return false;
    }
    const trimmed = value.replace(EDGE, '');
    if (trimmed === '') {
        return false;
    }

    return trimmed.replace(INNER, ' ') === FREE_FINANCIAL_STATUS;
}

/**
 * The editor's «مجاني» control, as a pure state machine.
 *
 * `status` is what will be saved to `financial_status`. `lastNonFree` is the
 * text to reveal when «مجاني» is switched off — and it NEVER holds a free
 * value. That invariant is the whole point: an earlier version stored whatever
 * the free-text box held into the fallback, so typing or picking «مجاني» made
 * the fallback «مجاني» too, and switching the toggle off restored «مجاني» and
 * left it on. Keeping the fallback non-free means switching off always reveals
 * another status (or an empty box), clearly and safely.
 *
 * Kept free of React and of the HTTP client so the interaction — pick, type,
 * paste, toggle on and off repeatedly — is asserted directly.
 */
export type FinancialStatusControl = {
    status: string;
    lastNonFree: string;
};

/** The control's state when the drawer hydrates from an account. */
export function financialStatusControl(value: string | null | undefined): FinancialStatusControl {
    const status = value ?? '';

    return { status, lastNonFree: isFreeFinancialStatus(status) ? '' : status };
}

/** Switch «مجاني» on or off. On → exact «مجاني»; off → the non-free fallback. */
export function toggleFreeFinancialStatus(state: FinancialStatusControl, free: boolean): FinancialStatusControl {
    if (free) {
        return {
            status: FREE_FINANCIAL_STATUS,
            // Capture a non-free status to restore later; never a free one.
            lastNonFree: isFreeFinancialStatus(state.status) ? state.lastNonFree : state.status,
        };
    }

    // Switching off reveals the last non-free text — never «مجاني».
    return { status: state.lastNonFree, lastNonFree: state.lastNonFree };
}

/**
 * The free-text box changed — typed, pasted, or a suggestion picked. The new
 * value alone determines the state: a free value flips the control to free and
 * clears the fallback, so switching off afterwards gives an empty box rather
 * than re-proposing «مجاني».
 */
export function editFinancialStatus(value: string): FinancialStatusControl {
    return { status: value, lastNonFree: isFreeFinancialStatus(value) ? '' : value };
}
