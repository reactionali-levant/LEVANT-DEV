/**
 * What the keyboard does inside a form dialog, as rules rather than handlers.
 *
 * The account drawer had no keyboard rules of its own. Tab walked out of the
 * dialog into the table behind it, which `aria-modal` says is not there, and
 * Escape did nothing at all — the page deliberately leaves the drawer alone
 * because it may hold unsaved edits. Both are kept apart here, free of React
 * and the DOM, so the decisions carry real assertions.
 */

/** What one Escape press inside the dialog should do. */
export type EscapeDecision = 'ignore' | 'close' | 'warn';

/**
 * Escape closes a dialog that holds nothing to lose, and only that.
 *
 * - A layer inside the dialog that already used the key (an open dropdown
 *   marks it handled) keeps it: one Escape shuts one thing.
 * - While a write is in flight nothing closes — the drawer's own save or its
 *   separate plan change. The answer may be a refusal the operator has to
 *   read, or the only word on whether the plan changed.
 * - Unsaved edits are never thrown away by a key press. The dialog says so
 *   instead, and «إلغاء» stays the one deliberate way out without saving.
 */
export function escapeDecision(state: { handled: boolean; busy: boolean; dirty: boolean }): EscapeDecision {
    if (state.handled || state.busy) return 'ignore';

    return state.dirty ? 'warn' : 'close';
}

/**
 * Where Tab goes from the focused control, so focus cycles inside the dialog.
 *
 * Returns the control to focus instead of the browser's default, or null when
 * the default is already right (somewhere in the middle of the dialog). Focus
 * that is not inside the dialog at all — the page behind it, or nothing —
 * is brought to the first control (or the last, going backwards).
 */
export function wrapFocus<T>(controls: readonly T[], current: T | null, backwards: boolean): T | null {
    if (controls.length === 0) return null;
    const first = controls[0];
    const last = controls[controls.length - 1];
    const index = current === null ? -1 : controls.indexOf(current);

    if (index === -1) return backwards ? last : first;
    if (backwards && index === 0) return last;
    if (!backwards && index === controls.length - 1) return first;

    return null;
}
