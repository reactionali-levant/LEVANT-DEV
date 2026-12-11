/*
 * The account-context parser, against the payload production actually returns.
 *
 * This exists because a regex over the source would have passed while the
 * extension was broken. The defect it pins was a shape assumption — the parser
 * treated `content` as possibly a list of results, and the real authenticated
 * response is a single object carrying both the account number and the billing
 * day — and no structural assertion can see that.
 *
 * Run by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to account-context.js>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';

await import(pathToFileURL(process.argv[2]).href);

const C = globalThis.OPS_ACCOUNT_CONTEXT;
assert.ok(C, 'account-context.js did not publish OPS_ACCOUNT_CONTEXT');

const failures = [];

function check(name, actual, expected) {
  try {
    assert.deepEqual(actual, expected);
    console.log(`  ok   ${name}`);
  } catch {
    failures.push(name);
    console.log(`  FAIL ${name}: got ${JSON.stringify(actual)}, want ${JSON.stringify(expected)}`);
  }
}

/*
 * The exact response captured from production, trimmed to the fields the
 * parser reads. `content` is an OBJECT, not an array.
 */
const PRODUCTION = {
  content: {
    accountNumber: 'ACC-8424247-23264-13',
    billingDayOfMonth: 3,
  },
  errors: [],
  warnings: [],
  information: [],
  isValid: true,
};

check(
  'the production payload yields the account number and the billing day',
  C.accountContext(PRODUCTION),
  { ok: true, accountNumber: 'ACC-8424247-23264-13', billingDay: 3 },
);

// The one documented tolerance: some collection endpoints wrap the same
// document in `content.results[]`, and the previous code already read it.
check(
  'the results-wrapped shape is supported explicitly',
  C.accountContext({
    content: { results: [{ accountNumber: 'ACC-1-2-3', billingDayOfMonth: 28 }] },
  }),
  { ok: true, accountNumber: 'ACC-1-2-3', billingDay: 28 },
);

// LEVANT's own operational number resolves too — the server matches either.
check(
  'a plain operational account number is accepted',
  C.accountContext({ content: { accountNumber: '1036', billingDayOfMonth: 15 } }),
  { ok: true, accountNumber: '1036', billingDay: 15 },
);

check(
  'the day is read as a number when the provider sends a string',
  C.accountContext({ content: { accountNumber: 'ACC-1-2-3', billingDayOfMonth: '3' } }),
  { ok: true, accountNumber: 'ACC-1-2-3', billingDay: 3 },
);

// ---- explicit refusals, each with its own reason ---------------------------

check(
  'a missing account number is named',
  C.accountContext({ content: { billingDayOfMonth: 3 } }),
  { ok: false, reason: C.REASON_NUMBER_MISSING },
);

check(
  'a blank account number is named',
  C.accountContext({ content: { accountNumber: '   ', billingDayOfMonth: 3 } }),
  { ok: false, reason: C.REASON_NUMBER_MISSING },
);

check(
  'a malformed account number is refused rather than passed on',
  C.accountContext({ content: { accountNumber: 'ACC 8424247 23264', billingDayOfMonth: 3 } }),
  { ok: false, reason: C.REASON_NUMBER_MISSING },
);

check(
  'a missing billing day is named',
  C.accountContext({ content: { accountNumber: 'ACC-1-2-3' } }),
  { ok: false, reason: C.REASON_DAY_MISSING },
);

check(
  'a null billing day is named',
  C.accountContext({ content: { accountNumber: 'ACC-1-2-3', billingDayOfMonth: null } }),
  { ok: false, reason: C.REASON_DAY_MISSING },
);

check(
  'a day outside the calendar is refused',
  C.accountContext({ content: { accountNumber: 'ACC-1-2-3', billingDayOfMonth: 32 } }),
  { ok: false, reason: C.REASON_DAY_MISSING },
);

check(
  'a fractional day is refused',
  C.accountContext({ content: { accountNumber: 'ACC-1-2-3', billingDayOfMonth: 2.5 } }),
  { ok: false, reason: C.REASON_DAY_MISSING },
);

check(
  'an unreadable envelope is named',
  C.accountContext({ errors: ['boom'] }),
  { ok: false, reason: C.REASON_UNREADABLE },
);

check(
  'a null payload is named',
  C.accountContext(null),
  { ok: false, reason: C.REASON_UNREADABLE },
);

// ---- the account the operator is ON, not the first one the login has -------

/*
 * The production defect this section pins.
 *
 * `fetchAccountContext` asked Starlink for `/accounts?limit=1` and read
 * `results[0]` — the FIRST account under the signed-in login, which on a
 * multi-account login is not the account whose page is open. Both values came
 * from that row, so the billing mailbox was reserved against the wrong account
 * and on the wrong billing day. When that first row was an account LEVANT does
 * not hold, every attempt from that login answered `account_not_matched` --
 * "لا يوجد حساب مطابق ضمن نطاقك" -- for an admin and an employee alike, because
 * nothing about it was a scope decision.
 *
 * The account under the cursor is named by the URL. It is the one source that
 * says which account the operator is looking at, and it is now required: with
 * more than one candidate and no way to tell which, the answer is a refusal.
 */
check(
  'the URL names the account the page is showing',
  C.accountNumberFromUrl('https://www.starlink.com/account/home?accountNumber=ACC-8424247-23264-13'),
  'ACC-8424247-23264-13',
);

check(
  // A realistic identifier, not the short `ACC-1-2-3` the cases above use:
  // reading one out of a URL goes through the provider's own grammar, the same
  // one `ops.js` matches with, and that grammar wants real octets. The short
  // form is fine everywhere else here because those paths only check the
  // permissive identifier shape.
  'the account number is found in a path segment too',
  C.accountNumberFromUrl('https://www.starlink.com/account/ACC-1234567-12345-12/billing'),
  'ACC-1234567-12345-12',
);

check(
  'a URL naming no account yields null rather than a guess',
  C.accountNumberFromUrl('https://www.starlink.com/account/home'),
  null,
);

check(
  'the row for the open account is chosen, not the first row',
  C.accountContext(
    {
      content: {
        results: [
          { accountNumber: 'ACC-OTHER-1-1', billingDayOfMonth: 3 },
          { accountNumber: 'ACC-8424247-23264-13', billingDayOfMonth: 28 },
        ],
      },
    },
    'ACC-8424247-23264-13',
  ),
  { ok: true, accountNumber: 'ACC-8424247-23264-13', billingDay: 28 },
);

check(
  'a document for a different account is refused, never used',
  C.accountContext(
    { content: { accountNumber: 'ACC-OTHER-1-1', billingDayOfMonth: 3 } },
    'ACC-8424247-23264-13',
  ),
  { ok: false, reason: C.REASON_MISMATCH },
);

check(
  'the open account absent from the list is a refusal, not row zero',
  C.accountContext(
    { content: { results: [{ accountNumber: 'ACC-OTHER-1-1', billingDayOfMonth: 3 }] } },
    'ACC-8424247-23264-13',
  ),
  { ok: false, reason: C.REASON_MISMATCH },
);

check(
  'more than one account and no URL to choose between them is refused',
  C.accountContext({
    content: {
      results: [
        { accountNumber: 'ACC-1-1-1', billingDayOfMonth: 3 },
        { accountNumber: 'ACC-2-2-2', billingDayOfMonth: 28 },
      ],
    },
  }),
  { ok: false, reason: C.REASON_AMBIGUOUS },
);

check(
  'a single-account login still works with no URL hint',
  C.accountContext({ content: { results: [{ accountNumber: 'ACC-1-2-3', billingDayOfMonth: 28 }] } }),
  { ok: true, accountNumber: 'ACC-1-2-3', billingDay: 28 },
);

check(
  'the matched row is used whatever the billing day is -- 28 is not special',
  C.accountContext(
    {
      content: {
        results: [
          { accountNumber: 'ACC-OTHER-1-1', billingDayOfMonth: 3 },
          { accountNumber: 'ACC-1-2-3', billingDayOfMonth: 31 },
        ],
      },
    },
    'ACC-1-2-3',
  ),
  { ok: true, accountNumber: 'ACC-1-2-3', billingDay: 31 },
);

// ---- the provider filter is a hint, not a guarantee -------------------------

/*
 * Nothing in this repository proves Starlink honours `?accountNumber=`. The two
 * pre-existing callers send it and then read `results[0]` regardless, so they
 * would behave identically either way and demonstrate nothing.
 *
 * These six cases are the matrix that makes the answer not depend on it.
 */

check(
  'filter honoured: one object, and it is the pinned account',
  C.accountContext(
    { content: { accountNumber: 'ACC-8424247-23264-13', billingDayOfMonth: 28 } },
    'ACC-8424247-23264-13',
  ),
  { ok: true, accountNumber: 'ACC-8424247-23264-13', billingDay: 28 },
);

check(
  'filter honoured: one row in results[], and it is the pinned account',
  C.accountContext(
    { content: { results: [{ accountNumber: 'ACC-8424247-23264-13', billingDayOfMonth: 28 }] } },
    'ACC-8424247-23264-13',
  ),
  { ok: true, accountNumber: 'ACC-8424247-23264-13', billingDay: 28 },
);

check(
  'filter IGNORED: the pinned row is found among many',
  C.accountContext(
    {
      content: {
        results: [
          { accountNumber: 'ACC-1111111-11111-11', billingDayOfMonth: 3 },
          { accountNumber: 'ACC-2222222-22222-22', billingDayOfMonth: 9 },
          { accountNumber: 'ACC-8424247-23264-13', billingDayOfMonth: 28 },
          { accountNumber: 'ACC-3333333-33333-33', billingDayOfMonth: 17 },
        ],
      },
    },
    'ACC-8424247-23264-13',
  ),
  { ok: true, accountNumber: 'ACC-8424247-23264-13', billingDay: 28 },
);

check(
  'filter IGNORED: the pinned row is absent, so nothing is used',
  C.accountContext(
    {
      content: {
        results: [
          { accountNumber: 'ACC-1111111-11111-11', billingDayOfMonth: 3 },
          { accountNumber: 'ACC-2222222-22222-22', billingDayOfMonth: 9 },
        ],
      },
    },
    'ACC-8424247-23264-13',
  ),
  { ok: false, reason: C.REASON_MISMATCH },
);

check(
  'a single row for the WRONG account is refused, never adopted',
  C.accountContext(
    { content: { results: [{ accountNumber: 'ACC-9999999-99999-99', billingDayOfMonth: 28 }] } },
    'ACC-8424247-23264-13',
  ),
  { ok: false, reason: C.REASON_MISMATCH },
);

check(
  'several rows and no pinned URL is refused rather than guessed',
  C.accountContext({
    content: {
      results: [
        { accountNumber: 'ACC-1111111-11111-11', billingDayOfMonth: 3 },
        { accountNumber: 'ACC-2222222-22222-22', billingDayOfMonth: 28 },
      ],
    },
  }),
  { ok: false, reason: C.REASON_AMBIGUOUS },
);

// Case matters no more than it does to the provider: the pin is compared
// case-insensitively, and it is still an exact whole-value match.
check(
  'the pinned match is exact but not case-sensitive',
  C.accountContext(
    { content: { results: [{ accountNumber: 'acc-8424247-23264-13', billingDayOfMonth: 28 }] } },
    'ACC-8424247-23264-13',
  ),
  { ok: true, accountNumber: 'acc-8424247-23264-13', billingDay: 28 },
);

check(
  'a longer number that merely CONTAINS the pin is not a match',
  C.accountContext(
    { content: { results: [{ accountNumber: 'ACC-8424247-23264-130', billingDayOfMonth: 28 }] } },
    'ACC-8424247-23264-13',
  ),
  { ok: false, reason: C.REASON_MISMATCH },
);

/*
 * ---------------------------------------------------------------------------
 * The account number ALONE, for the surfaces that do not need the billing day.
 * ---------------------------------------------------------------------------
 *
 * `sendReport` names an account to LEVANT, and LEVANT authorizes it: an
 * account the caller cannot reach is answered `account_not_matched` — the
 * exact sentence operators kept reporting. That path was reading `?limit=1`
 * and taking `results[0]`, or failing that scraping the whole payload with a
 * regex, so on a login holding several accounts it named the FIRST one rather
 * than the one on screen. Billing was pinned by the earlier fix; this path was
 * not, and it runs at the END of Execute All, after billing has already
 * succeeded — which is why the operation looked half-done.
 *
 * It deliberately does NOT borrow `accountContext`, which refuses a document
 * whose `billingDayOfMonth` is unreadable. A report has no use for the day,
 * and refusing to name the account because of a field it never reads would be
 * a new failure of its own.
 */
check(
  'the account number alone is read from the production payload',
  C.accountNumberOnly(PRODUCTION),
  { ok: true, accountNumber: 'ACC-8424247-23264-13' },
);

check(
  'a missing billing day does not stop the account number being read',
  C.accountNumberOnly({ content: { accountNumber: 'ACC-1-2-3' } }),
  { ok: true, accountNumber: 'ACC-1-2-3' },
);

check(
  'the pinned account is selected out of a collection, not row zero',
  C.accountNumberOnly(
    {
      content: {
        results: [
          { accountNumber: 'ACC-1111111-11111-11' },
          { accountNumber: 'ACC-8424247-23264-13' },
        ],
      },
    },
    'ACC-8424247-23264-13',
  ),
  { ok: true, accountNumber: 'ACC-8424247-23264-13' },
);

check(
  'a pinned account absent from the collection is refused, never row zero',
  C.accountNumberOnly(
    { content: { results: [{ accountNumber: 'ACC-1111111-11111-11' }] } },
    'ACC-8424247-23264-13',
  ),
  { ok: false, reason: C.REASON_MISMATCH },
);

check(
  'several accounts and no pin is refused rather than guessed',
  C.accountNumberOnly({
    content: {
      results: [
        { accountNumber: 'ACC-1111111-11111-11' },
        { accountNumber: 'ACC-2222222-22222-22' },
      ],
    },
  }),
  { ok: false, reason: C.REASON_AMBIGUOUS },
);

check(
  'a longer number that merely contains the pin is not a match here either',
  C.accountNumberOnly(
    { content: { results: [{ accountNumber: 'ACC-8424247-23264-130' }] } },
    'ACC-8424247-23264-13',
  ),
  { ok: false, reason: C.REASON_MISMATCH },
);

check(
  'an unreadable payload names no account at all',
  C.accountNumberOnly({ nope: true }),
  { ok: false, reason: C.REASON_UNREADABLE },
);

check(
  'a row carrying no usable number is refused, not returned empty',
  C.accountNumberOnly({ content: { accountNumber: '' } }),
  { ok: false, reason: C.REASON_NUMBER_MISSING },
);

/*
 * ---------------------------------------------------------------------------
 * The reason codes are distinct VALUES, not just distinct names.
 * ---------------------------------------------------------------------------
 *
 * Every case above compares against `C.REASON_*`, which reads well and cannot
 * fail: point two of those constants at one string and both sides of the
 * assertion move together, so the suite stays green while the extension has
 * lost the ability to tell "the session answered about another account" from
 * "this login holds several and none is pinned". Those are different
 * operator instructions — open the right page, versus open a page at all —
 * and collapsing them is exactly the diagnostic defect this investigation was
 * asked to prevent.
 *
 * So the literals are asserted here, once, by hand.
 */
check('the refusal codes are the documented literals', {
  unreadable: C.REASON_UNREADABLE,
  numberMissing: C.REASON_NUMBER_MISSING,
  dayMissing: C.REASON_DAY_MISSING,
  mismatch: C.REASON_MISMATCH,
  ambiguous: C.REASON_AMBIGUOUS,
}, {
  unreadable: 'starlink_account_context_unreadable',
  numberMissing: 'starlink_account_number_missing',
  dayMissing: 'starlink_billing_day_missing',
  mismatch: 'starlink_account_mismatch',
  ambiguous: 'starlink_account_ambiguous',
});

check(
  'no two refusal reasons share a value',
  new Set([
    C.REASON_UNREADABLE,
    C.REASON_NUMBER_MISSING,
    C.REASON_DAY_MISSING,
    C.REASON_MISMATCH,
    C.REASON_AMBIGUOUS,
  ]).size,
  5,
);

/*
 * The matcher generation used to be asserted here. It moved to
 * `device-identity.js` with the rule it names: identity is the physical device
 * now, and this module answers a narrower question — which row of the
 * PROVIDER's account list the open account is, for the billing day and for
 * report context. It no longer decides which LEVANT account anything is.
 */
check('this module no longer claims to be the account matcher', C.MATCHER_GENERATION, undefined);

if (failures.length > 0) {
  console.error(`\n${failures.length} account-context case(s) failed`);
  process.exit(1);
}
console.log('\nall account-context cases passed');
