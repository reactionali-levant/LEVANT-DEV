/*
 * Sign-in accessibility assist (extension/ops/sign-in-assist.js).
 *
 * Two halves. The first EXERCISES the module's pure decision core — the part
 * that decides whether a fetched code may be typed, and how it maps onto the
 * OTP field. The second reads the shipped source for the invariants an
 * exercise cannot show: the feature is off by default, it never presses a
 * button or submits a form, it only acts on trusted gestures, and it never
 * logs the code. Each absence check is paired with a control so a blanket
 * refusal cannot read as the rule working.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { strict as assert } from 'node:assert';

const root = process.cwd();
const assistPath = resolve(root, 'extension/ops/sign-in-assist.js');
const assistSrc = readFileSync(assistPath, 'utf8');
const backgroundSrc = readFileSync(resolve(root, 'extension/background.js'), 'utf8');
const manifest = JSON.parse(readFileSync(resolve(root, 'extension/manifest.json'), 'utf8'));
const strings = readFileSync(resolve(root, 'extension/strings.js'), 'utf8');

const failures: string[] = [];

function check(name: string, fn: () => void | Promise<void>): Promise<void> {
    return Promise.resolve()
        .then(fn)
        .catch((error) => { failures.push(`${name}: ${(error as Error).message}`); });
}

async function main(): Promise<void> {
    // Loading the module runs its IIFE, which assigns globalThis.SIGN_IN_ASSIST
    // and then returns early because there is no `document` in Node. A dynamic
    // specifier keeps tsc from demanding a declaration file for the plain JS.
    const spec = pathToFileURL(assistPath).href;
    await import(spec);
    const core = (globalThis as unknown as { SIGN_IN_ASSIST?: { core?: any } }).SIGN_IN_ASSIST?.core;

    await check('the pure core loads without a DOM', () => {
        assert.ok(core, 'SIGN_IN_ASSIST.core was not exposed');
        assert.equal(core.MAX_FRESH_WITHIN_SECONDS, 900);
    });

    await check('the freshness window FLOORS the elapsed seconds (never widens past the submission)', () => {
        const t = 1_000_000_000_000;
        assert.equal(core.freshWindowSeconds(t, t + 3000), 3);
        assert.equal(core.freshWindowSeconds(t, t + 3900), 3, 'floors, so notBefore stays at/after submission');
        assert.equal(core.freshWindowSeconds(t, t + 2400), 2, 'floors down — ceil here would re-admit a prior code');
        assert.equal(core.freshWindowSeconds(t, t), 1);               // never below the server min
        assert.equal(core.freshWindowSeconds(t, t + 10_000_000), 900); // capped at the server max
        // The anti-contamination invariant: window <= elapsed, so the server's
        // notBefore = now - window is never earlier than the submission.
        for (const ms of [3001, 4999, 5000, 61_234, 123_456]) {
            assert.ok(core.freshWindowSeconds(t, t + ms) <= ms / 1000, `window exceeds elapsed at ${ms}ms`);
        }
    });

    await check('the fetch is gated on BOTH the OTP page and the 3s-from-submission delay', () => {
        const t = 1_000_000_000_000;
        assert.equal(core.readyToFetch(t, t + 3000, 3000, true), true);
        assert.equal(core.readyToFetch(t, t + 2999, 3000, true), false, 'before the delay');
        assert.equal(core.readyToFetch(t, t + 9999, 3000, false), false, 'OTP page not present yet');
        assert.equal(core.readyToFetch(NaN, t, 3000, true), false, 'no submission timestamp');
    });

    await check('a code is usable only when success, six digits, AND the echo matches the window sent', () => {
        const ok = { success: true, code: '123456', freshWithinSeconds: 5 };
        assert.equal(core.isUsableCodeResponse(ok, 5), true);
        // Control: the very same response with the RIGHT window is usable — so the
        // refusals below are the echo rule, not a method that always says no.
        assert.equal(core.isUsableCodeResponse({ ...ok }, 5), true);

        assert.equal(core.isUsableCodeResponse({ ...ok, freshWithinSeconds: 4 }, 5), false, 'echo mismatch');
        assert.equal(core.isUsableCodeResponse({ ...ok, freshWithinSeconds: null }, 5), false, 'old server, no echo');
        assert.equal(core.isUsableCodeResponse(ok, null as unknown as number), false, 'no window was sent');
        assert.equal(core.isUsableCodeResponse({ success: true, code: '12345', freshWithinSeconds: 5 }, 5), false, 'five digits');
        assert.equal(core.isUsableCodeResponse({ success: false, code: '123456', freshWithinSeconds: 5 }, 5), false, 'not a success');
    });

    await check('a returned-but-unverifiable code is recognised distinctly from a transient miss', () => {
        assert.equal(core.isUnverifiableCode({ success: true, code: '123456', freshWithinSeconds: 4 }, 5), true);
        assert.equal(core.isUnverifiableCode({ success: true, code: '123456', freshWithinSeconds: null }, 5), true);
        // A usable code is NOT "unverifiable", and a plain miss is not either.
        assert.equal(core.isUnverifiableCode({ success: true, code: '123456', freshWithinSeconds: 5 }, 5), false);
        assert.equal(core.isUnverifiableCode({ success: false, status: 'not_found' }, 5), false);
    });

    await check('only not_found / empty are retried; auth-class outcomes are terminal', () => {
        assert.equal(core.shouldRetry('not_found'), true);
        assert.equal(core.shouldRetry('empty'), true);
        assert.equal(core.shouldRetry('forbidden'), false);
        for (const s of ['forbidden', 'unauthorized', 'not_configured', 'permission_required', 'token_expired', 'reconnect_required', 'invalid_input']) {
            assert.equal(core.isTerminal(s), true, `${s} should be terminal`);
        }
        // Control: a transient status is NOT terminal, so the loop keeps trying.
        assert.equal(core.isTerminal('not_found'), false);
        assert.equal(core.isTerminal('timeout'), false);
    });

    await check('the OTP plan fills a single field, or one digit per box, and refuses a mismatch', () => {
        assert.deepEqual(core.planOtpFill('123456', { kind: 'single', count: 1 }), ['123456']);
        assert.deepEqual(core.planOtpFill('123456', { kind: 'segments', count: 6 }), ['1', '2', '3', '4', '5', '6']);
        assert.equal(core.planOtpFill('123456', { kind: 'segments', count: 4 }), null, 'box count must match code length');
        assert.equal(core.planOtpFill('12345', { kind: 'single', count: 1 }), null, 'not six digits');
        assert.equal(core.planOtpFill('123456', null), null);
    });

    // ---- shipped-source invariants ------------------------------------------

    await check('the feature is OFF unless the local setting is explicitly true', () => {
        assert.ok(assistSrc.includes("'signInAssistEnabled'"), 'the setting key is read');
        // `enabled` starts false and only applyEnabled(true) flips it.
        assert.ok(/let enabled = false/.test(assistSrc), 'enabled defaults to false');
        assert.ok(assistSrc.includes('if (!enabled'), 'the cycle is gated on enabled');
        // The options toggle writes the same key the content script reads.
        const optionsSrc = readFileSync(resolve(root, 'extension/options.js'), 'utf8');
        assert.ok(optionsSrc.includes("'signInAssistEnabled'"), 'options.js persists the same key');
    });

    await check('it never presses Sign In / Verify and never submits a form', () => {
        // No programmatic form submission, and no synthetic click on a control.
        assert.ok(!/\.submit\s*\(/.test(assistSrc), 'calls form.submit()');
        assert.ok(!/\.click\s*\(/.test(assistSrc), 'synthesises a click');
        // Control: it DOES fill inputs — proving the absence above is real work
        // deliberately stopping short of submitting, not an empty module.
        assert.ok(assistSrc.includes('setReactInputValue'), 'it fills the field');
        assert.ok(assistSrc.includes('function fillOtp'), 'it has an OTP fill path');
    });

    await check('it only reacts to trusted gestures, and stops on a human challenge', () => {
        assert.ok(assistSrc.includes('function handleSubmit'), 'listens for submit');
        // Every top-level gesture handler bails unless the event is trusted.
        for (const handler of ['handleSubmit', 'handleClick', 'handleKeydown']) {
            const body = assistSrc.slice(assistSrc.indexOf(`function ${handler}`), assistSrc.indexOf(`function ${handler}`) + 240);
            assert.ok(/e\.isTrusted/.test(body), `${handler} does not check e.isTrusted`);
        }
        assert.ok(assistSrc.includes('detectChallenge'), 'has challenge detection');
        assert.ok(assistSrc.includes('assist_challenge'), 'stops with a challenge message');
    });

    await check('it asks for the code through the shared paired channel, with the freshness window', () => {
        assert.ok(assistSrc.includes("type: 'fetchCode'"), 'uses the fetchCode message');
        assert.ok(assistSrc.includes('freshWithinSeconds: windowSeconds'), 'sends the measured window');
        // No direct fetch() to the backend from the content script — the token
        // stays in the worker, as everywhere else in this extension.
        assert.ok(!/\bfetch\s*\(/.test(assistSrc), 'the content script must not call fetch() directly');
    });

    await check('the verification code is never logged', () => {
        // No console.* calls at all in this module (the code would be the only
        // interesting thing to log, and it must never reach a log).
        assert.ok(!/console\./.test(assistSrc), 'the module writes to console');
    });

    await check('the background threads fresh_within_seconds and echoes the applied window', () => {
        assert.ok(backgroundSrc.includes('fresh_within_seconds: freshWithinSeconds'), 'adds the param to the body');
        assert.ok(backgroundSrc.includes('freshWithinSeconds !== null'), 'omits it when none, so the code button is unchanged');
        assert.ok(/freshWithinSeconds:\s*Number\.isInteger\(json\.fresh_within_seconds\)/.test(backgroundSrc), 'echoes the server-applied window');
        assert.ok(backgroundSrc.includes('function normalizeFreshWithin'), 'validates the window before sending');
    });

    await check('the pending attempt is kept in the worker per tab, survives navigation, and holds no secret', () => {
        // The content script keeps no durable attempt state of its own; it asks
        // the worker, so a full-page navigation to the OTP step does not lose it.
        for (const msg of ['assistMarkSubmission', 'assistGetAttempt', 'assistClearAttempt', 'assistNoteEmail']) {
            assert.ok(assistSrc.includes(`type: '${msg}'`), `assist does not use ${msg}`);
            assert.ok(backgroundSrc.includes(`${msg}: handle`), `background does not register ${msg}`);
        }
        // Tab- and origin-bound, in session storage, with a TTL.
        assert.ok(backgroundSrc.includes('chrome.storage.session'), 'attempt is not in session storage');
        assert.ok(backgroundSrc.includes('assistKey(tabId)') && backgroundSrc.includes('sender.tab'), 'not keyed by the asking tab');
        assert.ok(backgroundSrc.includes('starlinkOrigin('), 'origin is not checked');
        assert.ok(/ASSIST_ATTEMPT_TTL_MS\s*=\s*\d/.test(backgroundSrc), 'no TTL on the pending attempt');
        // The record carries only origin, email, submittedAt, expiresAt — never
        // a password or an OTP value.
        assert.ok(!/password/i.test(backgroundSrc.slice(backgroundSrc.indexOf('ASSIST_ATTEMPT_PREFIX'), backgroundSrc.indexOf('handleFetchCode'))), 'the attempt path mentions a password');
    });

    await check('the content script resumes on load and clears the attempt when it ends', () => {
        assert.ok(assistSrc.includes('function resumeIfPending'), 'no resume-after-navigation path');
        assert.ok(/beginArming\(attempt\.submittedAt/.test(assistSrc), 'resume does not arm from the ORIGINAL submission time');
        assert.ok(assistSrc.includes('function endAttempt') && assistSrc.includes('clearAttempt('), 'the attempt is not cleared on terminal states');
        // Two-step flow: the email is noted at stage 1 and not required at the
        // Sign In press (stage 2 hides the field).
        assert.ok(assistSrc.includes('function noteEmailIfVisible'), 'stage-1 email is not noted');
        const click = assistSrc.slice(assistSrc.indexOf('function handleClick'), assistSrc.indexOf('function handleKeydown'));
        assert.ok(!/if \(!email\) return/.test(click), 'the Sign In press still requires a visible email field');
    });

    await check('the manifest ships the assist in the auth content-script block', () => {
        const block = manifest.content_scripts.find((b: { js: string[] }) => b.js.includes('content.js'));
        assert.ok(block, 'the auth block exists');
        assert.ok(block.js.includes('ops/sign-in-assist.js'), 'the assist script is listed');
        assert.ok(block.js.includes('strings.js'), 'strings.js is present for EXT_STRINGS');
        // The assist shipped in 0.12.0; later features bump the manifest
        // further, so assert "at or after its release", not an exact pin that
        // every unrelated bump (0.13.0's inventory report, …) would re-break.
        const [maj, min] = manifest.version.split('.').map(Number);
        assert.ok(maj > 0 || min >= 12, `expected the assist's version (>=0.12.0), got ${manifest.version}`);
    });

    await check('the Arabic strings the assist reads all exist', () => {
        for (const key of ['assist_waiting', 'assist_fetching', 'assist_filled', 'assist_not_arrived', 'assist_unverifiable', 'assist_challenge', 'opt_assist_title', 'opt_assist_enabled_label']) {
            assert.ok(strings.includes(`${key}:`), `missing string ${key}`);
        }
    });
}

main().then(() => {
    if (failures.length > 0) {
        console.error(failures.join('\n'));
        process.exit(1);
    }
    console.log('signInAssistContract: ok');
});
