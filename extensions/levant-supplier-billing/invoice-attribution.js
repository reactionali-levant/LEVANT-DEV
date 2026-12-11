/**
 * Which Starlink invoice a payment settled — the decisions, with no network.
 *
 * ## Why this is a module
 *
 * The panel does the fetching, because only the authenticated browser can. But
 * the DECISIONS — is this the right payment, did it succeed, are these the
 * invoices it names, is there another page worth asking for — are exactly the
 * kind that fail silently: a wrong invoice attached to a real payment looks
 * completely normal on screen and is permanent financial history.
 *
 * So they live here, pure, and `supplier-invoice-attribution.mjs` runs them
 * under Node against the file that actually ships.
 *
 * ## The rules
 *
 * **The payment is identified by `publicId` and nothing else.** Not amount —
 * one observed account has three `Captured` payments of exactly 95 EUR, so
 * amount identifies nothing. Not date proximity, not "the newest one". The same
 * `publicId` appears in `/public/payments/account/{ACC}` and in
 * `/public/payment/with-invoices`, which is what makes the join exact.
 *
 * **Only `Captured` settled anything.** Every `Failed` payment observed carries
 * an empty `appliedInvoiceNumbers`; the provider is being consistent, and
 * attributing one would put an invoice under a charge that never cleared.
 *
 * **Invoices match by `payableEntityReferenceId`, exactly.** Never by month,
 * never by amount — the same account holds several invoices of 95 EUR.
 *
 * **Nothing here computes money**, the same rule the daily view keeps: amounts
 * pass through as the provider wrote them.
 */
(() => {
  'use strict';

  /** A hard stop against a provider that never says `isLastPage`. */
  const MAX_INVOICE_PAGES = 24;

  const asString = (value) => (typeof value === 'string' ? value.trim() : '');

  /**
   * The provider's payment statuses, canonicalised in ONE place.
   *
   * A settled payment has been seen under three names, and only two are API
   * values:
   *
   *     Settled    payments/account/{ACC}     the ACC-scoped history
   *     Captured   payment/with-invoices      the login-wide sibling
   *     Complete   the Starlink WEB UI        not an API value at all
   *
   * This file learned `Captured` from the sibling and applied it to BOTH
   * endpoints, so `selectCurrentPayment` — which reads the ACC-scoped one —
   * refused every real successful payment as `current_payment_not_captured`.
   * That reads exactly like "the payment has not propagated yet", which is why
   * it went unnoticed: the blocked state was indistinguishable from the
   * ordinary one it was designed to report.
   *
   * Both API words map to one canonical success. `Complete` does not: it is
   * what a screen renders, and screen vocabulary has no business deciding which
   * invoice a payment settled.
   *
   * Matched by name, case-sensitively, against a closed list — no prefix, no
   * case folding, no "looks successful". The server keeps the same mapping in
   * `ProviderPaymentStatus`, and it re-verifies everything this module decides.
   */
  const STATUS = {
    SUCCESS: 'success',
    FAILURE: 'failure',
    PENDING: 'pending',
    UNKNOWN: 'unknown',
  };

  const canonicalStatus = (raw) => {
    switch (asString(raw)) {
      case 'Settled':
      case 'Captured':
        return STATUS.SUCCESS;
      case 'Failed':
        return STATUS.FAILURE;
      case 'Pending':
        return STATUS.PENDING;
      default:
        return STATUS.UNKNOWN;
    }
  };

  const isSuccess = (raw) => canonicalStatus(raw) === STATUS.SUCCESS;

  /** The `content.results` shape both billing endpoints return. */
  const results = (body) => {
    const content = body && body.content;
    return content && Array.isArray(content.results) ? content.results : [];
  };

  const isLastPage = (body) => {
    const content = body && body.content;
    // Absent is treated as LAST. A provider that stops sending the flag must
    // end the walk rather than start an unbounded one.
    return !content || content.isLastPage !== false;
  };

  /**
   * The one payment with this public id, if it succeeded.
   *
   * Returns null when the id is absent from the page, when it appears with any
   * other status, or when no id was asked for — never "the closest match".
   */
  const findPayment = (body, publicId) => {
    const wanted = asString(publicId);
    if (!wanted) return null;

    const hit = results(body).find((p) => p && asString(p.publicId) === wanted);
    if (!hit || !isSuccess(hit.status)) return null;

    return hit;
  };

  /**
   * How recent a payment must be to be the one just made.
   *
   * Six hours, and the size is doing two jobs. It has to absorb clock and
   * timezone error — the provider states `paymentDate` WITHOUT an offset on
   * this endpoint while stating it WITH one elsewhere — and it has to be far
   * short of "yesterday", which is the case that actually matters. A tighter
   * window would start refusing real payments over a zone guess; a wider one
   * would start admitting last week's.
   */
  const FRESHNESS_MS = 6 * 60 * 60 * 1000;

  /** Why no current payment could be identified. Machine-readable, no secrets. */
  const BLOCKED = Object.freeze({
    NO_HISTORY: 'no_payment_history',
    NOT_CAPTURED: 'current_payment_not_captured',
    STALE: 'current_payment_stale',
    NOT_IN_HISTORY: 'payment_not_in_paginated_history',
    PAGE_CEILING: 'payment_page_ceiling_reached',
    APPLIED_EMPTY: 'applied_invoices_still_empty',
  });

  /**
   * The provider's timestamp, in epoch ms.
   *
   * `payment/with-invoices` states `paymentDate` with no zone
   * (`2026-09-09T12:48:16.534925`) while `payments/account` states `paidDate`
   * with `+00:00`. Treating the zoneless form as local would shift it by the
   * viewer's offset — up to fourteen hours — so it is read as UTC, which is
   * what the sibling field's explicit `+00:00` says the provider means.
   */
  const providerTime = (raw) => {
    const text = asString(raw);
    if (!text) return NaN;

    const zoned = /(Z|[+-]\d{2}:?\d{2})$/.test(text) ? text : text + 'Z';

    return Date.parse(zoned);
  };

  /**
   * WHICH payment the supplier just made — or a reason it cannot be known yet.
   *
   * ## Two guards, and neither is sufficient alone
   *
   * **The newest row must ITSELF be Captured.** Not "the newest Captured row":
   * the walk never steps past a non-Captured row to find a Captured one. If the
   * top row is Failed, the supplier's payment either failed or has not
   * propagated, and in both cases the Captured row beneath it is an OLDER
   * payment. Selecting it would attach a real invoice to the wrong charge, and
   * the resolver downstream would confirm that attribution as exact — a false
   * link is far worse than an absent one.
   *
   * **And it must be recent.** The first guard alone still fails when nothing
   * has propagated: with no new row of any status, the newest row IS last
   * week's Captured payment, and it passes the status check. Freshness is what
   * catches that.
   *
   * Both, together. Anything else is unresolved, and unresolved is retried and
   * then recorded as `unavailable`.
   */
  const selectCurrentPayment = (body, nowMs) => {
    const row = results(body)[0];
    if (!row) return { blocked: BLOCKED.NO_HISTORY };

    if (!isSuccess(row.status)) {
      /*
       * The note string is unchanged on purpose: the server allow-lists it and
       * the SPA maps it to Arabic. What changed is only WHICH rows reach it.
       */
      return { blocked: BLOCKED.NOT_CAPTURED };
    }

    const publicId = asString(row.publicId);
    if (!publicId) return { blocked: BLOCKED.NO_HISTORY };

    // `paidDate` is this endpoint's field; `paymentDate` is the sibling's. Both
    // are read so the guard does not depend on which one the provider fills.
    const stamp = providerTime(row.paidDate) || providerTime(row.paymentDate);
    if (!Number.isFinite(stamp)) {
      // No usable timestamp is not a licence to proceed: the freshness guard is
      // the only thing standing between "not propagated" and last week.
      return { blocked: BLOCKED.STALE };
    }

    if (nowMs - stamp > FRESHNESS_MS) {
      return { blocked: BLOCKED.STALE };
    }

    return { publicId };
  };

  /**
   * The retry schedule, in milliseconds before each attempt.
   *
   * Roughly ten seconds across four attempts, front-loaded. It was two attempts
   * 1500ms apart, which is shorter than the provider's own consistency
   * boundary — the payment is frequently not in `with-invoices` yet, and the
   * applied invoice list later still.
   *
   * Bounded on purpose: this runs while a person waits, and a supplier watching
   * a spinner for a minute will click something else.
   */
  const retryDelays = () => [0, 2000, 3000, 5000];

  /**
   * Whether to ask for another page of PAYMENT history.
   *
   * The bug this closes: the payment lookup asked for `page=0` and stopped,
   * while the invoice lookup thirty lines below walked every page. The observed
   * page 0 holds ten rows of which SEVEN were failed attempts, so the window
   * covers about three successful payments — and `isLastPage` was `false`.
   */
  const nextPaymentPage = (pages, publicId) => {
    const seen = Array.isArray(pages) ? pages.length : 0;

    if (findPaymentAcross(pages, publicId)) {
      return { fetch: false, reason: 'complete' };
    }
    if (seen > 0 && isLastPage(pages[seen - 1])) {
      return { fetch: false, reason: BLOCKED.NOT_IN_HISTORY };
    }
    if (seen >= MAX_INVOICE_PAGES) {
      return { fetch: false, reason: BLOCKED.PAGE_CEILING };
    }

    return { fetch: true, page: seen };
  };

  /** The Captured payment with this exact id, anywhere in the pages walked. */
  const findPaymentAcross = (pages, publicId) => {
    for (const page of (Array.isArray(pages) ? pages : [])) {
      const hit = findPayment(page, publicId);
      if (hit) return hit;
    }

    return null;
  };

  /** The invoice numbers a payment names, de-duplicated, in provider order. */
  const appliedInvoiceNumbers = (payment) => {
    if (!payment || !Array.isArray(payment.appliedInvoiceNumbers)) return [];

    const seen = [];
    payment.appliedInvoiceNumbers.forEach((raw) => {
      const number = asString(raw);
      if (number && seen.indexOf(number) === -1) seen.push(number);
    });
    return seen;
  };

  /**
   * Exact matches for the wanted numbers, across the pages seen so far.
   *
   * A later page never replaces an invoice an earlier one already answered, so
   * a provider repeating a row cannot change what was already matched.
   */
  const matchInvoices = (pages, wanted) => {
    const found = {};
    (Array.isArray(pages) ? pages : []).forEach((page) => {
      results(page).forEach((invoice) => {
        const number = asString(invoice && invoice.payableEntityReferenceId);
        if (number && wanted.indexOf(number) !== -1 && !found[number]) {
          found[number] = invoice;
        }
      });
    });

    // Ordered by the payment's own list, so two runs over the same data submit
    // the same thing.
    return wanted.filter((n) => found[n]).map((n) => found[n]);
  };

  /**
   * Whether to ask for another page of invoice history.
   *
   * Three ways to stop, and the reason matters: everything found, the provider
   * said this was the last page, or the ceiling was hit. Only the last is a
   * defect, and it is reported rather than silently treated as "not found".
   *
   * An old April invoice will not be on page 0 of an account with a long
   * history — `limit=10` and `isLastPage:false` is the observed page-0 response
   * — so stopping early is how the feature would quietly fail.
   */
  const nextPage = (pages, wanted) => {
    const seen = Array.isArray(pages) ? pages.length : 0;
    if (matchInvoices(pages, wanted).length >= wanted.length) {
      return { fetch: false, reason: 'complete' };
    }
    if (seen > 0 && isLastPage(pages[seen - 1])) {
      return { fetch: false, reason: 'exhausted' };
    }
    if (seen >= MAX_INVOICE_PAGES) {
      return { fetch: false, reason: 'ceiling' };
    }
    return { fetch: true, pageIndex: seen };
  };

  /**
   * What gets sent to LEVANT.
   *
   * An allow-list, built key by key. The provider's response carries customer
   * name, email and phone on some of these endpoints, and none of that is
   * LEVANT's business — a snapshot assembled by spreading the response would
   * ship all of it the first time Starlink adds a field.
   *
   * Auth material never appears here at all: this reads response bodies, and
   * the session stays in the browser.
   */
  const paymentSnapshot = (payment) => (payment ? {
    publicId: asString(payment.publicId),
    status: asString(payment.status),
    // Passed through as written. Not parsed, not rounded, not multiplied.
    amount: payment.amount,
    currencyCode: asString(payment.currencyCode),
    paymentDate: asString(payment.paymentDate),
    appliedInvoiceNumbers: appliedInvoiceNumbers(payment),
  } : null);

  const invoiceSnapshot = (invoice) => ({
    payableEntityReferenceId: asString(invoice.payableEntityReferenceId),
    accountNumber: asString(invoice.accountNumber),
    // The invoice's OWN due date, which is the entire point: an account's
    // `nextDueDate` is the invoice coming NEXT and is the one invoice a payment
    // provably did not settle.
    paymentDueDate: asString(invoice.paymentDueDate),
    payableEntityCreatedDate: asString(invoice.payableEntityCreatedDate),
    totalAmount: invoice.totalAmount,
    isoCurrencyCode: asString(invoice.isoCurrencyCode),
    payableEntityType: typeof invoice.payableEntityType === 'number' ? invoice.payableEntityType : null,
    payableEntityStatus: typeof invoice.payableEntityStatus === 'number' ? invoice.payableEntityStatus : null,
  });

  const api = {
    STATUS,
    canonicalStatus,
    MAX_INVOICE_PAGES,
    FRESHNESS_MS,
    BLOCKED,
    providerTime,
    // Exported so the payment-HISTORY walk can share the same page reader.
    // Two copies of "what is a results page" would eventually disagree about
    // an empty body, and one of them would be reading money.
    results,
    isLastPage,
    findPayment,
    findPaymentAcross,
    selectCurrentPayment,
    retryDelays,
    nextPaymentPage,
    appliedInvoiceNumbers,
    matchInvoices,
    nextPage,
    paymentSnapshot,
    invoiceSnapshot,
  };

  if (typeof globalThis !== 'undefined') {
    globalThis.LSB_INVOICE_ATTRIBUTION = api;
  }
})();
