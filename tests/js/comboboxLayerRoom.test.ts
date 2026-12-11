/**
 * How tall the searchable list may be, by the room its field leaves.
 *
 * The hierarchy list was absolute inside its field, so the bulk move dialog
 * clipped it on a laptop. It now floats in the dropdown layer
 * (`anchoredLayer`), placed by `placeLayer` and capped by `layerRoom`, so a
 * list that cannot have its 15rem scrolls inside itself instead of leaving
 * the window. These are the rules without a browser; the browser half is
 * tests/e2e/combobox-layer.spec.ts.
 */
import { LAYER_EDGE, layerRoom, type LayerPlacement } from '../../resources/js/components/anchoredLayer.js';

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

function equal(actual: number, expected: number, message: string): void {
    if (actual !== expected) throw new Error(`${message}: expected ${expected}, got ${actual}`);
}

const at = (top: number, drop: 'down' | 'up'): LayerPlacement => ({ top, left: 100, width: 300, drop });

test('a list that drops down may reach the bottom edge, less the margin', () => {
    equal(layerRoom(at(300, 'down'), 720), 720 - 300 - LAYER_EDGE, 'down');
});

test('a list that flips up may reach the top edge, less the margin', () => {
    // `top` is the field's top edge less the gap: the list hangs above it.
    equal(layerRoom(at(500, 'up'), 720), 500 - LAYER_EDGE, 'up');
});

test('no room is no room, never a negative height', () => {
    equal(layerRoom(at(716, 'down'), 720), 0, 'past the bottom');
    equal(layerRoom(at(4, 'up'), 720), 0, 'past the top');
});

test('the window height is the one given, not a guess', () => {
    equal(layerRoom(at(200, 'down'), 420), 420 - 200 - LAYER_EDGE, 'a short window');
    equal(layerRoom(at(200, 'down'), 1180), 1180 - 200 - LAYER_EDGE, 'a tall window');
});

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) console.log(failure);
    throw new Error(`comboboxLayerRoom: ${failures.length} failing, ${passed} passing`);
}

console.log(`comboboxLayerRoom: ${passed} passing, 0 failing`);
