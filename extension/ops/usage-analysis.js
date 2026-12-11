/*
 * «تحليل الاستهلاك» — whether a line's usage supports moving it from the
 * unlimited plan to the 100 GB plan. Decision support for a Classification
 * Supervisor, never a decision made for them, and never a write.
 *
 * ## What is measured: Starlink BILLING CYCLES, not calendar months
 *
 * The values come from the one usage document the workspace already reads,
 * `content.billingCyclesAnnotated[].totalAmountGB` (parsed and checked by
 * `OPS_PROVIDER_READS.usageCycles`). Each is one billing cycle, and Starlink's
 * cycles run from the billing day to the billing day — observed `03 Jan 00:00
 * UTC → 03 Feb 00:00 UTC`. Calling that "January" would be wrong by up to a
 * month's worth of days, so a cycle is always shown with its exact bounds; the
 * month named beside it is only the month the cycle STARTS in.
 *
 * The review window is the completed cycles that START in January through
 * September of the review year (owner, 2026-10-20) — by default the latest
 * such window that has ended: this year from October, last year before it
 * (a review in March of nine months that have not happened would be empty).
 * A cycle still running is
 * never an input — however much it has used so far, it is not a month's usage
 * — and is reported as running. A month whose cycle Starlink did not return is
 * reported as missing, never counted as zero.
 *
 * `serviceStartedMidCycle` is NOT "the current cycle". It is the old monthly
 * extension's «جزئية»: the plan's line became active after the cycle began
 * (Starlink's `activeFrom` later than `startDate`), so the cycle measured part
 * of a month. It is shown, and it never decides completeness.
 *
 * ## The policy: recent usage decides, history is risk
 *
 * Fewer than three completed cycles with a reading → AMBER, not enough data.
 * Otherwise, over the readings oldest to newest:
 *
 *   RED   (لا ينصح بالتخفيض) — any of the latest three ≥ 100 GB, or two or
 *         more cycles in the window ≥ 100 GB;
 *   GREEN (ينصح بالتخفيض)    — each of the latest three ≤ 80 GB, their average
 *         ≤ 70 GB, and at most one cycle in the window ≥ 100 GB;
 *   AMBER (يحتاج مراجعة)      — everything else.
 *
 * 80 rather than 100 is deliberate headroom: a line at 95–99 GB a cycle is not
 * moved onto a 100 GB plan. The two rules cannot both hold (GREEN needs the
 * recent cycles under 80 and at most one high cycle), so the order RED → GREEN
 * → AMBER only names which one did. The trend is shown beside the verdict and
 * is never a hidden fourth rule. Every threshold is in POLICY; tuning one is an
 * edit there and in `tests/Support/ops-usage-analysis.mjs`.
 *
 * Pure: no DOM, no chrome.*, no request of any kind — it is handed parsed
 * cycles and a clock. Executed under Node by `tests/Support/ops-usage-analysis.mjs`.
 */
(() => {
  const POLICY = Object.freeze({
    /** The review window: cycles STARTING in these months (1 = January). */
    REVIEW_FIRST_MONTH: 1,
    REVIEW_LAST_MONTH: 9,
    /** How many of the latest completed cycles count as "recent". */
    RECENT_CYCLES: 3,
    /** Fewer completed readings than this is not enough to recommend anything. */
    MIN_CYCLES: 3,
    /** GREEN: every recent cycle at or under this… */
    GREEN_RECENT_MAX_GB: 80,
    /** …their average at or under this… */
    GREEN_RECENT_AVG_GB: 70,
    /** …and no more than this many high cycles in the whole window. */
    GREEN_MAX_HIGH_CYCLES: 1,
    /** A "high" cycle: at or above the 100 GB plan's size. */
    HIGH_GB: 100,
    /** RED when this many cycles in the window are high. */
    RED_MIN_HIGH_CYCLES: 2,
    /** Trend: newest minus oldest recent cycle must move more than the larger of these. */
    TREND_MIN_DELTA_GB: 10,
    TREND_RELATIVE: 0.15,
  });

  const VERDICT = Object.freeze({ GREEN: 'green', RED: 'red', AMBER: 'amber' });
  const REASON = Object.freeze({
    INSUFFICIENT: 'insufficient',
    RECENT_HIGH: 'recent_high',
    HISTORY_HIGH: 'history_high',
    LOW: 'low',
    BORDERLINE: 'borderline',
  });
  const TREND = Object.freeze({ UP: 'up', DOWN: 'down', STABLE: 'stable' });

  const mean = (values) => (values.length ? values.reduce((a, b) => a + b, 0) / values.length : null);
  const max = (values) => (values.length ? Math.max(...values) : null);

  /**
   * The recommendation for completed readings, oldest first. Pure: the same
   * numbers always give the same answer.
   *
   * @param {number[]} values  GB per completed cycle, oldest to newest
   * @returns {{verdict: string, reason: string}}
   */
  function decide(values) {
    if (!Array.isArray(values) || values.length < POLICY.MIN_CYCLES) {
      return { verdict: VERDICT.AMBER, reason: REASON.INSUFFICIENT };
    }
    const recent = values.slice(-POLICY.RECENT_CYCLES);
    const high = values.filter((v) => v >= POLICY.HIGH_GB).length;
    if (recent.some((v) => v >= POLICY.HIGH_GB)) return { verdict: VERDICT.RED, reason: REASON.RECENT_HIGH };
    if (high >= POLICY.RED_MIN_HIGH_CYCLES) return { verdict: VERDICT.RED, reason: REASON.HISTORY_HIGH };
    if (recent.every((v) => v <= POLICY.GREEN_RECENT_MAX_GB)
      && mean(recent) <= POLICY.GREEN_RECENT_AVG_GB
      && high <= POLICY.GREEN_MAX_HIGH_CYCLES) {
      return { verdict: VERDICT.GREEN, reason: REASON.LOW };
    }
    return { verdict: VERDICT.AMBER, reason: REASON.BORDERLINE };
  }

  /**
   * Up, down or stable across the recent cycles: newest against oldest,
   * moving more than the larger of TREND_MIN_DELTA_GB and TREND_RELATIVE of
   * their average. Null with fewer than two readings.
   *
   * @param {number[]} recent  oldest to newest
   */
  function trend(recent) {
    if (!Array.isArray(recent) || recent.length < 2) return null;
    const delta = recent[recent.length - 1] - recent[0];
    const threshold = Math.max(POLICY.TREND_MIN_DELTA_GB, POLICY.TREND_RELATIVE * mean(recent));
    if (delta > threshold) return TREND.UP;
    if (delta < -threshold) return TREND.DOWN;
    return TREND.STABLE;
  }

  const monthOf = (cycle) => new Date(cycle.startMs).getUTCMonth() + 1;
  const yearOf = (cycle) => new Date(cycle.startMs).getUTCFullYear();

  /**
   * The whole analysis of one line's cycles.
   *
   * @param {Array<{start: string, end: string, startMs: number, endMs: number,
   *                totalGB: ?number, serviceStartedMidCycle: boolean}>} cycles
   *        from `OPS_PROVIDER_READS.usageCycles`
   * @param {{now: number, year?: number}} options  the review year defaults to
   *        the latest whose window has ended (UTC): the clock's year once its
   *        last review month is over, the year before until then
   */
  function analyze(cycles, { now, year } = {}) {
    const clock = typeof now === 'number' ? now : Date.now();
    const today = new Date(clock);
    const reviewYear = Number.isInteger(year)
      ? year
      : today.getUTCFullYear() - (today.getUTCMonth() + 1 > POLICY.REVIEW_LAST_MONTH ? 0 : 1);
    const list = Array.isArray(cycles) ? cycles.filter((c) => c && Number.isFinite(c.startMs) && Number.isFinite(c.endMs)) : [];
    const inWindow = (c) => yearOf(c) === reviewYear
      && monthOf(c) >= POLICY.REVIEW_FIRST_MONTH && monthOf(c) <= POLICY.REVIEW_LAST_MONTH;

    const completed = list.filter((c) => c.endMs <= clock && inWindow(c)).sort((a, b) => a.startMs - b.startMs);
    const running = list.find((c) => c.startMs <= clock && clock < c.endMs) || null;
    const readings = completed.filter((c) => typeof c.totalGB === 'number');
    const values = readings.map((c) => c.totalGB);
    const recentCycles = readings.slice(-POLICY.RECENT_CYCLES);
    const recent = recentCycles.map((c) => c.totalGB);

    // A month of the window that is entirely over and started no completed
    // cycle. Not one whose cycle is still running — that is "running", said
    // separately — and not the month the clock is in or any later one: a
    // cycle may not have started in it yet.
    const covered = new Set(completed.map(monthOf));
    if (running && inWindow(running)) covered.add(monthOf(running));
    const missingMonths = [];
    for (let m = POLICY.REVIEW_FIRST_MONTH; m <= POLICY.REVIEW_LAST_MONTH; m++) {
      if (Date.UTC(reviewYear, m, 1) > clock) break;
      if (!covered.has(m)) missingMonths.push(m);
    }

    const decision = decide(values);
    return {
      window: { year: reviewYear, firstMonth: POLICY.REVIEW_FIRST_MONTH, lastMonth: POLICY.REVIEW_LAST_MONTH },
      cycles: completed.map((c) => ({
        start: c.start,
        end: c.end,
        month: monthOf(c),
        totalGB: typeof c.totalGB === 'number' ? c.totalGB : null,
        serviceStartedMidCycle: c.serviceStartedMidCycle === true,
        recent: recentCycles.includes(c),
        high: typeof c.totalGB === 'number' && c.totalGB >= POLICY.HIGH_GB,
      })),
      running: running ? { start: running.start, end: running.end, totalGB: typeof running.totalGB === 'number' ? running.totalGB : null } : null,
      missingMonths,
      metrics: {
        readings: values.length,
        recentAvgGB: mean(recent),
        recentMaxGB: max(recent),
        windowAvgGB: mean(values),
        windowMaxGB: max(values),
        highCycles: values.filter((v) => v >= POLICY.HIGH_GB).length,
        trend: trend(recent),
      },
      verdict: decision.verdict,
      reason: decision.reason,
    };
  }

  /** GB as people read it: one decimal, never a unit conversion. */
  const gb = (value) => (typeof value === 'number' ? `${(Math.round(value * 10) / 10).toFixed(1)} GB` : null);
  /** The provider's bound, as written: its UTC day. */
  const day = (iso) => (typeof iso === 'string' ? iso.slice(0, 10) : '—');

  /**
   * The text copied for the Supervisor: identifiers the panel already shows,
   * the exact cycle bounds, every figure, the verdict and its reason — and
   * nothing else. No login, token, payment or personal field can reach it:
   * it is built from the analysis and the identifiers it is handed, only.
   *
   * @param {object} analysis  from `analyze()`
   * @param {{account?: ?string, serviceLine?: ?string, levantNumber?: ?string, strings: object}} context
   */
  function report(analysis, { account = null, serviceLine = null, levantNumber = null, strings: S }) {
    const months = S.usage_month_names;
    const m = analysis.metrics;
    const lines = [S.usage_report_title];
    if (levantNumber) lines.push(`${S.usage_report_levant_number}: ${levantNumber}`);
    if (account) lines.push(`${S.usage_report_account}: ${account}`);
    if (serviceLine) lines.push(`${S.usage_report_service_line}: ${serviceLine}`);
    lines.push(S.usage_report_window(analysis.window.year, months[analysis.window.firstMonth - 1], months[analysis.window.lastMonth - 1]));
    lines.push('', S.usage_report_cycles);
    for (const c of analysis.cycles) {
      const value = c.totalGB === null ? S.usage_value_missing : gb(c.totalGB);
      const notes = [c.serviceStartedMidCycle ? S.usage_note_started_mid_cycle : null].filter(Boolean);
      lines.push(`- ${S.usage_cycle_label(months[c.month - 1])} (${day(c.start)} → ${day(c.end)} UTC): ${value}${notes.length ? ` — ${notes.join('، ')}` : ''}`);
    }
    if (analysis.cycles.length === 0) lines.push(`- ${S.usage_no_cycles}`);
    if (analysis.missingMonths.length) {
      lines.push(`${S.usage_report_missing}: ${analysis.missingMonths.map((n) => months[n - 1]).join('، ')}`);
    }
    if (analysis.running) {
      lines.push(`${S.usage_report_running} (${day(analysis.running.start)} → ${day(analysis.running.end)} UTC)`);
    }
    lines.push(
      '',
      `${S.usage_metric_recent_avg}: ${gb(m.recentAvgGB) || '—'}`,
      `${S.usage_metric_recent_max}: ${gb(m.recentMaxGB) || '—'}`,
      `${S.usage_metric_window_avg}: ${gb(m.windowAvgGB) || '—'}`,
      `${S.usage_metric_window_max}: ${gb(m.windowMaxGB) || '—'}`,
      `${S.usage_metric_high_cycles}: ${m.highCycles}`,
      `${S.usage_metric_trend}: ${m.trend ? S['usage_trend_' + m.trend] : '—'}`,
      '',
      `${S.usage_report_verdict}: ${S['usage_verdict_' + analysis.verdict]}`,
      `${S.usage_report_reason}: ${S['usage_reason_' + analysis.reason]}`,
    );
    return lines.join('\n');
  }

  globalThis.OPS_USAGE_ANALYSIS = { POLICY, VERDICT, REASON, TREND, decide, trend, analyze, report, gb };
})();
