/*
 * The billing decision, exercised for real.
 *
 * Every other extension assertion in this repository is static — it reads the
 * shipped source and checks that a guard is present and in the right order.
 * That is worth having, and it is not enough for THIS decision: the rule is a
 * truth table, and a truth table is exactly the thing you get subtly wrong
 * while every structural assertion stays green.
 *
 * So the decision was extracted into a pure module with no `chrome` and no DOM,
 * and this runs it under Node against the file that actually ships. Called by
 * `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to billing-decision.js>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';

/*
 * Loaded as a real module, not eval'd.
 *
 * `billing-decision.js` is an IIFE that publishes exactly one global, the way
 * `strings.js` does — so importing it for its side effect is the same thing
 * Chrome does when it loads the content script, and a change that breaks that
 * contract breaks this harness too.
 */
await import(pathToFileURL(process.argv[2]).href);

const D = globalThis.OPS_BILLING_DECISION;
assert.ok(D, 'billing-decision.js did not publish OPS_BILLING_DECISION');

const decide = D.decideBilling;
const failures = [];

function check(name, actual, expected) {
  try {
    assert.deepEqual(
      { action: actual.action, reason: actual.reason },
      expected,
    );
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push(name);
    console.log(`  FAIL ${name}: got ${JSON.stringify({ action: actual.action, reason: actual.reason })}, want ${JSON.stringify(expected)}`);
  }
}

// 1. Same mailbox on both sides, LEVANT is the authority: idempotent success.
check(
  'DB and Starlink agree on the mailbox',
  decide({
    bgContactEmails: ['bg-18-02@shamstar.site'],
    outcome: 'already_assigned',
    assignedEmail: 'bg-18-02@shamstar.site',
  }),
  { action: D.ACTION_IDEMPOTENT, reason: null },
);

// Case-insensitively, and with the assigned mailbox anywhere in the list.
check(
  'the comparison is case and order insensitive',
  decide({
    bgContactEmails: ['bg-4@shamstar.site', 'BG-18-02@ShamStar.Site'],
    outcome: 'already_assigned',
    assignedEmail: 'bg-18-02@shamstar.site',
  }),
  { action: D.ACTION_IDEMPOTENT, reason: null },
);

// 2. LEVANT assigned one mailbox, Starlink holds another. Not idempotent.
check(
  'DB assigned but Starlink holds a different bg mailbox',
  decide({
    bgContactEmails: ['bg-18-01@shamstar.site'],
    outcome: 'already_assigned',
    assignedEmail: 'bg-18-02@shamstar.site',
  }),
  { action: D.ACTION_MISMATCH, reason: D.REASON_DIFFERENT_MAILBOX },
);

// 3. Starlink has a mailbox, LEVANT has none: the account was allocated
//    outside the system. Never a second contact, never a client-asserted key.
check(
  'Starlink has a bg mailbox and the server returned reserved',
  decide({
    // The 7th's family on both sides: before the billing-day rule this used
    // bg-18-02, which is now (rightly) another day's contact — see below.
    bgContactEmails: ['bg-7-01@shamstar.site'],
    outcome: 'reserved',
    assignedEmail: 'bg-7@shamstar.site',
  }),
  { action: D.ACTION_MISMATCH, reason: D.REASON_LEVENT_MISSING },
);

// The coincidence case, and it is still a mismatch: the server chose that name
// without knowing a contact existed, so agreement here is luck, not a record.
check(
  'reserved happens to match the existing contact',
  decide({
    bgContactEmails: ['bg-7@shamstar.site'],
    outcome: 'reserved',
    assignedEmail: 'bg-7@shamstar.site',
  }),
  { action: D.ACTION_MISMATCH, reason: D.REASON_LEVENT_MISSING },
);

// 4. A stored value the grammar cannot read: nothing may guess what it meant.
check(
  'the stored assignment is unreadable',
  decide({
    bgContactEmails: ['bg-18-02@shamstar.site'],
    outcome: 'already_assigned',
    assignedEmail: null,
  }),
  { action: D.ACTION_MISMATCH, reason: D.REASON_UNREADABLE },
);

// 5. The ordinary path: nothing on Starlink, create what the server named.
check(
  'no bg contact at all',
  decide({
    bgContactEmails: [],
    outcome: 'reserved',
    assignedEmail: 'bg-28-04@shamstar.site',
  }),
  { action: D.ACTION_CREATE, reason: null },
);

check(
  'no bg contact although the DB already holds an assignment',
  decide({
    bgContactEmails: [],
    outcome: 'already_assigned',
    assignedEmail: 'bg-18-02@shamstar.site',
  }),
  { action: D.ACTION_CREATE, reason: null },
);

// A non-billing contact is not a billing contact.
check(
  'unrelated contacts are ignored',
  decide({
    bgContactEmails: ['ahmad@example.test', 'billing@example.test'],
    outcome: 'reserved',
    assignedEmail: 'bg-2@shamstar.site',
  }),
  { action: D.ACTION_CREATE, reason: null },
);

// ---- The billing day (owner, 2026-11-16) ------------------------------------
// The server names a mailbox of the line's own day family; a Starlink contact
// in no such family is another day's — whatever LEVANT held.

check(
  'Starlink holds another day\'s mailbox; the server reserved the right day\'s',
  decide({ bgContactEmails: ['bg-10@shamstar.site'], outcome: 'reserved', assignedEmail: 'bg-15-02@shamstar.site' }),
  { action: D.ACTION_MISMATCH, reason: D.REASON_WRONG_DAY },
);

check(
  'LEVANT already holds the right day; Starlink another day\'s',
  decide({ bgContactEmails: ['bg-10-03@shamstar.site'], outcome: 'already_assigned', assignedEmail: 'bg-15@shamstar.site' }),
  { action: D.ACTION_MISMATCH, reason: D.REASON_WRONG_DAY },
);

// Control: the same family is a NAME difference, as before the rule.
check(
  'same day, another mailbox of its family',
  decide({ bgContactEmails: ['bg-15-01@shamstar.site'], outcome: 'already_assigned', assignedEmail: 'bg-15-02@shamstar.site' }),
  { action: D.ACTION_MISMATCH, reason: D.REASON_DIFFERENT_MAILBOX },
);

// Day 30 is the 28th's: the server named bg-28-03, Starlink's bg-28 is that day.
check(
  'days 29–31 ride the 28th family the server chose',
  decide({ bgContactEmails: ['bg-28@shamstar.site'], outcome: 'already_assigned', assignedEmail: 'bg-28-03@shamstar.site' }),
  { action: D.ACTION_MISMATCH, reason: D.REASON_DIFFERENT_MAILBOX },
);

// bg-2 is not bg-20's family, nor bg-20 bg-2's.
check(
  'day 2 and day 20 are different families',
  decide({ bgContactEmails: ['bg-20@shamstar.site'], outcome: 'reserved', assignedEmail: 'bg-2-01@shamstar.site' }),
  { action: D.ACTION_MISMATCH, reason: D.REASON_WRONG_DAY },
);

// One contact on the right day is enough to make it a name question.
check(
  'one right-day contact beside a stale one',
  decide({ bgContactEmails: ['bg-10@shamstar.site', 'bg-15@shamstar.site'], outcome: 'already_assigned', assignedEmail: 'bg-15@shamstar.site' }),
  { action: D.ACTION_IDEMPOTENT, reason: null },
);

if (failures.length > 0) {
  console.error(`\n${failures.length} billing-decision case(s) failed`);
  process.exit(1);
}
console.log(`\nall ${15 - failures.length} billing-decision cases passed`);
