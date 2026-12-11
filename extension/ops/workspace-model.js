/*
 * What LEVANT's workspace shows, decided here and nowhere in the DOM code.
 *
 * Pure: it is handed what was read — Starlink's line list and snapshot, the
 * account-wide and line reads (`OPS_PROVIDER_READS`), LEVANT's own answer —
 * and returns rows of `{label, value: {kind, text}}` for the screen. Kinds:
 * `value` (as reported), `missing` (reported as nothing), `unreadable` (the
 * read FAILED), `hidden` (LEVANT withheld it), `loading` (still being read —
 * never shown as a failure), `pending` (waits for the employee to pick a line).
 *
 * Every section says its source. Nothing is inferred to fill a gap: "online"
 * is never derived from a time (a device's last report is shown as a time),
 * a limit is never invented for an unlimited plan, a suspension reason is
 * never derived from a service status.
 *
 * ## Matched is not synchronized
 *
 * LEVANT naming the account (`BillingTargetResolver`) is IDENTITY. Whether
 * LEVANT's record agrees with Starlink is a different question, and LEVANT
 * answers it (`details.convergence`): Provider Sync's own decision on the
 * snapshot this page read, over EVERY provider-backed field — the name, the
 * ACC, the device, the plan, the service status, the due date, the alias,
 * and, never written by a sync, the number, the device type and the billing
 * mailbox. `syncSummary()` reads that verdict, with a fail-closed downgrade
 * if an exact fixed-plan comparison contradicts an old synced verdict:
 * this screen once compared the plan and the device alone, and called a line
 * Starlink showed Active and LEVANT held as stopped «متزامن» (0.10.10).
 *
 * The chip says «متزامن» only on LEVANT's `synced`; «يحتاج مزامنة» when a
 * field differs that a sync repairs; «يحتاج مراجعة» when one differs that a
 * sync may not touch; and «الحساب مطابق» — identity, and nothing more — when
 * LEVANT could not decide, or gave no verdict. The plan and the device keep
 * their own alerts (`planComparison()`, `deviceComparison()`); every other
 * differing field is listed with both values where the reader may see them.
 * Starlink's selected line is the truth for the plan it is on now — LEVANT
 * names it from the exact `fixed_plan_match` when supplied, or the line's
 * product (`provider_plan`) on legacy responses. LEVANT's RECORDED plan is shown beside it
 * (`details.plan`), never in place of it. The screen never writes: «مزامنة
 * LEVANT» is the deliberate way to bring LEVANT up to date, and the re-read
 * after it asks LEVANT again.
 *
 * Executed under Node by `tests/Support/ops-overlay-model.mjs` and
 * `tests/Support/ops-workspace.mjs`.
 */
(() => {
  const STATE = Object.freeze({
    LOADING: 'loading',
    MATCHED: 'matched',
    UNMATCHED: 'unmatched',
    AMBIGUOUS: 'ambiguous',
    UNAVAILABLE: 'unavailable',
    NOT_PAIRED: 'not_paired',
    FORBIDDEN: 'forbidden',
  });

  const UNMATCHED_CODES = new Set(['account_not_matched', 'alias_missing']);
  const AMBIGUOUS_CODES = new Set(['alias_ambiguous', 'device_registered_elsewhere', 'identity_conflict']);

  /**
   * The worker's answer as one of a closed set of states. Only a DEFINITE
   * answer about the account is unmatched or ambiguous; anything LEVANT did
   * not say — a network failure, a 5xx, a dormant worker — is `unavailable`,
   * which decides nothing.
   */
  function resolution(response) {
    if (response && response.ok === true && response.account && typeof response.account.account_number === 'string') {
      return { state: STATE.MATCHED, reason: null, account: response.account, providerPlan: response.providerPlan || null };
    }
    const code = response && typeof response.error === 'string' ? response.error : 'no_response';
    if (UNMATCHED_CODES.has(code)) return { state: STATE.UNMATCHED, reason: code, account: null };
    if (AMBIGUOUS_CODES.has(code)) return { state: STATE.AMBIGUOUS, reason: code, account: null };
    if (code === 'not_paired' || code === 'reconnect_required') return { state: STATE.NOT_PAIRED, reason: code, account: null };
    if (code === 'forbidden') return { state: STATE.FORBIDDEN, reason: code, account: null };
    return { state: STATE.UNAVAILABLE, reason: code, account: null };
  }

  const PLAN_PACKAGES = new Set(['100gb', 'unlimited']);
  const planPackage = (value) => (typeof value === 'string' && PLAN_PACKAGES.has(value) ? value : null);

  /**
   * Starlink's live plan against LEVANT's recorded one.
   *
   *   synced    both known, and the same package
   *   mismatch  both known, and different — LEVANT needs a sync
   *   unknown   either side unknown: nothing is claimed either way
   *   null      LEVANT has not named the account, or withheld its record
   *
   * Both values are LEVANT's two packages or null; a product LEVANT does not
   * sell, a plan nobody recorded, or a reader the comparison is not for
   * (no `details.plan`) is unknown — never a guessed direction.
   */
  function planComparison(res) {
    if (!res || res.state !== STATE.MATCHED || !res.account || !res.account.details) return null;
    const details = res.account.details;
    // A base SKU can name several fixed offers. Only the server's exact
    // recurring-block match may compare those offers; no fallback to the SKU.
    const fixed = fixedPlanMatch(res);
    if (fixed) {
      // Agreement needs an actual identity, even if a malformed response kept
      // the words matched/same after losing its ID.
      const storedId = details.plan?.commercial_plan_id;
      const sameIdentity = Number.isSafeInteger(storedId) && storedId > 0 && storedId === fixed.commercial_plan_id;
      const coherent = fixed.comparison === 'same' ? sameIdentity
        : fixed.comparison === 'different' ? !sameIdentity : true;
      const known = fixed.state === 'matched' && Number.isSafeInteger(fixed.commercial_plan_id) && fixed.commercial_plan_id > 0 && coherent;
      return {
        state: known && fixed.comparison === 'same' ? 'synced'
          : known && fixed.comparison === 'different' ? 'mismatch' : 'unknown',
        live: known ? fixed.commercial_plan_id : null,
        stored: details.plan?.commercial_plan_id || null,
        storedSource: details.plan?.source || null,
        lastSyncedAt: details.last_synced_at || null,
        fixed,
      };
    }
    const commercial = details.plan && Object.prototype.hasOwnProperty.call(details.plan, 'commercial_plan_id');
    const live = commercial ? res.providerPlan?.commercialPlanId || null : (res.providerPlan ? planPackage(res.providerPlan.package) : null);
    const stored = commercial ? details.plan.commercial_plan_id : (details.plan ? planPackage(details.plan.package) : null);
    const state = live && stored ? (live === stored ? 'synced' : 'mismatch') : 'unknown';
    return {
      state,
      live,
      stored,
      storedSource: details.plan ? details.plan.source : null,
      lastSyncedAt: details.last_synced_at || null,
    };
  }

  // Hidden plan data stays hidden, even if an incomplete response contains
  // a match. This read result is presentation only, never write eligibility.
  function fixedPlanMatch(res) {
    const details = res?.state === STATE.MATCHED ? res.account?.details : null;
    if (!details?.plan || !Object.prototype.hasOwnProperty.call(details, 'fixed_plan_match')) return null;
    return details.fixed_plan_match && typeof details.fixed_plan_match === 'object'
      ? details.fixed_plan_match : { state: 'unknown', comparison: 'unknown', mode: 'off' };
  }

  const IDENTITY_FIELDS = Object.freeze(['serial', 'kit', 'ut']);
  const FIELD_STATES = new Set(['same', 'different', 'unknown']);
  const text = (value) => (typeof value === 'string' && value.trim() !== '' ? value.trim() : null);

  /**
   * LEVANT's stored serial, KIT and UT against the page's, as the SERVER
   * compared them (`details.device_comparison`, the resolver's own lookup
   * forms — never raw strings here).
   *
   *   synced            every field the same
   *   mismatch          a field different, and it IS the recorded dish (one
   *                     identifier the same, or LEVANT holds none) — a sync
   *                     repairs it
   *   different_device  a field different and none the same: another dish
   *                     than the one LEVANT recorded — a sync REFUSES it
   *                     (`physical_device_mismatch`), so it needs review, never
   *                     a "sync to fix it"
   *   unknown           nothing different, something not compared (a field
   *                     Starlink did not report, a failed read)
   *   null      LEVANT has not named the account, withheld its record, or is
   *             a server that does not compare
   *
   * The account was FOUND from one positive identifier; this is whether the
   * others agree. A live identifier held by another account never gets here:
   * that is `device_registered_elsewhere`, refused.
   */
  function deviceComparison(res) {
    if (!res || res.state !== STATE.MATCHED || !res.account || !res.account.details) return null;
    const raw = res.account.details.device_comparison;
    if (!raw || typeof raw !== 'object' || !raw.fields || typeof raw.fields !== 'object') return null;
    const fields = IDENTITY_FIELDS.map((key) => {
      const f = raw.fields[key] && typeof raw.fields[key] === 'object' ? raw.fields[key] : {};
      return { key, state: FIELD_STATES.has(f.state) ? f.state : 'unknown', provider: text(f.provider), stored: text(f.stored) };
    });
    // The server's own word on whether it is the recorded dish; a server that
    // does not say is read as not proven.
    const physicalMatch = raw.physical_match === true;
    const differs = fields.some((f) => f.state === 'different');
    const state = differs ? (physicalMatch ? 'mismatch' : 'different_device')
      : fields.every((f) => f.state === 'same') ? 'synced' : 'unknown';
    return { state, physicalMatch, fields, different: fields.filter((f) => f.state === 'different') };
  }

  const CONVERGENCE_STATES = new Set(['synced', 'mismatch', 'review', 'unknown']);
  const CONVERGENCE_FIELD_STATES = new Set(['same', 'different', 'review', 'unknown', 'not_reported']);

  /**
   * LEVANT's verdict for the chip (`details.convergence`), never one made
   * here:
   *
   *   synced    every provider-backed field Starlink reported agrees
   *   mismatch  a field differs, and «مزامنة LEVANT» repairs it
   *   review    a field differs that a sync may not touch — another dish,
   *             another account's identifier, the device type, the billing
   *             mailbox, the number
   *   unknown   LEVANT could not decide (a read failed, a line in Standby, an
   *             activation running) — or gave no verdict at all: an older
   *             server, or no snapshot to judge. Never «متزامن» by default.
   *   null      LEVANT has not named the account, or withheld its record —
   *             a restricted reader is not told even whether it differs
   *
   * `fields` are LEVANT's field-by-field answers, with both values only
   * where this reader may see them (`hidden` otherwise).
   */
  function syncSummary(res) {
    const plan = planComparison(res);
    const device = deviceComparison(res);
    const details = res && res.state === STATE.MATCHED && res.account ? res.account.details : null;
    const raw = details && details.convergence && typeof details.convergence === 'object' ? details.convergence : null;
    // A held current-cycle plan is actionable uncertainty, not an identity-only
    // success. A future-cycle reservation is expected and is not a failed sync.
    const heldReview = plan?.fixed?.state === 'held' && plan.fixed.reason !== 'monthly_change_pending';
    if (!raw) return plan || device ? { state: heldReview ? 'review' : 'unknown', plan, device, fields: [] } : null;
    const given = raw.fields && typeof raw.fields === 'object' ? raw.fields : {};
    const fields = Object.keys(given)
      .filter((key) => given[key] && CONVERGENCE_FIELD_STATES.has(given[key].state))
      .map((key) => {
        const f = given[key];
        const hidden = f.values_hidden === true;
        return { key, state: f.state, hidden, provider: hidden ? null : text(f.provider), levant: hidden ? null : text(f.levant) };
      });
    let state = CONVERGENCE_STATES.has(raw.state) ? raw.state : 'unknown';
    // Never let an old base-SKU verdict conceal an unresolved fixed offer.
    if (state === 'synced' && plan?.fixed && plan.state !== 'synced') {
      state = plan.state === 'mismatch' ? 'review' : 'unknown';
    }
    if (heldReview) state = 'review';
    return { state, plan, device, fields };
  }

  // Fields with an alert of their own, kept out of the generic "these differ"
  // table: the device identity rows, the commercial plan (the plan alert names
  // it — its convergence field carries internal plan ids, never shown raw), and
  // the legacy money/plan field EXCEPT on a linked account, where the plan alert
  // is about the commercial plan and the money field is an ordinary syncable
  // difference the generic table must still explain (see `coveredByOwnAlert`).
  const OWN_ALERT_FIELDS = new Set(['plan', 'commercial_plan', 'serial', 'kit', 'ut']);

  /** A refusal that says Starlink's device names more than one LEVANT account. */
  const IDENTITY_CONFLICTS = new Set(['device_registered_elsewhere', 'identity_conflict']);

  /** Does LEVANT's answer forbid a write that needs LEVANT to know the account? */
  const blocksWrites = (res) => !!res && (res.state === STATE.UNMATCHED || res.state === STATE.AMBIGUOUS);

  /**
   * What «إعادة التفعيل» will do for a line in Standby — asked of LEVANT's
   * answer in the order the reactivation's own Standby rules refuse
   * (`OPS_REACTIVATION`: unmatched, record hidden, another dish, no recorded
   * package), so the alert never promises what the press would refuse. Before
   * LEVANT has answered, or while it cannot, the package is named by where
   * it lives: the press asks LEVANT again.
   */
  function standbyText(res, S) {
    if (blocksWrites(res)) return S.overlay_alert_standby_unmatched;
    if (!res || res.state !== STATE.MATCHED) return S.overlay_alert_standby_text.replace('{package}', S.overlay_alert_standby_recorded);
    const details = res.account.details;
    if (!details || !Object.prototype.hasOwnProperty.call(details, 'plan')) return S.overlay_alert_standby_hidden;
    if (!details.device_comparison || details.device_comparison.physical_match !== true) return S.overlay_alert_standby_other_device;
    const recorded = details.plan ? planPackage(details.plan.package) : null;
    if (!recorded) return S.overlay_alert_standby_unknown;
    return S.overlay_alert_standby_text.replace('{package}', S['overlay_package_' + recorded]);
  }

  /**
   * Starlink's own word for the line, from its own flags — the key of a
   * string, or null when the flags do not say. Never LEVANT's status. The
   * ONE classifier the reactivation decides with (`OPS_LINE_STATE`), so the
   * badge can never say Standby while the button says it is not.
   */
  function providerState(subscription) {
    if (!subscription || typeof subscription !== 'object') return null;
    const state = globalThis.OPS_LINE_STATE.fromSnapshot(subscription);
    return state === globalThis.OPS_LINE_STATE.STATE.UNKNOWN ? null : state;
  }

  const STATE_TONE = { active: 'ok', inactive: 'warn', paused: 'warn', suspended: 'danger', standby: 'warn', standby_pending: 'warn' };

  /** A provider DATE as the provider wrote it — the day part, never converted. */
  function providerDay(value) {
    if (typeof value !== 'string') return null;
    const match = /^(\d{4}-\d{2}-\d{2})/.exec(value.trim());
    return match ? match[1] : null;
  }

  /** One line of the account's list, as a card names it: plan, state, dish. */
  function lineCard(line, S, selectedId) {
    const state = providerState(line.subscription);
    return {
      id: line.service_line_id,
      plan: line.product_description || null,
      status: state ? S['overlay_provider_' + state] : null,
      tone: state ? STATE_TONE[state] : 'neutral',
      serial: line.dish_serial_number || null,
      selected: line.service_line_id === selectedId,
    };
  }

  /** The text a line card would say in one line — kept for the chooser's label. */
  function lineLabel(line, S) {
    const card = lineCard(line, S, null);
    return [card.plan, card.status, card.serial].filter((part) => typeof part === 'string' && part !== '').join(' · ');
  }

  const LINE_STATUS = {
    choose: ['overlay_starlink_choose', 'warn'],
    none: ['overlay_starlink_no_lines', 'warn'],
    unreadable: ['overlay_starlink_lines_unreadable', 'warn'],
    mismatch: ['overlay_starlink_mismatch', 'warn'],
  };

  /**
   * A date, an amount or an identifier set inside an Arabic sentence, kept
   * left-to-right as one unit: unisolated, «آخر موعد 2026-10-15» was drawn
   * as «15-10-2026».
   */
  const ltr = (value) => '\u2066' + value + '\u2069';

  /** Seconds as Arabic days/hours or hours/minutes. */
  const duration = (seconds, S) => {
    if (typeof seconds !== 'number' || !Number.isFinite(seconds) || seconds < 0) return null;
    const d = Math.floor(seconds / 86400);
    const h = Math.floor((seconds % 86400) / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    return d > 0
      ? S.overlay_duration_dh.replace('{d}', String(d)).replace('{h}', String(h))
      : S.overlay_duration_hm.replace('{h}', String(h)).replace('{m}', String(m));
  };

  const money = (amount, currency, formatMoney) => {
    if (typeof amount !== 'number' || !currency) return null;
    return formatMoney ? formatMoney(amount, currency) : `${amount.toFixed(2)} ${currency}`;
  };

  /**
   * Everything the operations view draws.
   *
   * @param {object} input
   *   snapshot, levant, lineContext, serviceLineId, loading, strings,
   *   formatInstant, formatMoney, now,
   *   main: {billingCycle, balances, paymentMethod, suspensions, obligations,
   *          dataSharing, usage, outages, devices, schedule} — each a
   *          parsed value, null (not reported) or {failed: true}
   */
  function viewModel(input) {
    const { snapshot, levant, lineContext, serviceLineId, loading = false, strings, formatInstant, formatMoney, now = Date.now() } = input;
    const main = input.main || {};
    const S = strings;
    const lineState = lineContext ? lineContext.state : null;
    const waitingForPick = lineState === 'choose';
    const errors = new Set(((snapshot && snapshot.read_errors) || []).map((e) => e.source));
    const v = (text) => (text === null || text === undefined || text === '' ? { kind: 'missing', text: S.overlay_value_missing } : { kind: 'value', text: String(text) });
    const pendingValue = { kind: 'loading', text: S.overlay_value_loading };
    const unreadable = { kind: 'unreadable', text: S.overlay_value_unreadable };
    const fromRead = (source, text) => {
      if (loading) return pendingValue;
      if (errors.has(source)) return unreadable;
      return v(text);
    };
    /** A main-view read: still loading, failed, or its shaped value. */
    const fromMain = (key, render) => {
      if (loading || main[key] === undefined) return pendingValue;
      if (main[key] && main[key].failed) return unreadable;
      return v(render(main[key]));
    };
    const hidden = () => ({ kind: 'hidden', text: S.overlay_value_hidden });
    const when = (iso) => (iso ? (formatInstant ? formatInstant(iso) : iso) : null);

    const line = snapshot ? snapshot.service_line : null;
    const terminal = line && line.terminal_status === 'selected' ? line.terminal : null;
    const terminalNote = line && line.terminal_status === 'ambiguous' ? S.ops_terminals_ambiguous : null;
    // A line nobody picked yet, or an account with none, is not a failed read.
    const lineValue = (text) => {
      if (loading) return pendingValue;
      if (waitingForPick) return { kind: 'pending', text: S.overlay_value_choose_line };
      if (lineState === 'none') return { kind: 'missing', text: S.overlay_value_missing };
      if (errors.has('service_line')) return unreadable;
      return v(text);
    };
    const terminalValue = (field) => {
      if (!loading && !waitingForPick && terminalNote && !errors.has('service_line')) return { kind: 'unreadable', text: terminalNote };
      return lineValue(terminal ? terminal[field] : null);
    };
    // A limited line's speed row is drawn as an alert, not as a plain value.
    const limitedValue = (value) => (value.kind === 'value' && value.text === S.overlay_speed_limited ? { kind: 'alert', text: value.text } : value);
    const lineMain = (key, render) => {
      if (loading) return pendingValue;
      if (waitingForPick) return { kind: 'pending', text: S.overlay_value_choose_line };
      if (lineState === 'none') return { kind: 'missing', text: S.overlay_value_missing };
      return fromMain(key, render);
    };

    const state = providerState(line ? line.subscription : null);
    const billing = snapshot ? snapshot.billing : null;
    const contacts = snapshot && snapshot.billing_contacts ? snapshot.billing_contacts.mailboxes : null;
    const acc = (billing && billing.account_reference) || (line && line.account_reference_id)
      || (snapshot && snapshot.account && snapshot.account.provider_account_reference)
      || (lineContext && lineContext.account) || null;
    const row = (labelKey, value) => ({ label: S[labelKey], value });

    // ---- the plan: Starlink's live one, and what LEVANT recorded -----------
    const packageLabel = (pkg) => (pkg ? S['overlay_package_' + pkg] : null);
    const livePlan = levant && levant.state === STATE.MATCHED && levant.providerPlan ? planPackage(levant.providerPlan.package) : null;
    const fixed = fixedPlanMatch(levant);
    const liveCommercialName = fixed ? (fixed.state === 'matched' ? fixed.commercial_plan_name : null)
      : levant?.providerPlan?.commercialPlanName;
    // The live plan in LEVANT's words where LEVANT could name it, with
    // Starlink's own description kept beside it; otherwise Starlink's words.
    const planText = (description) => {
      const label = liveCommercialName || (fixed ? null : packageLabel(livePlan));
      if (!label) return description;
      return description ? `${label} (${ltr(description)})` : label;
    };
    const storedPlanValue = (plan) => {
      // Absent: this LEVANT does not report it (a server older than the
      // comparison). Null: reported, and withheld from this reader.
      if (plan === undefined) return { kind: 'missing', text: S.overlay_value_missing };
      if (!plan) return hidden();
      const label = Object.prototype.hasOwnProperty.call(plan, 'commercial_plan_id') ? plan.commercial_plan_name : packageLabel(planPackage(plan.package));
      if (!label) return { kind: 'missing', text: S.overlay_value_plan_unknown };
      return v(!Object.prototype.hasOwnProperty.call(plan, 'commercial_plan_id') && plan.source === 'package_snapshot' ? `${label} — ${S.overlay_plan_source_snapshot}` : label);
    };
    const fromTo = (pair) => S.overlay_plan_from_to
      .replace('{from}', pair.current_plan_name || packageLabel(pair.current_package))
      .replace('{to}', pair.target_plan_name || packageLabel(pair.target_package));

    // ---- the line: service, usage, the stop, the device -------------------
    const gb = (n) => `${Math.round(n * 10) / 10} GB`;
    const usageText = (u) => (u && typeof u.usedGB === 'number' ? gb(u.usedGB) : null);
    // Priority data is the allowance a capped plan includes and what of it was
    // used, both as Starlink states them. An unlimited plan has none and gets
    // no row; nothing is subtracted into a "remaining".
    const priorityText = (u) => {
      const p = u && u.priority;
      if (!p) return null;
      return typeof p.usedGB === 'number'
        ? S.overlay_priority_of.replace('{used}', ltr(gb(p.usedGB))).replace('{allowance}', ltr(gb(p.allowanceGB)))
        : S.overlay_priority_allowance.replace('{allowance}', ltr(gb(p.allowanceGB)));
    };
    // Starlink's own rate-limit alert on this line's dish — beside, never
    // instead of, the service's status: a line can be active AND limited.
    const speedText = (d) => (d && d.dish && d.dish.rateLimited === true ? S.overlay_speed_limited
      : d && d.dish && d.dish.rateLimited === false ? S.overlay_speed_normal : null);
    const usageRead = main.usage && !main.usage.failed ? main.usage : null;
    const dishRead = main.devices && !main.devices.failed && main.devices.dish ? main.devices.dish : null;
    const capped = Boolean(usageRead && usageRead.priority);
    const rateLimited = Boolean(dishRead && dishRead.rateLimited === true);
    // 0.14.0 — travel/roam, device-disabled and telemetry freshness, so an
    // active subscription never hides a current restriction or disabled device.
    const roam = main.roam && !main.roam.failed ? main.roam : null;
    const roamViolation = Boolean(roam && typeof roam.result === 'string' && /violat/i.test(roam.result));
    const roamPending = Boolean(roam && typeof roam.result === 'string' && /pending/i.test(roam.result));
    const disablingKeys = dishRead && Array.isArray(dishRead.alertKeys) ? dishRead.alertKeys.filter((k) => /^disabled_/.test(k)) : [];
    const accountDisabledAlert = disablingKeys.includes('disabled_account_disabled');
    const dishReportedMs = dishRead && dishRead.reportedAt ? Date.parse(dishRead.reportedAt) : NaN;
    // Fresh only when DATED and recent; a missing/invalid timestamp is "not
    // fresh" and never treated as the current state.
    const telemetryFresh = Number.isFinite(dishReportedMs) && (now - dishReportedMs) <= 6 * 3600 * 1000;
    const telemetryStaleHours = Number.isFinite(dishReportedMs) && !telemetryFresh ? Math.round((now - dishReportedMs) / 36e5) : null;
    // A disabled/restricted service behind an "active" subscription: a FRESH
    // dish alert or the roam disablement flag establishes it; a stale or undated
    // reading alone never does.
    const serviceDisabled = (disablingKeys.length > 0 && telemetryFresh) || Boolean(roam && Number.isInteger(roam.disablement_reason));
    const serviceRestricted = !serviceDisabled && roamViolation;
    const registrationAllComplete = Array.isArray(main.obligationsFull) && main.obligationsFull.length > 0
      && main.obligationsFull.every((o) => o.done && !o.restricted);
    // The add-on (Ocean Mode on the live account) under its own name: off
    // says so; on shows Starlink's price per GB.
    const extraText = (u) => {
      const x = u && u.extra;
      if (!x || typeof x.on !== 'boolean') return null;
      const name = x.name ? x.name + ': ' : '';
      if (!x.on) return name + S.overlay_usage_overage_off;
      return typeof x.pricePerGB === 'number' && x.currency
        ? `${name}${money(x.pricePerGB, x.currency, formatMoney)} ${S.overlay_usage_per_gb}` : name + S.overlay_usage_overage_on;
    };
    const scheduleText = (s) => {
      if (!s) return null;
      if (s.stopScheduled && s.endDate) return S.overlay_schedule_stop_on.replace('{date}', ltr(s.endDate));
      if (s.ended && s.endDate) return S.overlay_schedule_ended_on.replace('{date}', ltr(s.endDate));
      return S.overlay_schedule_none;
    };
    const capabilityText = (s) => {
      if (!s) return null;
      const parts = [];
      if (s.canPause !== null) parts.push(s.canPause ? S.overlay_can_pause_yes : S.overlay_can_pause_no);
      // Resuming cancels a stop that is scheduled; with none, it says nothing.
      if (s.stopScheduled && s.canResume !== null) parts.push(s.canResume ? S.overlay_can_resume_yes : S.overlay_can_resume_no);
      return parts.length ? parts.join(' · ') : null;
    };
    // When Starlink last heard from each device, and for how long it has run —
    // never a verdict that it is online now.
    const reportText = (r) => {
      if (!r || !r.reportedAt) return null;
      const up = duration(r.uptimeS, S);
      return [ltr(when(r.reportedAt)), up ? S.overlay_uptime.replace('{d}', up) : null].filter(Boolean).join(' · ');
    };
    const dishText = (d) => (d ? reportText(d.dish) : null);
    const routersText = (d) => (d && d.routers.length ? d.routers.map(reportText).filter(Boolean).join('، ') || null : null);

    // Starlink holds the ACCOUNT for an unpaid bill (its own banner's test):
    // the reason the selected line is down, when it is down.
    const suspensionItems = Array.isArray(main.suspensions) ? main.suspensions : [];
    const billingSuspended = !loading && suspensionItems.some((i) => i && i.kind === 'billing');
    const lineDown = state === 'suspended' || state === 'inactive';
    // A Priority line's blocks (0.16.0), from the page's own pool read: what
    // renews each cycle, and what this cycle holds until when. Sizes come
    // from Starlink's own byte counts; the extension holds no product table.
    const pool = snapshot && snapshot.data_pool ? snapshot.data_pool : null;
    const poolValue = (render) => {
      if (loading) return pendingValue;
      if (pool.read_error) return unreadable;
      return v(render(pool));
    };
    const blockSize = (b, bytes) => (Number.isFinite(bytes) && bytes > 0 ? gb(bytes / 1e9) : b.product_id);
    // This cycle told apart by Starlink's dataBlockType (OPS_PROVIDER_SNAPSHOT.
    // cycleOf): what renews now, what was bought once, and what is reserved
    // for the next cycle are three facts, never added into one another — the
    // same 50 GB id can be all of them (observed 2026-11-10).
    const snapshotApi = globalThis.OPS_PROVIDER_SNAPSHOT;
    // Classified once per render, at the page read's own time.
    const poolCycle = pool && !pool.read_error && snapshotApi && typeof snapshotApi.cycleOf === 'function'
      ? snapshotApi.cycleOf(pool.current_cycle, pool.recurring, snapshot.observed_at || null) : null;
    const cycle = () => poolCycle;
    const until = (text, date) => (date ? S.overlay_data_blocks_until.replace('{amount}', text).replace('{date}', ltr(String(date).slice(0, 10))) : text);
    const recurringText = (p) => {
      const next = p.recurring.filter((b) => b.units > 0).map((b) => `${b.units} × ${ltr(blockSize(b, b.unit_bytes))}`).join(' + ') || null;
      const c = cycle(p);
      if (!next || !c || c.change_pending !== true) return next;
      // A reserved configuration that is not what renews now starts when this
      // cycle's RECURRING blocks end — one date, or "the next cycle" undated.
      return c.recurring_ends_at
        ? S.overlay_data_blocks_from.replace('{blocks}', next).replace('{date}', ltr(String(c.recurring_ends_at).slice(0, 10)))
        : S.overlay_data_blocks_next.replace('{blocks}', next);
    };
    // Without the read's time no block can be told current or expired, so
    // nothing this cycle holds is claimed; what renews now needs a cycle the
    // one rule can judge at all.
    const timed = (c) => !!c && c.readable && c.undecidable !== (snapshotApi && snapshotApi.CYCLE ? snapshotApi.CYCLE.TIME_UNKNOWN : null);
    const capacityText = (p) => {
      const c = cycle(p);
      if (!timed(c) || c.total_bytes === null || c.total_bytes === 0) return null;
      return until(ltr(gb(c.total_bytes / 1e9)), c.ends_at);
    };
    const recurringNowText = (p) => {
      const c = cycle(p);
      if (!c || !c.readable || c.undecidable !== null || c.recurring_bytes === null) return null;
      return ltr(gb(c.recurring_bytes / 1e9));
    };
    const oneTimeText = (p) => {
      const c = cycle(p);
      if (!timed(c)) return null;
      if (c.one_time_bytes) return ltr(gb(c.one_time_bytes / 1e9));
      // Bought, but its size not stated in bytes: shown by count, never hidden.
      const units = Object.values(c.one_time_units).reduce((n, u) => n + u, 0);
      return units > 0 ? S.overlay_data_blocks_units_size_unknown.replace('{count}', ltr(String(units))) : null;
    };
    const topUpText = (p) => (p.automatic_top_up === true ? S.overlay_top_up_on : p.automatic_top_up === false ? S.overlay_top_up_off : null);
    const hasOneTime = timed(poolCycle) && Object.keys(poolCycle.one_time_units).length > 0;
    const poolRows = pool ? [
      row('overlay_field_data_blocks_cycle', poolValue(capacityText)),
      row('overlay_field_data_blocks_recurring_now', poolValue(recurringNowText)),
      ...(hasOneTime ? [row('overlay_field_data_blocks_one_time', poolValue(oneTimeText))] : []),
      row('overlay_field_data_blocks', poolValue(recurringText)),
      row('overlay_field_top_up', poolValue(topUpText)),
    ] : [];

    const serviceRows = [
      row('overlay_field_provider_status', lineValue(state ? S['overlay_provider_' + state] : null)),
    ].concat(
      billingSuspended && lineDown && !waitingForPick ? [row('overlay_field_suspension_reason', v(S.overlay_suspension_reason_billing))] : [],
    ).concat([
      row('overlay_field_schedule', lineMain('schedule', scheduleText)),
      row('overlay_field_next_steps', lineMain('schedule', capabilityText)),
      row('overlay_field_plan', lineValue(planText(line && line.subscription ? line.subscription.product_description : null))),
      row('overlay_field_usage', lineMain('usage', usageText)),
    ]).concat(
      capped ? [row('overlay_field_priority_data', lineMain('usage', priorityText))] : [],
      poolRows,
      capped || rateLimited ? [row('overlay_field_speed', limitedValue(lineMain('devices', speedText)))] : [],
      [row('overlay_field_overage', lineMain('usage', extraText))],
    );
    const deviceRows = [
      row('overlay_field_service_line', loading ? pendingValue : waitingForPick ? { kind: 'pending', text: S.overlay_value_choose_line } : v(serviceLineId)),
      row('overlay_field_serial', terminalValue('dish_serial_number')),
      row('overlay_field_kit', terminalValue('kit_number')),
      row('overlay_field_ut', terminalValue('user_terminal_id')),
      row('overlay_field_dish_report', lineMain('devices', dishText)),
      row('overlay_field_router_report', lineMain('devices', routersText)),
    ];

    // ---- the account's billing at Starlink ---------------------------------
    const cycleText = (c) => (c && c.start && c.end ? `${c.start} → ${c.end}` : null);
    const dueText = (c) => (c && c.paymentDue ? c.paymentDue : null);
    const balanceText = (b) => (Array.isArray(b) && b.length ? b.map((x) => money(x.amount, x.currency, formatMoney)).join(' + ') : null);
    const methodText = (p) => (p === true ? S.overlay_payment_method_present : p === false ? S.overlay_payment_method_absent : null);
    const billingRows = [
      row('overlay_field_cycle', fromMain('billingCycle', cycleText)),
      row('overlay_field_payment_due', fromMain('billingCycle', dueText)),
      row('overlay_field_balance', fromMain('balances', balanceText)),
      row('overlay_field_payment_method', fromMain('paymentMethod', methodText)),
      row('overlay_field_acc', loading ? pendingValue : v(acc)),
      row('overlay_field_account_name', fromRead('account_contact', snapshot && snapshot.account ? snapshot.account.account_name : null)),
      row('overlay_field_billing_contact', fromRead('billing_contacts', contacts && contacts.length ? contacts.join('، ') : null)),
    ];

    // ---- LEVANT ------------------------------------------------------------
    let levantRows = [];
    let note = null;
    const res = levant || { state: STATE.LOADING, reason: null, account: null };
    const comparison = loading ? null : planComparison(res);
    const summary = loading ? null : syncSummary(res);
    const device = summary ? summary.device : null;
    if (res.state === STATE.MATCHED) {
      const details = res.account.details;
      levantRows.push(row('overlay_field_account_number', v(res.account.account_number)));
      if (!details) {
        note = S.overlay_value_outside_scope;
      } else {
        const financial = details.financial;
        const statusText = financial
          ? [financial.status, financial.mailbox].filter((x) => typeof x === 'string' && x !== '').join(' · ')
          : null;
        const open = details.open_plan_change;
        levantRows = levantRows.concat([
          row('overlay_field_account_name', v(details.account_name)),
          row('overlay_field_stored_plan', storedPlanValue(details.plan)),
          row('overlay_field_service_status', v(details.service_status)),
          row('overlay_field_levant_payment_date', v(details.payment_due_date)),
          row('overlay_field_financial', financial ? v(statusText) : hidden()),
          // LEVANT's own figure (65 / 130), labelled as LEVANT's: it is not
          // the price Starlink charges for the plan.
          row('overlay_field_levant_value', financial ? v(financial.plan_sell_price ? financial.plan_sell_price.amount + ' ' + financial.plan_sell_price.currency : S.overlay_value_plan_price_unknown) : hidden()),
        ], fixed ? [row('overlay_field_fixed_plan_binding', v([
          // A Priority line mid-change says so (ProviderDataBlockCycle): a
          // monthly change reserved for the next cycle, or a one-off bought
          // beside one — never a generic "pending" a person cannot act on.
          S['overlay_fixed_plan_reason_' + fixed.reason] || S['overlay_fixed_plan_' + (fixed.state === 'matched' ? 'matched'
            : fixed.state === 'held' ? 'pending' : fixed.state === 'unknown' ? 'unknown' : 'review')],
          S['overlay_fixed_plan_mode_' + fixed.mode],
        ].filter(Boolean).join(' · ')))] : [], open ? [row('overlay_field_open_plan_change', v(open.reference + ' — ' + fromTo(open)
          + (S['overlay_plan_execution_' + open.execution] ? ' — ' + S['overlay_plan_execution_' + open.execution] : '')))] : [], [
          row('overlay_field_last_sync', details.last_synced_at
            ? v(when(details.last_synced_at))
            : { kind: 'missing', text: S.overlay_value_never_synced }),
        ]);
      }
    }

    const levantKey = {
      [STATE.LOADING]: 'overlay_levant_loading',
      [STATE.MATCHED]: 'overlay_state_matched',
      [STATE.UNMATCHED]: 'overlay_state_unmatched',
      [STATE.AMBIGUOUS]: 'overlay_state_ambiguous',
      [STATE.UNAVAILABLE]: 'overlay_state_unavailable',
      [STATE.NOT_PAIRED]: 'overlay_state_not_paired',
      [STATE.FORBIDDEN]: 'overlay_state_forbidden',
    }[res.state];
    const reasonText = res.reason && S['overlay_reason_' + res.reason] ? S['overlay_reason_' + res.reason] : null;
    // A matched account is identity only; the chip says synchronized only
    // on LEVANT's verdict that every provider-backed field agrees.
    const syncKey = summary && summary.state === 'synced' ? 'overlay_state_synced'
      : summary && summary.state === 'mismatch' ? 'overlay_state_needs_sync'
        : summary && summary.state === 'review' ? 'overlay_state_needs_review' : null;
    const levantStatus = syncKey ? S[syncKey]
      : reasonText && (res.state === STATE.UNMATCHED || res.state === STATE.AMBIGUOUS)
        ? S[levantKey] + ' — ' + reasonText
        : S[levantKey];
    const levantTone = res.state === STATE.MATCHED
      ? (summary && summary.state === 'synced' ? 'ok' : summary && (summary.state === 'mismatch' || summary.state === 'review') ? 'warn' : 'neutral')
      : res.state === STATE.LOADING ? 'neutral' : IDENTITY_CONFLICTS.has(res.reason) ? 'danger' : 'warn';

    let starlinkStatus;
    let starlinkTone;
    if (loading) {
      [starlinkStatus, starlinkTone] = [S.overlay_starlink_loading, 'neutral'];
    } else if (lineState && LINE_STATUS[lineState]) {
      [starlinkStatus, starlinkTone] = [S[LINE_STATUS[lineState][0]], LINE_STATUS[lineState][1]];
    } else if (errors.size > 0) {
      [starlinkStatus, starlinkTone] = [S.overlay_starlink_partial, 'warn'];
    } else {
      [starlinkStatus, starlinkTone] = [S.overlay_starlink_ok, 'ok'];
    }

    // ---- what needs attention, first ---------------------------------------
    const alerts = [];
    if (!loading) {
      // Starlink's device names more than one LEVANT account: a data-integrity
      // conflict, first and in red. Writes already fail closed on it
      // (`blocksWrites`), and no sync overwrites it.
      if (res.state === STATE.AMBIGUOUS && IDENTITY_CONFLICTS.has(res.reason)) {
        alerts.push({ tone: 'danger', title: S.overlay_alert_identity_conflict, text: S.overlay_alert_identity_conflict_text });
      }
      // Starlink holds the account for an unpaid bill — its «disabled due to
      // a billing issue» banner, by the same field. The amount is Starlink's
      // own payable balance when it states one; never a figure of ours.
      if (billingSuspended) {
        const balance = Array.isArray(main.balances) ? main.balances.filter((b) => typeof b.amount === 'number' && b.amount > 0) : [];
        alerts.push({
          tone: 'danger',
          title: S.overlay_alert_billing_suspended,
          text: S.overlay_alert_billing_suspended_text,
          rows: balance.length ? [{ label: S.overlay_alert_billing_balance, value: balanceText(balance) }] : [],
        });
      }
      // The plan LEVANT holds is not the plan Starlink shows: first, and
      // impossible to miss — the next write is made from LEVANT's record.
      if (comparison && comparison.state === 'mismatch') {
        alerts.push({
          tone: 'warn',
          title: S.overlay_alert_plan_mismatch,
          text: comparison.fixed ? S.overlay_fixed_plan_mismatch_review : S.overlay_alert_plan_mismatch_text,
          rows: [
            { label: S.overlay_plan_row_starlink, value: liveCommercialName || packageLabel(comparison.live) },
            { label: S.overlay_plan_row_levant, value: res.account.details.plan?.commercial_plan_name || packageLabel(comparison.stored) },
            { label: S.overlay_plan_row_last_sync, value: comparison.lastSyncedAt ? when(comparison.lastSyncedAt) : S.overlay_value_never_synced },
          ],
        });
      }
      // Use the same plan-discrepancy surface for a refused binding. Do not
      // label the reservation as the CURRENT plan: the missing intent is
      // exactly why the server held it. The existing sync action owns recovery.
      if (comparison?.fixed?.state === 'held' && comparison.fixed.reason !== 'monthly_change_pending') {
        alerts.push({
          tone: 'warn',
          title: S.overlay_alert_plan_review,
          text: S['overlay_fixed_plan_reason_' + comparison.fixed.reason] || S.overlay_fixed_plan_pending,
          rows: [
            { label: S.overlay_plan_row_starlink, value: S.overlay_plan_current_unconfirmed },
            { label: S.overlay_plan_row_levant, value: res.account.details.plan?.commercial_plan_name || packageLabel(comparison.stored) },
            { label: S.overlay_plan_row_last_sync, value: comparison.lastSyncedAt ? when(comparison.lastSyncedAt) : S.overlay_value_never_synced },
          ],
        });
      }
      // LEVANT's record of the device differs: only the fields that differ,
      // each with both values. The same dish is repaired by «مزامنة LEVANT»
      // (Provider Sync) and its re-read clears this; another dish is what a
      // sync refuses, so it is said as that and nobody is told to sync.
      if (device && (device.state === 'mismatch' || device.state === 'different_device')) {
        const other = device.state === 'different_device';
        alerts.push({
          tone: 'warn',
          title: other ? S.overlay_alert_device_other : S.overlay_alert_device_mismatch,
          text: other ? S.overlay_alert_device_other_text : S.overlay_alert_device_mismatch_text,
          rows: device.different.map((f) => ({
            label: S['overlay_field_' + f.key],
            value: S.overlay_device_values.replace('{starlink}', ltr(f.provider || '—')).replace('{levant}', ltr(f.stored || S.overlay_value_missing)),
          })),
          footer: other ? S.overlay_alert_device_other_footer : S.overlay_alert_device_mismatch_footer,
        });
      }
      // Every other provider-backed field LEVANT found different: what a
      // sync repairs, and apart from it what a sync may not touch. Each with
      // both values where this reader may see them, and only that it
      // differs where not.
      const convergenceValue = (f) => {
        if (f.hidden) return S.overlay_convergence_values_hidden;
        const shown = (v) => (v === null ? S.overlay_value_missing
          : f.key === 'device_type' && S['overlay_device_type_' + v] ? S['overlay_device_type_' + v]
            : f.key === 'plan' && S['overlay_package_' + v] ? S['overlay_package_' + v] : ltr(v));
        return S.overlay_device_values.replace('{starlink}', shown(f.provider)).replace('{levant}', shown(f.levant));
      };
      // On a linked account the plan alert names the COMMERCIAL plan, so the
      // legacy money/plan field ('plan') is no longer the alert's subject — it
      // is an ordinary syncable difference the generic table must explain, or a
      // money mismatch would move the chip with nothing to say why. Unlinked, it
      // stays the plan alert's own field.
      const linkedPlan = Boolean(res.account && res.account.details && res.account.details.plan
        && res.account.details.plan.commercial_plan_id);
      const coveredByOwnAlert = (keyName) => (keyName === 'plan' ? ! linkedPlan : OWN_ALERT_FIELDS.has(keyName));
      for (const [fieldState, key] of [['different', 'mismatch'], ['review', 'review']]) {
        const differing = summary ? summary.fields.filter((f) => f.state === fieldState && !coveredByOwnAlert(f.key)) : [];
        if (differing.length) {
          alerts.push({
            tone: 'warn',
            title: S['overlay_alert_fields_' + key],
            text: S['overlay_alert_fields_' + key + '_text'],
            rows: differing.map((f) => ({ label: S['overlay_convergence_' + f.key], value: convergenceValue(f) })),
            footer: S['overlay_alert_fields_' + key + '_footer'],
          });
        }
      }
      // A Priority line's blocks beside the configuration LEVANT sold it
      // (0.16.0) — LEVANT's comparison, shown for a person to reconcile by
      // hand; nothing in LEVANT or at Starlink is changed from here.
      const blocks = res.state === STATE.MATCHED && res.account.details ? res.account.details.data_blocks : null;
      if (blocks && blocks.state === 'differs') {
        const levantText = blocks.levant
          ? blocks.levant.blocks.filter((b) => b.quantity > 0).map((b) => `${b.quantity} × ${b.size_gb} GB`).join(' + ') || S.overlay_value_missing
          : S.overlay_data_blocks_levant_none;
        const starlinkText = blocks.provider && blocks.provider.data_pool_id
          ? blocks.provider.recurring.filter((b) => b.units > 0).map((b) => `${b.units} × ${b.size_gb ? b.size_gb + ' GB' : b.product_id}`).join(' + ') || S.overlay_value_missing
          : S.overlay_data_blocks_starlink_none;
        alerts.push({
          tone: 'warn',
          title: S.overlay_alert_data_blocks_differ,
          text: S['overlay_data_blocks_reason_' + blocks.reason] || S.overlay_alert_data_blocks_differ_text,
          rows: [{ label: S.overlay_data_blocks_levant, value: ltr(levantText) }, { label: S.overlay_data_blocks_starlink, value: ltr(starlinkText) }],
          footer: S.overlay_alert_data_blocks_footer,
        });
      }
      // A line in Standby is a bridge back to the package LEVANT recorded —
      // never a choice (0.10.7: the Standby reactivation picks no package).
      if (state === 'standby' && !waitingForPick) {
        alerts.push({ tone: 'warn', title: S.overlay_alert_standby, text: standbyText(res, S) });
      }
      // An open «تغيير الباقة» built on a package Starlink no longer shows:
      // its requested direction may now be the wrong one. Shown, never fixed.
      // Not when LEVANT knows the line moved because the request was carried
      // out (0.10.5): that is the request done, waiting for its Operator.
      const open = res.state === STATE.MATCHED && res.account.details ? res.account.details.open_plan_change : null;
      const liveIdentity = open?.current_plan_id ? (fixed ? (fixed.state === 'matched' ? fixed.commercial_plan_id : null) : res.providerPlan?.commercialPlanId) : (fixed ? null : livePlan);
      const expectedIdentity = open?.current_plan_id || open?.current_package;
      if (open && liveIdentity && liveIdentity !== expectedIdentity && open.execution !== 'verified') {
        alerts.push({
          tone: 'warn',
          title: S.overlay_alert_plan_request_changed,
          text: S.overlay_alert_plan_request_text,
          rows: [
            { label: S.overlay_plan_request_filed.replace('{ref}', open.reference), value: fromTo(open) },
            { label: S.overlay_plan_starlink_now, value: liveCommercialName || packageLabel(livePlan) },
          ],
        });
      }
      // Every other category Starlink names, in words — a code it does not
      // name is shown as its code, never guessed.
      const others = suspensionItems.filter((i) => i && i.kind !== 'billing').map((i) => (i.kind === 'text' ? i.text
        : i.kind === 'unknown' ? S.overlay_suspension_unknown.replace('{code}', ltr(String(i.code)))
          : S['overlay_suspension_' + i.kind])).filter(Boolean);
      if (others.length) {
        alerts.push({ tone: 'danger', title: S.overlay_alert_suspended, text: others.join('، ') });
      }
      const obligations = main.obligations;
      if (Array.isArray(obligations)) {
        for (const o of obligations) {
          const parts = [o.type ? S['overlay_obligation_' + o.type] : null, o.deadline ? S.overlay_alert_deadline.replace('{date}', ltr(o.deadline)) : null, o.restricted ? S.overlay_alert_restricted : null];
          alerts.push({ tone: o.restricted ? 'danger' : 'warn', title: S.overlay_alert_registration, text: parts.filter(Boolean).join(' — ') });
        }
      }
      const out = main.outages;
      if (Array.isArray(out)) {
        for (const o of out) alerts.push({ tone: 'warn', title: S.overlay_alert_outage, text: o.text || S.overlay_alert_outage_text });
      }
      // Out of priority data: Starlink's own alert on THIS line's dish. The
      // line stays whatever its status says; only its speed is limited.
      if (rateLimited && !waitingForPick) {
        const p = usageRead && usageRead.priority;
        alerts.push({
          tone: 'warn',
          title: S.overlay_alert_priority_exhausted,
          text: p && typeof p.usedGB === 'number'
            ? S.overlay_alert_priority_used.replace('{used}', ltr(gb(p.usedGB))).replace('{allowance}', ltr(gb(p.allowanceGB)))
            : S.overlay_alert_priority_text,
        });
      }
      const sched = main.schedule;
      if (sched && sched.stopScheduled && sched.endDate && !waitingForPick) {
        alerts.push({ tone: 'warn', title: S.overlay_alert_stop_scheduled, text: S.overlay_schedule_stop_on.replace('{date}', ltr(sched.endDate)) });
      }
      // ---- travel/roam and device-disabled (0.14.0) -----------------------
      // An active subscription never hides a current restriction or a disabled
      // device. The roam read and the dish alert each stand on their own.
      const roamDays = (r) => (r && typeof r.days_used === 'number' && typeof r.allowance_days === 'number'
        ? S.overlay_alert_travel_days.replace('{used}', ltr(String(r.days_used))).replace('{allowance}', ltr(String(r.allowance_days)))
          .replace('{remaining}', ltr(String(r.days_remaining)))
        : null);
      if (roam && !waitingForPick) {
        if (roamViolation || Number.isInteger(roam.disablement_reason)) {
          alerts.push({ tone: 'danger', title: S.overlay_alert_travel_violation, text: [S.overlay_alert_travel_violation_text, roamDays(roam)].filter(Boolean).join(' — ') });
        } else if (roamPending) {
          alerts.push({ tone: 'warn', title: S.overlay_alert_travel_pending, text: [S.overlay_alert_travel_pending_text, roamDays(roam)].filter(Boolean).join(' — ') });
        }
      }
      // Starlink's network reports the dish disabled. From a stale reading it
      // is still shown, but the staleness note below says it is not current.
      if (disablingKeys.length && !waitingForPick) {
        alerts.push({
          tone: 'danger',
          title: S.overlay_alert_device_disabled,
          text: S.overlay_alert_device_disabled_text.replace('{reasons}', ltr(disablingKeys.map((k) => k.replace(/_/g, ' ')).join('، '))),
        });
        // The contradiction a person must see (M1951): the network reports the
        // ACCOUNT disabled (`disabled_account_disabled`, alert 95 — whose
        // banner is the Travel-Registration text), from a FRESH reading, while
        // every registration is Completed and nothing suspends the account.
        // Specific to that alert: a «لا خط خدمة فعال» disable is not a
        // registration contradiction.
        if (accountDisabledAlert && telemetryFresh && registrationAllComplete && !billingSuspended && suspensionItems.length === 0 && !(roam && Number.isInteger(roam.disablement_reason))) {
          alerts.push({ tone: 'warn', title: S.overlay_alert_disabled_despite_registration, text: S.overlay_alert_disabled_despite_registration_text });
        }
        // When the disabled reading is not fresh, say so — a 72-hour-old (1359)
        // or undated dish alert is not proof of the state now. The general
        // freshness is on the device Details tab and in «تشخيص الحساب».
        if (!telemetryFresh) {
          alerts.push({ tone: 'warn', title: S.overlay_alert_telemetry_stale,
            text: telemetryStaleHours !== null
              ? S.overlay_alert_telemetry_stale_text.replace('{hours}', ltr(String(telemetryStaleHours)))
              : S.overlay_alert_telemetry_undated_text });
        }
      }
    }

    const lines = lineContext && Array.isArray(lineContext.lines) && lineContext.lines.length > 1
      ? lineContext.lines.map((l) => Object.assign(lineCard(l, S, serviceLineId), { label: lineLabel(l, S) }))
      : [];

    const levantNumber = res.state === STATE.MATCHED ? res.account.account_number : null;
    const levantName = res.state === STATE.MATCHED && res.account.details ? res.account.details.account_name : null;
    // Starlink's own name for the account, as Starlink shows it; LEVANT's
    // record has its own row.
    const providerName = snapshot && snapshot.account ? snapshot.account.account_name : null;
    const sharing = main.dataSharing;

    return {
      state: res.state,
      status: levantStatus,
      tone: levantTone,
      levantStatus,
      planSync: comparison ? comparison.state : null,
      deviceSync: device ? device.state : null,
      sync: summary ? summary.state : null,
      starlinkStatus,
      starlinkTone,
      identity: {
        title: levantNumber || acc || S.overlay_identity_unknown,
        subtitle: providerName || levantName || null,
        acc: levantNumber ? acc : null,
      },
      serviceState: !loading && !waitingForPick && state
        ? (state === 'active' && serviceDisabled ? { text: S.overlay_service_active_but_disabled, tone: 'danger' }
          : state === 'active' && serviceRestricted ? { text: S.overlay_service_active_but_restricted, tone: 'danger' }
          : { text: billingSuspended && state === 'suspended' ? S.overlay_provider_suspended_billing : S['overlay_provider_' + state], tone: STATE_TONE[state] })
        : null,
      note,
      alerts,
      lines,
      // Shown beside the «مشاركة البيانات» action: what it would change.
      dataSharing: loading || sharing === undefined ? { kind: 'loading', text: S.overlay_value_loading }
        : sharing && sharing.failed ? unreadable
        : sharing === 'off' ? { kind: 'value', text: S.overlay_data_sharing_off, tone: 'ok' }
        : sharing === 'on' ? { kind: 'value', text: S.overlay_data_sharing_on, tone: 'warn' }
        : { kind: 'missing', text: S.overlay_value_missing },
      levant: levantRows,
      provider: serviceRows.concat(deviceRows, billingRows),
      sections: [
        {
          key: 'account', titleKey: 'overlay_section_account', source: 'levant', rows: levantRows,
          // LEVANT's own card says why it has nothing, not only the chip.
          note: note || (res.state !== STATE.MATCHED && res.state !== STATE.LOADING ? levantStatus : null),
        },
        { key: 'billing', titleKey: 'overlay_section_billing', source: 'starlink', rows: billingRows, note: null },
        { key: 'service', titleKey: 'overlay_section_service', source: 'starlink', rows: serviceRows, note: null },
        { key: 'device', titleKey: 'overlay_section_device', source: 'starlink', rows: deviceRows, note: null },
      ],
    };
  }

  // ---- details ---------------------------------------------------------------

  const DETAIL_TABS = Object.freeze(['payments', 'plans', 'device', 'users', 'contact', 'orders', 'usage']);

  /** A verdict's tone, in the panel's own three: the same as every alert and badge. */
  const USAGE_TONE = Object.freeze({ green: 'ok', red: 'danger', amber: 'warn' });

  /**
   * One details tab: its rows, or why it has none. `data` is the parsed read,
   * `undefined` while loading, `{failed: true}` when it failed.
   */
  function detailsModel(tab, data, { strings: S, formatMoney, formatInstant } = {}) {
    if (data === undefined) return { state: 'loading', text: S.overlay_value_loading_long };
    if (data && data.failed) return { state: 'failed', text: S.overlay_details_failed };
    if (data && data.needsLine) return { state: 'empty', text: S.overlay_details_choose_line };
    const empty = (key) => ({ state: 'empty', text: S[key] });
    switch (tab) {
      case 'payments': {
        if (!Array.isArray(data) || data.length === 0) return empty('overlay_details_no_payments');
        return {
          state: 'table',
          columns: [S.overlay_col_date, S.overlay_col_amount, S.overlay_col_status, S.overlay_col_note],
          rows: data.map((p) => ({
            tone: p.failed ? 'danger' : 'neutral',
            cells: [p.date || '—', money(p.amount, p.currency, formatMoney) || '—', p.failed ? S.overlay_payment_failed : (p.status || '—'), p.failureReason || p.description || ''],
          })),
        };
      }
      case 'plans': {
        if (!Array.isArray(data) || data.length === 0) return empty('overlay_details_no_plans');
        // The balance an immediate change would leave behind, as Starlink
        // states it on this line's own options — never computed here.
        const unused = data.map((p) => p.unusedPriorityGB).find((x) => typeof x === 'number' && x > 0);
        const note = typeof unused === 'number'
          ? `${S.overlay_plans_note} ${S.overlay_plans_unused_priority.replace('{amount}', `${unused} GB`)}`
          : S.overlay_plans_note;
        return {
          state: 'table',
          note,
          columns: [S.overlay_col_plan, S.overlay_col_price, S.overlay_col_details],
          rows: data.map((p) => ({
            tone: p.current ? 'ok' : 'neutral',
            cells: [
              p.current ? `${p.name} — ${S.overlay_plan_current}` : p.name,
              p.price !== null && p.currency ? money(p.price, p.currency, formatMoney) : '—',
              [p.description || '', Array.isArray(p.blockSizesGB) && p.blockSizesGB.length
                ? S.overlay_plans_blocks.replace('{sizes}', p.blockSizesGB.map((s) => `${s} GB`).join(' · ')) : ''].filter(Boolean).join(' — '),
            ],
          })),
        };
      }
      case 'device': {
        const when = (iso) => (iso ? (formatInstant ? formatInstant(iso) : iso) : null);
        const pct = (n) => (typeof n === 'number' ? `${Math.round(n * 100) / 100}%` : null);
        const rows = [];
        const add = (label, value) => { if (value !== null && value !== undefined && value !== '') rows.push({ label, value: String(value) }); };
        if (data.dish) {
          add(S.overlay_dev_dish_report, when(data.dish.reportedAt));
          add(S.overlay_dev_dish_uptime, duration(data.dish.uptimeS, S));
          add(S.overlay_dev_obstruction, pct(data.dish.obstructionPct));
          add(S.overlay_dev_latency, typeof data.dish.latencyMs === 'number' ? `${Math.round(data.dish.latencyMs)} ms` : null);
          add(S.overlay_dev_drop, typeof data.dish.dropRate === 'number' ? pct(data.dish.dropRate * 100) : null);
          add(S.overlay_dev_software, data.dish.software);
          add(S.overlay_dev_alerts, data.dish.alerts.length ? data.dish.alerts.join('، ') : S.overlay_dev_no_alerts);
        }
        data.routers.forEach((r, i) => {
          const name = data.routers.length > 1 ? `${S.overlay_router} ${i + 1}` : S.overlay_router;
          add(`${name} — ${S.overlay_dev_report}`, when(r.reportedAt));
          add(`${name} — ${S.overlay_dev_uptime}`, duration(r.uptimeS, S));
          add(`${name} — ${S.overlay_dev_clients}`, r.clients);
          add(`${name} — ${S.overlay_dev_software_short}`, r.software);
          if (r.alerts.length) add(`${name} — ${S.overlay_dev_alerts}`, r.alerts.join('، '));
        });
        if (rows.length === 0) return empty('overlay_details_no_device');
        return { state: 'pairs', note: S.overlay_device_note, rows };
      }
      case 'users': {
        if (!Array.isArray(data) || data.length === 0) return empty('overlay_details_no_users');
        return {
          state: 'table',
          columns: [S.overlay_col_user, S.overlay_col_roles],
          rows: data.map((u) => ({ tone: 'neutral', cells: [u.email || '—', u.roles && u.roles.length ? u.roles.join('، ') : '—'] })),
        };
      }
      case 'contact': {
        const rows = [
          [S.overlay_field_contact_name, data.name],
          [S.overlay_field_contact_email, data.email],
          [S.overlay_field_contact_phone, data.phone],
          [S.overlay_field_service_address, data.serviceAddress],
        ].filter(([, value]) => value);
        if (rows.length === 0) return empty('overlay_details_no_contact');
        return { state: 'pairs', note: S.overlay_contact_note, rows: rows.map(([label, value]) => ({ label, value })) };
      }
      case 'orders': {
        if (!data || !data.count) return empty('overlay_details_no_orders');
        return { state: 'pairs', note: S.overlay_orders_note, rows: [{ label: S.overlay_orders_count, value: String(data.count) }] };
      }
      case 'usage': {
        // «تحليل الاستهلاك»: the analysis `OPS_USAGE_ANALYSIS.analyze()` made
        // from this read's usage document. Drawn here, decided there.
        if (!data || !data.metrics) return { state: 'failed', text: S.overlay_details_failed };
        const A = globalThis.OPS_USAGE_ANALYSIS;
        const months = S.usage_month_names;
        const m = data.metrics;
        const value = (n) => A.gb(n) || '—';
        const range = (c) => `${String(c.start).slice(0, 10)} → ${String(c.end).slice(0, 10)}`;
        const pairs = [
          { label: S.usage_metric_recent_avg, value: value(m.recentAvgGB) },
          { label: S.usage_metric_recent_max, value: value(m.recentMaxGB) },
          { label: S.usage_metric_window_avg, value: value(m.windowAvgGB) },
          { label: S.usage_metric_window_max, value: value(m.windowMaxGB) },
          { label: S.usage_metric_high_cycles, value: String(m.highCycles) },
          { label: S.usage_metric_trend, value: m.trend ? S['usage_trend_' + m.trend] : '—' },
        ];
        if (data.missingMonths.length) {
          pairs.push({ label: S.usage_report_missing, value: data.missingMonths.map((n) => months[n - 1]).join('، ') });
        }
        if (data.running) pairs.push({ label: S.usage_report_running, value: range(data.running) });
        return {
          state: 'analysis',
          note: `${S.usage_report_window(data.window.year, months[data.window.firstMonth - 1], months[data.window.lastMonth - 1])}. ${S.usage_details_note}`,
          verdict: {
            tone: USAGE_TONE[data.verdict] || 'warn',
            title: S['usage_verdict_' + data.verdict],
            reason: S['usage_reason_' + data.reason],
          },
          columns: [S.usage_col_cycle, S.usage_col_range, S.usage_col_usage],
          rows: data.cycles.map((c) => ({
            tone: c.high ? 'danger' : 'neutral',
            cells: [
              S.usage_cycle_label(months[c.month - 1]) + (c.serviceStartedMidCycle ? ` — ${S.usage_note_started_mid_cycle}` : ''),
              range(c),
              c.totalGB === null ? S.usage_value_missing : value(c.totalGB),
            ],
          })),
          empty: data.cycles.length === 0 ? S.usage_no_cycles : null,
          pairs,
        };
      }
      default:
        return { state: 'empty', text: S.overlay_value_missing };
    }
  }

  globalThis.OPS_WORKSPACE_MODEL = {
    STATE,
    DETAIL_TABS,
    resolution,
    blocksWrites,
    planComparison,
    deviceComparison,
    syncSummary,
    providerState,
    providerDay,
    lineCard,
    lineLabel,
    viewModel,
    detailsModel,
  };
})();
