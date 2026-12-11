/*
 * Which row of Starlink's account list this page is about, and its billing day.
 *
 * PROVIDER account context. It does NOT decide which LEVANT account anything
 * is — that is the physical device, resolved server-side from the service line
 * (`device-identity.js`). What this answers is narrower and still needed: the
 * billing day comes from the account list and nowhere else.
 *
 * ## The account is pinned, and a miss is a refusal
 *
 * `accountNumberFromUrl` reads the identifier out of the address bar — the one
 * thing that says which account is on screen — and `accountContext` refuses any
 * document that is not about that account. Never row zero: on a login holding
 * several accounts the first row is not the one the operator opened, and
 * reserving a mailbox on its billing day would be wrong with nothing
 * downstream able to tell.
 *
 * Where the URL names no account, a login holding exactly one is unambiguous
 * and accepted; more than one is refused, because there is nothing left to
 * choose with.
 *
 * The address bar and the authenticated session are the only sources. Browser
 * storage and cookies survive navigation, so a value from them describes
 * whatever was last looked at.
 *
 * ## Reasons, not just failure
 *
 * Every refusal carries a machine-readable `reason`, so a failure reaches the
 * console as a cause rather than as one generic Arabic sentence.
 */
(() => {
  const REASON_UNREADABLE = 'starlink_account_context_unreadable';
  const REASON_NUMBER_MISSING = 'starlink_account_number_missing';
  const REASON_DAY_MISSING = 'starlink_billing_day_missing';

  /** The session answered about an account other than the one on screen. */
  const REASON_MISMATCH = 'starlink_account_mismatch';

  /** Several accounts, and nothing that says which one is open. */
  const REASON_AMBIGUOUS = 'starlink_account_ambiguous';

  /**
   * The identifier shape the provider issues, and the two the estate also
   * stores. Deliberately anchored and deliberately not "anything non-empty":
   * a permissive parser here is how a UI string ends up being sent as an
   * account identity.
   */
  const IDENTIFIER = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;

  /**
   * The provider's own account-number shape, as it appears in an address.
   *
   * Only the provider form is looked for. The operational number (`1036`,
   * `M1514`) is LEVANT's, never Starlink's, so a bare number in a URL is a
   * page index or an id and must not be read as an account.
   */
  const ACC_IN_URL = /ACC-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}/;

  /**
   * The account this page is about, from the address bar alone.
   *
   * Query string or path segment — Starlink has used both — and nothing else:
   * not the body, not storage, not a cookie. Those are the stale sources that
   * would file a mailbox against whoever the browser last looked at.
   *
   * @param {string} href
   * @returns {string|null}
   */
  function accountNumberFromUrl(href) {
    if (typeof href !== 'string' || href === '') return null;
    const found = href.toUpperCase().match(ACC_IN_URL);
    return found ? found[0] : null;
  }

  const sameAccount = (a, b) => String(a).trim().toUpperCase() === String(b).trim().toUpperCase();

  /**
   * The one row this document is allowed to yield.
   *
   * @returns {{row: object}|{reason: string}}
   */
  const selectRow = (payload, expected) => {
    if (!payload || typeof payload !== 'object') return { reason: REASON_UNREADABLE };
    const content = payload.content;
    if (!content || typeof content !== 'object') return { reason: REASON_UNREADABLE };

    /*
     * One documented tolerance, and only one.
     *
     * The account endpoint answers with a single object — that is the shape
     * production returns and the shape this is built for. Some Starlink
     * collection endpoints wrap the same document in `content.results[]`.
     * Anything else is unreadable.
     */
    if (Array.isArray(content.results)) {
      const rows = content.results.filter((r) => r && typeof r === 'object');
      if (rows.length === 0) return { reason: REASON_UNREADABLE };

      if (expected) {
        const match = rows.find((r) => r.accountNumber && sameAccount(r.accountNumber, expected));
        // Absent from the list is a refusal. Falling back to row zero is
        // exactly the bug: it looks like success and writes to another account.
        return match ? { row: match } : { reason: REASON_MISMATCH };
      }

      // No way to choose, and more than one candidate.
      return rows.length === 1 ? { row: rows[0] } : { reason: REASON_AMBIGUOUS };
    }

    if (expected && content.accountNumber && !sameAccount(content.accountNumber, expected)) {
      return { reason: REASON_MISMATCH };
    }

    return { row: content };
  };

  /**
   * @param {unknown} payload the authenticated account response
   * @param {string|null} [expected] the account the page is showing, if known
   * @returns {{ok: true, accountNumber: string, billingDay: number}
   *          |{ok: false, reason: string}}
   */
  function accountContext(payload, expected) {
    const selected = selectRow(payload, expected || null);
    if (selected.reason) {
      return { ok: false, reason: selected.reason };
    }
    const content = selected.row;

    const number = typeof content.accountNumber === 'string' ? content.accountNumber.trim() : '';
    if (number === '' || !IDENTIFIER.test(number)) {
      return { ok: false, reason: REASON_NUMBER_MISSING };
    }

    // The day is validated to the calendar, not to the business rule. The
    // clamp that turns 29-31 into 28 belongs to the server's BillingAccountKey
    // and is deliberately not duplicated here.
    const rawDay = content.billingDayOfMonth;
    const day = typeof rawDay === 'number' ? rawDay : Number(rawDay);
    if (rawDay === null || rawDay === undefined || rawDay === '' || !Number.isInteger(day) || day < 1 || day > 31) {
      return { ok: false, reason: REASON_DAY_MISSING };
    }

    return { ok: true, accountNumber: number, billingDay: day };
  }

  /**
   * The account this page is about, WITHOUT requiring the billing day.
   *
   * Same selection rule as `accountContext` — the pinned row or a refusal,
   * never row zero — for the surfaces that name an account but have no use for
   * the day: the operations report, the report body, and the data-sharing
   * flow.
   *
   * Those read `?limit=1` and took `results[0]`, or scraped the whole payload
   * with a regex when that failed. On a login holding one account that is
   * right by luck; on a login holding several it names the FIRST account
   * rather than the one on screen. The report then sends that name to LEVANT,
   * which authorizes it and answers `account_not_matched` — "لا يوجد حساب
   * مطابق ضمن نطاقك" — for an account nobody had opened. Billing was pinned
   * and this was not, and it runs at the END of Execute All, so billing
   * succeeded and the operation still ended in a scope-sounding refusal.
   *
   * Deliberately NOT `accountContext` with the day ignored: that refuses a
   * document whose `billingDayOfMonth` is unreadable, and a report that
   * declines to name its account because of a field it never reads would be a
   * new failure in place of the old one.
   *
   * @param {unknown} payload the authenticated account response
   * @param {string|null} [expected] the account the page is showing, if known
   * @returns {{ok: true, accountNumber: string}|{ok: false, reason: string}}
   */
  function accountNumberOnly(payload, expected) {
    const selected = selectRow(payload, expected || null);
    if (selected.reason) {
      return { ok: false, reason: selected.reason };
    }

    const raw = selected.row.accountNumber;
    const number = typeof raw === 'string' ? raw.trim() : '';
    if (number === '' || !IDENTIFIER.test(number)) {
      return { ok: false, reason: REASON_NUMBER_MISSING };
    }

    return { ok: true, accountNumber: number };
  }


  globalThis.OPS_ACCOUNT_CONTEXT = {
    accountContext,
    accountNumberOnly,
    accountNumberFromUrl,
    REASON_UNREADABLE,
    REASON_NUMBER_MISSING,
    REASON_DAY_MISSING,
    REASON_MISMATCH,
    REASON_AMBIGUOUS,
  };
})();
