/**
 * How the data-entry workspace labels and colours its four kinds of work.
 *
 * Pure functions, so they are tested without a browser or a framework — the
 * same harness the other contract tests use. A failing assertion throws and the
 * process exits non-zero.
 *
 * The property worth pinning is the pair that is deliberately asymmetric: stop
 * and temporary stop SHARE a badge colour, because their effect on the account
 * is identical and colouring them apart would imply a difference the account
 * does not have — and they keep DISTINCT labels, because the operator is
 * looking for the request they handled.
 */

import {
    operationBadgeClass,
    operationLabel,
    type ActivationDataEntryOperation,
} from '../../resources/js/api/activationDataEntryContract.js';

let passed = 0;
const failures: string[] = [];

function test(name: string, body: () => void): void {
    try {
        body();
        passed += 1;
    } catch (error) {
        failures.push(`${name}: ${(error as Error).message}`);
    }
}

function assert(condition: boolean, message: string): void {
    if (!condition) {
        throw new Error(message);
    }
}

const ALL: ActivationDataEntryOperation[] = [
    'new_activation',
    'device_stop',
    'device_temporary_stop',
    'stopped_device_reactivation',
];

test('every operation has a non-empty label', () => {
    for (const operation of ALL) {
        assert(operationLabel(operation).trim().length > 0, `${operation} has no label`);
    }
});

test('stop and temporary stop are labelled differently', () => {
    assert(
        operationLabel('device_stop') !== operationLabel('device_temporary_stop'),
        'the two stops are indistinguishable on the page',
    );
});

test('stop and temporary stop share the warning family', () => {
    assert(
        operationBadgeClass('device_stop') === operationBadgeClass('device_temporary_stop'),
        'the two stops are coloured apart, implying a difference the account does not have',
    );
    assert(operationBadgeClass('device_stop').includes('badge-warn'), 'a stop is not in the warning family');
});

test('reactivation reads as success and new activation stays neutral', () => {
    assert(operationBadgeClass('stopped_device_reactivation').includes('badge-ok'), 'reactivation is not success-coloured');
    assert(operationBadgeClass('new_activation').includes('badge-soft'), 'the ordinary case is not neutral');
});

test('every badge class comes from the existing palette', () => {
    // No new styling: whatever this returns has to already exist in app.css,
    // or the page renders an unstyled span.
    const allowed = ['badge badge-soft', 'badge badge-warn', 'badge badge-ok'];
    for (const operation of ALL) {
        assert(
            allowed.includes(operationBadgeClass(operation)),
            `${operation} uses a class outside the palette: ${operationBadgeClass(operation)}`,
        );
    }
});

test('an unknown operation degrades to the neutral case', () => {
    // The server could add one before the SPA is redeployed, and an unstyled
    // or blank badge is worse than an honest neutral one.
    const unknown = 'package_change' as ActivationDataEntryOperation;
    assert(operationLabel(unknown).trim().length > 0, 'an unknown operation has no label');
    assert(operationBadgeClass(unknown) === 'badge badge-soft', 'an unknown operation is not neutral');
});

if (failures.length > 0) {
    for (const failure of failures) {
        console.error(`FAIL ${failure}`);
    }
    process.exit(1);
}

console.log(`dataEntryOperationContract: ${passed} passed`);
