/*
 * Billing + Technical on the billing contact (owner, 2026-11-16), executed.
 *
 * Runs the shipped `extension/ops/billing-contact-access.js` under Node, on
 * contacts shaped as captured on M1864 (2026-11-17): `subjectId`, `roles`,
 * `customRoles`. The cases are the brief's: new and existing contacts, roles
 * already complete, other roles kept, custom roles never overwritten, a
 * contact that is missing or doubled, a read that cannot be trusted, a
 * refusal, a lost answer, and a repeat after success.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

await import(pathToFileURL(path.join(process.argv[2], 'ops', 'billing-contact-access.js')).href);
const A = globalThis.OPS_BILLING_CONTACT_ACCESS;
assert.ok(A, 'billing-contact-access.js did not publish OPS_BILLING_CONTACT_ACCESS');

let passed = 0;
const failures = [];
const check = (name, fn) => {
  try {
    fn();
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push(name);
    console.log(`  FAIL ${name}: ${e.message}`);
  }
};

const EMAIL = 'bg-15-02@shamstar.site';
// As read on M1864 after the proven write, but before it: Billing only.
const contact = (over = {}) => ({ subjectId: 'c1a2b3', email: EMAIL, roles: [1004], customRoles: [], ...over });
const other = (over = {}) => ({ subjectId: 'c9', email: 'ahmadsyria15@shamstar.site', roles: [1001], customRoles: [{ id: 'r-7' }], ...over });

check('the shipped shape is the captured one', () => {
  assert.deepEqual({ ...A.CONTACT_SHAPE }, { id: 'subjectId', customRoles: 'customRoles' });
});

check('a new contact (Billing only) gets Technical: the proven payload', () => {
  const p = A.plan([other(), contact()], EMAIL);
  assert.equal(p.state, 'update');
  assert.equal(p.contactId, 'c1a2b3');
  assert.deepEqual(p.payload, { roles: [1004, 1002], customRoleIds: [] });
});

check('control: complete roles plan nothing', () => {
  assert.equal(A.plan([contact({ roles: [1004, 1002] })], EMAIL).state, 'complete');
  // Complete needs only email and roles: a contact with custom roles is fine as it is.
  assert.equal(A.plan([contact({ roles: [1002, 1004], customRoles: [{ x: 1 }] })], EMAIL).state, 'complete');
});

check('an existing contact keeps every other role', () => {
  const p = A.plan([contact({ roles: [1001, 1004, 1003] })], EMAIL);
  assert.deepEqual(p.payload, { roles: [1001, 1004, 1003, 1002], customRoleIds: [] });
  assert.deepEqual(p.missing, [1002]);
});

check('Technical without Billing gets Billing back; neither gets both', () => {
  assert.deepEqual(A.plan([contact({ roles: [1002] })], EMAIL).payload.roles, [1002, 1004]);
  assert.deepEqual(A.plan([contact({ roles: [] })], EMAIL).payload.roles, [1004, 1002]);
});

check('a contact holding custom roles is never written: their shape is unverified', () => {
  for (const custom of [[{ id: 'r-1' }], ['r-1'], [7], [null]]) {
    const p = A.plan([contact({ customRoles: custom })], EMAIL);
    assert.deepEqual([p.state, p.reason, p.payload], ['unreadable', 'custom_roles_unverified', undefined], JSON.stringify(custom));
  }
});

check('custom roles that were not read are never sent as "none"', () => {
  for (const absent of [undefined, null, 'r-1', { id: 'r-1' }]) {
    const p = A.plan([contact({ customRoles: absent })], EMAIL);
    assert.deepEqual([p.state, p.reason], ['unreadable', 'custom_roles_unreadable'], JSON.stringify(absent));
  }
  // The WRITE field's name is not the read's: a list that only carries
  // `customRoleIds` was not read as custom roles.
  const p = A.plan([contact({ customRoles: undefined, customRoleIds: [] })], EMAIL);
  assert.equal(p.reason, 'custom_roles_unreadable');
});

check('the id is subjectId, and only subjectId', () => {
  const p = A.plan([contact({ subjectId: undefined, id: 'c1a2b3' })], EMAIL);
  assert.deepEqual([p.state, p.reason], ['unreadable', 'contact_id_unreadable']);
  for (const id of ['', '../x', 'a/b', 'a b', 0, -3, { v: 1 }, null]) {
    const q = A.plan([contact({ subjectId: id })], EMAIL);
    assert.deepEqual([q.state, q.reason], ['unreadable', 'contact_id_unreadable'], JSON.stringify(id));
  }
  assert.equal(A.plan([contact({ subjectId: 42 })], EMAIL).contactId, '42');
  assert.equal(A.plan([contact({ subjectId: '7f1c-9a_2' })], EMAIL).contactId, '7f1c-9a_2');
});

check('the address is matched case-insensitively and exactly', () => {
  assert.equal(A.plan([contact({ email: 'BG-15-02@ShamStar.site' })], EMAIL).state, 'update');
  assert.equal(A.plan([contact({ email: 'bg-15-020@shamstar.site' })], EMAIL).reason, 'contact_missing');
});

check('two contacts with the address: refused, never chosen', () => {
  const p = A.plan([contact(), contact({ subjectId: 'c2' })], EMAIL);
  assert.deepEqual([p.state, p.reason], ['unreadable', 'contact_ambiguous']);
});

check('no contact, or no list: nothing to write', () => {
  assert.equal(A.plan([other()], EMAIL).reason, 'contact_missing');
  assert.equal(A.plan(null, EMAIL).reason, 'contacts_unreadable');
});

check('unreadable roles are refused', () => {
  assert.equal(A.plan([contact({ roles: '1004' })], EMAIL).reason, 'roles_unreadable');
  assert.equal(A.plan([contact({ roles: [1004, 'x'] })], EMAIL).reason, 'roles_unreadable');
});

check('the answer: only 200 + isValid is accepted; a 4xx is refused; the rest unknown', () => {
  assert.equal(A.answer(200, { isValid: true }), 'accepted');
  assert.equal(A.answer(200, { isValid: false }), 'unknown');
  assert.equal(A.answer(200, null), 'unknown');
  assert.equal(A.answer(403, { errors: [] }), 'refused');
  assert.equal(A.answer(500, null), 'unknown');
  assert.equal(A.answer(0, null), 'unknown');
});

const planned = A.plan([contact({ roles: [1001, 1004] })], EMAIL);

check('the read back proves it: every role plus Technical, still no custom role', () => {
  const v = A.verify([contact({ roles: [1002, 1001, 1004] })], EMAIL, planned);
  assert.deepEqual(v, { ok: true, reason: null });
  assert.equal(A.settle('accepted', v), 'added');
});

check('accepted but not read back is unknown, never added', () => {
  const v = A.verify([contact({ roles: [1001, 1004] })], EMAIL, planned);
  assert.deepEqual(v, { ok: false, reason: 'roles_not_applied' });
  assert.equal(A.settle('accepted', v), 'unknown');
});

check('roles a read shows after a lost answer or a refusal are present, not added', () => {
  const v = A.verify([contact({ roles: [1001, 1004, 1002] })], EMAIL, planned);
  assert.equal(A.settle('unknown', v), 'present');
  assert.equal(A.settle('refused', v), 'present');
});

check('a refusal the read agrees with is refused', () => {
  const v = A.verify([contact({ roles: [1001, 1004] })], EMAIL, planned);
  assert.equal(A.settle('refused', v), 'refused');
});

check('a custom role appearing, or the field going missing, is not "added"', () => {
  const appeared = A.verify([contact({ roles: [1001, 1004, 1002], customRoles: [{ id: 'r-1' }] })], EMAIL, planned);
  assert.deepEqual(appeared, { ok: false, reason: 'custom_roles_changed' });
  const missing = A.verify([contact({ roles: [1001, 1004, 1002], customRoles: undefined })], EMAIL, planned);
  assert.deepEqual(missing, { ok: false, reason: 'custom_roles_unreadable' });
  assert.equal(A.settle('accepted', appeared), 'unknown');
});

check('a dropped other role is not "added"', () => {
  assert.equal(A.verify([contact({ roles: [1004, 1002] })], EMAIL, planned).reason, 'roles_not_applied');
});

check('a read back that fails or doubles the contact is unknown', () => {
  assert.equal(A.settle('accepted', A.verify(null, EMAIL, planned)), 'unknown');
  assert.equal(A.settle('accepted', A.verify([contact(), contact()], EMAIL, planned)), 'unknown');
});

check('repeat after success: the next run plans nothing', () => {
  assert.equal(A.plan([contact({ roles: [1001, 1004, 1002] })], EMAIL).state, 'complete');
});

check('role names for the operations log, never an address', () => {
  assert.equal(A.roleNames([1004, 1002, 1001, 1777]), 'Billing, Technical, Admin, 1777');
  assert.equal(A.roleNames(null), '');
});

// ---- The same contact, not the same address (independent review, 2026-11-17) ----

check('a same-address contact with another subjectId is not the contact written to', () => {
  // Deleted and created again between the reads: same email, same roles, a
  // new subjectId. Before the fix verify() accepted it as a success.
  const v = A.verify([contact({ subjectId: 'c-new', roles: [1001, 1004, 1002] })], EMAIL, planned);
  assert.deepEqual(v, { ok: false, reason: 'contact_changed' });
  assert.equal(A.settle('accepted', v), 'unknown');
  assert.equal(A.settle('unknown', v), 'unknown');
  // Control: the same subjectId with the roles is the proof it always was.
  assert.equal(A.settle('accepted', A.verify([contact({ roles: [1001, 1004, 1002] })], EMAIL, planned)), 'added');
});

// ---- Every page, or a refusal (independent review, 2026-11-17) ----

const pages = (list) => {
  const asked = [];
  const read = async (page, limit) => {
    asked.push([page, limit]);
    const value = typeof list === 'function' ? list(page) : list[page];
    if (value instanceof Error) throw value;
    return value;
  };
  return { read, asked };
};
const run = async (name, list, expected, extra = () => {}) => {
  try {
    const r = pages(list);
    const out = await A.readAllContacts(r.read);
    assert.deepEqual(out.ok ? { ok: true, n: out.contacts.length } : out, expected);
    extra(out, r.asked);
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push(name);
    console.log(`  FAIL ${name}: ${e.message}`);
  }
};

await run('isLastPage ends the list after one read', [{ results: [contact()], isLastPage: true }], { ok: true, n: 1 },
  (_, asked) => assert.deepEqual(asked, [[0, 100]]));
await run('no signal: the next page is read, and an empty page ends it', [{ results: [contact()] }, { results: [] }], { ok: true, n: 1 },
  (_, asked) => assert.deepEqual(asked, [[0, 100], [1, 100]]));
await run('a total that matches ends it', [{ results: [contact(), other()], totalCount: 2 }], { ok: true, n: 2 });
await run('the page parameter ignored (the same page again): unreliable', () => ({ results: [contact()] }),
  { ok: false, reason: 'contacts_pagination_unreliable' });
await run('the same contact twice in one page: unreliable', [{ results: [contact(), contact()] }],
  { ok: false, reason: 'contacts_pagination_unreliable' });
await run('fewer than the total, then an empty page: incomplete', [{ results: [contact()], totalCount: 3 }, { results: [] }],
  { ok: false, reason: 'contacts_incomplete' });
await run('a total that changes between pages: unreliable', [{ results: [contact()], totalCount: 2 }, { results: [other()], totalCount: 3 }],
  { ok: false, reason: 'contacts_pagination_unreliable' });
await run('a total stated once, met on a later page', [{ results: [contact()], totalCount: 2 }, { results: [other()] }], { ok: true, n: 2 });
await run('isLastPage with fewer than the total: incomplete', [{ results: [contact()], totalCount: 2, isLastPage: true }],
  { ok: false, reason: 'contacts_incomplete' });
await run('more than the total: unreliable', [{ results: [contact(), other()], totalCount: 1 }],
  { ok: false, reason: 'contacts_pagination_unreliable' });
await run('no end within the page cap: incomplete', (page) => ({ results: [contact({ subjectId: 'p' + page, email: 'x' + page + '@shamstar.site' })] }),
  { ok: false, reason: 'contacts_incomplete' });
await run('a failed page read: unreadable', [{ results: [contact()] }, new Error('HTTP 500')], { ok: false, reason: 'contacts_unreadable' });
await run('a page without results: unreadable', [{ results: [contact()] }, { items: [] }], { ok: false, reason: 'contacts_unreadable' });
await run('a second contact with the address on page 2 makes the address ambiguous',
  [{ results: [contact()] }, { results: [contact({ subjectId: 'c-other' })] }, { results: [] }], { ok: true, n: 2 },
  (out) => assert.deepEqual(A.plan(out.contacts, EMAIL).reason, 'contact_ambiguous'));

if (failures.length > 0) {
  console.error(`\n${failures.length} billing-contact-access case(s) failed`);
  process.exit(1);
}
console.log(`\nall ${passed} billing-contact-access cases passed`);
