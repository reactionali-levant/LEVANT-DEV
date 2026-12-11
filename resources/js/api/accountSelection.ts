/**
 * Row selection, bulk operations and focus mode for the Accounts table — the
 * decisions, without React.
 *
 * Import-free like the other contract modules, so `npm run test:contract` runs
 * it under plain Node. The page holds the state; every rule about it is here.
 *
 * ## A selection is the accounts somebody chose, wherever they found them
 *
 * It used to be page-scoped: a new search, filter, sort or page cleared it.
 * The owner gathers accounts one search at a time — fifteen account numbers,
 * fifteen searches — and then edits exactly those, which a page-scoped
 * selection made impossible (2026-11-15). So a selection now keeps every
 * account chosen, with the number and name it was chosen by, across
 * searches, filters, sorting and pages, until the employee removes one,
 * clears it, or a bulk edit applies.
 *
 * - The header checkbox acts on the visible page only: it adds that page's
 *   rows, or takes them out, and never touches a row chosen elsewhere.
 * - The total stays within the server's limit (100). What would pass it is
 *   refused whole and said — never added in part, so nothing is added that
 *   the employee did not see added.
 * - Nothing leaves a selection on its own. An account deleted, or moved out of
 *   the employee's scope, since it was chosen is marked unavailable from the
 *   server's own answer (`bulk/selection`) and stays named until the employee
 *   removes it: the preview refuses such a selection whole, and dropping the
 *   row silently would edit fourteen accounts when fifteen were meant.
 * - The server decides the edit itself, on exactly these ids, again on apply.
 */

/**
 * The bulk edits the server may offer, in the order the bar shows them. No row
 * colour: nobody sets one by hand any more (owner, 2026-11-14); stored colours
 * are still drawn.
 */
export const BULK_OPERATIONS = ['service_status', 'location', 'ownership_type', 'account_type', 'financial_status', 'notes', 'due_date', 'billing_account', 'plan'] as const;

export type BulkOperation = (typeof BULK_OPERATIONS)[number];

/** What a selection keeps of a row, to name it when the row is not on screen. */
export type SelectedAccount = {
    id: number;
    account_number: string;
    account_name: string | null;
};

export type Selection = {
    /** The chosen accounts, in the order they were chosen. */
    accounts: SelectedAccount[];
    /** The last row clicked without Shift: where a Shift+Click range starts (on its own page). */
    anchor: number | null;
    /** Chosen ids the server last said a bulk edit would not take. Shown, never dropped. */
    unavailable: number[];
    /**
     * For each chosen id, the moment (a page's own counter) of the newest
     * evidence about it — an availability answer, or a page showing the row.
     * Answers can arrive out of order; one older than this is not the truth
     * about that id any more.
     */
    seen: Record<number, number>;
};

export const EMPTY_SELECTION: Selection = { accounts: [], anchor: null, unavailable: [], seen: {} };

/** A change to a selection, and whether the limit refused it. */
export type SelectionResult = {
    selection: Selection;
    /** True when the change would have passed the limit, so nothing changed. */
    limited: boolean;
};

/** The ids a bulk edit is sent, in the order they were chosen. */
export function selectedIds(selection: Selection): number[] {
    return selection.accounts.map((account) => account.id);
}

export function isSelected(selection: Selection, id: number): boolean {
    return selection.accounts.some((account) => account.id === id);
}

/** No room for another account. */
export function atLimit(selection: Selection, max: number): boolean {
    return selection.accounts.length >= max;
}

/**
 * One click on a row's checkbox.
 *
 * Without Shift it adds or removes that row and moves the anchor to it. With
 * Shift and an anchor on this page, it adds every row between the anchor and
 * this one inclusive (the way a spreadsheet extends a selection) and leaves
 * the anchor, so a second Shift+Click re-extends from the same row. A
 * Shift+Click with no anchor on the page is an ordinary click. An addition
 * that would pass `max` changes nothing and says so.
 */
export function clickRow(selection: Selection, page: readonly SelectedAccount[], id: number, shift: boolean, max: number): SelectionResult {
    const row = page.find((candidate) => candidate.id === id);
    if (row === undefined) return unchanged(selection);

    const pageIds = page.map((candidate) => candidate.id);
    const anchorIndex = selection.anchor === null ? -1 : pageIds.indexOf(selection.anchor);
    if (shift && anchorIndex !== -1) {
        const index = pageIds.indexOf(id);
        const [from, to] = anchorIndex <= index ? [anchorIndex, index] : [index, anchorIndex];
        const added = add(selection, page.slice(from, to + 1), max);

        return added === null ? limited(selection) : { selection: { ...added, anchor: selection.anchor }, limited: false };
    }

    if (isSelected(selection, id)) {
        return { selection: { ...remove(selection, id), anchor: id }, limited: false };
    }
    const added = add(selection, [row], max);

    return added === null ? limited(selection) : { selection: { ...added, anchor: id }, limited: false };
}

/**
 * The header checkbox: this page's rows in, or — when all of them already
 * are — this page's rows out. Rows chosen on other pages or searches stay
 * either way.
 */
export function togglePage(selection: Selection, page: readonly SelectedAccount[], max: number): SelectionResult {
    const pageIds = page.map((row) => row.id);
    if (pageState(selection, pageIds) === 'all') {
        const onPage = new Set(pageIds);
        return {
            selection: {
                accounts: selection.accounts.filter((account) => !onPage.has(account.id)),
                anchor: selection.anchor,
                unavailable: selection.unavailable.filter((id) => !onPage.has(id)),
                seen: without(selection.seen, onPage),
            },
            limited: false,
        };
    }
    const added = add(selection, page, max);

    return added === null ? limited(selection) : { selection: added, limited: false };
}

/** What the header checkbox shows for the visible page: checked, indeterminate, or empty. */
export function pageState(selection: Selection, pageIds: readonly number[]): 'none' | 'some' | 'all' {
    if (pageIds.length === 0) return 'none';
    const onPage = pageIds.filter((id) => isSelected(selection, id)).length;
    if (onPage === 0) return 'none';

    return onPage === pageIds.length ? 'all' : 'some';
}

/** One account out of the selection, by the employee's hand. */
export function remove(selection: Selection, id: number): Selection {
    if (!isSelected(selection, id)) return selection;

    return {
        accounts: selection.accounts.filter((account) => account.id !== id),
        anchor: selection.anchor === id ? null : selection.anchor,
        unavailable: selection.unavailable.filter((held) => held !== id),
        seen: without(selection.seen, new Set([id])),
    };
}

/**
 * Rows on screen bring their current number and name to the selection, and a
 * row on screen is plainly available — evidence as of `at`, newer than any
 * availability answer still on its way. The same object when nothing
 * changed, so a page load does not re-render the selection for nothing.
 */
export function refreshFromPage(selection: Selection, page: readonly SelectedAccount[], at: number): Selection {
    const shown = new Map(page.map((row) => [row.id, row]));
    let changed = false;
    const accounts = selection.accounts.map((account) => {
        const row = shown.get(account.id);
        if (row === undefined || (row.account_number === account.account_number && row.account_name === account.account_name)) {
            return account;
        }
        changed = true;

        return { id: account.id, account_number: row.account_number, account_name: row.account_name };
    });
    const onScreen = selection.accounts.filter((account) => shown.has(account.id)).map((account) => account.id);
    if (!changed && onScreen.length === 0) return selection;
    const seen = { ...selection.seen };
    for (const id of onScreen) seen[id] = Math.max(seen[id] ?? -1, at);

    return {
        accounts,
        anchor: selection.anchor,
        unavailable: selection.unavailable.filter((id) => !shown.has(id)),
        seen,
    };
}

/**
 * The server's answer on which chosen accounts a bulk edit would take now
 * (`POST …/bulk/selection`), for the ids that request `asked`, sent at `at`.
 *
 * Answers can arrive out of order, so each id takes this answer only when the
 * request asked about it AND nothing newer has spoken for it since: an old
 * answer neither clears a newer mark nor sets a stale one, and an id it never
 * asked about is left exactly as it is. Names are brought up to date for the
 * ids it speaks for; nothing is removed, and an id outside the selection is
 * never added.
 */
export function markAvailability(
    selection: Selection,
    answer: { accounts: readonly SelectedAccount[]; unavailable: readonly number[] },
    request: { asked: readonly number[]; at: number },
): Selection {
    const asked = new Set(request.asked);
    const speaksFor = new Set(selectedIds(selection).filter((id) => asked.has(id) && (selection.seen[id] ?? -1) < request.at));
    if (speaksFor.size === 0) return selection;

    const named = new Map(answer.accounts.filter((row) => speaksFor.has(row.id)).map((row) => [row.id, row]));
    const gone = new Set(answer.unavailable);
    const unavailable = new Set(selection.unavailable);
    const seen = { ...selection.seen };
    for (const id of speaksFor) {
        seen[id] = request.at;
        if (gone.has(id)) unavailable.add(id);
        else unavailable.delete(id);
    }

    return {
        accounts: selection.accounts.map((account) => {
            const row = named.get(account.id);
            return row === undefined ? account : { id: account.id, account_number: row.account_number, account_name: row.account_name };
        }),
        anchor: selection.anchor,
        unavailable: selectedIds(selection).filter((id) => unavailable.has(id)),
        seen,
    };
}

/** Every unavailable account out at once, by the employee's hand. */
export function removeUnavailable(selection: Selection): Selection {
    if (selection.unavailable.length === 0) return selection;
    const gone = new Set(selection.unavailable);

    return {
        accounts: selection.accounts.filter((account) => !gone.has(account.id)),
        anchor: selection.anchor !== null && gone.has(selection.anchor) ? null : selection.anchor,
        unavailable: [],
        seen: without(selection.seen, gone),
    };
}

/** The server's list, in the bar's order, unknown names dropped. */
export function offeredOperations(server: readonly string[] | undefined): BulkOperation[] {
    return BULK_OPERATIONS.filter((operation) => (server ?? []).includes(operation));
}

/**
 * The selection after a bulk edit returns: cleared when it applied — those
 * rows are done, and the table reloads — and kept exactly when it was refused
 * or cancelled, so nobody gathers fifteen accounts again to try again.
 */
export function selectionAfterBulk(selection: Selection, applied: boolean): Selection {
    return applied ? EMPTY_SELECTION : selection;
}

/**
 * What Escape does: closes a bulk dialog first, and only then leaves focus
 * mode. Null when it has nothing to close here.
 */
export function escapeAction(dialogOpen: boolean, focusMode: boolean): 'close-dialog' | 'exit-focus' | null {
    if (dialogOpen) return 'close-dialog';

    return focusMode ? 'exit-focus' : null;
}

/** Appends the rows not yet chosen, or null when they would pass `max`. */
function add(selection: Selection, rows: readonly SelectedAccount[], max: number): Selection | null {
    const fresh = rows.filter((row) => !isSelected(selection, row.id));
    if (selection.accounts.length + fresh.length > max) return null;
    if (fresh.length === 0) return selection;

    return {
        accounts: [...selection.accounts, ...fresh.map((row) => ({ id: row.id, account_number: row.account_number, account_name: row.account_name }))],
        anchor: selection.anchor,
        unavailable: selection.unavailable,
        seen: selection.seen,
    };
}

/** The evidence record without these ids: a removed account leaves nothing behind. */
function without(seen: Record<number, number>, ids: ReadonlySet<number>): Record<number, number> {
    return Object.fromEntries(Object.entries(seen).filter(([id]) => !ids.has(Number(id))));
}

function unchanged(selection: Selection): SelectionResult {
    return { selection, limited: false };
}

function limited(selection: Selection): SelectionResult {
    return { selection, limited: true };
}
