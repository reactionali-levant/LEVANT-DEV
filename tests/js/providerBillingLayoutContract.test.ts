/*
 * The breakdown cards must not clip their own rows.
 *
 * The bug: «التفصيل حسب حساب الفوترة» and the amount card above it rendered
 * their headers and the amount chips, and nothing else — the account name, the
 * count and the subtotal were simply gone, at every viewport width tested.
 *
 * The cause was two rules meeting:
 *
 *  1. `.pb-mix` — the chip row — sat inside a `<td>` with `overflow-x: auto` and
 *     `max-inline-size: 100%`. A percentage max-width in a table cell is
 *     circular (the cell is sized FROM its content), so it is ignored while
 *     measuring, and every chip is `flex: none; white-space: nowrap`. The cell's
 *     MIN-CONTENT width became all the chips laid end to end, and a table never
 *     shrinks below min-content.
 *
 *  2. `.pb-sub` clipped with a flat `overflow: hidden`, and unlike the main
 *     ledger table had no `overflow-x: auto` anywhere. So the columns past the
 *     clip edge were cut off instead of scrollable.
 *
 * It was never a breakpoint problem, which is why a media query would not have
 * fixed it: four chips outrun a half-width grid column on a 1440px desktop just
 * as they outrun the full width on a phone.
 *
 * These assertions are deliberately narrow. They do not describe what the cards
 * look like — a stylesheet scan cannot know that — they pin the two specific
 * declarations whose return would reproduce the clipping.
 */

import { readFileSync } from 'node:fs';
import { strict as assert } from 'node:assert';

const failures: string[] = [];

function check(name: string, fn: () => void): void {
    try {
        fn();
    } catch (error) {
        failures.push(`${name}: ${(error as Error).message}`);
    }
}

/** Comments stripped: this stylesheet explains the bug in prose naming the rules. */
function withoutComments(css: string): string {
    return css.replace(/\/\*[\s\S]*?\*\//g, '');
}

const css = withoutComments(readFileSync('resources/css/app.css', 'utf8'));

/** The declarations of the first rule with this exact selector. */
function rule(selector: string): string {
    const at = css.indexOf(selector + ' {');
    if (at === -1) return '';
    const open = css.indexOf('{', at);

    return css.slice(open + 1, css.indexOf('}', open));
}

check('the amount chips wrap instead of scrolling sideways', () => {
    const body = rule('.pb-mix');

    assert.notEqual(body, '', '.pb-mix rule not found');
    assert.match(body, /flex-wrap\s*:\s*wrap/, 'the chips no longer wrap');
    // The exact declaration that made the cell unboundedly wide.
    assert.doesNotMatch(body, /overflow-x\s*:\s*auto/,
        'the chip row scrolls sideways again — this is what clipped the card');
});

check('the chip row contributes no intrinsic width of its own', () => {
    // Without this a flex container still reports its content's width as its
    // min-content size, which is what a table cell measures.
    assert.match(rule('.pb-mix'), /min-inline-size\s*:\s*0/,
        '.pb-mix can force its table cell wide again');
});

check('a breakdown card scrolls horizontally rather than clipping', () => {
    const body = rule('.pb-sub');

    assert.notEqual(body, '', '.pb-sub rule not found');
    // `overflow: hidden` on both axes is the regression: it makes anything
    // wider than the card unreachable rather than scrollable.
    assert.doesNotMatch(body, /overflow\s*:\s*hidden\s*;/,
        '.pb-sub clips on both axes again');
    assert.match(body, /overflow\s*:\s*auto hidden/,
        '.pb-sub no longer offers a horizontal scroll');
});

check('the main ledger table still has its own scroll region', () => {
    // The control. The mini tables were broken precisely because they lacked
    // what this one has had since it was written; if this disappeared the
    // comparison the fix is built on would be gone too.
    assert.match(rule('.pb-table-wrap'), /overflow-x\s*:\s*auto/);
});

check('the split collapses to one column on narrow viewports', () => {
    // Not the fix — the bug reproduced at 1440px — but the cards still have to
    // stack on a phone, and losing this while fixing the clipping would trade
    // one layout problem for another.
    assert.match(css, /\.pb-split\s*\{\s*grid-template-columns\s*:\s*minmax\(0, 1fr\)/,
        'the breakdown cards no longer stack on narrow screens');
});

check('no breakdown rule pins a fixed height', () => {
    // The tempting non-fix: a min-height large enough to reveal the rows, which
    // hides the clipping at one content size and leaves it at every other.
    for (const selector of ['.pb-sub', '.pb-mix', '.pb-mini']) {
        const body = rule(selector);
        assert.doesNotMatch(body, /(^|[;\s])(height|min-height|max-height)\s*:/,
            `${selector} pins a height instead of sizing to its content`);
    }
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('providerBillingLayoutContract: ok');
