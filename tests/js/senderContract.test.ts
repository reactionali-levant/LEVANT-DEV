/**
 * Unit tests for the sender workspace's pure helpers.
 *
 * Same harness as `masterDataContract.test.ts` — the TypeScript compiler and
 * Node, both already required to build the app, with no test framework
 * introduced. A failing assertion throws, so the process exits non-zero.
 *
 *     npm run test:contract
 *
 * These are not authorisation tests. The server decides the scope and refuses
 * a forged entity on every write; what is pinned here is what the form offers,
 * which is where a wrong default quietly becomes a wrong request.
 */

import {
    canLinkTelegram,
    canSubmitInvite,
    entitiesForClassification,
    fixedClassificationId,
    retainEntitiesForClassification,
    senderAlias,
    type EntityOption,
} from '../../resources/js/api/senderContract.js';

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

const ENTITIES: EntityOption[] = [
    { id: 10, name: 'جهة أ١', classification_id: 1 },
    { id: 11, name: 'جهة أ٢', classification_id: 1 },
    { id: 20, name: 'جهة ب١', classification_id: 2 },
];

/* ---- entity options ---------------------------------------------------- */

test('entities are filtered to the chosen classification', () => {
    assertEqual(
        entitiesForClassification(ENTITIES, 1).map((e) => e.id),
        [10, 11],
        'only the chosen classification',
    );
});

test('no classification chosen offers nothing rather than everything', () => {
    // The alternative — offering the whole organisation — invites picking an
    // entity the server will refuse, and reads as though it were allowed.
    assertEqual(entitiesForClassification(ENTITIES, null), [], 'empty until chosen');
});

test('a classification with no entities yields an empty list, not a crash', () => {
    assertEqual(entitiesForClassification(ENTITIES, 99), [], 'unknown classification');
});

test('an empty payload is handled', () => {
    assertEqual(entitiesForClassification([], 1), [], 'no entities at all');
});

test('changing classification clears entity selections from the previous classification', () => {
    assertEqual(
        retainEntitiesForClassification(ENTITIES, 2, [10, 11, 20]),
        [20],
        'only selections inside the next classification survive',
    );
});

test('clearing classification clears every entity selection', () => {
    assertEqual(
        retainEntitiesForClassification(ENTITIES, null, [10, 20]),
        [],
        'no classification means no entity selection',
    );
});

/* ---- the pinned classification ------------------------------------------ */

test('a supervisor payload pins its single classification', () => {
    assertEqual(
        fixedClassificationId({ classifications: [{ id: 7 }], is_fixed: true }),
        7,
        'the one it was given',
    );
});

test('an unfixed payload pins nothing even with one classification', () => {
    // An admin with exactly one classification in the estate still chooses it
    // deliberately; pinning would hide that a choice exists.
    assertEqual(
        fixedClassificationId({ classifications: [{ id: 7 }], is_fixed: false }),
        null,
        'not fixed',
    );
});

test('a fixed payload with several classifications pins none of them', () => {
    // Not a state the server produces. Guessing would put somebody in a branch
    // nobody assigned them to, so the form stays empty instead.
    assertEqual(
        fixedClassificationId({ classifications: [{ id: 7 }, { id: 8 }], is_fixed: true }),
        null,
        'ambiguous, so nothing',
    );
});

test('a fixed payload with no classifications pins none', () => {
    assertEqual(fixedClassificationId({ classifications: [], is_fixed: true }), null, 'empty');
});

/* ---- invite completeness -------------------------------------------------- */

test('a complete invite is submittable', () => {
    assert(
        canSubmitInvite({ email: 'a@example.test', classificationId: 1, entityId: 10 }),
        'complete',
    );
});

test('a classification without an entity is not submittable', () => {
    // The case that looks finished on screen.
    assert(
        !canSubmitInvite({ email: 'a@example.test', classificationId: 1, entityId: null }),
        'entity still missing',
    );
});

test('whitespace is not an email address', () => {
    assert(!canSubmitInvite({ email: '   ', classificationId: 1, entityId: 10 }), 'blank email');
});

/* ---- telegram linking ------------------------------------------------------ */

test('a linked sender without a chat can be given one', () => {
    assert(
        canLinkTelegram({ telegram_linked: false, user: { id: 1 } }, { can_link_telegram: true }),
        'linkable',
    );
});

test('a record with no platform user cannot take a chat', () => {
    // The chat has to belong to somebody; otherwise the allow-list would answer
    // to a person the platform does not know.
    assert(
        !canLinkTelegram({ telegram_linked: false, user: null }, { can_link_telegram: true }),
        'no user to bind it to',
    );
});

test('an already-linked sender is not offered the link control', () => {
    assert(
        !canLinkTelegram({ telegram_linked: true, user: { id: 1 } }, { can_link_telegram: true }),
        'already linked',
    );
});

test('without the capability nothing is offered', () => {
    assert(
        !canLinkTelegram({ telegram_linked: false, user: { id: 1 } }, { can_link_telegram: false }),
        'server said no',
    );
});

/* ---- report ----------------------------------------------------------------- */

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    // Throwing is what fails the gate — the harness has no Node type
    // definitions, so `process.exit` is not available here.
    throw new Error(`senderContract: ${failures.length} failing, ${passed} passing`);
}

test('a row whose label matches the displayed name shows no alias', () => {
    assertEqual(senderAlias('Ahmad', 'Ahmad'), null, 'An identical alias is noise.');
});

test('a row with no linked user shows no alias, because the label IS the name', () => {
    assertEqual(senderAlias('مرسل الشام', ''), null, 'The label is already what the row displays.');
});

test('a label that differs from the displayed name is surfaced', () => {
    // The ghost, made visible. The server matches this string, so the page has
    // to be able to say that it did.
    assertEqual(senderAlias('الاسم القديم', 'ابو عدنان'), 'الاسم القديم', 'A searchable name must be showable.');
});

test('whitespace alone is not an alias', () => {
    assertEqual(senderAlias('  Ahmad  ', 'Ahmad'), null, 'Padding is not a different name.');
    assertEqual(senderAlias('   ', 'Ahmad'), null, 'Blank is not a name.');
});

console.log(`senderContract: ${passed} passing, 0 failing`);
