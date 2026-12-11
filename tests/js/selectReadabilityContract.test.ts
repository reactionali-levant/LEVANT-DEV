/*
 * Dropdown options must be readable without hovering them.
 *
 * The bug: the operation-type dropdown in the supplier panel rendered its
 * options as white text on a white background, so the list looked empty until
 * the pointer moved over an entry and the browser painted its own hover colours.
 *
 * Two independent causes, one class of defect — a `<select>` that never states
 * what colour its options are:
 *
 *  1. The EXTENSION panel has no shadow DOM. `styles.css` is injected as a
 *     content-script stylesheet into starlink.com's document, so the panel's
 *     `<option>` elements live in the host page's DOM and inherit whatever
 *     starlink.com's stylesheet says. `.lsb-select` declared a white background
 *     and no colour at all, so the host page decided the text.
 *
 *  2. The SPA sets `appearance: none` on `select` and styled `select option`
 *     with padding only. Same latent hole, on every native select in the app.
 *
 * Asserted against the shipped stylesheets because what is being proved is that
 * a DECLARATION exists. A rendering test cannot see a colour the browser
 * inherited from a page it did not load.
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

const EXT = 'extensions/levant-supplier-billing/styles.css';
const SPA = 'resources/css/app.css';

/**
 * Comments are stripped first.
 *
 * Both stylesheets explain these rules in prose, and the prose names the very
 * things being asserted against — a scan that read a comment saying "no
 * `!important` anywhere" as a violation would make the honest comment the thing
 * that fails the build.
 */
function withoutComments(css: string): string {
    return css.replace(/\/\*[\s\S]*?\*\//g, '');
}

const ext = withoutComments(readFileSync(EXT, 'utf8'));
const spa = withoutComments(readFileSync(SPA, 'utf8'));

/** The declarations inside the first rule whose selector matches. */
function rule(css: string, selector: string): string {
    const at = css.indexOf(selector + ' {');
    const alt = at === -1 ? css.indexOf(selector + '{') : at;
    if (alt === -1) return '';
    const open = css.indexOf('{', alt);
    const close = css.indexOf('}', open);

    return css.slice(open + 1, close);
}

/* ---- the extension panel -------------------------------------------------- */

check('the panel select states its own text colour', () => {
    // Not inherited. The panel is injected into a third-party page, so
    // "whatever the parent says" is whatever starlink.com says.
    const body = rule(ext, '.lsb-select');

    assert.notEqual(body, '', '.lsb-select rule not found');
    assert.match(body, /(^|[;\s])color\s*:/, '.lsb-select declares no color');
    assert.match(body, /background/, '.lsb-select declares no background');
});

check('the panel states option colours explicitly', () => {
    // The option POPUP is the half that was invisible; the closed control was
    // always fine, which is why the bug survived review.
    assert.match(ext, /\.lsb-panel\s+\.lsb-select\s+option\s*\{/,
        'no option rule for the panel select');

    const body = rule(ext, '.lsb-panel .lsb-select option');
    assert.match(body, /(^|[;\s])color\s*:/, 'option text colour is still inherited');
    assert.match(body, /background/, 'option background is still inherited');
});

check('the option rule outranks a host-page option selector', () => {
    // `.lsb-panel .lsb-select option` is (0,2,1). starlink.com would need two
    // classes AND the element to tie, and the stylesheet uses no `!important`
    // anywhere — specificity is how this file has always defended itself.
    assert.equal(ext.includes('!important'), false,
        'the fix reached for !important instead of specificity');
});

/* ---- the SPA -------------------------------------------------------------- */

check('the SPA states option colours explicitly', () => {
    const body = rule(spa, 'select option');

    assert.notEqual(body, '', 'no `select option` rule');
    assert.match(body, /(^|[;\s])color\s*:/, 'SPA option text colour is still inherited');
    assert.match(body, /background-color\s*:/, 'SPA option background is still inherited');
});

check('the SPA uses design tokens rather than literals', () => {
    const body = rule(spa, 'select option');

    assert.match(body, /var\(--/, 'the option colours bypass the theme tokens');
});

/* ---- neither fix is hover-only -------------------------------------------- */

check('readability does not depend on hover', () => {
    // The tempting non-fix: colour the option only in `:hover`, which makes the
    // reported symptom disappear while leaving the list unreadable.
    for (const [label, css, selector] of [
        ['extension', ext, '.lsb-panel .lsb-select option'],
        ['SPA', spa, 'select option'],
    ] as const) {
        const body = rule(css, selector);
        assert.match(body, /(^|[;\s])color\s*:/,
            `${label}: the base option rule has no colour of its own`);
    }
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('selectReadabilityContract: ok');
