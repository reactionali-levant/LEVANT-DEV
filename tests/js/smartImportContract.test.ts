/**
 * Unit tests for the Smart Import panel's client-side decisions.
 *
 * Same harness as the other contract tests: the TypeScript compiler and Node, no
 * framework. A failing assertion throws and the process exits non-zero.
 *
 * The rule worth stating plainly, because it shapes every test here: none of these
 * functions is a security boundary. The server re-resolves scope when an apply
 * runs, so the worst a bug in this file can do is mislabel a row or offer a button
 * that then 403s. What they must get right is *honesty* — never claim authority the
 * capability block did not grant, and never make a truncated list look complete.
 */

import {
    canOfferApply,
    KNOWN_BLOCKED_REASONS,
    planNeedsMissingAuthority,
    planTotal,
    reasonKey,
    warningKey,
    KNOWN_WARNINGS,
    withheldKey,
    KNOWN_WITHHELD,
    rowStatusKey,
    type CapabilityShape,
    type PlanShape,
} from '../../resources/js/api/smartImportContract.js';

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

function caps(overrides: Partial<CapabilityShape> = {}): CapabilityShape {
    return {
        can_apply: true,
        can_create_classifications: true,
        can_create_entities: true,
        can_create_distribution_places: true,
        ...overrides,
    };
}

function plan(overrides: Partial<PlanShape> = {}): PlanShape {
    return {
        classifications: [],
        entities: [],
        distribution_places: [],
        ...overrides,
    };
}

// -- reason labels ----------------------------------------------------------

/**
 * The exact reason codes the server can emit.
 *
 * Duplicated here deliberately. If the server adds a reason and this list is not
 * updated, that is a reviewer's problem; if the server adds a reason and the *label
 * map* is not updated, that is an operator's problem, and this test is what turns
 * the second into the first.
 *
 * **There are two sources, and this list once knew about only one.** It was
 * transcribed from `HierarchyResolution`'s constants, and the six codes in
 * `AccountCsvReader::ROW_ERROR_CODES` were never added — so the test passed at
 * full green while every row the reader refused reached the operator as "unknown
 * reason". A completeness check is only as complete as the set it compares
 * against, and this one was comparing against two thirds of the answer.
 *
 * Anything added to either source belongs here.
 */
const SERVER_REASONS = [
    // HierarchyResolution.
    //
    // `classification_missing_in_file`, `entity_missing_in_file` and
    // `entity_scope_violation` were removed with the hierarchy rules that
    // emitted them: a blank cell now keeps whatever the account already
    // has instead of refusing the row, so there is no longer a reason code
    // to translate. A code that cannot be emitted fails the second test
    // below, which is what keeps this list from accumulating fossils.
    'distribution_place_not_found',
    'requires_admin_hierarchy_creation',
    'classification_scope_violation',
    'distribution_place_scope_violation',
    'distribution_place_code_name_conflict',
    'inactive_hierarchy',
    'ambiguous_exact_match',
    'invalid_public_code',
    'malformed_row',
    'account_identifier_conflict',

    // AccountCsvReader::ROW_ERROR_CODES — refused before hierarchy is consulted
    'missing_account_number',
    'duplicate_account_number',
    'invalid_account_number',
    'invalid_device_type',
    'invalid_payment_due_date',
    'invalid_row_color',
    // A machine status that was written and is neither of the two legal values.
    // An absent column and an empty cell are fine; a typed mistake is not.
    'inventory_service_status_invalid',

    // Two rows for one account that disagree. Identical repeats merge.
    'conflicting_duplicate_account_number',

    // FinancialCellParser::ERROR_CODES — the money column, which blocks
    // its row rather than being guessed at.
    'financial_value_unreadable',
    'financial_amount_missing',
    'financial_amount_invalid',
    // Descriptive cells are allowed to price a package, but only when exactly
    // one amount can be identified in them. Two is refused rather than picked.
    'financial_value_ambiguous',

    // A blank parent cell under a named child. Refused rather than reconciled:
    // no row can be both "no company" and "in that branch".
    'contradictory_hierarchy',

    // ServiceStatusTransitionService pool-rule refusals, surfaced when a row
    // asks for جاهز للتفعيل that the domain refuses. These were emitted by the
    // preview but absent from this list AND the label map, so every one of
    // them reached the operator as «سبب غير معروف» — the production report
    // that exposed the gap.
    'service_status_blocked_active_job',
    'service_status_blocked_serial_present',
    'service_status_blocked_activated',
];

/**
 * Every warning the server can emit.
 *
 * Warnings are newer than reasons and are the commonest thing the importer
 * now says — a blank hierarchy cell preserving what the account has happens
 * on most rows of a real file. An untranslated one would put "unknown" on
 * the ordinary path rather than the exceptional one.
 */
const SERVER_WARNINGS = [
    'hierarchy_preserved_from_account',
    // A blank cell in a column the file HAS clears the value. Distinct from
    // preservation, which now means only that the file had no such column.
    'hierarchy_cleared_by_blank',
    'distribution_place_needs_entity',
    'entity_needs_classification',
    'hierarchy_reset_by_move',
    'duplicate_rows_merged',
];

/** Columns the apply will not write, and why. */
const SERVER_WITHHELD = [
    'notes_permission_missing',
    'sensitive_permission_missing',
    'allocation_change_skipped_activation_in_progress',
    'field_change_skipped_activation_in_progress',
];

test('every server reason has a translation', () => {
    for (const reason of SERVER_REASONS) {
        assert(
            KNOWN_BLOCKED_REASONS.includes(reason),
            `reason "${reason}" has no Arabic label, so it would render as "unknown"`,
        );
    }
});

test('the label map carries no reason the server cannot emit', () => {
    for (const reason of KNOWN_BLOCKED_REASONS) {
        assert(
            SERVER_REASONS.includes(reason),
            `label map has "${reason}", which no longer exists server-side`,
        );
    }
});

test('every server warning has a translation', () => {
    for (const warning of SERVER_WARNINGS) {
        assert(
            KNOWN_WARNINGS.includes(warning),
            `warning "${warning}" has no Arabic label, so it would render as "unknown"`,
        );
    }
});

test('the warning map carries no warning the server cannot emit', () => {
    for (const warning of KNOWN_WARNINGS) {
        assert(
            SERVER_WARNINGS.includes(warning),
            `warning map has "${warning}", which no longer exists server-side`,
        );
    }
});

test('every withheld reason has a translation', () => {
    for (const reason of SERVER_WITHHELD) {
        assert(
            KNOWN_WITHHELD.includes(reason),
            `withheld reason "${reason}" has no Arabic label`,
        );
    }
});

test('the withheld map carries nothing the server cannot emit', () => {
    for (const reason of KNOWN_WITHHELD) {
        assert(
            SERVER_WITHHELD.includes(reason),
            `withheld map has "${reason}", which no longer exists server-side`,
        );
    }
});

test('an untranslated withheld reason falls back instead of being echoed', () => {
    const key = withheldKey('some_future_reason_nobody_translated');
    assert(key === 'smart_import_withheld_unknown', `expected the generic key, got ${key}`);
});

test('an untranslated warning falls back instead of being echoed', () => {
    const key = warningKey('some_future_warning_nobody_translated');
    assert(key === 'smart_import_warn_unknown', `expected the generic key, got ${key}`);
    assert(!key.includes('some_future_warning'), 'the raw warning code leaked into the key');
});

test('an untranslated reason falls back instead of being echoed', () => {
    const key = reasonKey('some_future_reason_nobody_translated');
    assert(key === 'smart_import_reason_unknown', `expected the generic key, got ${key}`);
    // The raw code must not become part of the key either, which is the other way
    // an internal identifier could reach the screen.
    assert(!key.includes('some_future_reason'), 'the raw reason code leaked into the key');
});

test('each reason maps to its own distinct key', () => {
    const keys = new Set(KNOWN_BLOCKED_REASONS.map((reason) => reasonKey(reason)));
    assert(
        keys.size === KNOWN_BLOCKED_REASONS.length,
        'two reasons share a translation key, so one renders as the other',
    );
});

test('no real reason falls through to the unknown key', () => {
    for (const reason of SERVER_REASONS) {
        assert(
            reasonKey(reason) !== 'smart_import_reason_unknown',
            `"${reason}" fell through to the generic label`,
        );
    }
});

test('a truncated row is distinguished from a ready one', () => {
    assert(
        rowStatusKey({ status: 'detail_truncated' }) !== rowStatusKey({ status: 'ready' }),
        'truncated detail was shown as ready',
    );
});

test('a row needing hierarchy is distinguished from a ready one', () => {
    assert(
        rowStatusKey({ status: 'needs_hierarchy' }) !== rowStatusKey({ status: 'ready' }),
        'a row that will create hierarchy looked identical to one that will not',
    );
});

test('a blocked row is labelled blocked', () => {
    assert(rowStatusKey({ status: 'blocked' }) === 'smart_import_row_blocked', 'a blocked row was not labelled so');
});

test('an unrecognised row status reads as ready rather than crashing', () => {
    assert(rowStatusKey({ status: 'something_new' }) === 'smart_import_row_ready', 'an unknown status threw');
});

// -- plan counting ----------------------------------------------------------

test('an empty plan counts zero', () => {
    assert(planTotal(plan()) === 0, 'an empty plan counted something');
    assert(planTotal(null) === 0, 'a null plan threw or counted something');
});

test('the plan total spans all three levels', () => {
    const total = planTotal(plan({
        classifications: [{ name: 'a' }],
        entities: [{ name: 'b', classification_id: 1, classification_name: null }],
        distribution_places: [
            { name: 'c', entity_id: 2, entity_name: null, classification_name: null },
            { name: 'd', entity_id: 2, entity_name: null, classification_name: null },
        ],
    }));
    assert(total === 4, `expected 4, got ${total}`);
});

// -- missing authority ------------------------------------------------------

test('a plan within the actors authority raises no warning', () => {
    assert(
        !planNeedsMissingAuthority(
            plan({ distribution_places: [{ name: 'c', entity_id: 1, entity_name: null, classification_name: null }] }),
            caps(),
        ),
        'a permitted plan warned anyway',
    );
});

test('a plan needing a classification warns when the actor cannot create one', () => {
    assert(
        planNeedsMissingAuthority(
            plan({ classifications: [{ name: 'a' }] }),
            caps({ can_create_classifications: false }),
        ),
        'the actor was not told the plan exceeds their authority',
    );
});

test('the check is per level, not aggregate', () => {
    // Places only, and places are permitted — a missing classification grant is
    // irrelevant here and must not raise a warning about work nobody planned.
    assert(
        !planNeedsMissingAuthority(
            plan({ distribution_places: [{ name: 'c', entity_id: 1, entity_name: null, classification_name: null }] }),
            caps({ can_create_classifications: false, can_create_entities: false }),
        ),
        'a place-only plan warned about classification authority it does not need',
    );
});

test('an entity plan warns on a missing entity grant', () => {
    assert(
        planNeedsMissingAuthority(
            plan({ entities: [{ name: 'b', classification_id: 1, classification_name: null }] }),
            caps({ can_create_entities: false }),
        ),
        'a missing entity grant went unmentioned',
    );
});

test('a null plan needs no authority', () => {
    assert(!planNeedsMissingAuthority(null, caps({ can_create_classifications: false })), 'a null plan warned');
});

// -- offering apply ---------------------------------------------------------

test('apply is offered to an authorized actor with writable rows', () => {
    assert(canOfferApply(caps(), 5), 'apply was withheld from an authorized actor');
});

test('apply is withheld when the server says no', () => {
    // The button is a courtesy; the server decides. But showing it here would
    // invite a guaranteed 403.
    assert(!canOfferApply(caps({ can_apply: false }), 5), 'apply was offered without authority');
});

test('apply is withheld when every row is blocked', () => {
    assert(!canOfferApply(caps(), 0), 'apply was offered on a file that would write nothing');
});

test('capability defaults cannot be inferred from an absent field', () => {
    // A capability object missing `can_apply` must not read as permitted. This is
    // the one place a client-side default would be genuinely dangerous: a stripped
    // or malformed response would silently unlock the button.
    assert(!canOfferApply({}, 5), 'a missing can_apply defaulted to permitted');
    assert(
        planNeedsMissingAuthority(plan({ classifications: [{}] }), {}),
        'a missing can_create_classifications defaulted to permitted',
    );
});

// Throwing rather than calling process.exit, like the sibling contract tests: the
// tsconfig sets `types: []`, so Node globals are deliberately not in scope. An
// uncaught throw still exits non-zero, which is all the npm script needs.
if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    throw new Error(`smartImportContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`smartImportContract: ${passed} passing, 0 failing`);
