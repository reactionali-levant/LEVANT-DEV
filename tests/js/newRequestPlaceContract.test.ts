/**
 * «تقديم طلب»: the branch is required, the place never is (owner, 2026-10-20).
 *
 * The Entity is the lowest mandatory level of an Intake destination and a
 * Distribution Place is optional metadata. The form used to refuse to continue
 * without a place, and to hide every branch that had none — so a branch with no
 * «الجهة الفرعية» could not file anything on the web at all. These checks run
 * against the page and the copy the browser loads.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const page = readFileSync(resolve(process.cwd(), 'resources/js/pages/NewRequestPage.tsx'), 'utf8');
const contract = readFileSync(resolve(process.cwd(), 'resources/js/api/senderWorkspaceContract.ts'), 'utf8');
const strings = readFileSync(resolve(process.cwd(), 'resources/js/i18n/ar.ts'), 'utf8');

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

function assert(condition: boolean, message: string): void {
    if (!condition) throw new Error(message);
}

test('the empty place row is an answer, worded «بدون جهة فرعية»', () => {
    assert(/new_request_no_place:\s*'بدون جهة فرعية'/.test(strings), 'the no-place copy is missing');
    assert(/id="req-place"[\s\S]{0,200}placeholder=\{ar\.new_request_no_place\}/.test(page), 'the place select has no empty «بدون جهة فرعية» row');
    assert(!/new_request_pick_place/.test(page + strings), 'the old «اختر الجهة الفرعية» prompt is still there');
});

test('continuing needs a branch and never a place', () => {
    const end = page.indexOf('{ar.new_request_continue}');
    const start = page.lastIndexOf('disabled={busy', end);
    assert(end > 0 && start > 0, 'the continue button was not found');
    const condition = page.slice(start, end);
    assert(/draft\.entity_id === ''/.test(condition), 'continuing no longer requires a branch');
    assert(!/public_code/.test(condition), 'continuing still requires a place');
});

test('no place chosen sends no place', () => {
    assert(
        /public_code:\s*isExistingAccountRequest\(draft\.type\)\s*\|\|\s*draft\.public_code === ''\s*\?\s*undefined/.test(page),
        'an empty place is sent instead of omitted',
    );
    assert(/entity_id:\s*isExistingAccountRequest\(draft\.type\)\s*\?\s*undefined\s*:\s*Number\(draft\.entity_id\)/.test(page), 'the branch is no longer sent');
});

test('a branch with no place is offered', () => {
    const offered = /export function selectableBranches[\s\S]*?\n}/.exec(contract);
    assert(offered !== null, 'selectableBranches was not found');
    assert(!/placesOf/.test(offered![0]), 'a branch is still offered only when it has places');
    assert(/branch\.is_active/.test(offered![0]), 'an inactive branch is offered');
});

test('the review names the missing place instead of a blank', () => {
    assert(/value=\{chosen\?\.name \?\? ar\.new_request_no_place\}/.test(page), 'the review shows no answer for "no place"');
    assert(/chosen !== null && <Row label=\{ar\.md_public_code\}/.test(page), 'the review prints a place code nobody chose');
});

if (failures.length > 0) {
    console.error(`newRequestPlaceContract: ${failures.length} failing, ${passed} passing`);
    console.error(failures.join('\n'));
    throw new Error(`newRequestPlaceContract: ${failures.length} failing`);
}

console.log(`newRequestPlaceContract: ${passed} passing, 0 failing`);
