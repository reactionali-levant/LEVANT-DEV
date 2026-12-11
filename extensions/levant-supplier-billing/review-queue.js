/**
 * What the review queue may DO with a row, decided in one place.
 *
 * ## Why this is a module and not branches inside the panel
 *
 * Every question here has a wrong answer that looks fine on screen. Offering
 * «تطبيق» on a proposal that changes nothing invites somebody to "fix" a row
 * that was never wrong; offering it on a row a human already corrected invites
 * them to fight a refusal the server will issue anyway; and rechecking a row
 * whose account the provider session has not selected reads ANOTHER account's
 * cycle and relies on the server to notice.
 *
 * None of those are visible in a screenshot, so they live in a pure module with
 * no `chrome`, no DOM and no `fetch`, and `supplier-review-queue.mjs` runs this
 * exact shipped file under Node.
 *
 * ## The rules
 *
 * - **The ROW is the unit of work.** Keyed by `entry_id`, never by ACC. One
 *   account legitimately carries several rows, and today's cycle is evidence
 *   about today — it cannot reconstruct what was true when a row from three
 *   months ago was recorded. There is no "fix every row on this ACC" and none
 *   is wanted.
 * - **A recheck reads the SELECTED account.** `/subscriptions/query` is scoped
 *   by the provider's own session selection and takes no account parameter, so
 *   reading it while another account is selected answers about that one. The
 *   server compares the echoed ACC and refuses the mismatch — that guard stays
 *   — but a UI that leans on it turns "you are looking at the wrong account"
 *   into "recheck is broken".
 * - **Nothing is applied without a person.** The proposal is shown, the human
 *   presses Apply, and the apply carries the COMPLETE snapshot the proposal was
 *   formed against.
 */
(() => {
  'use strict';

  /** The three keys an apply must echo. Incomplete is refused by the server. */
  const EXPECTED_KEYS = ['billing_period_month', 'billing_due_date', 'billing_period_state'];

  /**
   * The ONE reason this panel's recheck can do anything about.
   *
   * The queue carries four independent reasons and three of them have nothing
   * to do with the billing cycle. Reading today's provider cycle for a row
   * whose cycle is already answered — queued for an unmatched ACC, say — and
   * applying it would overwrite a period that was true when the payment was
   * made with one that is true now. That is the broad historical write this
   * whole workstream exists to refuse, and the service's own docblock says
   * today's cycle cannot reconstruct a row recorded three months ago.
   *
   * The server refuses it too, under the row lock. This is the other end of the
   * same rule: a button that would be refused should not be offered.
   */
  const CYCLE_REASON = 'billing_cycle_unresolved';

  /**
   * May this row be rechecked right now?
   *
   * Only when the provider session has THIS row's account selected. Returns a
   * reason rather than a bare false, because "not now" and "never" need
   * different words on screen.
   */
  /**
   * Does THIS row, as the server last described it, have a cycle to resolve?
   *
   * Asked in two places and they must not drift: whether to offer the action at
   * all, and whether a proposal already on screen may still be applied. A held
   * proposal lives in its own slot and survives a queue refresh, so a row whose
   * cycle got resolved in between — by somebody else, or by the operator's own
   * earlier apply — would otherwise keep showing a stale Apply button built
   * from an answer that is no longer about a question.
   */
  const hasCycleProblem = (row) => {
    const reasons = row && Array.isArray(row.reasons) ? row.reasons : [];

    return reasons.indexOf(CYCLE_REASON) !== -1;
  };

  const recheckability = (row, selectedAcc) => {
    const acc = row && typeof row.acc === 'string' ? row.acc : '';
    const reasons = row && Array.isArray(row.reasons) ? row.reasons : [];

    if (!acc) return 'no_acc';

    /*
     * Checked BEFORE the account, deliberately.
     *
     * A row with no cycle problem is not made actionable by opening its
     * account, so "open this account first" would be advice that leads nowhere.
     * The row belongs in the queue — somebody still has to deal with the
     * unmatched ACC or the contradicted invoice — but not through this button.
     */
    if (!hasCycleProblem(row)) return 'no_cycle_problem';

    if (!selectedAcc) return 'no_selection';

    // Exact, case-sensitive. The server matches the echoed ACC the same way,
    // and a lenient comparison here would let a near-miss through to a request
    // that reads the wrong account.
    return acc === selectedAcc ? 'ready' : 'other_account';
  };

  /**
   * What the operator may do with a proposal that came back.
   *
   * `apply` is deliberately the narrowest outcome: the evidence resolved, it
   * differs from what the row says, and no human has already decided this
   * cycle. Everything else is shown and explained rather than actioned.
   */
  const applyability = (proposal) => {
    if (!proposal || typeof proposal !== 'object') return 'none';

    // Order matters. A manual correction stands even when the provider's view
    // differs — the difference is worth SEEING, which is why the server still
    // computes it, but the apply would be refused and offering it would teach
    // the operator to expect a failure.
    if (proposal.manual_correction_stands === true) return 'manual_stands';
    if (!proposal.proposed) return 'unresolved';
    if (proposal.differs !== true) return 'no_change';

    return 'apply';
  };

  /**
   * The snapshot an apply must echo: exactly the row state the proposal was
   * formed against, complete, with `null` carried as a VALUE.
   *
   * An unresolved row legitimately has a null month and due date, so a missing
   * key must never be able to mean "this matches" — the server refuses an
   * incomplete snapshot for that reason, and this builds the complete one
   * rather than copying whichever keys happen to be non-null.
   */
  const expectedFrom = (proposal) => {
    const current = proposal && proposal.current ? proposal.current : {};
    const out = {};
    EXPECTED_KEYS.forEach((key) => {
      out[key] = Object.prototype.hasOwnProperty.call(current, key) ? current[key] : null;
    });

    return out;
  };

  /**
   * The rows to render, in the server's order, keyed for identity.
   *
   * Two rows on ONE account are two separate items and must stay so — collapsing
   * them by ACC is the bulk workflow this design refuses.
   */
  const rows = (payload) => {
    const entries = payload && Array.isArray(payload.entries) ? payload.entries : [];

    return entries
      .filter((entry) => entry && typeof entry.entry_id === 'string' && entry.entry_id !== '')
      .map((entry) => ({
        id: entry.entry_id,
        acc: typeof entry.acc === 'string' ? entry.acc : '',
        amount: typeof entry.amount_usd === 'string' ? entry.amount_usd : '',
        mailbox: typeof entry.billing_account === 'string' ? entry.billing_account : '',
        month: entry.billing_period_month || null,
        due: entry.billing_due_date || null,
        state: entry.billing_period_state || null,
        source: entry.billing_period_source || null,
        reasons: Array.isArray(entry.review_reasons) ? entry.review_reasons.slice() : [],
        /*
         * EVERY reason's sentence, written by the server.
         *
         * The panel used to render only the cycle sentence, which the server
         * sends only when the cycle is unresolved — so a row queued for an
         * unmatched ACC arrived with no explanation at all, and a row with two
         * reasons showed one and hid the other.
         *
         * Strings only: anything else the payload might carry is dropped rather
         * than coerced, because this text goes straight onto the screen.
         */
        reasonTexts: Array.isArray(entry.review_reason_texts)
          ? entry.review_reason_texts.filter((text) => typeof text === 'string' && text !== '')
          : [],
      }));
  };

  /**
   * The paging facts, taken from the server and never inferred.
   *
   * A queue that assumed page one was everything is the defect this endpoint
   * was repaginated to fix; deciding `hasMore` from the length of the array
   * would reintroduce it one layer up.
   */
  const paging = (payload) => {
    const meta = payload && payload.meta ? payload.meta : {};
    const page = Number.isInteger(meta.current_page) ? meta.current_page : 1;
    const last = Number.isInteger(meta.last_page) ? meta.last_page : 1;

    return {
      page,
      last,
      total: Number.isInteger(meta.total) ? meta.total : 0,
      hasPrev: page > 1,
      hasNext: page < last,
    };
  };

  window.LSB_REVIEW = {
    EXPECTED_KEYS, CYCLE_REASON, hasCycleProblem, recheckability, applyability, expectedFrom,
    rows, paging,
  };
})();
