/**
 * An admin table wider than its column scrolls inside its own surface.
 *
 * `.admin-table-wrap` was `overflow: hidden`, for its rounded corners, and only
 * the `--scroll` variant scrolled. Pages that write the wrapper by hand had
 * their last cells — the action buttons — cut off with no way to reach them.
 * The fix is one rule, so the check is about that rule: the base wrapper
 * scrolls sideways, and nothing later in the sheet puts the clipping back.
 *
 * Read from `resources/css/app.css`, the file the browser loads.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const css = readFileSync(resolve(process.cwd(), 'resources/css/app.css'), 'utf8');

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

/** Every rule body whose selector list names exactly `.admin-table-wrap`. */
function wrapperRules(): string[] {
    const bodies: string[] = [];
    const rule = /([^{}]+)\{([^{}]*)\}/g;
    for (let match = rule.exec(css); match !== null; match = rule.exec(css)) {
        const selectors = match[1].replace(/\/\*[\s\S]*?\*\//g, '').split(',').map((s) => s.trim());
        if (selectors.includes('.admin-table-wrap')) {
            bodies.push(match[2]);
        }
    }

    return bodies;
}

test('the base wrapper scrolls sideways', () => {
    const rules = wrapperRules();
    assert(rules.length > 0, 'no .admin-table-wrap rule — the sheet was restructured');
    assert(
        rules.some((body) => /overflow-x:\s*auto/.test(body)),
        '.admin-table-wrap no longer scrolls sideways; a wide table clips its actions again',
    );
});

test('nothing on the base wrapper clips what it cannot show', () => {
    for (const body of wrapperRules()) {
        assert(!/overflow(-x)?:\s*hidden/.test(body), `.admin-table-wrap clips again: ${body.trim()}`);
    }
});

test('the wrapper never widens the page', () => {
    assert(
        wrapperRules().some((body) => /max-inline-size:\s*100%/.test(body)),
        '.admin-table-wrap may grow past its column and scroll the page instead',
    );
});

test('an action cell keeps its controls on one line, so it scrolls rather than grows', () => {
    assert(/\.admin-table \.row-actions\s*\{[^}]*flex-wrap:\s*nowrap/.test(css), 'row actions wrap again');
});

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(failure);
    }
    throw new Error(`adminTableOverflow: ${failures.length} failing, ${passed} passing`);
}

console.log(`adminTableOverflow: ${passed} passing, 0 failing`);
