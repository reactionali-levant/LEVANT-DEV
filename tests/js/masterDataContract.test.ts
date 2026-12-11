/**
 * Unit tests for the Master Data detail normalizer.
 *
 * The repository has no JavaScript test framework installed, and this phase is
 * not the place to introduce one. These run on the TypeScript compiler and
 * Node, both of which are already required to build the app:
 *
 *     npm run test:contract
 *
 * A failing assertion throws, so the process exits non-zero and the gate fails.
 *
 * What matters here is the exact input that caused the production crash —
 * `users: []`, a JSON array where the contract declares a map — plus every
 * other way a payload can arrive incomplete during a rolling deployment.
 */

import {
    INVALID_DETAIL_PAYLOAD,
    normalizeAssignedUsers,
    normalizeCapabilities,
    normalizeIntake,
    normalizeMasterDataDetail,
    summarizeAssignedEntities,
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

/** A complete, well-formed payload — the baseline the variations depart from. */
function validPayload(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        record: { id: 1, name: 'شركة الشام', is_active: true },
        children: [{ id: 2, name: 'المدير محمد', is_active: true, accounts_count: 0 }],
        users: { direct: [], inherited: [] },
        users_withheld: false,
        intake: null,
        intake_withheld: false,
        capabilities: { can_manage_user_grants: true },
        ...overrides,
    };
}

// ---- the regression that caused the crash ---------------------------------

test('users: [] becomes the empty map instead of an array', () => {
    const users = normalizeAssignedUsers([]);

    assertEqual(users, { direct: [], inherited: [] }, 'An array is not a valid users map.');
    assert(Array.isArray(users.direct), 'users.direct must be an array.');
    assert(Array.isArray(users.inherited), 'users.inherited must be an array.');
    // The exact expression that threw in production.
    assert(users.direct.length === 0 && users.inherited.length === 0, 'Both lists must be readable.');
});

test('a detail payload carrying users: [] still yields both arrays', () => {
    const detail = normalizeMasterDataDetail(validPayload({ users: [] }), 'classifications');

    assert(detail.users.direct.length === 0, 'direct must be readable.');
    assert(detail.users.inherited.length === 0, 'inherited must be readable.');
});

test('missing users yields both arrays', () => {
    const payload = validPayload();
    delete payload.users;

    assertEqual(normalizeMasterDataDetail(payload, 'entities').users, { direct: [], inherited: [] }, 'Absent users.');
});

test('null, a string and a number all collapse to the empty map', () => {
    for (const bad of [null, undefined, 'users', 42, true]) {
        assertEqual(normalizeAssignedUsers(bad), { direct: [], inherited: [] }, `Input ${String(bad)}`);
    }
});

test('a half-formed users map keeps the list it has', () => {
    const users = normalizeAssignedUsers({ direct: [{ grant_id: 1 }] });

    assert(users.direct.length === 1, 'A present list survives.');
    assertEqual(users.inherited, [], 'A missing sibling becomes an empty array.');
});

// ---- children -------------------------------------------------------------

test('missing children becomes an empty array', () => {
    const payload = validPayload();
    delete payload.children;

    assertEqual(normalizeMasterDataDetail(payload, 'distribution-places').children, [], 'Absent children.');
});

test('a non-array children becomes an empty array', () => {
    for (const bad of [null, {}, 'x', 7]) {
        assertEqual(normalizeMasterDataDetail(validPayload({ children: bad }), 'entities').children, [], `Input ${String(bad)}`);
    }
});

test('valid children are preserved untouched', () => {
    const detail = normalizeMasterDataDetail(validPayload(), 'classifications');

    assert(detail.children.length === 1, 'One child.');
    assertEqual(detail.children[0].name, 'المدير محمد', 'Server data is not rewritten.');
});

// ---- capabilities ---------------------------------------------------------

test('every capability key is present and a missing one defaults to denied', () => {
    const capabilities = normalizeCapabilities({ can_manage_user_grants: true });

    assertEqual(capabilities.can_manage_user_grants, true, 'A sent capability is preserved.');
    assertEqual(capabilities.can_create_entity, false, 'A missing capability is denied, not undefined.');
    assertEqual(capabilities.can_manage_group, false, 'Intake administration is denied by default.');
    for (const [key, value] of Object.entries(capabilities)) {
        assert(typeof value === 'boolean', `capabilities.${key} must be a boolean.`);
    }
});

test('a non-object capabilities block denies everything', () => {
    const capabilities = normalizeCapabilities([]);

    assert(Object.values(capabilities).every((value) => value === false), 'All denied.');
});

test('a non-boolean capability value is denied rather than coerced', () => {
    // "false", 0 and 1 are all truthy-or-falsy traps; only a real boolean counts.
    assertEqual(normalizeCapabilities({ can_manage_user_grants: 'true' }).can_manage_user_grants, false, 'String.');
    assertEqual(normalizeCapabilities({ can_manage_user_grants: 1 }).can_manage_user_grants, false, 'Number.');
});

// ---- withheld flags -------------------------------------------------------

test('the server flags are honoured when present', () => {
    const detail = normalizeMasterDataDetail(
        validPayload({ users_withheld: true, capabilities: { can_manage_user_grants: true } }),
        'classifications',
    );

    assertEqual(detail.users_withheld, true, 'The server decides, not the capability.');
});

test('an absent users_withheld falls back to the server rule', () => {
    // What a bundle newer than its backend sees mid-deployment.
    const withGrantManagement = validPayload({ capabilities: { can_manage_user_grants: true } });
    delete withGrantManagement.users_withheld;
    assertEqual(normalizeMasterDataDetail(withGrantManagement, 'entities').users_withheld, false, 'Can manage → visible.');

    const withoutGrantManagement = validPayload({ capabilities: {} });
    delete withoutGrantManagement.users_withheld;
    assertEqual(normalizeMasterDataDetail(withoutGrantManagement, 'entities').users_withheld, true, 'Cannot manage → withheld.');
});

test('an absent intake_withheld is derived per level', () => {
    const classification = validPayload({ capabilities: {} });
    delete classification.intake_withheld;
    assertEqual(
        normalizeMasterDataDetail(classification, 'classifications').intake_withheld,
        true,
        'A classification with no intake and no permission is withheld.',
    );

    const entity = validPayload({ capabilities: {} });
    delete entity.intake_withheld;
    assertEqual(
        normalizeMasterDataDetail(entity, 'entities').intake_withheld,
        false,
        'An entity has no intake section to withhold.',
    );
});

test('a withheld section is emptied even if contents were sent', () => {
    // Fail closed on a contradictory payload: withheld wins over contents.
    const detail = normalizeMasterDataDetail(
        validPayload({
            users_withheld: true,
            users: { direct: [{ grant_id: 1, email: 'leak@example.test' }], inherited: [] },
            intake_withheld: true,
            intake: { group: { id: 1, telegram_chat_id: '-100999' }, senders: [], supervisors: [], operators: [] },
        }),
        'classifications',
    );

    assertEqual(detail.users, { direct: [], inherited: [] }, 'Withheld users carry nothing.');
    assertEqual(detail.intake, null, 'Withheld intake carries nothing.');
    assert(!JSON.stringify(detail).includes('leak@example.test'), 'No assignment data survives.');
    assert(!JSON.stringify(detail).includes('-100999'), 'No Telegram chat id survives.');
});

// ---- intake ---------------------------------------------------------------

test('a null intake stays null', () => {
    assertEqual(normalizeIntake(null), null, 'null.');
    assertEqual(normalizeIntake(undefined), null, 'undefined.');
    assertEqual(normalizeIntake([]), null, 'An array is not an intake block.');
});

test('an intake block has all four collections made total', () => {
    const intake = normalizeIntake({ group: null, routing_ready: true });

    assert(intake !== null, 'Present.');
    assertEqual(intake!.senders, [], 'senders.');
    assertEqual(intake!.supervisors, [], 'supervisors.');
    assertEqual(intake!.operators, [], 'operators.');
    assertEqual(intake!.routing_ready, true, 'routing_ready is preserved.');
});

test('a non-boolean routing_ready defaults to false', () => {
    assertEqual(normalizeIntake({ routing_ready: 'yes' })!.routing_ready, false, 'Not routed unless it says so.');
});

// ---- invalid payloads -----------------------------------------------------

test('a payload with no record is rejected rather than half-rendered', () => {
    for (const bad of [null, undefined, [], {}, { record: null }, { record: [] }, 'nope']) {
        let threw = false;
        try {
            normalizeMasterDataDetail(bad, 'classifications');
        } catch (error) {
            threw = (error as Error).message === INVALID_DETAIL_PAYLOAD;
        }
        assert(threw, `Input ${JSON.stringify(bad)} must be rejected with ${INVALID_DETAIL_PAYLOAD}.`);
    }
});

test('a legacy payload shaped like the pre-consolidation contract still renders', () => {
    // The old backend sent intake_parties and no withheld flags. It must not
    // crash a new bundle, and the retired key must not resurface as data.
    const legacy = {
        record: { id: 1, name: 'شركة الشام', is_active: true },
        children: [],
        users: { direct: [], inherited: [] },
        intake_parties: [{ id: 9, name: 'جهة قديمة', is_active: true }],
        capabilities: { can_manage_user_grants: true },
    };

    const detail = normalizeMasterDataDetail(legacy, 'classifications');

    assertEqual(detail.users_withheld, false, 'Derived from capabilities.');
    assertEqual(detail.intake, null, 'No intake block in the legacy payload.');
    assert(!('intake_parties' in detail), 'The retired key is dropped, not carried forward.');
});

// ---- shareable places -----------------------------------------------------

test('shareable places are dropped for a caller who may not act on them', () => {
    // Fails closed with the capability, like the withheld flags above. A
    // payload offering options to somebody who cannot use them is
    // contradictory, and the safe reading is the one that shows less.
    const detail = normalizeMasterDataDetail(
        validPayload({
            shareable_places: [{ id: 7, name: 'مستودع', entity_name: 'جهة' }],
            capabilities: { can_manage_place_assignments: false },
        }),
        'entities',
    );

    assertEqual(detail.shareable_places, [], 'Offered without the capability → not offered.');
});

test('shareable places survive for a caller who may share', () => {
    const detail = normalizeMasterDataDetail(
        validPayload({
            shareable_places: [{ id: 7, name: 'مستودع', entity_name: 'جهة' }],
            capabilities: { can_manage_place_assignments: true },
        }),
        'entities',
    );

    assertEqual(detail.shareable_places.map((place) => place.id), [7], 'Kept.');
});

test('an absent shareable_places is a list, not undefined', () => {
    // The page maps over it unconditionally. An older backend that has never
    // heard of the key must not produce a crash on a page that otherwise works.
    const payload = validPayload({ capabilities: { can_manage_place_assignments: true } });
    delete (payload as { shareable_places?: unknown }).shareable_places;

    assertEqual(normalizeMasterDataDetail(payload, 'entities').shareable_places, [], 'Total.');
});

test('linkable entities are dropped for a caller who may not act on them', () => {
    // The Place page's picker, under the same fail-closed rule as the Entity
    // page's: a payload offering options without the capability shows none.
    const detail = normalizeMasterDataDetail(
        validPayload({
            linkable_entities: [{ id: 3, name: 'جهة', classification_name: 'تصنيف' }],
            capabilities: { can_manage_place_assignments: false },
        }),
        'distribution-places',
    );

    assertEqual(detail.linkable_entities, [], 'Offered without the capability → not offered.');
});

test('linkable entities survive for a caller who may link, and absent is a list', () => {
    const kept = normalizeMasterDataDetail(
        validPayload({
            linkable_entities: [{ id: 3, name: 'جهة', classification_name: 'تصنيف' }],
            capabilities: { can_manage_place_assignments: true },
        }),
        'distribution-places',
    );
    assertEqual(kept.linkable_entities.map((entity) => entity.id), [3], 'Kept.');

    const payload = validPayload({ capabilities: { can_manage_place_assignments: true } });
    delete (payload as { linkable_entities?: unknown }).linkable_entities;
    assertEqual(normalizeMasterDataDetail(payload, 'distribution-places').linkable_entities, [], 'Total.');
});

// ---- Distribution Place entity assignments -------------------------------

test('a shared place summary uses current assignments and stays compact', () => {
    const summary = summarizeAssignedEntities([
        { id: 1, name: 'E1', is_active: true, assignment_is_active: true },
        { id: 2, name: 'E2', is_active: true, assignment_is_active: true },
        { id: 3, name: 'E3', is_active: false, assignment_is_active: true },
        { id: 4, name: 'retired', is_active: true, assignment_is_active: false },
    ], 27);

    assertEqual(summary.names, ['E1', 'E2', 'E3'], 'Only the first three current assignments are previewed.');
    assertEqual(summary.total, 27, 'The authoritative count does not depend on the bounded preview.');
    assertEqual(summary.remaining, 24, 'The hidden remainder is explicit.');
});

test('a place with no current assignment cannot fall back to legacy entity fields', () => {
    const summary = summarizeAssignedEntities([
        { id: 1, name: 'legacy origin', is_active: true, assignment_is_active: false },
    ], 0);

    assertEqual(summary, { names: [], total: 0, remaining: 0 }, 'Retired means no current assignment.');
});

test('the normalized detail has exactly the declared keys', () => {
    const detail = normalizeMasterDataDetail(validPayload(), 'classifications');

    assertEqual(
        Object.keys(detail).sort(),
        [
            'capabilities', 'children', 'intake', 'intake_withheld', 'linkable_entities', 'record',
            'shareable_places', 'users', 'users_withheld',
        ],
        'Declared key set.',
    );
});

// ---- report ---------------------------------------------------------------

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    throw new Error(`masterDataContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`masterDataContract: ${passed} passing, 0 failing`);
