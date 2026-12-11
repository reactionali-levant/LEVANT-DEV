/**
 * The controls are one shape, checked as text rather than looked at.
 *
 * The owner's complaint was that the fields, the dropdowns and the buttons did
 * not line up — and the cause was not a bad value anywhere, it was four copies
 * of the same values that had drifted: `2.75rem` in one rule, a browser
 * default in another, `.65rem .85rem` here and `.45rem .85rem` there. Nothing
 * was wrong enough to point at, and the row still looked ragged.
 *
 * So the fix was a single set of `--control-*` tokens, and the thing worth
 * guarding is not the numbers themselves — those are a design decision and may
 * change — but that every control still reads them. A rule that hard-codes
 * `min-height: 44px` would look identical today and drift again the first time
 * the token moves.
 *
 * Read from `resources/css/app.css`, the file the browser loads. A second copy
 * of the values in a test would be one more thing to keep in step, which is
 * the defect this exists to prevent.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const css = readFileSync(resolve(process.cwd(), 'resources/css/app.css'), 'utf8');

let failures: string[] = [];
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

/** A declaration block by its selector, with comments stripped. */
function block(selector: string): string {
    const at = css.indexOf(selector);
    assert(at !== -1, `no rule for \`${selector}\` — the sheet was restructured`);

    const open = css.indexOf('{', at);
    const close = css.indexOf('}', open);

    return css.slice(open + 1, close).replace(/\/\*[\s\S]*?\*\//g, '');
}

const CONTROL_TOKENS = [
    '--control-h',
    '--control-pad-x',
    '--control-pad-y',
    '--control-radius',
    '--control-border',
    '--control-bg',
    '--control-affix',
];

// -- the tokens exist -----------------------------------------------------------

test('every control token is declared', () => {
    for (const token of CONTROL_TOKENS) {
        assert(css.includes(`${token}:`), `${token} is not declared`);
    }
});

test('the touch target floor is 44px', () => {
    // Not a preference. These forms are filled in one-handed on a phone, and
    // this was tried at 36px for density once and failed on the owner's own
    // phone inside a minute. If it changes, that should be a decision.
    const match = /--control-h:\s*([0-9.]+)rem/.exec(css);
    assert(match !== null, '--control-h is no longer expressed in rem');
    const px = parseFloat(match![1]) * 16;
    assert(px >= 44, `--control-h is ${px}px, under the 44px a finger needs`);
});

// -- the controls read them -------------------------------------------------------

test('the shared control rule is driven by the tokens, not by literals', () => {
    const rule = block('.control,\n.field input,');

    for (const property of ['min-height', 'padding', 'border', 'border-radius', 'background-color']) {
        const line = new RegExp(`${property}:\\s*([^;]+);`).exec(rule);
        assert(line !== null, `the control rule no longer sets ${property}`);
        assert(
            line![1].includes('var(--control-'),
            `${property} is hard-coded as \`${line![1].trim()}\` instead of reading its token`,
        );
    }
});

test('the custom dropdown reserves the same room for its chevron as a native one', () => {
    // The chevron sits on the inline-start edge in this right-to-left
    // interface. If the trigger and the native fallback reserve different
    // amounts of room, long Arabic labels are clipped in one and not the
    // other — which is the bug that started all of this.
    // The native rule is found by its own content rather than by selector:
    // `select {` also appears inside the shared control rule's selector list,
    // and matching that one made this assertion pass against the wrong block.
    const nativeAt = css.indexOf('appearance: none;');
    assert(nativeAt !== -1, 'the native select rule no longer strips the system arrow');
    const nativeRule = css.slice(nativeAt, css.indexOf('}', nativeAt));

    const rules: Array<[string, string]> = [
        ['.sel__trigger', block('.sel__trigger {')],
        ['native select', nativeRule],
    ];

    for (const [name, rule] of rules) {
        assert(
            /padding-inline-start:\s*var\(--control-affix\)/.test(rule),
            `${name} does not reserve --control-affix for the chevron`,
        );
    }
});

test('the dropdown trigger inherits the control shape rather than restating it', () => {
    // `.sel__trigger` carries the `control` class in the markup, so it must NOT
    // set height, padding or radius of its own — a second declaration is how
    // the shapes drifted apart the first time.
    const rule = block('.sel__trigger {');

    for (const property of ['min-height', 'border-radius', 'border:']) {
        assert(
            !new RegExp(`(^|\\s)${property}`).test(rule),
            `.sel__trigger sets its own ${property}; it should come from .control`,
        );
    }
});

// -- motion is a token too ----------------------------------------------------------

test('the easing curve is declared once', () => {
    assert(/--ease-out:\s*cubic-bezier/.test(css), '--ease-out is missing');
    // `ease-in` withholds movement for the first few frames, which is exactly
    // when the eye is on the element — the same duration reads as slower.
    const uses = css.match(/transition:[^;]*\bease-in\b(?!-out)/g) ?? [];
    assert(uses.length === 0, `${uses.length} transition(s) use ease-in: ${uses.join(' | ')}`);
});

test('reduced motion is honoured', () => {
    assert(
        css.includes('prefers-reduced-motion'),
        'no prefers-reduced-motion block — animation can cause motion sickness',
    );
});

// -- stacking: an open dropdown is the topmost thing on screen -------------------------

/**
 * The bug this guards is not visible in a screenshot of the CSS.
 *
 * `.sel__list` is portaled to `document.body`, so it stacks against the root
 * rather than against the control that opened it. It sat at `z-index: 60`
 * while `.modal-overlay` sat at 1000, so the classification dropdown inside
 * the hierarchy form drawer opened, loaded its options and painted them
 * underneath the dialog. The report was "the dropdown is empty" — and the
 * request was 200 with four records in it.
 *
 * Asserted as "higher than every other layer" rather than "equals 1100",
 * because the number is a design decision and the invariant is not.
 */
function zIndexOf(selector: string): number {
    const at = css.indexOf(`${selector} {`);
    assert(at !== -1, `${selector} is missing from app.css`);
    const block = css.slice(at, css.indexOf('}', at));
    const found = /z-index:\s*(\d+)/.exec(block);
    assert(found !== null, `${selector} declares no z-index`);
    return Number(found![1]);
}

test('the dropdown list outranks every other stacking layer', () => {
    const list = zIndexOf('.sel__list');
    const others = [...css.matchAll(/z-index:\s*(\d+)/g)]
        .map((m) => Number(m[1]))
        .filter((value) => value !== list);
    const highest = Math.max(...others);

    assert(
        list > highest,
        `.sel__list is z-index ${list} but another layer reaches ${highest} — `
        + 'an open dropdown would paint behind it and read as empty',
    );
});

test('the dropdown clears the modal overlay specifically', () => {
    // Named on its own because this is the pairing that actually broke, and a
    // future overlay could pass the test above while this one regressed.
    assert(
        zIndexOf('.sel__list') > zIndexOf('.modal-overlay'),
        '.sel__list sits under .modal-overlay — dropdowns inside dialogs will be invisible',
    );
});

// -- report -----------------------------------------------------------------------------

if (failures.length > 0) {
    console.error(`${failures.length} failing:`);
    console.error(failures.join('\n'));
    throw new Error(`controlTokens: ${failures.length} failing, ${passed} passing`);
}

console.log(`controlTokens: ${passed} passing, 0 failing`);
