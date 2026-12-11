/*
 * The repair collector's decisions, under Node.
 *
 * The failure this tool is most likely to have is stopping the invoice walk one
 * page early — an unpaid April invoice is not on page 0 of an account with a
 * year of history — and it fails SILENTLY, surfacing later as
 * `payment_not_found` on a row that was perfectly repairable.
 *
 * argv: <path to collect.js>
 *
 * Fixtures are synthetic: the provider's shape, none of its values.
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';

await import(pathToFileURL(process.argv[2]).href);

const C = globalThis.LEVENT_REPAIR_COLLECT;
assert.ok(C, 'collect.js did not publish LEVENT_REPAIR_COLLECT');

const failures = [];
const check = (name, fn) => {
  try {
    fn();
  } catch (e) {
    failures.push(`${name}: ${e && e.message ? e.message : e}`);
  }
};

const page = (rows, last) => ({ content: { pageIndex: 0, limit: 10, isLastPage: last, results: rows } });

const payment = (publicId, status, applied, amount = 95) => ({
  publicId,
  status,
  amount,
  currencyCode: 'EUR',
  paymentDate: '2026-09-09T12:48:16.534925',
  appliedInvoiceNumbers: applied,
  customerEmail: 'someone@example.test',
  customerFullName: 'A Person',
});

const invoice = (number, due) => ({
  payableEntityReferenceId: number,
  accountNumber: 'ACC-SYNTH-1000001-20002-13',
  paymentDueDate: `${due}T02:24:21.838679+00:00`,
  payableEntityCreatedDate: `${due}T02:24:21.988951+00:00`,
  totalAmount: 95,
  isoCurrencyCode: 'EUR',
  payableEntityType: 5,
  payableEntityStatus: 2,
  customerPhone: '+000000000',
});

/* ---- pagination ---------------------------------------------------------- */

check('the first call asks for page 0', () => {
  assert.deepEqual(C.planNextPage([]), { fetch: true, pageIndex: 0 });
});

check('a non-last page is followed by the next one', () => {
  const plan = C.planNextPage([page([], false)]);
  assert.equal(plan.fetch, true);
  assert.equal(plan.pageIndex, 1, 'stopping here is how an old invoice goes missing');
});

check('the walk stops when the provider says last page', () => {
  const plan = C.planNextPage([page([], true)]);
  assert.equal(plan.fetch, false);
  assert.equal(plan.reason, 'exhausted');
});

check('a missing isLastPage flag ends the walk', () => {
  const plan = C.planNextPage([{ content: { results: [] } }]);
  assert.equal(plan.fetch, false);
  assert.equal(plan.reason, 'exhausted');
});

check('a provider that never says last page is stopped by the ceiling', () => {
  const forever = [];
  for (let i = 0; i < C.MAX_PAGES; i += 1) forever.push(page([], false));
  const plan = C.planNextPage(forever);
  assert.equal(plan.fetch, false);
  assert.equal(plan.reason, 'ceiling', 'a truncated history must be reported, not looped');
});

/* ---- only Captured, and no duplicates ------------------------------------ */

check('only Captured payments are collected', () => {
  const out = C.capturedOnly([page([
    payment('PAY-A', 'Captured', ['INV-A']),
    payment('PAY-B', 'Failed', []),
    payment('PAY-C', 'Pending', []),
  ], true)]);
  assert.deepEqual(out.map((p) => p.publicId), ['PAY-A']);
});

check('a payment repeated across pages is collected once', () => {
  const out = C.capturedOnly([
    page([payment('PAY-A', 'Captured', ['INV-A'])], false),
    page([payment('PAY-A', 'Captured', ['INV-A'])], true),
  ]);
  assert.equal(out.length, 1);
});

check('invoices are collected across pages and de-duplicated', () => {
  const out = C.allInvoices([
    page([invoice('INV-SEP', '2026-09-02')], false),
    page([invoice('INV-APR', '2026-04-01'), invoice('INV-SEP', '2026-09-02')], true),
  ]);
  assert.deepEqual(out.map((i) => i.payableEntityReferenceId), ['INV-SEP', 'INV-APR']);
});

/* ---- the snapshot is an allow-list --------------------------------------- */

check('the payment snapshot carries nothing the provider added', () => {
  const snap = C.paymentSnapshot(payment('PAY-A', 'Captured', ['INV-A']));
  assert.deepEqual(Object.keys(snap).sort(), [
    'amount', 'appliedInvoiceNumbers', 'currencyCode', 'paymentDate', 'publicId', 'status',
  ]);
  assert.equal(snap.customerEmail, undefined, 'customer PII must not reach the file');
  assert.equal(snap.customerFullName, undefined);
});

check('the invoice snapshot carries nothing the provider added', () => {
  const snap = C.invoiceSnapshot(invoice('INV-SEP', '2026-09-02'));
  assert.deepEqual(Object.keys(snap).sort(), [
    'accountNumber', 'isoCurrencyCode', 'payableEntityCreatedDate', 'payableEntityReferenceId',
    'payableEntityStatus', 'payableEntityType', 'paymentDueDate', 'totalAmount',
  ]);
  assert.equal(snap.customerPhone, undefined);
});

check('the invoice snapshot sends the invoice due date, never an account date', () => {
  const snap = C.invoiceSnapshot(invoice('INV-SEP', '2026-09-02'));
  assert.ok(snap.paymentDueDate.startsWith('2026-09-02'));
  assert.equal(snap.nextDueDate, undefined);
  assert.equal(snap.previousDueDate, undefined);
});

check('amounts pass through untouched', () => {
  assert.equal(C.invoiceSnapshot(invoice('INV-SEP', '2026-09-02')).totalAmount, 95);
  assert.equal(C.paymentSnapshot(payment('PAY-A', 'Captured', [], 71.2)).amount, 71.2);
});

/* ---- it forwards no credential ------------------------------------------- */

check('the collector constructs no auth material', () => {
  const source = C.run.toString() + C.planNextPage.toString();
  ['Authorization', 'Bearer', 'document.cookie', 'localStorage'].forEach((word) => {
    assert.equal(source.includes(word), false, `collector referenced ${word}`);
  });
});

if (failures.length) {
  console.error(`repair-collector: ${failures.length} failing`);
  failures.forEach((f) => console.error(`  - ${f}`));
  process.exit(1);
}

console.log('repair-collector: all checks passed');
