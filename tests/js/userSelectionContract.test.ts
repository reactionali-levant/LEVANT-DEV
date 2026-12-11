/**
 * Picking a person out of the user list, honestly.
 *
 * The defect these cover: "Add Operator" fetched page 1 of the admin user list
 * and rendered `page.items` as if it were the whole answer. `total` and
 * `last_page` came back in the same response and were thrown away, so an estate
 * with more than one page of users silently hid everyone past the first fifty —
 * with nothing on screen saying the list was partial. A selector that shows a
 * short list and a selector that shows a truncated list look identical, which is
 * why the truncation has to be a value somebody can assert on.
 *
 * The second half is the opposite failure: the list offered users who already
 * had an operator record, and adding one answered 422 `intake_operator_exists`.
 * Excluding them is deliberate — proven here rather than assumed.
 */

import {
    assignableUsers,
    userSelectionNotice,
    type SelectableUser,
} from '../../resources/js/api/userSelection.js';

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

const user = (id: number, name = `user-${id}`): SelectableUser => ({
    id,
    name,
    email: `${name}@example.test`,
});

// ---- eligibility ------------------------------------------------------------

test('a user who already has an operator record is not offered again', () => {
    const offered = assignableUsers([user(1), user(2), user(3)], [2]);
    assert(offered.length === 2, `expected 2 offered, got ${offered.length}`);
    assert(!offered.some((u) => u.id === 2), 'an existing operator was offered again');
});

test('every other user stays offered', () => {
    // The control. Exclusion must remove exactly the taken ids and nothing
    // else, or "not showing all users" is reintroduced as a fix for itself.
    const offered = assignableUsers([user(1), user(2), user(3)], [2]);
    assert(offered.some((u) => u.id === 1) && offered.some((u) => u.id === 3), 'an eligible user went missing');
});

test('an empty taken list hides nobody', () => {
    assert(assignableUsers([user(1), user(2)], []).length === 2, 'users vanished with nothing to exclude');
});

test('order is preserved so the server decides it', () => {
    const offered = assignableUsers([user(3), user(1), user(2)], []);
    assert(
        offered.map((u) => u.id).join(',') === '3,1,2',
        'the selector re-ordered the server list',
    );
});

// ---- truncation disclosure --------------------------------------------------

test('a partial page is reported as partial', () => {
    // The root cause, as a value: 50 loaded of 63 matches is not the whole
    // answer, and the screen has to be able to say so.
    const notice = userSelectionNotice(50, 63);
    assert(notice !== null, 'a truncated list reported nothing');
    assert(notice?.loaded === 50 && notice?.total === 63, 'the notice lost its counts');
});

test('a complete list reports nothing', () => {
    assert(userSelectionNotice(12, 12) === null, 'a complete list claimed to be truncated');
});

test('an empty list reports nothing', () => {
    assert(userSelectionNotice(0, 0) === null, 'an empty list claimed to be truncated');
});

test('more loaded than total never reports truncation', () => {
    // Client-side exclusion can make the loaded count disagree with the
    // server's total. Reporting "50 of 12" would be worse than saying nothing.
    assert(userSelectionNotice(50, 12) === null, 'an over-full list claimed to be truncated');
});

// ---- report -----------------------------------------------------------------

if (failures.length > 0) {
    console.error(`userSelectionContract: ${failures.length} failing, ${passed} passing`);
    for (const failure of failures) {
        console.error(`  ✗ ${failure}`);
    }
    throw new Error(`userSelectionContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`userSelectionContract: ${passed} passing, 0 failing`);
