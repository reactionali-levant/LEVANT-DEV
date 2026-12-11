/**
 * Selecting rows of the Accounts table, offering bulk edits, and Escape.
 *
 * The page holds the state; these rules decide it. A selection is the
 * accounts somebody chose, wherever they found them: a click adds or removes,
 * Shift+Click extends a range on the rendered page, the header checkbox takes
 * or releases the visible page only, and a new search, filter, sort or page
 * keeps what was chosen. The total stays within the server's limit, refused
 * whole and never added in part; an account the server says is gone is
 * marked, never dropped.
 *
 * Until 2026-11-15 the selection was page-scoped and these tests asserted the
 * opposite — a new list context cleared it, and a refresh pruned it to the
 * page. The owner gathers accounts one search at a time and edits exactly
 * those, so the old rules are restated below as the boundary that replaced
 * them, not deleted.
 */

import {
    BULK_OPERATIONS,
    EMPTY_SELECTION,
    atLimit,
    clickRow,
    escapeAction,
    markAvailability,
    offeredOperations,
    pageState,
    refreshFromPage,
    remove,
    removeUnavailable,
    selectedIds,
    selectionAfterBulk,
    togglePage,
    type SelectedAccount,
    type Selection,
} from '../../resources/js/api/accountSelection.js';

let passed = 0;
const failures: string[] = [];

function test(name: string, body: () => void): void {
    try {
        body();
        passed++;
    } catch (error) {
        failures.push(`${name}\n    ${(error as Error).message}`);
    }
}

function assert(condition: boolean, message: string): void {
    if (!condition) {
        throw new Error(message);
    }
}

function same(actual: readonly number[], expected: readonly number[], message: string): void {
    assert(JSON.stringify(actual) === JSON.stringify(expected), `${message}: got ${JSON.stringify(actual)}, expected ${JSON.stringify(expected)}`);
}

const row = (id: number): SelectedAccount => ({ id, account_number: `ST-${id}`, account_name: `اسم ${id}` });
const PAGE = [11, 12, 13, 14, 15, 16].map(row);
const OTHER_PAGE = [21, 22, 23].map(row);
const MAX = 100;
const ids = (selection: Selection) => selectedIds(selection);
const click = (selection: Selection, id: number, shift = false, page = PAGE, max = MAX) => clickRow(selection, page, id, shift, max).selection;

// ---- one row -------------------------------------------------------------------

test('a click selects one row, with its number and name, and a second click clears it', () => {
    const one = click(EMPTY_SELECTION, 13);
    same(ids(one), [13], 'one row');
    assert(one.accounts[0].account_number === 'ST-13' && one.accounts[0].account_name === 'اسم 13', 'the row was not named');
    assert(one.anchor === 13, 'the clicked row is the anchor');
    same(ids(click(one, 13)), [], 'a second click did not clear it');
});

test('accounts are kept in the order they were chosen, across pages', () => {
    let selection: Selection = EMPTY_SELECTION;
    for (const id of [15, 11]) selection = click(selection, id);
    selection = click(selection, 22, false, OTHER_PAGE);
    selection = click(selection, 13);
    same(ids(selection), [15, 11, 22, 13], 'choice order');
});

test('a row not on the page is never selected by a click', () => {
    const result = clickRow(EMPTY_SELECTION, PAGE, 99, false, MAX);
    assert(result.selection === EMPTY_SELECTION && !result.limited, 'an off-page id changed the selection');
});

// ---- Shift+Click ------------------------------------------------------------------

test('Shift+Click adds the range from the anchor, in either direction', () => {
    same(ids(click(click(EMPTY_SELECTION, 12), 15, true)), [12, 13, 14, 15], 'forward range');
    same(ids(click(click(EMPTY_SELECTION, 15), 12, true)), [15, 12, 13, 14], 'backward range, after the anchor');
});

test('a range adds to the selection and keeps the anchor for the next Shift+Click', () => {
    let selection = click(EMPTY_SELECTION, 16);
    selection = click(selection, 11);
    selection = click(selection, 13, true);
    same(ids(selection), [16, 11, 12, 13], 'the range was not added to what was selected');
    assert(selection.anchor === 11, 'the anchor moved on a Shift+Click');
    same(ids(click(selection, 14, true)), [16, 11, 12, 13, 14], 're-extension from the same anchor');
});

test('Shift+Click with no anchor on this page is an ordinary click', () => {
    const elsewhere = click(EMPTY_SELECTION, 22, false, OTHER_PAGE);
    same(ids(click(elsewhere, 14, true)), [22, 14], 'an anchor from another page drew a range');
});

// ---- the page ------------------------------------------------------------------------

test('the header checkbox takes the visible page, then releases only it', () => {
    const elsewhere = click(EMPTY_SELECTION, 22, false, OTHER_PAGE);
    const all = togglePage(elsewhere, PAGE, MAX).selection;
    same(ids(all), [22, 11, 12, 13, 14, 15, 16], 'select page');
    assert(pageState(all, PAGE.map((r) => r.id)) === 'all', 'state after select page');
    same(ids(togglePage(all, PAGE, MAX).selection), [22], 'releasing the page touched another page');
});

test('the header checkbox is indeterminate for a partial page, empty for none', () => {
    const pageIds = PAGE.map((r) => r.id);
    assert(pageState(click(EMPTY_SELECTION, 12), pageIds) === 'some', 'partial page');
    assert(pageState(EMPTY_SELECTION, pageIds) === 'none', 'empty page');
    assert(pageState(click(EMPTY_SELECTION, 22, false, OTHER_PAGE), pageIds) === 'none', 'a row elsewhere marked this page');
    assert(pageState(EMPTY_SELECTION, []) === 'none', 'an empty page read as all');
});

// ---- the limit -------------------------------------------------------------------------

test('the total never passes the limit; what would is refused whole, and said', () => {
    const three = [11, 12, 13].reduce((selection, id) => click(selection, id, false, PAGE, 4), EMPTY_SELECTION);
    assert(!atLimit(three, 4) && atLimit(click(three, 14, false, PAGE, 4), 4), 'the limit count');

    const page = togglePage(three, PAGE, 4);
    assert(page.limited && page.selection === three, 'the header took part of a page past the limit');

    const range = clickRow(click(three, 11, false, PAGE, 4), PAGE, 16, true, 4);
    assert(range.limited, 'a range past the limit was not refused');

    const full = click(three, 14, false, PAGE, 4);
    const one = clickRow(full, PAGE, 15, false, 4);
    assert(one.limited && one.selection === full, 'a click past the limit added a row');
    // Taking a row out is never limited.
    same(ids(clickRow(full, PAGE, 12, false, 4).selection), [11, 13, 14], 'a removal at the limit');
});

// ---- nothing is lost, nothing is added ----------------------------------------------------

/*
 * Replaces "a new filter, sort, page or page size is a new selection
 * context": the page no longer clears a selection when the list changes.
 * Nothing here takes a list context at all — a new page is just other rows.
 */
test('another search, filter, sort or page keeps every chosen account', () => {
    const chosen = click(click(EMPTY_SELECTION, 12), 21, false, OTHER_PAGE);
    // A page that shows none of them changes nothing.
    assert(refreshFromPage(chosen, [row(31), row(32)], 1) === chosen, 'a page without them touched the selection');
    assert(refreshFromPage(chosen, [], 2) === chosen, 'an empty result touched the selection');
});

/*
 * Replaces "a refresh drops rows that left the page, and their anchor": a row
 * that left the page is still chosen. What a page does is bring its rows'
 * current number and name, and say a shown row is available after all.
 */
test('a page brings its rows\' current names, and nothing else', () => {
    const chosen: Selection = { ...click(click(EMPTY_SELECTION, 12), 21, false, OTHER_PAGE), unavailable: [21] };
    const renamed = refreshFromPage(chosen, [{ id: 21, account_number: 'ST-21', account_name: 'اسم جديد' }, row(22)], 1);
    same(ids(renamed), [12, 21], 'the page added or dropped a row');
    assert(renamed.accounts[1].account_name === 'اسم جديد', 'the new name was not taken');
    same(renamed.unavailable, [], 'a row on screen stayed unavailable');
});

test('the server marks what is gone and never removes or adds an account', () => {
    const chosen = [11, 12, 13].reduce((selection, id) => click(selection, id), EMPTY_SELECTION);
    const answered = markAvailability(chosen, {
        accounts: [{ id: 11, account_number: 'ST-11', account_name: 'اسم محدّث' }, row(13), row(99)],
        unavailable: [12, 98],
    }, { asked: [11, 12, 13, 98, 99], at: 1 });
    same(ids(answered), [11, 12, 13], 'the answer removed or added an account');
    same(answered.unavailable, [12], 'an id outside the selection was marked');
    assert(answered.accounts[0].account_name === 'اسم محدّث', 'the answer\'s name was not taken');
    // Removing them is the employee's own act, all at once or one by one.
    same(ids(removeUnavailable(answered)), [11, 13], 'remove unavailable');
    same(removeUnavailable(answered).unavailable, [], 'the marks outlived their rows');
    same(ids(remove(answered, 12)), [11, 13], 'remove one');
    same(remove(answered, 12).unavailable, [], 'a removed row stayed marked');
    assert(remove(answered, 77) === answered, 'removing an absent row changed the selection');
});

/*
 * Availability answers arrive out of order (review, 2026-11-15). Each one is
 * the truth only about the ids it asked, as of when it was sent: an older
 * answer neither clears a newer mark nor sets a stale one, and an id it never
 * asked about is left exactly as it is.
 */
test('an availability answer that arrives late never overrules newer evidence', () => {
    const ab = [11, 12].reduce((selection, id) => click(selection, id), EMPTY_SELECTION);
    const abc = click(ab, 13);
    // Sent first, about 11 and 12; sent second, about all three, saying 13 is gone.
    const first = { answer: { accounts: [row(11), row(12)], unavailable: [] as number[] }, request: { asked: [11, 12], at: 1 } };
    const second = { answer: { accounts: [row(11), row(12)], unavailable: [13] }, request: { asked: [11, 12, 13], at: 2 } };

    const inOrder = markAvailability(markAvailability(abc, first.answer, first.request), second.answer, second.request);
    const late = markAvailability(markAvailability(abc, second.answer, second.request), first.answer, first.request);
    same(inOrder.unavailable, [13], 'in order');
    same(late.unavailable, [13], 'the late answer cleared a mark for an account it never asked about');

    // A stale mark about an id a newer answer already cleared is not taken.
    const stale = { answer: { accounts: [row(11)], unavailable: [12] }, request: { asked: [11, 12], at: 1 } };
    const fresh = { answer: { accounts: [row(11), row(12)], unavailable: [] as number[] }, request: { asked: [11, 12], at: 2 } };
    same(markAvailability(markAvailability(ab, fresh.answer, fresh.request), stale.answer, stale.request).unavailable, [], 'a stale answer re-marked an account');

    // A page showing the row is newer evidence than an answer still on its way.
    const shown = refreshFromPage({ ...ab, unavailable: [12] }, [row(12)], 3);
    same(shown.unavailable, [], 'a row on screen stayed unavailable');
    same(markAvailability(shown, stale.answer, { asked: [11, 12], at: 2 }).unavailable, [], 'an answer sent before the page re-marked a row on screen');

    // An answer about nothing it may speak for changes nothing at all.
    assert(markAvailability(late, first.answer, first.request) === late, 'a spent answer rebuilt the selection');

    // An answer is taken only for what it was asked: one naming an account
    // it was not asked about (never this server's; still never taken) marks
    // nothing — as an answer can never add an account.
    same(markAvailability(ab, { accounts: [row(11)], unavailable: [12] }, { asked: [11], at: 1 }).unavailable, [], 'an answer marked an account it was not asked about');
});

test('a bulk edit that applied clears the selection; a refused or cancelled one keeps it exactly', () => {
    const selection = [11, 12, 13].reduce((current, id) => click(current, id), EMPTY_SELECTION);
    assert(selectionAfterBulk(selection, true) === EMPTY_SELECTION, 'success kept the selection');
    assert(selectionAfterBulk(selection, false) === selection, 'a refusal changed the selection');
});

// ---- offered operations -------------------------------------------------------------------

// Notes, the account type and the financial status joined the list on the
// owner's request (2026-11-15); `notes` was this test's unknown name until
// then. The due date, the billing account and the plan joined on the owner's
// decisions the same day — `billing_account` was the undecided name here until
// then. The billing day is never a bulk edit of its own: it follows the due
// date (AccountBulkOperation::DUE_DATE), so the two cannot disagree.
test('only what the server offers, in the bar\'s order, unknown names dropped', () => {
    assert(JSON.stringify(offeredOperations(['notes', 'ownership_type', 'ameen_code', 'location'])) === JSON.stringify(['location', 'ownership_type', 'notes']), 'order or filtering');
    assert(offeredOperations([]).length === 0 && offeredOperations(undefined).length === 0, 'nothing offered still offered something');
    assert(JSON.stringify(offeredOperations([...BULK_OPERATIONS])) === JSON.stringify(BULK_OPERATIONS), 'all of them');
    assert(JSON.stringify(BULK_OPERATIONS) === JSON.stringify(['service_status', 'location', 'ownership_type', 'account_type', 'financial_status', 'notes', 'due_date', 'billing_account', 'plan']), 'the field list changed');
    for (const never of ['payment_date', 'payment_due_date', 'ameen_code', 'device_type']) {
        assert(!(BULK_OPERATIONS as readonly string[]).includes(never), `${never} became a bulk edit of its own`);
    }
});

// Row colour left the bulk edit (owner, 2026-11-14): nobody sets one by hand
// any more. A server still naming it — an old build — draws no such action.
test('row colour is no longer a bulk edit, even if a server still names it', () => {
    assert(!(BULK_OPERATIONS as readonly string[]).includes('row_color'), 'row colour is still a bulk operation');
    assert(JSON.stringify(offeredOperations(['row_color', 'location'])) === JSON.stringify(['location']), 'an offered row colour was drawn');
});

// ---- Escape -------------------------------------------------------------------------------------

test('Escape closes a dialog first, then leaves focus mode, and otherwise does nothing', () => {
    assert(escapeAction(true, true) === 'close-dialog', 'a dialog over focus mode');
    assert(escapeAction(true, false) === 'close-dialog', 'a dialog alone');
    assert(escapeAction(false, true) === 'exit-focus', 'focus mode alone');
    assert(escapeAction(false, false) === null, 'Escape acted on a plain page');
});

// ---- report ---------------------------------------------------------------------------------------

if (failures.length > 0) {
    console.error(`accountSelectionContract: ${failures.length} failing, ${passed} passing`);
    for (const failure of failures) {
        console.error(`  ✗ ${failure}`);
    }
    throw new Error(`accountSelectionContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`accountSelectionContract: ${passed} passing, 0 failing`);
