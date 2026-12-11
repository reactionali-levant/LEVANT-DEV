/**
 * When the panel may ask the supplier for a cycle start, and what it may send.
 *
 * ## Why this is a module and not two ifs inside the panel
 *
 * Both questions have a wrong answer that looks fine on screen. Showing the
 * controls when the provider read merely FAILED invites the supplier to invent
 * a billing period for an account Starlink might be publishing a cycle for;
 * hiding them when Starlink genuinely publishes nothing leaves the gap this
 * feature exists to close. And a day/month/year picker composes `2026-02-31`
 * as happily as `2026-02-28`.
 *
 * None of that is visible in a screenshot, so it lives in a pure module with no
 * `chrome`, no DOM and no `fetch`, and `supplier-cycle-fallback.mjs` runs this
 * exact shipped file under Node.
 *
 * ## The server is the boundary, and this is not
 *
 * `SupplierCycleFallback::isEligible()` decides on the write path from the same
 * evidence, and refuses a manual date the evidence does not support with a 422.
 * This module decides what to SHOW. It mirrors the server's rule closely so the
 * supplier is not offered a control whose submission would be refused — that is
 * a UX obligation, not a security one.
 */
(() => {
  'use strict';

  /**
   * The one client note that means "the provider answered and published
   * nothing". `cycle_read_failed:` and `cycle_script_error:` are the other two
   * the server allow-lists, and neither qualifies: a request that failed is not
   * evidence about what Starlink publishes.
   */
  const NOTE_NO_CYCLE = 'cycle_absent';

  /**
   * A provider date the SERVER would be able to read.
   *
   * Deliberately the same rule as `ProviderCycleDate::read()` — the ISO-ish
   * prefix plus a real calendar day — rather than a looser "looks like a date".
   * A start the server cannot read is `cycle_dates_unreadable`, which does NOT
   * qualify for the fallback, so a lenient check here would show the controls
   * for a row the server then refuses.
   */
  const readableProviderDay = (raw) => {
    if (typeof raw !== 'string') return false;

    const match = /^(\d{4})-(\d{2})-(\d{2})(?:[T ].*)?$/.exec(raw);
    if (!match) return false;

    return isRealDay(Number(match[1]), Number(match[2]), Number(match[3]));
  };

  /**
   * A real day in a real month, checked by construction rather than by rule.
   *
   * `new Date(2026, 1, 31)` silently becomes 3 March, which is exactly how an
   * impossible date reaches a financial field looking ordinary. Building the
   * date and asking whether it came back as the same day is what catches it,
   * and it costs one comparison.
   */
  const isRealDay = (year, month, day) => {
    if (!Number.isInteger(year) || !Number.isInteger(month) || !Number.isInteger(day)) return false;
    if (year < 2000 || year > 2100 || month < 1 || month > 12 || day < 1 || day > 31) return false;

    const built = new Date(Date.UTC(year, month - 1, day));

    return built.getUTCFullYear() === year
      && built.getUTCMonth() === month - 1
      && built.getUTCDate() === day;
  };

  /**
   * Does Starlink publish no current cycle for this account?
   *
   * Exactly two situations, and both are the provider ANSWERING:
   *
   *   - no cycle reached the panel, and the read said so with `cycle_absent`;
   *   - a response about this account with a readable start and NO boundary.
   *
   * Everything else is refused, including a read that failed and a response
   * about a different account. The panel never asks the supplier to fill a gap
   * it cannot prove exists.
   *
   * @param {object|null} cycle  the provider's own `/subscriptions/query` content
   * @param {string} note        the panel's diagnostic when there is no cycle
   * @param {string} acc         the account the panel is recording against
   */
  const isEligible = (cycle, note, acc) => {
    if (!cycle) return note === NOTE_NO_CYCLE;

    // The response has to be ABOUT this account. Every account in a billing
    // group was observed sharing identical cycle dates, so a wrong-account
    // response is plausible on its dates and can only be caught on identity.
    if (typeof acc !== 'string' || acc === '' || cycle.customerAccountId !== acc) return false;

    // A start the server can read, and no boundary after it. A boundary that is
    // present but unreadable is `cycle_dates_unreadable` on the server and does
    // not qualify, so it is checked rather than assumed absent.
    if (!readableProviderDay(cycle.previousDueDate)) return false;

    return cycle.nextDueDate === null || cycle.nextDueDate === undefined || cycle.nextDueDate === '';
  };

  /**
   * The three controls as one `YYYY-MM-DD`, or null if they are not a real day.
   *
   * Null covers both "not finished choosing" and "chose 31 February" on
   * purpose: the panel's only correct response to either is to keep Record
   * disabled, and giving them separate return values would invite a branch that
   * treats one of them as submittable.
   */
  const composeDate = (day, month, year) => {
    const d = Number(day);
    const m = Number(month);
    const y = Number(year);

    if (!isRealDay(y, m, d)) return null;

    const pad = (n) => String(n).padStart(2, '0');

    return `${y}-${pad(m)}-${pad(d)}`;
  };

  window.LSB_CYCLE_FALLBACK = { NOTE_NO_CYCLE, isEligible, composeDate, isRealDay };
})();
