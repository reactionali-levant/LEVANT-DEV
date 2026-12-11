/**
 * What a person is told when a request fails.
 *
 * The defect being guarded: this API answers a refusal with `{"code": "..."}`
 * and no `message`, and the old resolver looked only for `message`. The reason
 * the server gave was computed, sent, and discarded — every failure in the
 * application said some version of "something went wrong" while the server knew
 * exactly what had happened.
 *
 * These assert the two halves of the fix: a code an operator can act on gets its
 * own sentence, and everything else is described by the *kind* of failure rather
 * than collapsed into one message.
 */
import { readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';

import { describeError, isOutcomeUnknown, isRetryable } from '../../resources/js/api/errors.js';

let failures: string[] = [];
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

/** An axios-shaped rejection. */
function failed(httpStatus: number | null, data: Record<string, unknown> = {}): unknown {
    return httpStatus === null ? { message: 'Network Error' } : { response: { status: httpStatus, data } };
}

const FALLBACK = 'تعذّر إتمام العملية.';

// -- a code an operator can act on ----------------------------------------------

test('a known code produces its own sentence, not the caller fallback', () => {
    const message = describeError(failed(409, { code: 'import_hash_mismatch' }), FALLBACK);

    assert(message !== FALLBACK, 'fell through to the fallback');
    assert(message.includes('الملف'), `expected the file to be mentioned, got: ${message}`);
});

test('mixed Sender classifications explain the one-Classification rule', () => {
    const message = describeError(
        failed(422, { code: 'entities_must_share_classification' }),
        FALLBACK,
    );

    assert(message !== FALLBACK, 'fell through to the generic validation message');
    assert(message.includes('تصنيفاً واحداً'), `expected the domain rule, got: ${message}`);
});

test('the sentence says what to do, not only what happened', () => {
    // A message that names the problem and stops leaves the reader exactly as
    // stuck as before. Every actionable entry should carry a next step.
    const cases: Array<[string, string]> = [
        ['import_expired', 'ارفع'],
        ['permission_denied', 'اطلب'],
        ['import_hash_mismatch', 'ارفعه'],
        ['import_in_progress', 'انتظر'],
    ];

    for (const [code, verb] of cases) {
        const message = describeError(failed(409, { code }), FALLBACK);
        assert(message.includes(verb), `"${code}" does not tell the reader what to do: ${message}`);
    }
});

test('a data-entry item that is gone says so, and says to refresh', () => {
    // «مكتمل» on a row somebody else already closed, or on a page left open.
    // The generic 404 wording would leave the reader wondering what they broke.
    const message = describeError(failed(404, { code: 'activation_data_entry_task_not_found' }), FALLBACK);

    assert(message !== FALLBACK, 'fell through to the caller fallback');
    assert(message.includes('حدّث'), `expected the next step, got: ${message}`);
});

test('account status refusals explain the actual guard and the next action', () => {
    const cases: Array<[string, string, string]> = [
        ['service_status_blocked_active_job', 'طلب تفعيل جارٍ', 'انتظر'],
        ['service_status_blocked_serial_present', 'سيريال', 'اختر'],
        ['service_status_blocked_activated', 'سجل تفعيل سابق', 'اختر'],
    ];

    for (const [code, reason, action] of cases) {
        const message = describeError(failed(422, { code }), FALLBACK);
        assert(message.includes(reason), `${code}: no explanation of the blocker: ${message}`);
        assert(message.includes(action), `${code}: no useful next action: ${message}`);
        assert(!message.includes(code), `${code}: raw code reached the employee`);
        // A refusal should never tell staff to erase a serial or history just
        // to make ready stock accept an account that is not actually free.
        assert(!/احذف|امسح/.test(message), `${code}: suggests bypassing the guard: ${message}`);
    }
});

// -- the kinds of failure stay distinct -------------------------------------------

test('403, 409, 422, network and 500 each read differently', () => {
    // The reviewer's list. Collapsing these into one message is what makes an
    // interface feel like it is hiding something, because it is.
    const messages = [
        describeError(failed(403), FALLBACK),
        describeError(failed(409), FALLBACK),
        describeError(failed(422), FALLBACK),
        describeError(failed(500), FALLBACK),
        describeError(failed(null), FALLBACK),
    ];

    assert(new Set(messages).size === messages.length, `not all distinct:\n${messages.join('\n')}`);
    for (const message of messages) {
        assert(message !== FALLBACK, 'a status fell through to the caller fallback');
    }
});

/**
 * What a lost connection or a 5xx cannot know.
 *
 * This replaced «a lost connection says nothing was saved», which asserted
 * «لم يُحفظ شيء». That reassurance was not knowable: a connection can drop
 * after the server committed, and a 5xx can follow a write that landed or a
 * provider call that went out. This platform verifies an uncertain write and
 * never repeats it blind, so the generic wording may claim no outcome and may
 * not simply say to try again. It says to check the state first. Only a code
 * that KNOWS nothing changed says so, in its own sentence.
 */
const DEFINITIVE_OUTCOMES = [
    'لم يُحفظ', 'لم تُحفظ', 'لم يتم حفظ', 'لم يتغير شيء', 'لم يتغيّر شيء',
    'فشلت العملية', 'لم تتم العملية', 'حاول مرة أخرى', 'حاول مجدداً',
];

test('a lost connection or a server fault never claims what happened to the write', () => {
    const cases: Array<[string, unknown]> = [
        ['no response', failed(null)],
        ['500', failed(500)],
        ['502', failed(502)],
        ['503', failed(503)],
        ['504', failed(504)],
        ['500 with an unrecognised code', failed(500, { code: 'storage_init_failed' })],
        ['500 with an English message', failed(500, { message: 'Server Error' })],
    ];

    for (const [label, err] of cases) {
        const message = describeError(err, FALLBACK);
        for (const claim of DEFINITIVE_OUTCOMES) {
            assert(!message.includes(claim), `${label} claims «${claim}»: ${message}`);
        }
        assert(message.includes('قبل إعادة المحاولة'), `${label} does not say to check before retrying: ${message}`);
    }
});

test('a lost connection says the outcome is unknown, not that it failed', () => {
    const message = describeError(failed(null), FALLBACK);
    assert(message.includes('لا يمكن تأكيد'), `expected the outcome to be called unknown, got: ${message}`);
});

test('a server fault does not blame the operator', () => {
    const message = describeError(failed(500), FALLBACK);
    assert(message.includes('لدينا'), `expected our fault to be owned, got: ${message}`);
});

// -- nothing raw ever reaches the screen -------------------------------------------

test('an unrecognised code is never echoed', () => {
    // 117 codes exist and only the actionable ones are translated. The rest must
    // degrade to the kind-of-failure wording — never to the identifier itself.
    const message = describeError(failed(422, { code: 'preview_atomic_rename_failed' }), FALLBACK);

    assert(!message.includes('preview_atomic'), `the raw code leaked: ${message}`);
    assert(!message.includes('_'), `something identifier-shaped leaked: ${message}`);
});

test('a message field that is really a code is not echoed either', () => {
    // Parts of this API put the code in `message`. Trusting `message` because it
    // is called "message" is how the identifier reaches the screen anyway.
    const message = describeError(failed(422, { message: 'import_not_found' }), FALLBACK);

    assert(!message.includes('import_not_found'), `a code-shaped message leaked: ${message}`);
});

test('a real sentence from the server is respected', () => {
    // The other side of that guard: when the server writes prose for a person,
    // it knows something this map does not.
    const written = 'الحد الأقصى ٢٤٧٠ صفاً.';
    const message = describeError(failed(422, { message: written }), FALLBACK);

    assert(message === written, `expected the server sentence, got: ${message}`);
});

test('Laravel\'s English defaults never reach the screen; the status words them', () => {
    // FE-04: these are what the framework answered before the server envelope,
    // and what any route that slips past it still might.
    const cases: Array<[number, string]> = [
        [401, 'Unauthenticated.'],
        [422, 'The selected type is invalid.'],
        [404, 'The route api/platform/x could not be found.'],
        [429, 'Too Many Attempts.'],
        [419, 'CSRF token mismatch.'],
        [500, 'Server Error'],
    ];
    for (const [httpStatus, english] of cases) {
        const message = describeError(failed(httpStatus, { message: english }), FALLBACK);
        assert(message !== english, `${httpStatus}: the English default reached the screen`);
        assert(/\p{Script=Arabic}/u.test(message), `${httpStatus}: not worded in Arabic: ${message}`);
    }
});

test('an expired page says to refresh', () => {
    const message = describeError(failed(419, { message: 'CSRF token mismatch.' }), FALLBACK);

    assert(message.includes('حدّث'), `expected the next step, got: ${message}`);
});

test('a billing refusal says what it is about, not that the input was invalid', () => {
    // FE-05: these arrived with «البيانات المُرسلة غير صالحة.» whatever they were.
    const cases: Array<[number, string, string]> = [
        [409, 'settlement_conflict', 'التسوية'],
        [409, 'manual_correction_stands', 'يدوياً'],
        [422, 'cycle_unresolved', 'دورة'],
        [404, 'provider_billing_entry_not_found', 'حدّث'],
    ];
    for (const [httpStatus, refusal, word] of cases) {
        const message = describeError(failed(httpStatus, { code: refusal, message: 'البيانات المُرسلة غير صالحة.' }), FALLBACK);
        assert(message.includes(word), `${refusal}: ${message}`);
    }
});

test('a taken Telegram id reads the same at 409 and at 422', () => {
    // FE-10: the Sender, Supervisor and lookup pages answer 409, the Users page 422.
    const at409 = describeError(failed(409, { code: 'telegram_id_taken' }), FALLBACK);
    const at422 = describeError(failed(422, { code: 'telegram_id_taken' }), FALLBACK);

    assert(at409 === at422, `${at409} / ${at422}`);
    assert(at409.includes('Telegram'), at409);
});

test('a refused workbook names the current sheet, the old one and nineteen columns', () => {
    // ACC-04/05 (#51): the live workbook heads its accounts sheet
    // «الصفحة الرئيسية» and carries nineteen contract columns since رمز الأمين
    // was inserted; «عام» is the older name the reader still accepts. The
    // sentence said «عام» and eighteen, and a branch cut before #51 carried
    // that copy back on a rebase. This copy wins over the server's own.
    const message = describeError(failed(422, { code: 'workbook_structure_invalid' }), FALLBACK);

    assert(message.includes('«الصفحة الرئيسية»'), `the current sheet is not named: ${message}`);
    assert(message.includes('«عام»'), `the older sheet name is not named: ${message}`);
    assert(message.includes('التسعة عشر'), `not nineteen columns: ${message}`);
    assert(!message.includes('الثمانية عشر'), `still eighteen columns: ${message}`);
});

test('no form falls back to printing the refusal code itself', () => {
    // FE-07: three master-data forms did `ar[`err_${code}`] ?? code`, so a code
    // with no `err_*` string — `cannot_self` — appeared on screen as itself.
    // AccountFormDrawer had already been fixed the same way.
    const offenders: string[] = [];
    const walk = (dir: string): void => {
        for (const entry of readdirSync(dir, { withFileTypes: true })) {
            const path = join(dir, entry.name);
            if (entry.isDirectory()) walk(path);
            else if (/\.(ts|tsx)$/.test(entry.name) && /as string\)\s*\?\?\s*code\)/.test(readFileSync(path, 'utf8'))) offenders.push(path);
        }
    };
    walk(resolve(process.cwd(), 'resources/js'));

    assert(offenders.length === 0, `a raw code is still the fallback in: ${offenders.join(', ')}`);
});

// -- offering a retry only when one could work ----------------------------------------

test('a refusal is not retryable and a fault is', () => {
    // A retry button next to a 403 is a lie about what will happen.
    assert(!isRetryable(failed(403)), '403 offered a retry');
    assert(!isRetryable(failed(422)), '422 offered a retry');
    assert(!isRetryable(failed(409)), '409 offered a retry');

    assert(isRetryable(failed(null)), 'a network drop offered no retry');
    assert(isRetryable(failed(500)), 'a server fault offered no retry');
    assert(isRetryable(failed(429)), 'a rate limit offered no retry');
});

test('a write may have landed only when nothing, or a fault, answered', () => {
    // The bulk dialog keeps its preview and says the edit may be applied.
    assert(isOutcomeUnknown(failed(null)), 'a network drop read as known');
    assert(isOutcomeUnknown(failed(500)), 'a 500 read as known');
    assert(isOutcomeUnknown(failed(503)), 'a 503 read as known');
    // Turned away before anything ran: the outcome is known, nothing landed.
    assert(!isOutcomeUnknown(failed(429)), 'a throttled request read as maybe landed');
    assert(!isOutcomeUnknown(failed(422)), 'a refusal read as maybe landed');
    assert(!isOutcomeUnknown(failed(403)), 'a 403 read as maybe landed');
});

// -- report --------------------------------------------------------------------------

if (failures.length > 0) {
    console.error(`${failures.length} failing:`);
    console.error(failures.join('\n'));
    throw new Error(`errorMessages: ${failures.length} failing, ${passed} passing`);
}

console.log(`errorMessages: ${passed} passing, 0 failing`);
