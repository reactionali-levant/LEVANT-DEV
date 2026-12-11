/**
 * The edit drawer's payload rule, asserted rather than assumed.
 *
 * The Accounts table's Edit action used to post the whole hydrated record. On
 * an account whose hierarchy history left incomplete — a null trio, or a
 * classification with no entity — that echoed a PARTIAL trio back, which the
 * endpoint reads as a request to MOVE the account and refuses. The operator
 * could not change a serial without first repairing master data they had not
 * come to repair.
 *
 * The rule that replaced it is here: send what changed. Every case below is one
 * of the ways the old behaviour went wrong, plus the controls that stop the fix
 * from becoming "never send the hierarchy", which would make a real move
 * impossible instead.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    HIERARCHY_KEYS,
    accountEditPayload,
    sameValue,
    type HierarchyTriple,
} from '../../resources/js/api/accountEditContract.js';

// From the repo root, the way designTokens.test.ts does it: the compiled test
// runs out of .tmp/js-tests, so its own directory is not where the sources are.
const ROOT = process.cwd();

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
    if (!condition) {
        throw new Error(message);
    }
}

function assertPayload(actual: Record<string, unknown>, expected: Record<string, unknown>): void {
    const a = JSON.stringify(actual, Object.keys(actual).sort());
    const b = JSON.stringify(expected, Object.keys(expected).sort());
    assert(a === b, `expected ${b}, got ${a}`);
}

const NO_HIERARCHY: HierarchyTriple = {
    classification_id: null,
    entity_id: null,
    distribution_place_id: null,
};

const PARTIAL_HIERARCHY: HierarchyTriple = {
    classification_id: 7,
    entity_id: null,
    distribution_place_id: null,
};

const FULL_HIERARCHY: HierarchyTriple = {
    classification_id: 7,
    entity_id: 12,
    distribution_place_id: 30,
};

// -- The reported defect --------------------------------------------------

test('an account with no hierarchy sends no hierarchy keys at all', () => {
    const loaded = { account_name: 'اسم', serial_number: null };
    const current = { account_name: 'اسم', serial_number: '4PBA00000001' };

    const payload = accountEditPayload(loaded, current, NO_HIERARCHY, NO_HIERARCHY, true);

    assertPayload(payload, { serial_number: '4PBA00000001' });
    HIERARCHY_KEYS.forEach((key) => {
        assert(!(key in payload), `${key} must not be sent when the hierarchy did not change`);
    });
});

test('a classification-only account sends no partial trio', () => {
    const loaded = { service_status: 'إيقاف مؤقت' };
    const current = { service_status: 'فعال' };

    const payload = accountEditPayload(loaded, current, PARTIAL_HIERARCHY, PARTIAL_HIERARCHY, true);

    assertPayload(payload, { service_status: 'فعال' });
});

test('an unchanged complete hierarchy is not a move', () => {
    const payload = accountEditPayload(
        { notes_placeholder: 'x' },
        { notes_placeholder: 'x' },
        FULL_HIERARCHY,
        { ...FULL_HIERARCHY },
        true,
    );

    assertPayload(payload, {});
});

// -- The controls: a real move must still be expressible ------------------

test('a real move sends all three levels together', () => {
    const payload = accountEditPayload({}, {}, PARTIAL_HIERARCHY, FULL_HIERARCHY, true);

    assertPayload(payload, { classification_id: 7, entity_id: 12, distribution_place_id: 30 });
});

test('a deliberate clear sends three explicit nulls, never three absences', () => {
    const payload = accountEditPayload({}, {}, FULL_HIERARCHY, NO_HIERARCHY, true);

    assertPayload(payload, { classification_id: null, entity_id: null, distribution_place_id: null });
    HIERARCHY_KEYS.forEach((key) => {
        assert(key in payload, `${key} must be present as null so the server reads a clear, not silence`);
    });
});

test('changing only the deepest level still sends the whole trio', () => {
    const moved: HierarchyTriple = { ...FULL_HIERARCHY, distribution_place_id: 31 };

    const payload = accountEditPayload({}, {}, FULL_HIERARCHY, moved, true);

    assertPayload(payload, { classification_id: 7, entity_id: 12, distribution_place_id: 31 });
});

test('clearing only the Place files the account at its Entity, with the Place sent as null', () => {
    // The Place is optional (2026-11). Clearing it is a move to the Entity as a
    // whole: the trio is sent with an explicit null, never with the key
    // missing, which the server would refuse as an incomplete hierarchy.
    const atEntity: HierarchyTriple = { ...FULL_HIERARCHY, distribution_place_id: null };

    const payload = accountEditPayload({}, {}, FULL_HIERARCHY, atEntity, true);

    assertPayload(payload, { classification_id: 7, entity_id: 12, distribution_place_id: null });
    assert('distribution_place_id' in payload, 'the empty Place must be sent, not omitted');
});

test('a viewer who may not move an account never posts a hierarchy', () => {
    const payload = accountEditPayload({ type: 'a' }, { type: 'b' }, PARTIAL_HIERARCHY, FULL_HIERARCHY, false);

    assertPayload(payload, { type: 'b' });
});

// -- Stale overwrite, and the empty-box rule ------------------------------

test('a field the operator did not touch is never sent back', () => {
    // The allocator owns billing_account. A drawer opened before it wrote must
    // not put its own stale value back while the operator edits a note.
    const loaded = { billing_account: 'bg.7', ownership_type: 'ملكية' };
    const current = { billing_account: 'bg.7', ownership_type: 'إيجار' };

    const payload = accountEditPayload(loaded, current, NO_HIERARCHY, NO_HIERARCHY, true);

    assertPayload(payload, { ownership_type: 'إيجار' });
});

test('an untouched empty box is not a change', () => {
    // Hydrated null, rendered as '' by the input, focused and left alone.
    const payload = accountEditPayload({ account_name: null }, { account_name: '' }, NO_HIERARCHY, NO_HIERARCHY, true);

    assertPayload(payload, {});
});

test('a real clear is a change and is sent', () => {
    const payload = accountEditPayload({ account_name: 'اسم' }, { account_name: '' }, NO_HIERARCHY, NO_HIERARCHY, true);

    assertPayload(payload, { account_name: '' });
});

test('nothing touched sends nothing', () => {
    const same = { account_name: 'اسم', serial_number: '4PBA00000001', payment_due_date: '2026-03-01' };

    assertPayload(accountEditPayload(same, { ...same }, FULL_HIERARCHY, { ...FULL_HIERARCHY }, true), {});
});

test('sameValue treats blanks alike but never conflates a value with a blank', () => {
    assert(sameValue(null, ''), 'null and empty string are both empty');
    assert(sameValue(undefined, null), 'undefined and null are both empty');
    assert(!sameValue('اسم', ''), 'a value cleared is a change');
    assert(!sameValue(0, null), 'zero is a value, not a blank');
    assert(!sameValue(12, '12'), 'a number and its string are not the same id');
});

// -- رمز الأمين ------------------------------------------------------------

test('editing only the Ameen code sends only the Ameen code', () => {
    const loaded = { ameen_code: null, account_name: 'اسم', billing_account: 'bg.7' };
    const current = { ameen_code: '001234', account_name: 'اسم', billing_account: 'bg.7' };

    const payload = accountEditPayload(loaded, current, PARTIAL_HIERARCHY, PARTIAL_HIERARCHY, true);

    // Nothing else travels - not the hierarchy the account only half has, and
    // not the billing mailbox the allocator owns.
    assertPayload(payload, { ameen_code: '001234' });
});

test('an Ameen code keeps its leading zeros and stays a string', () => {
    const payload = accountEditPayload({ ameen_code: null }, { ameen_code: '00012345' }, NO_HIERARCHY, NO_HIERARCHY, true);

    assert(payload.ameen_code === '00012345', `expected the exact string, got ${String(payload.ameen_code)}`);
    assert(typeof payload.ameen_code === 'string', 'an identifier must never be coerced to a Number');
});

test('a code longer than a double can hold survives the payload untouched', () => {
    const long = '001234567890123456789';
    const payload = accountEditPayload({ ameen_code: null }, { ameen_code: long }, NO_HIERARCHY, NO_HIERARCHY, true);

    assert(payload.ameen_code === long, `expected ${long}, got ${String(payload.ameen_code)}`);
});

test('an untouched Ameen code is not resent', () => {
    const payload = accountEditPayload({ ameen_code: '00042' }, { ameen_code: '00042', type: 'b' }, NO_HIERARCHY, NO_HIERARCHY, true);

    assertPayload(payload, { type: 'b' });
});

test('clearing the Ameen code is an intentional clear and is sent', () => {
    const payload = accountEditPayload({ ameen_code: '00042' }, { ameen_code: '' }, NO_HIERARCHY, NO_HIERARCHY, true);

    assertPayload(payload, { ameen_code: '' });
});

// -- the surfaces that render it -------------------------------------------

test('the table renders the Ameen code as a copyable identifier', () => {
    const source = readFileSync(resolve(ROOT, 'resources/js/components/accountColumns.tsx'), 'utf8');

    assert(source.includes('ameen_code:'), 'the column must be defined');
    const column = source.slice(source.indexOf('ameen_code:'), source.indexOf('ameen_code:') + 200);
    assert(column.includes('Identifier'), 'it is an identifier, shown like S/N and KIT');
    assert(!source.includes('temp_need'), 'the retired placeholder must be gone');
});

test('the editor uses a text input, never a number input', () => {
    const source = readFileSync(resolve(ROOT, 'resources/js/components/AccountFormDrawer.tsx'), 'utf8');
    const field = source.slice(source.indexOf('id="ameen_code"'), source.indexOf('id="ameen_code"') + 400);

    assert(field.length > 0, 'the field must exist');
    // type="number" drops leading zeros, offers a spinner for a value nothing
    // increments, and rounds anything past fifteen digits.
    assert(!/type="number"/.test(field), 'an Ameen code must never be a number input');
    assert(/type="text"/.test(field), 'it is a text input');
    // And no numeric HINT either. `inputMode="numeric"` restricted nothing but
    // put a digits-only keypad in front of the operator, which tells them the
    // field is numeric. Finance issues whatever code they issue; the UI must not
    // narrow that domain by suggestion any more than by validation.
    assert(!/inputMode/i.test(field), 'no numeric keyboard hint on a free-form identifier');
    assert(!/pattern=/.test(field), 'no digits pattern on a free-form identifier');
    assert(!source.includes('temp_need'), 'the retired placeholder must be gone');
});

test('the Arabic catalog names it and no longer names the placeholder', () => {
    const source = readFileSync(resolve(ROOT, 'resources/js/i18n/ar.ts'), 'utf8');

    assert(source.includes('accounts_ameen_code:'), 'the label must exist');
    assert(source.includes('رمز الأمين'), 'and it must read رمز الأمين');
    assert(!source.includes('accounts_temp_need'), 'the retired label must be gone');
});

// -- Report ---------------------------------------------------------------

if (failures.length > 0) {
    console.error(`accountEditContract: ${failures.length} failed, ${passed} passed`);
    failures.forEach((failure) => console.error(`  - ${failure}`));
    process.exit(1);
}

console.log(`accountEditContract: ${passed} passed`);
