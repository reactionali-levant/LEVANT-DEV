/**
 * The create form's device type follows the account number it is typed with.
 *
 * `271` is a Standard and `M271` a Mini; the server refuses a number that
 * disagrees with the type sent beside it. The form defaulted to Standard, so
 * a Mini number was refused as "invalid" until somebody found the type
 * control. Arabic-Indic and Persian digits count as digits (the server folds
 * them, AccountNumberDigitsTest).
 */
import { inferDeviceType } from '../../resources/js/api/accountNumberInput.js';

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

function same(actual: unknown, expected: unknown, label: string): void {
    if (actual !== expected) throw new Error(`${label}: expected ${String(expected)}, got ${String(actual)}`);
}

test('an M prefix is a Mini, either case, after spaces', () => {
    same(inferDeviceType('M271'), 'mini', 'M271');
    same(inferDeviceType('m271'), 'mini', 'm271');
    same(inferDeviceType('  M'), 'mini', 'leading spaces');
});

test('a leading digit is a Standard, in any of the three digit scripts', () => {
    same(inferDeviceType('271'), 'standard', 'ASCII');
    same(inferDeviceType('٢٧١'), 'standard', 'Arabic-Indic');
    same(inferDeviceType('۲۷۱'), 'standard', 'Persian');
});

test('anything else leaves the type alone', () => {
    same(inferDeviceType(''), null, 'empty');
    same(inferDeviceType('م٢٧١'), null, 'an Arabic letter is not the Mini prefix');
    same(inferDeviceType('X12'), null, 'another letter');
});

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(failure);
    }
    throw new Error(`accountNumberInput: ${failures.length} failing, ${passed} passing`);
}

console.log(`accountNumberInput: ${passed} passing, 0 failing`);
