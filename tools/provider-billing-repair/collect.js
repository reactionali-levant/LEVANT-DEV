/*
 * Step 2 of the one-off historical Provider Billing repair: look the facts up.
 *
 * ## How to run it
 *
 * 1. `php artisan provider-billing:repair-export` on the server, and bring
 *    `manifest.json` to this machine.
 * 2. Open Starlink in the browser that is ALREADY SIGNED IN as the billing
 *    login, on any page of https://www.starlink.com.
 * 3. Open DevTools → Console, paste this whole file, press Enter.
 * 4. Run:  await LEVENT_REPAIR_COLLECT.run(<paste the manifest object>)
 * 5. It downloads `snapshots.json`. Take that back to the server and run
 *    `php artisan provider-billing:repair --snapshots=…`.
 *
 * ## What it does and does not touch
 *
 * Three GETs per account, all same-origin, all read-only. The browser attaches
 * its own session the way it does for the page itself; nothing here reads,
 * writes or forwards a cookie, a token or an Authorization header, and nothing
 * is sent to LEVANT — the output is a file the operator carries.
 *
 * It never posts, never changes a payment method, and never touches a
 * subscription. If it throws, nothing has changed anywhere.
 *
 * ## Why the decisions are separated
 *
 * `plan*` and `*Snapshot` below are pure and are exercised under Node by
 * `tests/Support/repair-collector.mjs`. Pagination that stops one page early
 * is the failure this tool is most likely to have — an old April invoice is
 * not on page 0 of an account with a year of history — and it fails silently,
 * as "payment_not_found" rather than as an error.
 */
(() => {
  'use strict';

  const CAPTURED = 'Captured';

  /** Bounds against a provider that never reports a last page. */
  const MAX_PAGES = 24;

  const asString = (v) => (typeof v === 'string' ? v.trim() : '');

  const results = (body) => {
    const content = body && body.content;
    return content && Array.isArray(content.results) ? content.results : [];
  };

  /* Absent is treated as LAST: a missing flag must end a walk, never start an
     unbounded one. */
  const isLastPage = (body) => {
    const content = body && body.content;
    return !content || content.isLastPage !== false;
  };

  /**
   * Whether to ask for another page, and why the walk stopped.
   *
   * `complete` is not a stop condition here as it is in the extension: this
   * collects an account's whole recent history rather than hunting named
   * invoices, so it walks until the provider says there is no more or the
   * ceiling trips. `ceiling` is reported so a truncated history is visible
   * rather than being mistaken for a short one.
   */
  const planNextPage = (pages) => {
    const seen = Array.isArray(pages) ? pages.length : 0;
    if (seen >= MAX_PAGES) return { fetch: false, reason: 'ceiling' };
    if (seen > 0 && isLastPage(pages[seen - 1])) return { fetch: false, reason: 'exhausted' };
    return { fetch: true, pageIndex: seen };
  };

  /**
   * The payment fields LEVANT needs, and nothing else.
   *
   * An allow-list built key by key. These endpoints carry customer name, email
   * and phone; a snapshot assembled by spreading the response would carry all
   * of it into a file that travels between machines.
   */
  const paymentSnapshot = (payment) => ({
    publicId: asString(payment.publicId),
    status: asString(payment.status),
    // Passed through as written — never parsed, rounded or re-scaled.
    amount: payment.amount,
    currencyCode: asString(payment.currencyCode),
    paymentDate: asString(payment.paymentDate),
    appliedInvoiceNumbers: Array.isArray(payment.appliedInvoiceNumbers)
      ? payment.appliedInvoiceNumbers.map(asString).filter(Boolean)
      : [],
  });

  const invoiceSnapshot = (invoice) => ({
    payableEntityReferenceId: asString(invoice.payableEntityReferenceId),
    accountNumber: asString(invoice.accountNumber),
    // The invoice's OWN due date. The whole repair exists because history
    // stored the account's nextDueDate instead of this.
    paymentDueDate: asString(invoice.paymentDueDate),
    payableEntityCreatedDate: asString(invoice.payableEntityCreatedDate),
    totalAmount: invoice.totalAmount,
    isoCurrencyCode: asString(invoice.isoCurrencyCode),
    payableEntityType: typeof invoice.payableEntityType === 'number' ? invoice.payableEntityType : null,
    payableEntityStatus: typeof invoice.payableEntityStatus === 'number' ? invoice.payableEntityStatus : null,
  });

  /** Only Captured payments are ever worth collecting; the rest settled nothing. */
  const capturedOnly = (pages) => {
    const out = [];
    const seen = {};
    (pages || []).forEach((page) => {
      results(page).forEach((payment) => {
        const id = asString(payment && payment.publicId);
        if (!id || seen[id] || asString(payment.status) !== CAPTURED) return;
        seen[id] = true;
        out.push(paymentSnapshot(payment));
      });
    });
    return out;
  };

  const allInvoices = (pages) => {
    const out = [];
    const seen = {};
    (pages || []).forEach((page) => {
      results(page).forEach((invoice) => {
        const id = asString(invoice && invoice.payableEntityReferenceId);
        if (!id || seen[id]) return;
        seen[id] = true;
        out.push(invoiceSnapshot(invoice));
      });
    });
    return out;
  };

  /* ---- the network half, which the pure half above never touches --------- */

  const get = async (path) => {
    const res = await fetch(path, {
      // The browser's own session, exactly as the page uses it. No header is
      // constructed here and none is forwarded anywhere.
      credentials: 'include',
      headers: { Accept: 'application/json' },
    });
    if (!res.ok) throw new Error('HTTP ' + res.status + ' for ' + path);
    return res.json();
  };

  const walk = async (build) => {
    const pages = [];
    for (;;) {
      const plan = planNextPage(pages);
      if (!plan.fetch) return { pages, reason: plan.reason };
      pages.push(await get(build(plan.pageIndex)));
    }
  };

  const collectAccount = async (acc) => {
    const payments = await walk((page) =>
      '/api/billing/v1/public/payment/with-invoices'
      + '?limit=10&excludeReversedExternal=true&page=' + page);

    const invoices = await walk((page) =>
      '/api/billing/v1/public/balance/order-or-invoice'
      + '?excludeFullyInvoicedOrders=true&limit=10&orderVersion=2&sortOrder=DESC&pageIndex=' + page);

    return {
      payments: capturedOnly(payments.pages),
      invoices: allInvoices(invoices.pages),
      // Recorded so a truncated history is visible in the file rather than
      // being read as an account that simply has few payments.
      payment_pages: payments.reason,
      invoice_pages: invoices.reason,
    };
  };

  const download = (name, text) => {
    const url = URL.createObjectURL(new Blob([text], { type: 'application/json' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    a.click();
    URL.revokeObjectURL(url);
  };

  /**
   * One account at a time, in the order the manifest lists them.
   *
   * Sequential on purpose: this is somebody's live billing session and a burst
   * of parallel requests against it is the kind of thing that gets an account
   * rate-limited in the middle of a maintenance window.
   */
  const run = async (manifest) => {
    const accounts = (manifest && manifest.accounts) || [];
    if (!accounts.length) throw new Error('manifest has no accounts');

    const out = { collected_at: new Date().toISOString(), accounts: {} };

    for (let i = 0; i < accounts.length; i += 1) {
      const acc = accounts[i];
      console.log(`[${i + 1}/${accounts.length}] ${acc}`);
      try {
        out.accounts[acc] = await collectAccount(acc);
      } catch (e) {
        // Recorded, not thrown: one unreachable account must not cost the
        // whole window's work. The planner treats a missing account as
        // payment_not_found and leaves those rows alone.
        console.warn(`  failed: ${e && e.message}`);
        out.accounts[acc] = { payments: [], invoices: [], error: String(e && e.message) };
      }
    }

    download('snapshots.json', JSON.stringify(out, null, 1));
    console.log('Done. Take snapshots.json to the server.');
    return out;
  };

  const api = {
    CAPTURED, MAX_PAGES,
    planNextPage, paymentSnapshot, invoiceSnapshot, capturedOnly, allInvoices, run,
  };

  if (typeof globalThis !== 'undefined') {
    globalThis.LEVENT_REPAIR_COLLECT = api;
  }
})();
