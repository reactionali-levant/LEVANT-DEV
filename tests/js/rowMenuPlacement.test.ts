/**
 * The row `⋮` menu is placed wholly on screen, from its measured size.
 *
 * Reported 2026-11-13 from a 13-inch laptop: actions on the accounts table
 * fell off the screen. The actions column is the last column — the far left
 * in RTL — and the menu hung leftwards from the trigger with no clamp, so at
 * every viewport measured it started 54–84px past the left edge. It also
 * trusted an estimated height and could not scroll. `placeMenu` is the one
 * placement; these are its rules, without a browser. The browser half is
 * tests/e2e/row-menu-viewport.spec.ts.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { LAYER_EDGE, placeMenu } from '../../resources/js/components/anchoredLayer.js';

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

const laptop = { width: 1093, height: 526 };
const menu = { width: 208, height: 303 };
// The actions column: a trigger near the LEFT edge of an RTL page.
const leftEdgeTrigger = (top: number) => ({ top, bottom: top + 44, left: 80, right: 124 });

function onScreen(p: { top: number; left: number; maxHeight: number }, size: { width: number; height: number }, vp: { width: number; height: number }): void {
    const height = Math.min(size.height, p.maxHeight);
    assert(p.left >= LAYER_EDGE, `left ${p.left} is past the left edge`);
    assert(p.left + Math.min(size.width, vp.width - 2 * LAYER_EDGE) <= vp.width - LAYER_EDGE, `right ${p.left + size.width} is past the right edge`);
    assert(p.top >= LAYER_EDGE, `top ${p.top} is above the screen`);
    assert(p.top + height <= vp.height - LAYER_EDGE, `bottom ${p.top + height} is below the screen`);
}

test('a trigger at the far left of an RTL table keeps the menu on screen', () => {
    const p = placeMenu(leftEdgeTrigger(100), menu, laptop, 'rtl');
    onScreen(p, menu, laptop);
    // Old behaviour, for the record: right-aligned to the trigger = 124 - 208.
    assert(124 - menu.width < 0, 'the fixture no longer reproduces the reported overflow');
});

test('room below: it drops below the trigger', () => {
    const p = placeMenu(leftEdgeTrigger(100), menu, laptop, 'rtl');
    assert(p.top === 100 + 44 + 4, `expected to open below, top=${p.top}`);
});

test('no room below but room above: it opens upwards, ending at the trigger', () => {
    const p = placeMenu(leftEdgeTrigger(450), menu, laptop, 'rtl');
    assert(p.top + menu.height === 450 - 4, `expected the bottom at the trigger's top, got ${p.top + menu.height}`);
    onScreen(p, menu, laptop);
});

test('no room on either side: the roomier side, capped so the menu scrolls', () => {
    const short = { width: 1093, height: 360 };
    const p = placeMenu(leftEdgeTrigger(160), menu, short, 'rtl');
    assert(p.maxHeight < menu.height, `expected a scrolling cap, maxHeight=${p.maxHeight}`);
    onScreen(p, menu, short);
});

test('with room to spare in RTL it still hangs from the trigger\'s start edge', () => {
    const trigger = { top: 100, bottom: 144, left: 700, right: 744 };
    const p = placeMenu(trigger, menu, laptop, 'rtl');
    assert(p.left + menu.width === 744, `expected the right edges aligned, got ${p.left + menu.width}`);
});

test('a menu wider than the screen is pinned to the edge', () => {
    const narrow = { width: 180, height: 600 };
    const p = placeMenu(leftEdgeTrigger(100), menu, narrow, 'rtl');
    assert(p.left === LAYER_EDGE, `expected left=${LAYER_EDGE}, got ${p.left}`);
});

test('the row menu uses the shared placement, not its own estimate', () => {
    const source = readFileSync(resolve(process.cwd(), 'resources/js/components/RowOperationsMenu.tsx'), 'utf8');
    assert(source.includes('placeMenu('), 'RowOperationsMenu no longer calls placeMenu');
    assert(!/estimatedHeight|\* 40 \+/.test(source), 'RowOperationsMenu estimates its height again');
});

test('the menu can scroll when capped', () => {
    const css = readFileSync(resolve(process.cwd(), 'resources/css/app.css'), 'utf8');
    const body = /\.row-menu\s*\{([^}]*)\}/.exec(css)?.[1] ?? '';
    assert(/overflow-y:\s*auto/.test(body), '.row-menu cannot scroll, so a capped menu hides its last actions');
});

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(failure);
    }
    throw new Error(`rowMenuPlacement: ${failures.length} failing, ${passed} passing`);
}

console.log(`rowMenuPlacement: ${passed} passing, 0 failing`);
