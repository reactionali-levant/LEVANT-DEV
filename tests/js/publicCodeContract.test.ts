/**
 * Unit tests for the Distribution Place public code on the client.
 *
 * Same harness as the other contract tests: the TypeScript compiler and Node,
 * no test framework. `npm run test:contract` runs it, a failing assertion
 * throws, and the process exits non-zero.
 *
 * The rule under test is narrow and worth stating plainly: the client never
 * repairs a code. It renders one that is already canonical, and treats anything
 * else as "no code yet". Uppercasing or trimming here would make the screen
 * disagree with `places:verify-public-codes`, which is the command that decides
 * whether the estate is healthy.
 */

import {
    isDisplayablePublicCode,
    normalizeMasterDataDetail,
    normalizePublicCode,
    normalizeRecord,
} from '../../resources/js/api/masterDataContract.js';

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

function assertEqual(actual: unknown, expected: unknown, message: string): void {
    const a = JSON.stringify(actual);
    const b = JSON.stringify(expected);
    if (a !== b) {
        throw new Error(`${message}\n    expected: ${b}\n    actual:   ${a}`);
    }
}

function placePayload(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        record: {
            id: 3,
            name: 'مدرسة الزهور',
            short_name: null,
            code: null,
            public_code: '7KM4QX',
            is_active: true,
            entity_id: 2,
            entity_name: 'المدير محمد',
            classification_id: 1,
            classification_name: 'شركة الشام',
            accounts_count: 0,
            users_count: 0,
            created_by: null,
            created_at: null,
            ...(overrides.record as Record<string, unknown> ?? {}),
        },
        children: [],
        users: { direct: [], inherited: [] },
        users_withheld: false,
        intake: null,
        intake_withheld: false,
        capabilities: {},
    };
}

// ---- the value itself -----------------------------------------------------

test('a canonical code is preserved exactly', () => {
    assertEqual(normalizePublicCode('7KM4QX'), '7KM4QX', 'A valid code passes through.');
    assertEqual(normalizePublicCode('B29RHT'), 'B29RHT', 'The second published example.');
});

test('a missing code normalizes to null', () => {
    // What a legacy or partially deployed backend sends.
    assertEqual(normalizePublicCode(undefined), null, 'undefined is no code.');
    assertEqual(normalizePublicCode(null), null, 'null is no code.');
    assertEqual(normalizePublicCode(''), null, 'An empty string is no code.');
});

test('a malformed value fails safely to null rather than being repaired', () => {
    // Deliberately NOT uppercased. A stored lowercase code is a defect the
    // verifier reports; showing it as though it were issued would hide that.
    assertEqual(normalizePublicCode('7km4qx'), null, 'Lowercase is not silently uppercased.');
    assertEqual(normalizePublicCode(' 7KM4QX '), null, 'Padding is not silently trimmed.');
    assertEqual(normalizePublicCode('7KM4Q'), null, 'Too short.');
    assertEqual(normalizePublicCode('7KM4QXX'), null, 'Too long.');
    assertEqual(normalizePublicCode('7KM 4QX'), null, 'Internal space.');
    assertEqual(normalizePublicCode('7KM-4Q'), null, 'Hyphen.');
});

test('the four ambiguous characters are rejected, never substituted', () => {
    for (const bad of ['7KM4QI', '7KM4QO', '7KM4Q0', '7KM4Q1']) {
        assertEqual(normalizePublicCode(bad), null, `${bad} contains an excluded character.`);
    }
});

test('a non-string is never treated as a code', () => {
    for (const bad of [123456, true, {}, [], { toString: () => '7KM4QX' }]) {
        assertEqual(normalizePublicCode(bad), null, 'Only a string can be a code.');
    }
});

test('the copy affordance accepts only a valid code', () => {
    assert(isDisplayablePublicCode('7KM4QX'), 'A valid code is copyable.');
    assert(!isDisplayablePublicCode('7km4qx'), 'A lowercase value is not offered for copying.');
    assert(!isDisplayablePublicCode(null), 'A pending place is not offered for copying.');
    assert(!isDisplayablePublicCode(undefined), 'A missing key is not offered for copying.');
    assert(!isDisplayablePublicCode(''), 'An empty string is not offered for copying.');
});

// ---- the record -----------------------------------------------------------

test('a place record keeps its code', () => {
    const record = normalizeRecord({ id: 3, name: 'مدرسة الزهور', public_code: '7KM4QX' }, 'distribution-places');

    assertEqual(record.public_code, '7KM4QX', 'The issued code survives normalization.');
});

test('a place record with no code reads as pending, not undefined', () => {
    // The state every row is in between the migration and the backfill.
    const record = normalizeRecord({ id: 3, name: 'مكان قديم' }, 'distribution-places');

    assertEqual(record.public_code, null, 'A pending place is null, never undefined.');
    assert('public_code' in record, 'The key is present so the column renders a pending state.');
});

test('a place record with a malformed code reads as pending', () => {
    const record = normalizeRecord({ id: 3, name: 'م', public_code: 'nope' }, 'distribution-places');

    assertEqual(record.public_code, null, 'A malformed value is not displayed as an identifier.');
});

test('entities normalize their routing code while classifications remain without one', () => {
    // They have no public code and never will. A permanently null key would
    // invite a component to render an empty slot for it.
    const classification = normalizeRecord({ id: 1, name: 'شركة الشام' }, 'classifications');
    const entity = normalizeRecord({ id: 2, name: 'المدير محمد', public_code: 'B29RHT' }, 'entities');

    assert(!('public_code' in classification), 'A classification has no public code.');
    assertEqual(entity.public_code, 'B29RHT', 'An entity keeps its canonical public code.');
});

test('normalizing a record leaves every other field untouched', () => {
    const raw = { id: 3, name: 'م', short_name: 'x', code: 'LEGACY', is_active: false, accounts_count: 7 };
    const record = normalizeRecord({ ...raw, public_code: '7KM4QX' }, 'distribution-places');

    for (const [key, value] of Object.entries(raw)) {
        assertEqual((record as Record<string, unknown>)[key], value, `${key} was altered.`);
    }
});

test('the legacy code and the public code are separate fields', () => {
    const record = normalizeRecord(
        { id: 3, name: 'م', code: 'LEGACY-1', public_code: '7KM4QX' },
        'distribution-places',
    );

    assertEqual(record.code, 'LEGACY-1', 'The operator-typed label is untouched.');
    assertEqual(record.public_code, '7KM4QX', 'The issued identifier is separate.');
});

// ---- the detail payload ---------------------------------------------------

test('a place detail payload carries the code through', () => {
    const detail = normalizeMasterDataDetail(placePayload(), 'distribution-places');

    assertEqual(detail.record.public_code, '7KM4QX', 'The detail page reads the code.');
});

test('a place detail payload from a backend without the field reads as pending', () => {
    const payload = placePayload();
    delete (payload.record as Record<string, unknown>).public_code;

    const detail = normalizeMasterDataDetail(payload, 'distribution-places');

    assertEqual(detail.record.public_code, null, 'A rolling deploy shows pending, not a crash.');
});

test('a withheld code reads as pending rather than throwing', () => {
    // What a caller who may not read codes receives: the key is simply absent.
    const payload = placePayload();
    delete (payload.record as Record<string, unknown>).public_code;

    const detail = normalizeMasterDataDetail(payload, 'distribution-places');

    assert(!isDisplayablePublicCode(detail.record.public_code), 'Nothing is offered for copying.');
});

test('an entity detail normalizes its child places codes', () => {
    const payload = placePayload();
    payload.children = [
        { id: 10, name: 'أ', is_active: true, accounts_count: 0, public_code: 'B29RHT' },
        { id: 11, name: 'ب', is_active: true, accounts_count: 0 },
        { id: 12, name: 'ج', is_active: false, accounts_count: 0, public_code: 'b29rht' },
    ];

    const detail = normalizeMasterDataDetail(payload, 'entities');

    assertEqual(detail.children[0].public_code, 'B29RHT', 'A valid child code survives.');
    assertEqual(detail.children[1].public_code, null, 'A child awaiting backfill is pending.');
    assertEqual(detail.children[2].public_code, null, 'A malformed child code is not displayed.');
});

test('a classifications child entity normalizes its code', () => {
    // Its children are entities, which have no code.
    const payload = placePayload();
    payload.children = [{ id: 2, name: 'المدير محمد', is_active: true, accounts_count: 0, public_code: 'B29RHT' }];

    const detail = normalizeMasterDataDetail(payload, 'classifications');

    assertEqual(detail.children[0].public_code, 'B29RHT', 'An entity child keeps its code.');
});

test('the normalized detail still has exactly the declared keys', () => {
    // The code lives on the record, not as a new top-level section.
    const detail = normalizeMasterDataDetail(placePayload(), 'distribution-places');

    assertEqual(
        Object.keys(detail).sort(),
        [
            'capabilities', 'children', 'intake', 'intake_withheld',
            // The Place page's picker (2026-09-29), the other end of the same
            // relationship as `shareable_places`.
            'linkable_entities', 'record',
            // Added with entity-to-place sharing. Listed here rather than
            // loosened to a subset check: this assertion exists to notice a new
            // top-level section, and a subset check would stop noticing.
            'shareable_places', 'users', 'users_withheld',
        ],
        'Declared key set is unchanged.',
    );
});

// ---- no write path --------------------------------------------------------

test('nothing here can produce a code', () => {
    // The client has no generator and no editor. Everything it can do with a
    // code is read one the server issued.
    const exported = { isDisplayablePublicCode, normalizePublicCode, normalizeRecord };

    for (const fn of Object.values(exported)) {
        assert(typeof fn === 'function', 'Every export is a pure function.');
    }
    assertEqual(normalizePublicCode(normalizePublicCode('7km4qx')), null, 'Normalization is not chainable into a repair.');
});

// ---- report ---------------------------------------------------------------

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    throw new Error(`publicCodeContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`publicCodeContract: ${passed} passing, 0 failing`);
