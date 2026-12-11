/**
 * Turning the server's daily summary into rows to render. No arithmetic.
 *
 * ## Why this is a module and not ten lines inside the panel
 *
 * Every other assertion about this extension is static — read the shipped
 * source, check a guard is present. That is not enough for a money view, where
 * the failure mode is a number that is subtly wrong while every structural
 * check stays green. So the view decision lives in a pure module with no
 * `chrome` and no DOM, and `supplier-daily-view.mjs` runs it under Node against
 * the file that actually ships.
 *
 * ## The rule this file exists to keep
 *
 * **Nothing here computes money.** No `+`, no `*`, no `Number()`, no
 * `parseFloat` on an amount. `115.00 * 100` in JavaScript is 11500.000000000002
 * on the wrong day, and a reconciliation total that disagrees with the ledger by
 * a cent is worse than no total: it sends somebody looking for a discrepancy
 * that does not exist.
 *
 * The server sends exact decimal strings — `amount_usd`, `subtotal_usd`,
 * `grand_total_usd` — computed in integer cents. This file passes them through
 * as strings and decides only what to SHOW.
 */
(() => {
  'use strict';

  const asString = (value) => (typeof value === 'string' ? value : '');

  /** A count is an integer the server produced; it is displayed, never combined. */
  const asCount = (value) => (Number.isInteger(value) ? value : 0);

  /**
   * The amount rows, in the order the server sent them (commonest first).
   *
   * `is_rare` comes from the server too. Deciding rarity here would mean the
   * badge could disagree with the workspace's, and it would need a count of the
   * whole day to decide against — which is exactly the arithmetic this file
   * does not do.
   */
  const amountRows = (payload) => {
    const amounts = payload && Array.isArray(payload.amounts) ? payload.amounts : [];
    return amounts.map((row) => ({
      amount: asString(row && row.amount_usd),
      count: asCount(row && row.count),
      subtotal: asString(row && row.subtotal_usd),
      isRare: (row && row.is_rare) === true,
    }));
  };

  /** The per-mailbox groups, using the historical snapshot the server grouped by. */
  const mailboxRows = (payload) => {
    const groups = payload && Array.isArray(payload.billing_accounts) ? payload.billing_accounts : [];
    return groups.map((group) => ({
      billingAccount: asString(group && group.billing_account),
      count: asCount(group && group.entry_count),
      subtotal: asString(group && group.subtotal_usd),
      amounts: (group && Array.isArray(group.amounts) ? group.amounts : []).map((row) => ({
        amount: asString(row && row.amount_usd),
        count: asCount(row && row.count),
        subtotal: asString(row && row.subtotal_usd),
      })),
    }));
  };

  /**
   * The day's evidence state, as three answers the panel renders directly.
   *
   * `missing` is the one the owner asked to be hard to ignore: entries exist for
   * the day and no invoice image does. It is deliberately not "count === 0" on
   * its own — a day with no payments yet has nothing to warn about, and warning
   * anyway is how a warning stops being read.
   */
  const evidenceState = (payload) => {
    const evidence = (payload && payload.evidence) || {};
    const count = asCount(evidence.count);
    const entries = asCount(payload && payload.entry_count);

    return {
      count,
      uploadable: evidence.uploadable === true,
      hasEntries: entries > 0,
      missing: entries > 0 && count === 0,
      satisfied: count > 0,
    };
  };

  const build = (payload) => ({
    date: asString(payload && payload.date),
    entryCount: asCount(payload && payload.entry_count),
    distinctAmountCount: asCount(payload && payload.distinct_amount_count),
    // A string, straight through. The panel prints it; nothing recomputes it.
    grandTotal: asString(payload && payload.grand_total_usd),
    amounts: amountRows(payload),
    mailboxes: mailboxRows(payload),
    evidence: evidenceState(payload),
  });

  /*
   * `invoiceOptions()` used to live here.
   *
   * It built the «المستحقة القادمة» / «السابقة المتأخرة» choice from the
   * account's `nextDueDate` and `previousDueDate`. Adding the DATE to each
   * label was a real improvement over the undated version before it — and the
   * control itself was still asking the supplier a question with no business
   * answer, because a future invoice cannot be paid and the month the money
   * lands in is not theirs to choose.
   *
   * The billing cycle is read from the CURRENT CYCLE the provider publishes,
   * resolved on the server. It was read from the account's payment attempt
   * history in between; that source is withdrawn. The panel shows the
   * provider's stated invoice date as context, with no verdict attached.
   */

  const api = { build, amountRows, mailboxRows, evidenceState };

  // Published as one global, the way the ops extension's decision module is, so
  // importing it under Node for its side effect is the same thing Chrome does
  // when it loads the content script.
  if (typeof globalThis !== 'undefined') {
    globalThis.LSB_DAILY_VIEW = api;
  }
})();
