/*
 * The supplier panel's invoice attribution, exercised for real.
 *
 * The decisions here fail silently: a wrong invoice attached to a real payment
 * looks entirely normal on screen, and it is permanent financial history. So
 * they live in a pure module and this runs them under Node against the file
 * that actually ships. Called by `SupplierExtensionPackageTest`, which fails if
 * this exits non-zero.
 *
 * argv: <path to invoice-attribution.js>
 *
 * ## The fixtures are synthetic
 *
 * They carry the SHAPE observed in the provider's real responses and none of
 * the values: fake ids, fake account numbers, fake invoice references. The real
 * captures were used to learn the schema and are not committed anywhere.
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';

await import(pathToFileURL(process.argv[2]).href);

const A = globalThis.LSB_INVOICE_ATTRIBUTION;
assert.ok(A, 'invoice-attribution.js did not publish LSB_INVOICE_ATTRIBUTION');

const failures = [];

function check(name, fn) {
  try {
    fn();
  } catch (e) {
    failures.push(`${name}: ${e && e.message ? e.message : e}`);
  }
}

const ACC = 'ACC-SYNTH-1000001-20002-13';
const PAY = '11111111-2222-4333-8444-555555555555';
const OTHER = '99999999-8888-4777-8666-555555555555';

/** The `payment/with-invoices` shape: content.results, paged. */
const paymentsPage = (rows, last = true) => ({
  content: { totalCount: rows.length, pageIndex: 0, limit: 10, isLastPage: last, results: rows },
});

const payment = (publicId, status, applied, amount = 95) => ({
  publicId,
  currencyCode: 'EUR',
  amount,
  status,
  failureReason: null,
  paymentDate: '2026-09-09T12:48:16.534925',
  paymentMethod: 'CreditCard',
  appliedInvoiceNumbers: applied,
  appliedInvoiceDetails: applied.map((n) => ({ invoiceNumber: n, localizedInvoiceNumber: null })),
  appliedOrderNumbers: [],
});

/** The `balance/order-or-invoice` shape. */
const invoicePage = (rows, last) => ({
  content: { pageIndex: 0, limit: 10, isLastPage: last, results: rows },
});

const invoice = (number, due, acc = ACC, total = 95) => ({
  balanceType: 1,
  payableEntityReferenceId: number,
  accountNumber: acc,
  outstandingBalance: 0,
  totalAmount: total,
  isoCurrencyCode: 'EUR',
  payableEntityCreatedDate: `${due}T02:24:21.988951+00:00`,
  payableEntityStatus: 2,
  paymentDueDate: `${due}T02:24:21.838679+00:00`,
  paymentMethod: 'CreditCard',
  payableEntityType: 5,
});

/* ---- the payment is found by public id, and only by public id ----------- */

check('exact public id matches', () => {
  const page = paymentsPage([payment(PAY, 'Captured', ['INV-SYNTH-SEP'])]);
  assert.equal(A.findPayment(page, PAY).publicId, PAY);
});

check('a different public id never matches', () => {
  const page = paymentsPage([payment(PAY, 'Captured', ['INV-SYNTH-SEP'])]);
  assert.equal(A.findPayment(page, OTHER), null);
});

check('an identical amount does not make it the payment', () => {
  // The observed account holds three Captured payments of exactly 95 EUR.
  // Amount identifies nothing, and this is the assertion that says so.
  const page = paymentsPage([
    payment(OTHER, 'Captured', ['INV-SYNTH-AUG'], 95),
    payment(PAY, 'Captured', ['INV-SYNTH-SEP'], 95),
  ]);
  const hit = A.findPayment(page, PAY);
  assert.deepEqual(hit.appliedInvoiceNumbers, ['INV-SYNTH-SEP'], 'matched the wrong 95 EUR payment');
});

check('a near-identical payment date does not make it the payment', () => {
  const near = payment(OTHER, 'Captured', ['INV-SYNTH-AUG']);
  near.paymentDate = '2026-09-09T12:48:16.534926';
  const page = paymentsPage([near, payment(PAY, 'Captured', ['INV-SYNTH-SEP'])]);
  assert.deepEqual(A.findPayment(page, PAY).appliedInvoiceNumbers, ['INV-SYNTH-SEP']);
});

check('an empty or missing id matches nothing', () => {
  const page = paymentsPage([payment(PAY, 'Captured', ['INV-SYNTH-SEP'])]);
  assert.equal(A.findPayment(page, ''), null);
  assert.equal(A.findPayment(page, null), null);
  assert.equal(A.findPayment(page, undefined), null);
});

/* ---- only Captured settled anything -------------------------------------- */

check('a Failed payment is not attributable', () => {
  const page = paymentsPage([payment(PAY, 'Failed', [])]);
  assert.equal(A.findPayment(page, PAY), null);
});

check('every non-Captured status is refused', () => {
  ['Failed', 'Pending', 'Reversed', 'captured', 'CAPTURED', ''].forEach((status) => {
    const page = paymentsPage([payment(PAY, status, ['INV-SYNTH-SEP'])]);
    assert.equal(A.findPayment(page, PAY), null, `status ${status} was accepted`);
  });
});

/* ---- selecting the CURRENT payment --------------------------------------
 *
 * The guard the owner caught before this shipped: it is not enough to find a
 * Captured payment. It has to be THE payment just made, because the resolver
 * downstream will confirm whatever it is given as an exact attribution — and a
 * confidently wrong invoice link is far worse than an absent one.
 */

/** `payments/account` rows carry `paidDate` with an explicit offset. */
const accountRow = (publicId, status, paidAt) => ({
  publicId,
  status,
  amount: 95,
  isoCurrencyCode: 'EUR',
  paidDate: paidAt,
});

const NOW = Date.parse('2026-09-09T13:00:00Z');
const MINUTES = (n) => new Date(NOW - n * 60000).toISOString();

check('a fresh Captured payment on top is selected', () => {
  const body = paymentsPage([accountRow(PAY, 'Captured', MINUTES(2))]);
  assert.equal(A.selectCurrentPayment(body, NOW).publicId, PAY);
});

check('a newest FAILED row blocks, and the older Captured is NOT taken', () => {
  // The exact defect the owner named. Yesterday's Captured payment sits right
  // beneath a failed attempt; walking past it would attach a real invoice to
  // the wrong charge.
  const body = paymentsPage([
    accountRow(OTHER, 'Failed', MINUTES(1)),
    accountRow(PAY, 'Captured', MINUTES(24 * 60)),
  ]);

  const out = A.selectCurrentPayment(body, NOW);

  assert.equal(out.publicId, undefined, 'an older Captured payment was selected');
  assert.equal(out.blocked, A.BLOCKED.NOT_CAPTURED);
});

check('a stale Captured payment on top blocks too', () => {
  // Nothing propagated at all, so the newest row IS last week's payment and it
  // passes the status check. Freshness is the only thing that catches this,
  // which is why both guards exist.
  const body = paymentsPage([accountRow(PAY, 'Captured', MINUTES(8 * 24 * 60))]);

  const out = A.selectCurrentPayment(body, NOW);

  assert.equal(out.publicId, undefined);
  assert.equal(out.blocked, A.BLOCKED.STALE);
});

check('the new Captured payment is selected once it appears', () => {
  // Attempt 1: not propagated. Attempt 2: it is there.
  const before = paymentsPage([accountRow(OTHER, 'Failed', MINUTES(1))]);
  assert.equal(A.selectCurrentPayment(before, NOW).blocked, A.BLOCKED.NOT_CAPTURED);

  const after = paymentsPage([
    accountRow(PAY, 'Captured', MINUTES(0)),
    accountRow(OTHER, 'Failed', MINUTES(1)),
  ]);
  assert.equal(A.selectCurrentPayment(after, NOW).publicId, PAY, 'the NEW id, exactly');
});

/*
 * ---- the provider's success word, on THIS endpoint ------------------------
 *
 * `selectCurrentPayment` reads `payments/account/{ACC}`, and the owner's live
 * capture of that endpoint on 2026-09-13 spells a settled payment `Settled`.
 * `Captured` is the SIBLING endpoint's word — `payment/with-invoices` — which
 * is where this file learned it.
 *
 * So this guard has been refusing every real successful payment as
 * `current_payment_not_captured`, which reads exactly like "the payment has not
 * propagated yet" and is why attribution has been so consistently unavailable.
 *
 * Both words mean one thing and both are accepted, by name. Nothing else is.
 */

check('a fresh SETTLED payment on top is selected', () => {
  const body = paymentsPage([accountRow(PAY, 'Settled', MINUTES(2))]);

  assert.equal(A.selectCurrentPayment(body, NOW).publicId, PAY, 'the live success word was refused');
});

check('a SETTLED payment is found by id among the sibling pages', () => {
  const page = paymentsPage([payment(PAY, 'Settled', ['INV-1'])]);

  assert.equal(A.findPayment(page, PAY)?.publicId, PAY);
});

check('the UI word Complete is NOT a provider status', () => {
  // What the Starlink screen renders. Accepting screen vocabulary is how a rule
  // starts matching things the API never said.
  const body = paymentsPage([accountRow(PAY, 'Complete', MINUTES(2))]);

  assert.equal(A.selectCurrentPayment(body, NOW).blocked, A.BLOCKED.NOT_CAPTURED);
});

check('no other success-looking word is accepted', () => {
  for (const word of ['Completed', 'Success', 'Succeeded', 'Paid', 'SETTLED', 'settled', 'captured']) {
    const body = paymentsPage([accountRow(PAY, word, MINUTES(2))]);

    assert.equal(
      A.selectCurrentPayment(body, NOW).blocked,
      A.BLOCKED.NOT_CAPTURED,
      `'${word}' was accepted as a successful payment`,
    );
  }
});

check('a PENDING row on top is not a success', () => {
  // It is the payment being made right now. Taking it would attribute invoices
  // to a charge that has not settled.
  const body = paymentsPage([accountRow(PAY, 'Pending', MINUTES(2))]);

  assert.equal(A.selectCurrentPayment(body, NOW).blocked, A.BLOCKED.NOT_CAPTURED);
});

check('the canonical mapping is explicit and closed', () => {
  assert.equal(A.canonicalStatus('Settled'), A.STATUS.SUCCESS);
  assert.equal(A.canonicalStatus('Captured'), A.STATUS.SUCCESS);
  assert.equal(A.canonicalStatus('Failed'), A.STATUS.FAILURE);
  assert.equal(A.canonicalStatus('Pending'), A.STATUS.PENDING);

  for (const word of ['Complete', 'Completed', 'Success', 'Paid', '', 'settled', null, 7]) {
    assert.equal(A.canonicalStatus(word), A.STATUS.UNKNOWN, `'${word}' was mapped`);
  }
});

check('an empty account history blocks', () => {
  assert.equal(A.selectCurrentPayment(paymentsPage([]), NOW).blocked, A.BLOCKED.NO_HISTORY);
});

check('a row with no usable timestamp is treated as stale, not accepted', () => {
  const row = accountRow(PAY, 'Captured', '');
  const out = A.selectCurrentPayment(paymentsPage([row]), NOW);
  assert.equal(out.blocked, A.BLOCKED.STALE, 'no timestamp must not bypass the freshness guard');
});

check('a zoneless provider timestamp is read as UTC, not as local time', () => {
  // `payment/with-invoices` states paymentDate without an offset while
  // `payments/account` states paidDate with `+00:00`. Reading the zoneless form
  // as local would shift it by the viewer's offset — up to fourteen hours — and
  // a genuinely new payment would look stale.
  assert.equal(A.providerTime('2026-09-09T12:48:16.534925'),
    Date.parse('2026-09-09T12:48:16.534925Z'));
  assert.equal(A.providerTime('2026-09-09T12:48:16+00:00'),
    Date.parse('2026-09-09T12:48:16Z'));
});

check('same amount and currency never decide identity', () => {
  // Two Captured payments, identical money, different ids. The newest wins
  // because it is NEWEST, not because of anything about its value.
  const body = paymentsPage([
    accountRow(PAY, 'Captured', MINUTES(1)),
    accountRow(OTHER, 'Captured', MINUTES(30)),
  ]);
  assert.equal(A.selectCurrentPayment(body, NOW).publicId, PAY);
});

/* ---- paginating the PAYMENT history ------------------------------------- */

check('the payment walk starts at page 0', () => {
  assert.deepEqual(A.nextPaymentPage([], PAY), { fetch: true, page: 0 });
});

check('a payment on a later page is found', () => {
  // The confirmed defect: this used to be `page=0` and stop. The observed page
  // 0 held ten rows of which SEVEN were failed attempts, with isLastPage false.
  const page0 = paymentsPage([payment(OTHER, 'Captured', ['INV-X'])], false);
  const plan = A.nextPaymentPage([page0], PAY);
  assert.equal(plan.fetch, true, 'stopped before finding the payment');
  assert.equal(plan.page, 1);

  const page1 = paymentsPage([payment(PAY, 'Captured', ['INV-SYNTH-SEP'])], true);
  assert.equal(A.findPaymentAcross([page0, page1], PAY).publicId, PAY);
  assert.equal(A.nextPaymentPage([page0, page1], PAY).reason, 'complete');
});

check('a payment absent from every page reports why', () => {
  const page0 = paymentsPage([payment(OTHER, 'Captured', ['INV-X'])], true);
  const plan = A.nextPaymentPage([page0], PAY);
  assert.equal(plan.fetch, false);
  assert.equal(plan.reason, A.BLOCKED.NOT_IN_HISTORY);
});

check('the payment walk has a ceiling', () => {
  const forever = [];
  for (let i = 0; i < A.MAX_INVOICE_PAGES; i += 1) forever.push(paymentsPage([], false));
  const plan = A.nextPaymentPage(forever, PAY);
  assert.equal(plan.fetch, false);
  assert.equal(plan.reason, A.BLOCKED.PAGE_CEILING);
});

check('ten equal-amount payments across pages do not confuse the walk', () => {
  const pages = [];
  for (let i = 0; i < 3; i += 1) {
    pages.push(paymentsPage([
      payment(`PAY-${i}-a`, 'Captured', ['INV-A'], 95),
      payment(`PAY-${i}-b`, 'Captured', ['INV-B'], 95),
    ], false));
  }
  pages.push(paymentsPage([payment(PAY, 'Captured', ['INV-SYNTH-SEP'], 95)], true));

  const hit = A.findPaymentAcross(pages, PAY);
  assert.equal(hit.publicId, PAY);
  assert.deepEqual(hit.appliedInvoiceNumbers, ['INV-SYNTH-SEP']);
});

/* ---- the retry schedule -------------------------------------------------- */

check('the retry window is bounded and roughly ten seconds', () => {
  const delays = A.retryDelays();
  const total = delays.reduce((a, b) => a + b, 0);

  assert.ok(delays.length >= 3, 'two attempts was shorter than the provider boundary');
  assert.ok(total >= 8000 && total <= 15000, `total ${total}ms is outside the agreed window`);
  assert.equal(delays[0], 0, 'the first attempt is immediate');
});

/* ---- invoices match exactly ---------------------------------------------- */

check('applied numbers map to payableEntityReferenceId exactly', () => {
  const wanted = ['INV-SYNTH-SEP'];
  const found = A.matchInvoices([invoicePage([
    invoice('INV-SYNTH-AUG', '2026-08-09'),
    invoice('INV-SYNTH-SEP', '2026-09-09'),
  ], true)], wanted);
  assert.equal(found.length, 1);
  assert.equal(found[0].payableEntityReferenceId, 'INV-SYNTH-SEP');
  assert.ok(found[0].paymentDueDate.startsWith('2026-09-09'));
});

check('a same-amount same-month invoice is not substituted', () => {
  const found = A.matchInvoices(
    [invoicePage([invoice('INV-SYNTH-OTHER', '2026-09-09')], true)],
    ['INV-SYNTH-SEP'],
  );
  assert.deepEqual(found, [], 'matched an invoice the payment never named');
});

check('duplicate numbers collapse', () => {
  const numbers = A.appliedInvoiceNumbers(payment(PAY, 'Captured', ['INV-A', 'INV-A', 'INV-B']));
  assert.deepEqual(numbers, ['INV-A', 'INV-B']);
});

check('the matched order follows the payment, not the page', () => {
  const found = A.matchInvoices(
    [invoicePage([invoice('INV-B', '2026-05-09'), invoice('INV-A', '2026-04-09')], true)],
    ['INV-A', 'INV-B'],
  );
  assert.deepEqual(found.map((i) => i.payableEntityReferenceId), ['INV-A', 'INV-B']);
});

/* ---- pagination ---------------------------------------------------------- */

check('an invoice beyond page 0 is found', () => {
  const wanted = ['INV-SYNTH-APR'];
  const page0 = invoicePage([invoice('INV-SYNTH-SEP', '2026-09-09')], false);

  let plan = A.nextPage([page0], wanted);
  assert.equal(plan.fetch, true, 'stopped before finding an old invoice');
  assert.equal(plan.pageIndex, 1);

  const page1 = invoicePage([invoice('INV-SYNTH-APR', '2026-04-09')], true);
  assert.equal(A.matchInvoices([page0, page1], wanted).length, 1);
  assert.equal(A.nextPage([page0, page1], wanted).reason, 'complete');
});

check('the walk stops when everything is found', () => {
  const page0 = invoicePage([invoice('INV-SYNTH-SEP', '2026-09-09')], false);
  const plan = A.nextPage([page0], ['INV-SYNTH-SEP']);
  assert.equal(plan.fetch, false);
  assert.equal(plan.reason, 'complete');
});

check('the walk stops on isLastPage even with nothing found', () => {
  const page0 = invoicePage([invoice('INV-SYNTH-SEP', '2026-09-09')], true);
  const plan = A.nextPage([page0], ['INV-SYNTH-APR']);
  assert.equal(plan.fetch, false);
  assert.equal(plan.reason, 'exhausted');
});

check('a missing isLastPage flag ends the walk rather than starting an endless one', () => {
  const plan = A.nextPage([{ content: { results: [] } }], ['INV-SYNTH-APR']);
  assert.equal(plan.fetch, false);
  assert.equal(plan.reason, 'exhausted');
});

check('a provider that never says last page is stopped by the ceiling', () => {
  const forever = [];
  for (let i = 0; i < A.MAX_INVOICE_PAGES; i += 1) forever.push(invoicePage([], false));
  const plan = A.nextPage(forever, ['INV-SYNTH-APR']);
  assert.equal(plan.fetch, false);
  assert.equal(plan.reason, 'ceiling', 'a non-advancing provider must not loop for ever');
});

check('the first call asks for page 0', () => {
  assert.deepEqual(A.nextPage([], ['INV-SYNTH-APR']), { fetch: true, pageIndex: 0 });
});

/* ---- the snapshot is an allow-list --------------------------------------- */

check('the payment snapshot carries nothing the provider added', () => {
  const raw = payment(PAY, 'Captured', ['INV-SYNTH-SEP']);
  raw.customerEmail = 'someone@example.test';
  raw.customerFullName = 'A Person';
  raw.processorChargeId = 'ch_secret';

  const snap = A.paymentSnapshot(raw);
  assert.deepEqual(Object.keys(snap).sort(), [
    'amount', 'appliedInvoiceNumbers', 'currencyCode', 'paymentDate', 'publicId', 'status',
  ]);
  ['customerEmail', 'customerFullName', 'processorChargeId'].forEach((k) => {
    assert.equal(snap[k], undefined, `${k} leaked into the snapshot`);
  });
});

check('the invoice snapshot carries nothing the provider added', () => {
  const raw = invoice('INV-SYNTH-SEP', '2026-09-09');
  raw.customerEmail = 'someone@example.test';
  raw.internalNote = 'private';

  const snap = A.invoiceSnapshot(raw);
  assert.deepEqual(Object.keys(snap).sort(), [
    'accountNumber', 'isoCurrencyCode', 'payableEntityCreatedDate', 'payableEntityReferenceId',
    'payableEntityStatus', 'payableEntityType', 'paymentDueDate', 'totalAmount',
  ]);
  assert.equal(snap.customerEmail, undefined);
  assert.equal(snap.internalNote, undefined);
});

check('the snapshot sends the invoice due date, never a subscription date', () => {
  // The whole defect, as an assertion. The account's nextDueDate was 9 October
  // while the payment settled the invoice due 9 September.
  const snap = A.invoiceSnapshot(invoice('INV-SYNTH-SEP', '2026-09-09'));
  assert.ok(snap.paymentDueDate.startsWith('2026-09-09'));
  assert.equal(snap.nextDueDate, undefined);
  assert.equal(snap.previousDueDate, undefined);
});

check('provider integers stay integers and are not renamed', () => {
  const snap = A.invoiceSnapshot(invoice('INV-SYNTH-SEP', '2026-09-09'));
  assert.equal(snap.payableEntityType, 5);
  assert.equal(snap.payableEntityStatus, 2);
});

check('amounts pass through untouched', () => {
  // No parseFloat, no rounding, no cents arithmetic anywhere on this path.
  const snap = A.invoiceSnapshot(invoice('INV-SYNTH-SEP', '2026-09-09', ACC, 71.2));
  assert.equal(snap.totalAmount, 71.2);
});

if (failures.length) {
  console.error(`supplier-invoice-attribution: ${failures.length} failing`);
  failures.forEach((f) => console.error(`  - ${f}`));
  process.exit(1);
}

console.log('supplier-invoice-attribution: all checks passed');
