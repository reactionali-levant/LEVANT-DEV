/**
 * The Accounts table's layout promises, in ordinary and in focus mode.
 *
 * A wide table is usable because three things never move — the header, the
 * account number at the inline start, the actions at the inline end — and
 * because it scrolls inside its own frame instead of widening the page. Focus
 * mode keeps all of that while giving the table the screen. Each is one rule
 * somewhere in the sheet or the shell, so each is checked here, against the
 * files the browser actually loads.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const css = readFileSync(resolve(process.cwd(), 'resources/css/app.css'), 'utf8');
const shell = readFileSync(resolve(process.cwd(), 'resources/js/components/AppShell.tsx'), 'utf8');
const page = readFileSync(resolve(process.cwd(), 'resources/js/pages/StarlinkAccountsPage.tsx'), 'utf8');

const failures: string[] = [];
let passed = 0;

function test(name: string, fn: () => void): void {
    try {
        fn();
        passed += 1;
    } catch (error) {
        failures.push(`  ✗ ${name}\n    ${(error as Error).message}`);
    }
}

function assert(condition: boolean, message: string): void {
    if (!condition) throw new Error(message);
}

/** The bodies of every rule whose selector list includes `selector` exactly. */
function rules(selector: string): string[] {
    const bodies: string[] = [];
    const rule = /([^{}]+)\{([^{}]*)\}/g;
    for (let match = rule.exec(css); match !== null; match = rule.exec(css)) {
        const selectors = match[1].replace(/\/\*[\s\S]*?\*\//g, '').split(',').map((s) => s.trim());
        if (selectors.includes(selector)) bodies.push(match[2]);
    }

    return bodies;
}

function declares(selector: string, declaration: RegExp): boolean {
    return rules(selector).some((body) => declaration.test(body));
}

test('displayed plan price never sorts by historical raw money', () => {
    const columns = readFileSync(resolve(process.cwd(), 'resources/js/components/accountColumns.tsx'), 'utf8');
    const block = columns.slice(columns.indexOf('    financial_value: {'), columns.indexOf('    // payment_date'));
    assert(block.includes('a.plan_sell_price.amount') && block.includes('a.plan_sell_price.currency'), 'the displayed linked price is missing');
    assert(!block.includes('a.financial_value_amount'), 'historical money is displayed as a plan price');
    assert(page.includes("column !== 'financial_value'"), 'legacy-money sorting is offered for the new price display');
});

test('the header stays while the body scrolls', () => {
    assert(declares('.accounts-table thead th', /position:\s*sticky/), 'the header is not sticky');
    assert(declares('.accounts-table thead th', /inset-block-start:\s*0/), 'the sticky header is not pinned to the top');
});

test('the account number is pinned to the inline start, the actions to the inline end', () => {
    assert(declares('.accounts-table__sticky', /position:\s*sticky/) && declares('.accounts-table__sticky', /inset-inline-start:\s*0/),
        'the identity column is not pinned to the inline start');
    assert(declares('.accounts-table__sticky-end', /position:\s*sticky/) && declares('.accounts-table__sticky-end', /inset-inline-end:\s*0/),
        'the actions column is not pinned to the inline end');
    for (const selector of ['.accounts-table__sticky', '.accounts-table__sticky-end']) {
        for (const body of rules(selector)) {
            assert(!/(^|[\s;])(left|right):/.test(body), `${selector} uses a physical edge, which breaks in RTL: ${body.trim()}`);
        }
    }
});

test('the table scrolls inside its own frame', () => {
    assert(declares('.admin-table-wrap', /overflow-x:\s*auto/), 'the wrapper no longer scrolls sideways');
    assert(rules('.admin-table-wrap--scroll:has(.accounts-table)').some((body) => /overflow:\s*auto/.test(body)),
        'the accounts table does not scroll in both directions inside its wrapper');
});

test('focus mode is the app\'s own: no sidebar in the shell, one column, no reading width', () => {
    assert(/\{!focus && <Sidebar/.test(shell), 'AppShell still renders the sidebar in focus mode');
    assert(declares('.app-shell--focus', /grid-template-columns:\s*minmax\(0,\s*1fr\)/), 'the focus shell keeps the sidebar column');
    assert(declares('.app-shell--focus .app-main', /max-width:\s*none/), 'the focus page keeps the reading width');
    assert(!/requestFullscreen|fullscreenElement/.test(page), 'focus mode depends on the browser Fullscreen API');
});

test('in focus mode the table takes the height and still scrolls inside itself', () => {
    const wrap = '.accounts-workspace--focus .accounts-table-card > .admin-table-wrap--scroll:has(.accounts-table)';
    assert(declares(wrap, /max-block-size:\s*none/) && declares(wrap, /flex:\s*1 1 0/), 'the focused table does not fill the space');
    assert(declares('.accounts-workspace--focus', /block-size:\s*calc\(100dvh/), 'the focused workspace does not take the viewport');
    // The floor belongs to the table's frame itself. It was on the card, and on
    // a 390px phone the wrapped selection bar filled that floor: the frame
    // shrank to 44px, its header row, with the filters open.
    assert(declares(wrap, /min-block-size:\s*min\(\d/), 'the table frame has no floor when the filters are open');
    assert(!declares(wrap, /min-block-size:\s*0/), 'the table frame may shrink to nothing');
});

test('the way out of focus mode comes first and wraps on a phone', () => {
    const bar = page.slice(page.indexOf('className="accounts-focusbar"'));
    assert(bar.indexOf('accounts_focus_exit') !== -1 && bar.indexOf('accounts_focus_exit') < bar.indexOf('summary'),
        'the exit is not the first control of the focus toolbar');
    assert(declares('.accounts-focusbar', /flex-wrap:\s*wrap/), 'the focus toolbar does not wrap');
    // The bar is a column now (its count and edits, a notice, the list of what
    // is chosen); the row of controls is what must wrap on a phone.
    assert(declares('.accounts-bulkbar__row', /flex-wrap:\s*wrap/), 'the selection bar does not wrap');
});

/*
 * The bar used to sit inside the table card, asserted here by its position
 * there. A selection is kept across searches and pages now, so the bar sits
 * above the results — the table AND the "no matches" state — and is shown
 * when the search finds none of the chosen accounts, or nothing. (Checked by
 * its own position: the old form read -1 for a bar no longer in the card and
 * passed regardless.)
 */
test('the selection bar sits above the results, not over them, whatever the search finds', () => {
    for (const body of rules('.accounts-bulkbar')) {
        assert(!/position:\s*(fixed|absolute)/.test(body), `the selection bar floats over the table: ${body.trim()}`);
    }
    const bar = page.indexOf('<AccountSelectionBar');
    assert(bar !== -1, 'the selection bar is gone');
    assert(bar < page.indexOf('accounts_no_results_title'), 'the selection bar is not above the "no matches" state');
    assert(bar < page.indexOf('accounts-table-card'), 'the selection bar is not above the table');
    assert(/\{selectable && selection\.accounts\.length > 0 && \(\s*<AccountSelectionBar/.test(page), 'the bar depends on something besides a selection');
});

// ---- the selection checkboxes ----------------------------------------------------------------

/** Every selection box on the page, with the label that wraps it (if any). */
function selectionTargets(): { wrapped: number; boxes: number; labels: string[] } {
    const boxes = (page.match(/className="accounts-select"/g) ?? []).length;
    const labels = [...page.matchAll(/<label\s+className="accounts-select-target"[\s\S]*?>\s*(<input[\s\S]*?\/>)\s*<\/label>/g)].map((m) => m[1]);
    const wrapped = labels.filter((inner) => /^\s*<input\s[\s\S]*?className="accounts-select"[\s\S]*?\/>\s*$/.test(inner)).length;

    return { wrapped, boxes, labels };
}

test('both selection checkboxes sit inside a label that is their target', () => {
    const { wrapped, boxes, labels } = selectionTargets();
    assert(boxes === 2, `expected the page box and the row box, found ${boxes}`);
    assert(wrapped === 2 && labels.length === 2, `a selection box is not wrapped by its own label (${wrapped} of ${boxes})`);
});

test('the label adds no spoken text, and a row label decides only its own clicks', () => {
    // The input's aria-label stays its whole name: nothing but the input is
    // inside the label, so a screen reader hears it once.
    for (const inner of selectionTargets().labels) {
        assert(inner.replace(/<input\s[\s\S]*?\/>/, '').trim() === '', `the label carries more than the box: ${inner.trim().slice(0, 80)}`);
    }
    assert(/aria-label=\{ar\.accounts_select_page\}/.test(page), 'the page box lost its name');
    assert(/aria-label=\{ar\.accounts_select_row\.replace\(':number', account\.account_number\)\}/.test(page), 'the row box no longer names its account');

    // The browser forwards a label click to the box WITHOUT Shift (found in
    // the browser, 2026-10-19). So the row label decides a click on its own
    // padding from that click, cancels the forwarded one, and leaves a click
    // on the box — which bubbles to it — to the box: one decision per click.
    const rowLabel = page.slice(page.indexOf('<label\n'), page.indexOf("aria-label={ar.accounts_select_row"));
    assert(/if \(event\.target !== event\.currentTarget\) return;/.test(rowLabel), 'the row label also decides the click that bubbles from the box — a double toggle');
    assert(/event\.preventDefault\(\);/.test(rowLabel), 'the row label lets the browser forward its click as well — a double toggle without Shift');
    assert(/selectRow\(account\.id, event\.shiftKey\)/.test(rowLabel), 'the row label drops Shift');
    // The page box needs no Shift: its label stays a plain label.
    assert(/<label className="accounts-select-target">\s*<input[\s\S]*?aria-label=\{ar\.accounts_select_page\}/.test(page), 'the page label grew a handler');
});

test('the target is at least 32px tall while the box stays compact and the row does not grow', () => {
    assert(declares('.accounts-select-target', /min-block-size:\s*2rem/), 'the label target is under 2rem (32px) tall');
    assert(declares('.accounts-select-target', /min-inline-size:\s*2rem/), 'the label target is under 2rem wide');
    assert(declares('.accounts-select-target', /margin-block:\s*-\.5rem/), 'the target is not pulled into the cell padding — the row would grow');
    assert(declares('.accounts-select', /block-size:\s*1\.05rem/), 'the box itself was enlarged');
    assert(!/^\s*(left|right):/m.test(rules('.accounts-select-target').join('\n')), 'the target uses a physical edge, which breaks in RTL');
});

test('the row box still reads Shift from its click, and the page box keeps all, none and the cap', () => {
    // The row box's own tag, to its close — not a fixed length of source,
    // which a new attribute (the limit's `disabled`) pushed past.
    const tail = page.slice(page.indexOf("aria-label={ar.accounts_select_row"));
    const row = tail.slice(0, tail.indexOf('/>'));
    assert(/onChange=\{\(\) => undefined\}/.test(row), 'the row box decides on change, which never carries Shift');
    assert(/onClick=\{\(event\) => selectRow\(account\.id, event\.shiftKey\)\}/.test(row), 'the row click no longer passes Shift');
    assert(/changeSelection\(clickRow\(selection, pageRows, accountId, shift, maxBulkRows\)\)/.test(page), 'selectRow no longer passes Shift (or the cap) to clickRow');
    assert(/el\.indeterminate = pageSelection === 'some'/.test(page), 'the page box lost its partial state');
    assert(/togglePage\(selection, pageRows, maxBulkRows\)/.test(page), 'the page box lost its cap');
});

test('nobody without a bulk edit is offered a selection box', () => {
    assert(/const selectable = bulkOperations\.length > 0;/.test(page), 'selection no longer follows the offered operations');
    const guarded = (page.match(/\{selectable && \(\s*(?:\/\/[^\n]*\n\s*)*<label\s+className="accounts-select-target"/g) ?? []).length;
    assert(guarded === 2, `a selection target renders without the selectable guard (${guarded} of 2)`);
});

if (failures.length > 0) {
    console.error(`accountsTableLayoutContract: ${failures.length} failing, ${passed} passing`);
    console.error(failures.join('\n'));
    throw new Error(`accountsTableLayoutContract: ${failures.length} failing`);
}

console.log(`accountsTableLayoutContract: ${passed} passing, 0 failing`);
