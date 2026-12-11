/*
 * Two report values that were being derived wrongly, as pure functions.
 *
 * Both used to be a few lines inside buildReport() in a 1,900-line content
 * script that cannot run outside a Starlink page, so the only way to check them
 * was to read them. They are a date rule and a lookup table, which are exactly
 * the things you get subtly wrong while every structural assertion stays green.
 *
 * Extracted the way billing-decision.js and device-identity.js already are: no
 * chrome, no DOM, one global, loaded before ops.js by the manifest and executed
 * for real under Node by tests/Support/ops-report-values.mjs.
 */
(() => {
  "use strict";

  // ---------------------------------------------------------------------------
  // DUE_DATE
  // ---------------------------------------------------------------------------

  /*
   * The billing day belonging to the CURRENT calendar month.
   *
   * ## What was wrong
   *
   * The old rule built the day in this month and, if it had already passed,
   * moved it to NEXT month:
   *
   *     let target = new Date(y, m, n);
   *     if (target <= now) target = new Date(y, m + 1, n);
   *
   * So on 20 September with a billing day of 19 the report said 19/10/2026.
   * That is the next OCCURRENCE of the billing day, and the field does not mean
   * that. DUE_DATE names the billing day of the month the report describes: the
   * operator reading it is reconciling September, and 19 September is the date
   * they need. A day that has already passed is the ordinary case, not a signal
   * to look ahead.
   *
   * ## Clamping, not rolling over
   *
   * new Date(2026, 1, 31) is 3 March, silently. A provider billing day of 31 in
   * February has to become 28 (or 29), because the account is billed on the
   * last day that exists, never in the following month, which is the same bug
   * wearing a different hat.
   *
   * ## No timezone arithmetic
   *
   * Built and read entirely through the LOCAL date parts. Nothing here parses a
   * string, calls toISOString() or crosses UTC, each of which can move the
   * calendar day by one for a reader east or west of Greenwich, and on a
   * billing date the exact day is the whole value of the field.
   *
   * @param {unknown} billingDayOfMonth the provider's own billingDayOfMonth
   * @param {Date} now the day the report is being built
   * @returns {string} D/M/YYYY, or "" when there is no usable day
   */
  function currentMonthDueDate(billingDayOfMonth, now) {
    const day = Number(billingDayOfMonth);
    if (!Number.isFinite(day) || day < 1 || day > 31) return "";

    const reference =
      now instanceof Date && !Number.isNaN(now.getTime()) ? now : new Date();

    const year = reference.getFullYear();
    const month = reference.getMonth();

    // Day 0 of the NEXT month is the last day of this one. It is the only
    // arithmetic here and it is exact for every month, February in a leap year
    // included.
    const lastDay = new Date(year, month + 1, 0).getDate();
    const clamped = Math.min(Math.trunc(day), lastDay);

    return clamped + "/" + (month + 1) + "/" + year;
  }

  // ---------------------------------------------------------------------------
  // FINANCIAL_STATUS
  // ---------------------------------------------------------------------------

  /*
   * What LEVANT charges for each plan, in whole units and with no currency.
   *
   * These are OUR numbers. The provider's price is evidence about what Starlink
   * charged and it changes without notice; these are the business's own figures
   * for the two plans it resells, and the two must never be confused.
   */
  const UNLIMITED_VALUE = "130";
  const ONE_HUNDRED_GB_VALUE = "65";

  /*
   * Product ids proven in this repository.
   *
   * Only the 100GB one is known. There is deliberately no Unlimited entry: an
   * id nobody has observed would be a guess wearing a very confident shape, and
   * the name matcher below already covers that plan in both languages.
   *
   * Null-prototype, so a productId of "constructor" or "toString" is an
   * ordinary miss rather than a truthy inherited member -- which would have
   * returned a FUNCTION from a lookup whose only legitimate answers are "130"
   * and "65".
   */
  const KNOWN_PRODUCT_IDS = Object.assign(Object.create(null), {
    "cy-consumer-subscription-roam-100": ONE_HUNDRED_GB_VALUE,
    // The same plan in the -0526 catalogue, offered live on 2026-09-27.
    "cy-consumer-subscription-roam-100-0526": ONE_HUNDRED_GB_VALUE,
  });

  /*
   * Normalisation, before any matching.
   *
   * The provider returns localized descriptions, and one plan arrives spelled
   * several ways: NBSP for a space, an en-dash or an Arabic tatweel for a
   * hyphen, Arabic-Indic digits, 100GB against 100 GB. Every one of those is
   * the same plan and none of them should need its own table row.
   *
   * Written as \u escapes on purpose. Half of these characters are invisible,
   * and a character class holding the literal bytes is one a reviewer cannot
   * read and an editor or a formatting pass can silently rewrite.
   */
  const INVISIBLE = /[\u200B-\u200F\u061C\u0640\u202A-\u202E\u2066-\u2069]/g;
  const SPACE_LIKE = /[\s\u00A0\u1680\u2000-\u200A\u202F\u205F\u3000]+/g;
  const DASH_LIKE = /[\u2010-\u2015\u2212\uFE58\uFE63\uFF0D]/g;
  const ARABIC_INDIC = /[\u0660-\u0669]/g;
  const EASTERN_ARABIC_INDIC = /[\u06F0-\u06F9]/g;

  function normalize(value) {
    return String(value == null ? "" : value)
      .toLowerCase()
      .replace(INVISIBLE, "")
      .replace(SPACE_LIKE, " ")
      .replace(DASH_LIKE, "-")
      .replace(ARABIC_INDIC, (d) => String(d.charCodeAt(0) - 0x0660))
      .replace(EASTERN_ARABIC_INDIC, (d) => String(d.charCodeAt(0) - 0x06f0))
      .trim();
  }

  /*
   * The plan vocabulary, also as escapes, and for a second reason on top of the
   * first: an Arabic string literal inside a Latin-script source file reorders
   * on screen, so the one thing worse than a rule nobody can read is a rule
   * that reads as something else.
   */

  // tajawul (roaming) -- the substring shared by al-tajawul and tajawul.
  const ROAM_AR = "\u062A\u062C\u0648\u0627\u0644";

  // ghayr mahdood (unlimited), the space optional because both spellings have
  // been observed.
  const UNLIMITED_AR = /\u063A\u064A\u0631\s*\u0645\u062D\u062F\u0648\u062F/;

  // giga / jiga / jeeqa, each optionally followed by bayt. One character class
  // per letter position rather than a fixed list of spellings, because the
  // estate has produced more of them than anybody enumerated up front.
  const HUNDRED_GB_AR =
    /100\s*[\u063A\u062C][\u064A\u06CC][\u063A\u062C\u0642]\u0627(?:\u0628\u0627\u064A\u062A)?/;

  /** Does this text name the Roam product family, in either language? */
  function mentionsRoam(text) {
    return text.includes("roam") || text.includes(ROAM_AR);
  }

  /** Does it name the Unlimited plan? */
  function mentionsUnlimited(text) {
    return text.includes("unlimited") || UNLIMITED_AR.test(text);
  }

  /*
   * Does it name the 100GB plan?
   *
   * The 100 must be followed by a gigabyte word, and that is the whole defence
   * against matching on a price: "Roam Unlimited - 100 EUR" contains 100 and
   * must not become 65.
   */
  function mentionsHundredGb(text) {
    return /100\s*gb/.test(text) || HUNDRED_GB_AR.test(text);
  }

  /**
   * The value for a service line, or null when the plan is not one of ours.
   *
   * ## The PLAN decides, never the price
   *
   * The provider's recurring amount contributes exactly nothing. Roam Unlimited
   * at 45 EUR is 130 and Roam 100GB at 95 EUR is 65, because the identity of
   * the plan is the only input. Provider pricing moves; our figures do not
   * follow it, and a mapping that read the number would have silently changed
   * what LEVANT charges on the day Starlink changed what it charges.
   *
   * ## Null is the honest answer, and the report drops the line
   *
   * Residential, Priority, Mobile Priority, a description we cannot read, and a
   * string naming BOTH plans all return null. buildReport() already omits any
   * field whose value is empty, so an unclassifiable plan produces no
   * FINANCIAL_STATUS line at all.
   *
   * That behaviour was chosen over the alternatives deliberately: a guessed 130
   * or 65 is a wrong financial figure an operator forwards with no reason to
   * doubt it, and a placeholder like UNKNOWN would land in the same field a
   * downstream reader parses as a number. An absent line is visibly absent.
   *
   * @param {{productId?: unknown, productDescription?: unknown}} serviceLine
   * @returns {string|null} "130", "65", or null
   */
  function financialStatusFor(serviceLine) {
    const line =
      serviceLine && typeof serviceLine === "object" ? serviceLine : {};

    // The strongest identity first: an id the provider assigns and does not
    // localize. Only ids proven in this repository are listed.
    const byId = KNOWN_PRODUCT_IDS[normalize(line.productId)];
    if (byId) return byId;

    const text = normalize(line.productDescription);
    if (!text || !mentionsRoam(text)) return null;

    const unlimited = mentionsUnlimited(text);
    const hundred = mentionsHundredGb(text);

    // Both, or neither, is not a plan we can classify. Picking one would be a
    // guess about money.
    if (unlimited === hundred) return null;

    return unlimited ? UNLIMITED_VALUE : ONE_HUNDRED_GB_VALUE;
  }

  /** Current provider plan NAME only, from a fresh exact server-reviewed read.
   * Never a stored agreement, monetary derivation or a total-GB guess. The
   * report may follow a failed/queued sync: describing the observed plan does
   * not claim LEVANT was changed. No cached workspace response is accepted.
   */
  async function reviewedPlanName({ snapshot, serviceLineId, requestContext, isCurrent, now = Date.now }) {
    try {
      const line = snapshot && snapshot.service_line;
      const terminal = line && line.terminal;
      const sub = line && line.subscription;
      const observed = Date.parse(snapshot && snapshot.observed_at);
      if (!isCurrent() || !Number.isFinite(observed) || observed > now() || now() - observed > 5 * 60 * 1000
        || !line || line.service_line_id !== serviceLineId || line.terminal_status !== 'selected'
        || !terminal || !sub || !sub.product_id || !sub.subscription_reference_id) return null;
      const response = await requestContext({
        snapshot,
        aliasEvidence: snapshot.alias_evidence,
        identity: { dishSerialNumber: terminal.dish_serial_number, kitNumber: terminal.kit_number,
          userTerminalId: terminal.user_terminal_id, accountReferenceId: line.account_reference_id },
        plan: { productId: sub.product_id, productDescription: sub.product_description || null },
      });
      if (!isCurrent() || !response || response.ok !== true) return null;
      const details = response.account && response.account.details;
      const match = details && details.fixed_plan_match;
      if (!details || details.device_comparison?.physical_match !== true || !match || match.state !== 'matched'
        || !Number.isSafeInteger(match.commercial_plan_id) || match.commercial_plan_id <= 0) return null;
      const name = match.commercial_plan_name;
      // The report is KEY:value text; a plan name must never inject a new line.
      return typeof name === 'string' && name.trim() && name.length <= 255 && !/[\x00-\x1f\x7f]/.test(name)
        ? name.trim() : null;
    } catch {
      return null;
    }
  }

  globalThis.OPS_REPORT_VALUES = {
    reviewedPlanName,
    currentMonthDueDate,
    financialStatusFor,
    normalize,
    UNLIMITED_VALUE,
    ONE_HUNDRED_GB_VALUE,
  };
})();
