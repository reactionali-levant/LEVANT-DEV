/**
 * Unit tests for the sender workspace contract.
 *
 * Same harness as the other contract tests: the TypeScript compiler and Node,
 * no framework. A failing assertion throws and the process exits non-zero.
 *
 * The rule under test: the sender's pages render what the server said, fail
 * closed on anything they cannot read, and never repair a public code. A
 * malformed payload must produce an empty entity and no capability — not a
 * crash, and not a half-drawn page that looks like somebody else's data.
 */

import {
    asksClassification,
    BRANCH_SEARCH_THRESHOLD,
    branchesFor,
    filesInsideClassification,
    filingRefusalKey,
    hasUsableEntity,
    isCopyablePublicCode,
    isSenderRequestType,
    normalizeSenderBranches,
    normalizeSenderEntity,
    normalizeSenderPublicCode,
    placesOf,
    requiresStopReason,
    searchBranches,
    selectableBranches,
    selectablePlaces,
    selectedClassification,
    SENDER_REQUEST_TYPES,
} from '../../resources/js/api/senderWorkspaceContract.js';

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

function payload(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        entity: { name: 'المدير محمد', is_active: true },
        classification: { name: 'شركة الشام' },
        places: [
            { id: 1, name: 'مدرسة الزهور', public_code: '7KM4QX', is_active: true },
            { id: 2, name: 'مدرسة النور', public_code: 'B29RHT', is_active: true },
        ],
        capabilities: { can_submit_request: true },
        ...overrides,
    };
}

// ---- the payload ----------------------------------------------------------

test('a valid payload survives intact', () => {
    const data = normalizeSenderEntity(payload());

    assertEqual(data.entity.name, 'المدير محمد', 'entity name');
    assertEqual(data.classification.name, 'شركة الشام', 'classification name');
    assertEqual(data.places.length, 2, 'place count');
    assert(hasUsableEntity(data), 'the page can be drawn');
});

test('a malformed payload fails closed to an empty entity', () => {
    for (const bad of [null, undefined, 'nope', 42, [], { entity: 'x' }]) {
        const data = normalizeSenderEntity(bad);

        assertEqual(data.entity.name, '', 'no entity name is invented');
        assertEqual(data.places, [], 'no places are invented');
        assertEqual(data.capabilities.can_submit_request, false, 'no capability is granted');
        assert(!hasUsableEntity(data), 'the page shows a setup state');
    }
});

test('a capability the server did not send is denied', () => {
    const data = normalizeSenderEntity(payload({ capabilities: {} }));

    assertEqual(data.capabilities.can_submit_request, false, 'absent means denied');
});

test('a truthy non-boolean is not a capability', () => {
    const data = normalizeSenderEntity(payload({ capabilities: { can_submit_request: 'yes' } }));

    assertEqual(data.capabilities.can_submit_request, false, 'only a real boolean counts');
});

test('the payload keeps exactly its declared keys', () => {
    const data = normalizeSenderEntity(payload());

    assertEqual(Object.keys(data).sort(), ['capabilities', 'classification', 'entity', 'places'], 'key set');
    assertEqual(Object.keys(data.places[0]).sort(), ['id', 'is_active', 'name', 'public_code'], 'place key set');
});

// ---- places ---------------------------------------------------------------

test('a place row without a usable id is dropped', () => {
    // It could not be selected, and an entry that does nothing when clicked is
    // worse than one that is absent.
    const data = normalizeSenderEntity(payload({
        places: [
            { name: 'بلا معرّف', public_code: '7KM4QX', is_active: true },
            { id: 'x', name: 'معرّف نصي', public_code: '7KM4QX', is_active: true },
            { id: 3, name: 'صالح', public_code: '7KM4QX', is_active: true },
        ],
    }));

    assertEqual(data.places.length, 1, 'only the usable row survives');
    assertEqual(data.places[0].id, 3, 'and it is the right one');
});

test('a place that is not an object is dropped', () => {
    const data = normalizeSenderEntity(payload({ places: ['x', null, 7, []] }));

    assertEqual(data.places, [], 'nothing was invented from junk');
});

test('places is always an array', () => {
    for (const bad of [null, undefined, 'x', 42, {}]) {
        assertEqual(normalizeSenderEntity(payload({ places: bad })).places, [], 'places must be a list');
    }
});

// ---- the public code ------------------------------------------------------

test('a canonical code is preserved exactly', () => {
    assertEqual(normalizeSenderPublicCode('7KM4QX'), '7KM4QX', 'valid code');
    assertEqual(normalizeSenderPublicCode('B29RHT'), 'B29RHT', 'the second example');
});

test('a malformed code reads as pending and is never repaired', () => {
    // Not uppercased and not trimmed. A stored lowercase value is a defect the
    // verifier reports; showing it as issued would let a sender copy something
    // the server will refuse.
    for (const bad of ['7km4qx', ' 7KM4QX ', '7KM4Q', '7KM4QXX', '7KM 4QX', '7KM-4Q', '']) {
        assertEqual(normalizeSenderPublicCode(bad), null, `[${bad}] must not be displayed as a code`);
    }
});

test('the four ambiguous characters are rejected, never substituted', () => {
    for (const bad of ['7KM4QI', '7KM4QO', '7KM4Q0', '7KM4Q1']) {
        assertEqual(normalizeSenderPublicCode(bad), null, `${bad} contains an excluded character`);
    }
});

test('a missing code normalizes to null rather than undefined', () => {
    const data = normalizeSenderEntity(payload({
        places: [{ id: 1, name: 'بانتظار الرمز', is_active: true }],
    }));

    assertEqual(data.places[0].public_code, null, 'a pending place is null');
    assert('public_code' in data.places[0], 'the key is present so a pending state renders');
});

test('only a valid code is offered for copying', () => {
    assert(isCopyablePublicCode('7KM4QX'), 'a valid code is copyable');
    assert(!isCopyablePublicCode('7km4qx'), 'lowercase is not offered');
    assert(!isCopyablePublicCode(null), 'a pending place is not offered');
    assert(!isCopyablePublicCode(undefined), 'a missing key is not offered');
});

// ---- what may be filed ----------------------------------------------------

test('exactly the declared request types are accepted', () => {
    // Pinned as a list rather than a count, so adding a type is a deliberate
    // edit here and not something that happens by side effect.
    assertEqual(
        [...SENDER_REQUEST_TYPES],
        [
            'new_activation',
            'plan_change',
            'fault',
            'password_change',
            'device_stop',
            'device_temporary_stop',
            'stopped_device_reactivation',
        ],
        'declared set',
    );

    for (const type of SENDER_REQUEST_TYPES) {
        assert(isSenderRequestType(type), `${type} is a request type`);
    }
    for (const bad of ['approved', 'activation', '', null, 7, {}]) {
        assert(!isSenderRequestType(bad), 'an invented type is refused');
    }
});

test('the two stops stay two types', () => {
    /*
     * They ask the same questions and mean different things: ending a
     * subscription against pausing one. If somebody ever collapses them into
     * one type with a flag, this is the line that says no — and it says it on
     * the field the operator's queue filters by.
     */
    assert(isSenderRequestType('device_stop'), 'permanent stop');
    assert(isSenderRequestType('device_temporary_stop'), 'temporary stop');
    assert(
        (SENDER_REQUEST_TYPES as readonly string[]).includes('device_stop')
        && (SENDER_REQUEST_TYPES as readonly string[]).includes('device_temporary_stop'),
        'both are offered',
    );
});

test('only the stop types ask for a reason', () => {
    assert(requiresStopReason('device_stop'), 'permanent stop asks why');
    assert(requiresStopReason('device_temporary_stop'), 'temporary stop asks why');
    // A reactivation that sent a reason would be refused by the server, so the
    // form must not offer the field.
    assert(!requiresStopReason('stopped_device_reactivation'), 'reactivation does not');
    assert(!requiresStopReason('fault'), 'a fault has a problem, not a stop reason');
    assert(!requiresStopReason('new_activation'), 'a new activation has neither');
});

test('only active places carrying a code can be selected', () => {
    const data = normalizeSenderEntity(payload({
        places: [
            { id: 1, name: 'صالح', public_code: '7KM4QX', is_active: true },
            { id: 2, name: 'بلا رمز', public_code: null, is_active: true },
            { id: 3, name: 'معطل', public_code: 'B29RHT', is_active: false },
            { id: 4, name: 'رمز تالف', public_code: 'nope', is_active: true },
        ],
    }));

    // A place with no usable code cannot be named by code, so offering it
    // would produce a refusal the sender could do nothing about.
    assertEqual(selectablePlaces(data).map((place) => place.id), [1], 'selectable set');
    assertEqual(data.places.length, 4, 'but all four are still listed on جهتي');
});

test('there is no way to construct a code from the client', () => {
    // Every export is a pure predicate or reader. Nothing generates, uppercases
    // or otherwise manufactures a code.
    for (const fn of [normalizeSenderPublicCode, isCopyablePublicCode, selectablePlaces, hasUsableEntity]) {
        assert(typeof fn === 'function', 'exports are pure functions');
    }
    assertEqual(normalizeSenderPublicCode(normalizeSenderPublicCode('7km4qx')), null, 'not chainable into a repair');
});

// ---- several branches -----------------------------------------------------

const BRANCHES = {
    entities: [
        {
            id: 1,
            name: 'فرع الشمال',
            public_code: 'Q4VJMN',
            is_active: true,
            classification: { name: 'شركة الشام' },
            places: [
                { id: 10, name: 'مدرسة الزهور', public_code: '7KM4QX', is_active: true },
                { id: 11, name: 'موقع بلا رمز', public_code: null, is_active: true },
            ],
        },
        {
            id: 2,
            name: 'فرع الجنوب',
            public_code: '6AK3H7',
            is_active: true,
            classification: { name: 'شركة الشام' },
            places: [{ id: 20, name: 'مستودع مشترك', public_code: 'NY87T9', is_active: true }],
        },
    ],
    capabilities: { can_submit_request: true },
};

test('every branch is listed with its own places', () => {
    const data = normalizeSenderBranches(BRANCHES);

    assertEqual(data.entities.map((branch) => branch.id), [1, 2], 'both branches');
    assertEqual(data.entities[0].places.length, 2, 'listing shows the code-less place too');
});

test('a malformed payload produces no branches and no capability', () => {
    // Fails closed. Not a crash and not a half-drawn page that could look like
    // somebody else's branch.
    for (const bad of [null, undefined, 'nope', 42, [], { entities: 'x' }]) {
        const data = normalizeSenderBranches(bad);
        assertEqual(data.entities, [], 'no branches');
        assertEqual(data.capabilities.can_submit_request, false, 'no capability by omission');
    }
});

test('a branch without an id is dropped', () => {
    // The form sends the id. A branch that cannot be sent does nothing when
    // chosen, which is worse than not being offered.
    const data = normalizeSenderBranches({ entities: [{ name: 'بلا رقم', places: [] }] });

    assertEqual(data.entities, [], 'dropped');
});

test('a branch code is never repaired', () => {
    const data = normalizeSenderBranches({
        entities: [{ id: 1, name: 'فرع', public_code: 'q4vjmn', places: [] }],
    });

    assertEqual(data.entities[0].public_code, null, 'lowercase is not uppercased into a usable code');
});

test('every active branch is offered, with or without places', () => {
    /*
     * This used to offer only branches with a place that carries a code: a
     * branch whose places all lacked codes emptied the place list and left the
     * form with no way forward. A place is optional metadata now (owner,
     * 2026-10-20) — such a branch files with no place — so only an inactive
     * branch is left out.
     *
     * The listing page deliberately does not use this — it shows everything,
     * inactive branches included, because they are exactly what somebody needs
     * to see to understand why the bot offers less than they expected.
     */
    const data = normalizeSenderBranches({
        entities: [
            ...BRANCHES.entities,
            {
                id: 3,
                name: 'فرع بلا رموز',
                public_code: 'B29RHT',
                is_active: true,
                classification: { name: 'شركة الشام' },
                places: [{ id: 30, name: 'موقع', public_code: null, is_active: true }],
            },
            {
                id: 4,
                name: 'فرع موقوف',
                public_code: 'C33MTT',
                is_active: false,
                classification: { name: 'شركة الشام' },
                places: [{ id: 40, name: 'موقع', public_code: 'D44MTT', is_active: true }],
            },
        ],
        capabilities: { can_submit_request: true },
    });

    assertEqual(selectableBranches(data).map((branch) => branch.id), [1, 2, 3], 'offered set: the code-less branch files with no place');
    assertEqual(data.entities.length, 4, 'but all four are still listed');
});

test('the places offered inside a branch carry codes and are active', () => {
    const data = normalizeSenderBranches(BRANCHES);

    assertEqual(placesOf(data.entities[0]).map((place) => place.id), [10], 'code-less place not offered');
});

// ---- an Operator of several Classifications chooses one first ---------------

const OPERATOR_BRANCHES = {
    entities: [
        { id: 1, name: 'فرع ألفا', public_code: 'Q4VJMN', is_active: true, classification: { id: 7, name: 'شركة ألفا' }, places: [] },
        { id: 2, name: 'فرع ألفا الثاني', public_code: '6AK3H7', is_active: true, classification: { id: 7, name: 'شركة ألفا' }, places: [] },
        { id: 3, name: 'فرع بيتا', public_code: 'B29RHT', is_active: true, classification: { id: 9, name: 'شركة بيتا' }, places: [] },
        { id: 4, name: 'فرع بلا تصنيف مقروء', public_code: 'C33MTT', is_active: true, classification: { id: '9', name: 'شركة بيتا' }, places: [] },
    ],
    classifications: [{ id: 7, name: 'شركة ألفا' }, { id: 9, name: 'شركة بيتا' }],
    capabilities: { can_submit_request: true },
};

test('the server decides who is asked the Classification, and the form only follows', () => {
    const operator = normalizeSenderBranches(OPERATOR_BRANCHES);
    assert(asksClassification(operator), 'two Classifications from the server are a question');
    assertEqual(operator.classifications, [{ id: 7, name: 'شركة ألفا' }, { id: 9, name: 'شركة بيتا' }], 'in the server\'s order');

    assert(filesInsideClassification(operator), 'an Operator sends the Classification');
    assertEqual(selectedClassification(operator), '', 'two are a question, not a selection');

    // A Sender or a Supervisor: none, and the branch decides as before.
    for (const classifications of [undefined, []]) {
        const other = normalizeSenderBranches({ ...BRANCHES, classifications });
        assert(!asksClassification(other), `asked with ${JSON.stringify(classifications)}`);
        assert(!filesInsideClassification(other), `sends a Classification with ${JSON.stringify(classifications)}`);
        assertEqual(selectedClassification(other), '', 'nothing selected for somebody who is not an Operator');
        assertEqual(branchesFor(other, '').map((branch) => branch.id), [1, 2], 'not asked: every branch, as before');
    }

    // An Operator of one: not asked — selected, and sent.
    const solo = normalizeSenderBranches({ ...BRANCHES, classifications: [{ id: 7, name: 'شركة ألفا' }] });
    assert(!asksClassification(solo), 'one Classification is no question');
    assert(filesInsideClassification(solo), 'an Operator of one still files inside it');
    assertEqual(selectedClassification(solo), 7, 'selected without asking');
    assertEqual(branchesFor(solo, 7).map((branch) => branch.id), [1, 2], 'its branches');
});

test('the branches offered are the chosen Classification\'s and no other', () => {
    const operator = normalizeSenderBranches(OPERATOR_BRANCHES);

    assertEqual(branchesFor(operator, ''), [], 'nothing chosen yet offers no branch — never the mixed list');
    assertEqual(branchesFor(operator, 7).map((branch) => branch.id), [1, 2], 'ألفا');
    assertEqual(branchesFor(operator, 9).map((branch) => branch.id), [3], 'بيتا, and not the branch whose Classification id is unreadable');
    assertEqual(branchesFor(operator, 99), [], 'an id the server did not offer offers nothing');
});

test('a malformed Classification choice is dropped, never guessed', () => {
    const data = normalizeSenderBranches({
        ...OPERATOR_BRANCHES,
        classifications: [{ id: 7, name: 'شركة ألفا' }, { name: 'بلا رقم' }, { id: '9', name: 'نص' }, null],
    });

    assertEqual(data.classifications, [{ id: 7, name: 'شركة ألفا' }], 'only the well-formed one');
    assert(!asksClassification(data), 'one readable Classification is no question');
});

test('a search narrows the chosen Classification\'s branches and never reaches past them', () => {
    const operator = normalizeSenderBranches({
        ...OPERATOR_BRANCHES,
        entities: [
            ...OPERATOR_BRANCHES.entities,
            { id: 5, name: 'مدرسة الأمل', public_code: 'HX7KQ2', is_active: true, classification: { id: 7, name: 'شركة ألفا' }, places: [] },
            { id: 6, name: 'Alpha Clinic', public_code: 'J9M3TP', is_active: true, classification: { id: 7, name: 'شركة ألفا' }, places: [] },
        ],
    });
    const alpha = branchesFor(operator, 7);
    const ids = (query: string): number[] => searchBranches(alpha, query).map((branch) => branch.id);

    assertEqual(ids(''), [1, 2, 5, 6], 'no text leaves the list whole');
    assertEqual(ids('   '), [1, 2, 5, 6], 'blank text leaves the list whole');
    assertEqual(ids('الثاني'), [2], 'part of a name');
    assertEqual(ids('فرع   ألفا'), [1, 2], 'spacing as typed');
    assertEqual(ids('alpha clinic'), [6], 'case folded');
    assertEqual(ids('مدرسة الامل'), [5], 'letter forms folded, as the bot folds a partial name');
    assertEqual(ids('6ak3h7'), [2], 'the exact public code');
    assertEqual(ids('6AK3H'), [], 'part of a code is not a code');
    // بيتا's branch, by name and by code, is not in ألفا's list to be found.
    assertEqual(ids('فرع بيتا'), [], 'another Classification\'s branch by name');
    assertEqual(ids('B29RHT'), [], 'another Classification\'s branch by code');
    assertEqual(BRANCH_SEARCH_THRESHOLD, 8, 'one page of the bot\'s buttons');
});

// ---- report ---------------------------------------------------------------

test('every refusal the filing endpoint sends has its own sentence (FE-08)', () => {
    const codes = [
        'place_unavailable', 'entity_bound_not_ready', 'entity_bound_disabled', 'duplicate_open_request',
        'account_unavailable', 'invalid_serial_number', 'serial_not_eligible', 'serial_foreign',
        // No `place_required`: the server never asks for a place any more.
        'serial_duplicate', 'serial_in_flight', 'stop_reason_required',
        'invalid_request_type', 'plan_change_package_unknown', 'plan_change_intent_changed',
        'device_already_in_requested_state',
    ];
    for (const code of codes) {
        if (filingRefusalKey(code) === null) throw new Error(`${code} falls back to «راجع الحقول المحدّدة»`);
    }
    if (filingRefusalKey('something_new') !== null) throw new Error('an unknown code was given a sentence');
});

test('a device not eligible names its service status, and only when one was sent', () => {
    if (filingRefusalKey('serial_not_eligible', 'غير فعال') !== 'new_request_serial_not_eligible_status') throw new Error('status ignored');
    if (filingRefusalKey('serial_not_eligible', '  ') !== 'activation_result_serial_not_eligible') throw new Error('blank status named');
});

test('a request that would change nothing names the state the device already holds', () => {
    if (filingRefusalKey('device_already_in_requested_state', 'فعال') !== 'new_request_already_active') throw new Error('«فعال» lost its reactivation sentence');
    if (filingRefusalKey('device_already_in_requested_state', 'إيقاف مؤقت') !== 'new_request_already_in_state') throw new Error('a pause was not named');
});

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    throw new Error(`senderWorkspaceContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`senderWorkspaceContract: ${passed} passing, 0 failing`);
