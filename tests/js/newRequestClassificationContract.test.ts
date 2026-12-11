/**
 * «تقديم طلب»: an Operator of several Classifications chooses one before the
 * branch, an Operator of one has it selected (owner, 2026-10-21), and nobody
 * else is asked or sends one. An Operator's long branch list can be searched
 * inside the chosen Classification.
 *
 * The bot asks the same question; the server decides who is asked
 * (`classifications` in the «جهاتي ومواقعي» payload) and the form follows it.
 * These checks run against the page and the copy the browser loads.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const page = readFileSync(resolve(process.cwd(), 'resources/js/pages/NewRequestPage.tsx'), 'utf8');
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

test('the Classification is asked only when the server asks it, and before the branch', () => {
    const question = page.indexOf('id="req-classification"');
    const branch = page.indexOf('id="req-branch"');
    assert(question > 0, 'the form has no Classification question');
    assert(question < branch, 'the Classification is asked after the branch');
    assert(/\{asksClass && !isExistingAccountRequest\(draft\.type\) && \(\s*<div className="field">\s*<label htmlFor="req-classification">/.test(page),
        'the Classification question is not conditional on the server asking it, or is drawn for an existing-account request');
    assert(/const asksClass = workspace !== null && asksClassification\(workspace\)/.test(page), 'who is asked is decided by the client');
    assert(/new_request_classification:\s*'التصنيف'/.test(strings) && /new_request_pick_classification:\s*'اختر التصنيف'/.test(strings), 'the copy is missing');
});

test('the branches offered are the chosen Classification\'s', () => {
    assert(/const branches = workspace === null \? \[\] : branchesFor\(workspace, draft\.classification_id\)/.test(page),
        'the branch list is not narrowed to the chosen Classification');
    assert(/const classificationId = selectedClassification\(loaded\);\s*const only = branchesFor\(loaded, classificationId\)/.test(page),
        'a branch is preselected before the Classification is chosen, or an Operator\'s only Classification is not selected');
    assert(/classification_id: classificationId,/.test(page.slice(page.indexOf('const load ='), page.indexOf('useEffect('))),
        'the selected Classification is not kept on the draft');
});

test('changing the Classification empties the branch, the place and the search', () => {
    const start = page.indexOf('id="req-classification"');
    const end = page.indexOf('id="req-branch"');
    const control = page.slice(start, end);
    assert(/classification_id: classificationId/.test(control), 'the answer is not kept');
    assert(/entity_id: inside\.length === 1 \? inside\[0\]\.id : ''/.test(control), 'the previous branch survives a change of Classification');
    assert(/public_code: ''/.test(control), 'the previous place survives a change of Classification');
    assert(/setBranchQuery\(''\)/.test(control), 'a search typed in the previous Classification survives');
});

test('changing the branch empties the place', () => {
    const start = page.indexOf('id="req-branch"');
    const end = page.indexOf('id="req-place"');
    assert(/entity_id: next \? Number\(next\) : '',[\s\S]*?public_code: ''/.test(page.slice(start, end)), 'the previous place survives a change of branch');
});

test('the Classification is sent only by an Operator', () => {
    assert(/const insideClassification = workspace !== null && filesInsideClassification\(workspace\)/.test(page),
        'who sends a Classification is decided by the client');
    assert(
        /classification_id: isExistingAccountRequest\(draft\.type\) \|\| !insideClassification \|\| draft\.classification_id === ''\s*\?\s*undefined\s*:\s*Number\(draft\.classification_id\)/.test(page),
        'a Classification is sent by somebody who is not an Operator, or for an existing-account request',
    );
});

test('an Operator\'s long branch list is searched inside the chosen Classification, and the search never chooses', () => {
    assert(/const searchesBranches = insideClassification && branches\.length > BRANCH_SEARCH_THRESHOLD/.test(page),
        'the search is offered to somebody who is not an Operator, or on a short list');
    assert(/const matching = searchesBranches \? searchBranches\(branches, branchQuery\) : branches/.test(page),
        'the search does not run over the chosen Classification\'s branches');
    assert(/options=\{offeredBranches\.map/.test(page), 'the branch control does not draw the searched list');
    assert(!/setDraft\([^)]*matching/.test(page), 'the search picks a branch for the person');
    const search = page.indexOf('id="req-branch-search"');
    assert(search > page.indexOf('htmlFor="req-branch"') && search < page.indexOf('id="req-branch"\n'), 'the search box is not with the branch control');
    assert(/new_request_branch_search:\s*'ابحث باسم الجهة أو رمزها'/.test(strings) && /new_request_branch_search_none:/.test(strings), 'the copy is missing');
});

test('the review shows the Classification that was chosen', () => {
    assert(/asksClass && !isExistingAccountRequest\(draft\.type\) && \(\s*<Row label=\{ar\.new_request_classification\}/.test(page),
        'the review hides the Classification an Operator chose');
});

if (failures.length > 0) {
    console.error(`newRequestClassificationContract: ${failures.length} failing, ${passed} passing`);
    console.error(failures.join('\n'));
    throw new Error(`newRequestClassificationContract: ${failures.length} failing`);
}

console.log(`newRequestClassificationContract: ${passed} passing, 0 failing`);
