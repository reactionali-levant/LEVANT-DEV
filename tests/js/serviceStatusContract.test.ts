/**
 * The canonical service statuses, and the one rule that makes it safe to
 * write them down twice.
 *
 * The backend owns the vocabulary. This suite reads
 * `app/Modules/Accounts/Enums/ServiceStatus.php` and compares it to the
 * TypeScript list character for character, so a value added, removed, reordered
 * or respelled on one side fails here instead of reaching an operator as an
 * option the API refuses.
 *
 * Activation V2 shrank the vocabulary from seven to six: `جاهز للتفعيل`
 * arrived as the free-stock status, and `محجوز` / `غير فعال` retired to
 * legacy data. The hamza rule reversed deliberately: the backend now
 * canonicalises `ايقاف مؤقت` into `إيقاف مؤقت` on write through a closed
 * alias table — so this file carries only the canonical spelling, and the
 * legacy spelling must never appear in the offered list.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    SERVICE_STATUSES,
    SERVICE_STATUS_READY,
    SERVICE_STATUS_NOT_YET_ACTIVATED,
    isApprovedServiceStatus,
    serviceStatusOptions,
} from '../../resources/js/api/serviceStatusContract.js';

let passed = 0;
const failures: string[] = [];

function test(name: string, body: () => void): void {
    try {
        body();
        passed++;
    } catch (error) {
        failures.push(`${name}\n    ${(error as Error).message}`);
    }
}

function assert(condition: boolean, message: string): void {
    if (!condition) throw new Error(message);
}

function assertEqual(actual: unknown, expected: unknown, message: string): void {
    const a = JSON.stringify(actual);
    const b = JSON.stringify(expected);
    if (a !== b) throw new Error(`${message}\n    expected: ${b}\n    actual:   ${a}`);
}

// ---- the two lists are one list ------------------------------------------------

test('the client list matches the backend enum exactly, in order', () => {
    const php = readFileSync(
        resolve(process.cwd(), 'app/Modules/Accounts/Enums/ServiceStatus.php'),
        'utf8',
    );
    const cases = [...php.matchAll(/case\s+\w+\s*=\s*'([^']+)'/g)].map((m) => m[1]);

    // Length compared against the client list rather than a literal. The
    // literal was 6 and became wrong the moment محجوز للنقل was added, which
    // made a correct change look like a broken contract. assertEqual below
    // still pins the exact values and their order.
    assert(
        cases.length === SERVICE_STATUSES.length,
        `expected ${SERVICE_STATUSES.length} cases in the enum, found ${cases.length}`,
    );
    assertEqual(cases, [...SERVICE_STATUSES], 'the client vocabulary drifted from the backend enum');
});

test('the two eligibility statuses match the enum cases they mirror', () => {
    const php = readFileSync(
        resolve(process.cwd(), 'app/Modules/Accounts/Enums/ServiceStatus.php'),
        'utf8',
    );

    const ready = php.match(/case\s+ReadyForActivation\s*=\s*'([^']+)'/);
    assert(ready !== null, 'the enum no longer has a ReadyForActivation case');
    assertEqual(ready?.[1], SERVICE_STATUS_READY, 'the ready-for-activation status drifted');

    const notYet = php.match(/case\s+NotYetActivated\s*=\s*'([^']+)'/);
    assert(notYet !== null, 'the enum no longer has a NotYetActivated case');
    assertEqual(notYet?.[1], SERVICE_STATUS_NOT_YET_ACTIVATED, 'the not-yet-activated status drifted');
});

test('the retired statuses are not in the offered vocabulary', () => {
    assert(!SERVICE_STATUSES.includes('محجوز' as never), 'محجوز came back as an offered value');
    assert(!SERVICE_STATUSES.includes('غير فعال' as never), 'غير فعال came back as an offered value');
});

test('only the canonical hamza spelling is offered', () => {
    // The backend canonicalises `ايقاف مؤقت` on write; the offer list must
    // carry the target spelling, never the variant.
    assert(SERVICE_STATUSES.includes('إيقاف مؤقت'), 'the canonical spelling is gone');
    assert(!SERVICE_STATUSES.includes('ايقاف مؤقت' as never), 'the alias spelling became an offer');
});

// ---- what the editor offers ------------------------------------------------------

test('an approved value is recognised, a legacy one is not', () => {
    assert(isApprovedServiceStatus('جاهز للتفعيل'), 'جاهز للتفعيل should be approved');
    assert(isApprovedServiceStatus('  فعال  '), 'surrounding space should not matter');
    assert(!isApprovedServiceStatus('محجوز'), 'the retired محجوز should not be approved');
    assert(!isApprovedServiceStatus('عطل كهرباء'), 'a legacy value should not be approved');
    assert(!isApprovedServiceStatus(null), 'null is not a status');
});

test('a legacy row keeps its own value in the list', () => {
    // Dropping it would turn "edit this account's notes" into "silently change
    // its status to whichever option happened to be first". `محجوز` is such a
    // value now.
    const options = serviceStatusOptions('محجوز');

    assertEqual(options[0], 'محجوز', 'the stored legacy value is missing from the editor');
    // Derived, not a literal: the count is "the vocabulary plus the one legacy
    // value", and hardcoding it made a correct vocabulary change read as a
    // contract break.
    assertEqual(
        options.length,
        SERVICE_STATUSES.length + 1,
        'the approved values should still follow it',
    );
});

test('an approved or empty current value adds nothing', () => {
    assertEqual(serviceStatusOptions('فعال').length, SERVICE_STATUSES.length, 'an approved value was duplicated');
    assertEqual(serviceStatusOptions(null).length, SERVICE_STATUSES.length, 'an empty value added an option');
    assertEqual(serviceStatusOptions('   ').length, SERVICE_STATUSES.length, 'whitespace became an option');
});

// ---- report ---------------------------------------------------------------------

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    throw new Error(`serviceStatusContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`serviceStatusContract: ${passed} passing, 0 failing`);
