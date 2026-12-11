/**
 * The design tokens, checked as numbers rather than looked at.
 *
 * Written because the Levant Link palette was applied by editing one `:root`
 * block. That is the cheapest possible way to re-skin an application and it has
 * exactly one failure mode worth guarding: a global colour change can quietly
 * make a success, a warning and an error look alike, or push text under the
 * contrast it needs, and nothing in the build would notice. A screenshot suite
 * would not notice either — the page would look fine and mean the wrong thing.
 *
 * So the assertions here are about meaning, not appearance:
 *
 *   - text on its background stays readable
 *   - the semantic colours stay far enough apart to be told apart
 *   - the brand accent never becomes body text
 *
 * Everything is read from `resources/css/app.css`, the file the browser loads.
 * A second copy of the palette in a test would be a second thing to keep in
 * step, and the drift between two copies is the defect this is preventing.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

// Resolved from the working directory rather than the module's own path: these
// tests compile to CommonJS and run through `npm run test:contract`, so
// `import.meta.url` is unavailable and npm guarantees the project root.
const cssPath = resolve(process.cwd(), 'resources/css/app.css');
const css = readFileSync(cssPath, 'utf8');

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

/** The `:root` block, which is the only place tokens are declared. */
function tokens(): Record<string, string> {
    const start = css.indexOf(':root {');
    assert(start !== -1, 'no :root block — the sheet was restructured');
    const block = css.slice(start, css.indexOf('}', start));

    const found: Record<string, string> = {};
    for (const line of block.split('\n')) {
        const match = /^\s*--([a-z0-9-]+):\s*([^;]+);/i.exec(line);
        if (match !== null) found[match[1]] = match[2].trim();
    }

    return found;
}

const T = tokens();

function rgb(value: string): [number, number, number] {
    const hex = value.trim();
    assert(/^#[0-9a-f]{6}$/i.test(hex), `not a plain hex colour: ${hex}`);

    return [
        parseInt(hex.slice(1, 3), 16),
        parseInt(hex.slice(3, 5), 16),
        parseInt(hex.slice(5, 7), 16),
    ];
}

/** WCAG relative luminance. */
function luminance(value: string): number {
    const channels = rgb(value).map((c) => {
        const s = c / 255;
        return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
}

function contrast(a: string, b: string): number {
    const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);

    return (hi + 0.05) / (lo + 0.05);
}

/** Straight-line distance in RGB. Crude, and enough to catch "these look the same". */
function distance(a: string, b: string): number {
    const [ar, ag, ab] = rgb(a);
    const [br, bg, bb] = rgb(b);

    return Math.sqrt((ar - br) ** 2 + (ag - bg) ** 2 + (ab - bb) ** 2);
}

// -- readability ---------------------------------------------------------------

test('body text is readable on the page background', () => {
    const ratio = contrast(T.ink, T.bg);
    assert(ratio >= 4.5, `--ink on --bg is ${ratio.toFixed(2)}:1, under the 4.5:1 text needs`);
});

test('body text is readable on a card', () => {
    const ratio = contrast(T.ink, T.card);
    assert(ratio >= 4.5, `--ink on --card is ${ratio.toFixed(2)}:1`);
});

test('secondary text is still readable', () => {
    // Hints, help text and table sub-labels use this. It is allowed to be
    // quieter than body text, not quieter than legible.
    const ratio = contrast(T['ink-soft'], T.card);
    assert(ratio >= 4.5, `--ink-soft on --card is ${ratio.toFixed(2)}:1`);
});

test('the interactive colour is readable as text', () => {
    // Links and button labels take this. The brand teal itself does not meet
    // this, which is exactly why --teal is a darkened form of it.
    const ratio = contrast(T.teal, T.card);
    assert(ratio >= 4.5, `--teal on --card is ${ratio.toFixed(2)}:1`);
});

test('the brand accent is not being used where text contrast is required', () => {
    // The guard on the decision itself. If somebody later sets --teal to the
    // logo colour because it looks more "correct", this fails and says why.
    const ratio = contrast(T['brand-teal'], T.card);
    assert(
        ratio < 4.5,
        `--brand-teal now reaches ${ratio.toFixed(2)}:1 on white. If that is real, `
        + 'the accent/primary split in the sheet header is out of date and should be revisited.',
    );
});

// -- the semantic colours stay distinguishable ------------------------------------

const SEMANTIC: Array<[string, string]> = [
    ['danger', 'danger-bg'],
    ['warn', 'warn-bg'],
    ['success', 'success-bg'],
];

for (const [fg, bg] of SEMANTIC) {
    test(`${fg} text is readable on its own badge`, () => {
        const ratio = contrast(T[fg], T[bg]);
        assert(ratio >= 4.5, `--${fg} on --${bg} is ${ratio.toFixed(2)}:1`);
    });

    test(`${fg} badges are readable against the page`, () => {
        const ratio = contrast(T[fg], T.bg);
        assert(ratio >= 4.5, `--${fg} on --bg is ${ratio.toFixed(2)}:1`);
    });
}

test('success, warning and danger cannot be mistaken for one another', () => {
    // The failure the identity change could have caused: three states that all
    // read as "something happened" and none of which says which.
    const pairs: Array<[string, string]> = [
        ['danger', 'warn'],
        ['danger', 'success'],
        ['warn', 'success'],
    ];

    for (const [a, b] of pairs) {
        const apart = distance(T[a], T[b]);
        assert(apart >= 60, `--${a} and --${b} are ${apart.toFixed(0)} apart in RGB — too close to distinguish`);
    }
});

test('no status colour has drifted into the brand palette', () => {
    // A danger colour that resembles the brand teal, or a success that
    // resembles the navy, means an operator reads a state by its position
    // rather than its colour — which is the same as having no colour.
    for (const status of ['danger', 'warn', 'success']) {
        for (const brand of ['teal', 'brand-teal', 'ink']) {
            const apart = distance(T[status], T[brand]);
            assert(apart >= 60, `--${status} sits ${apart.toFixed(0)} from --${brand}`);
        }
    }
});

// -- the palette is actually the company's -------------------------------------------

test('the tokens still carry the brand colours the logo files use', () => {
    // Not a style opinion: these two values were read out of the logo SVGs. If
    // they change, somebody has re-coloured the identity, and that is a
    // decision to make deliberately rather than in a refactor.
    assert(T.ink.toLowerCase() === '#0d1321', `--ink is ${T.ink}, not the brand navy`);
    assert(
        T['brand-teal'].toLowerCase() === '#66b6c7',
        `--brand-teal is ${T['brand-teal']}, not the logo teal`,
    );
});

// -- report ----------------------------------------------------------------------------

if (failures.length > 0) {
    console.error(`${failures.length} failing:`);
    console.error(failures.join('\n'));
    throw new Error(`designTokens: ${failures.length} failing, ${passed} passing`);
}

console.log(`designTokens: ${passed} passing, 0 failing`);
