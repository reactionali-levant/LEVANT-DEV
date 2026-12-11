/*
 * What Starlink says about an account, beyond the sync snapshot — read for
 * LEVANT's workspace and shaped for people, never for LEVANT's records.
 *
 * ## Reads only, through one door per read
 *
 * Every function here is handed a GET function (`read`) and nothing else; no
 * request is built or sent here, so nothing in this file can write to a
 * customer's line. The one provider read that is not a GET — Starlink's
 * device telemetry CACHE query, see `telemetry()` — is sent by ops.js through
 * its own fixed door; this file only names the devices and reads the answer.
 * `createReader(get)` is the GET door for ONE read of the page:
 * the same URL asked twice in one read is fetched once and shared (the
 * logins, the line document, the account's contacts are each needed by more
 * than one card). A new read makes a new reader — nothing here outlives an
 * account switch.
 *
 * ## Shaped, not trusted
 *
 * Each parser takes the provider's raw answer and returns only the fields the
 * workspace shows, typed and bounded; anything else is dropped. A field the
 * provider did not return is null, never guessed. Personal and payment data
 * is narrowed here, before any surface sees it: a payment method is PRESENT
 * or NOT — no card type, digits or holder — and a payment row carries no
 * customer name, email, phone, card or processor id.
 *
 * Endpoints and shapes are the ones Starlink's own pages read, observed on
 * the live site (2026-10-02/03), field by field against what Starlink's own
 * screens printed from them. Executed under Node by
 * `tests/Support/ops-provider-reads.mjs`.
 */
(() => {
  const URLS = Object.freeze({
    billingCycle: '/api/webagg/v1/public/subscriptions/query?limit=1',
    balances: '/api/webagg/v1/public/billing/payable-balances',
    paymentMethod: '/api/webagg/v1/payment-method/default',
    obligations: '/api/accounts/v1/accounts/customer-details/obligations',
    suspensions: (acc) => `/api/accounts/v1/accounts/${encodeURIComponent(acc)}/active-suspension-categories`,
    account: (acc) => `/api/accounts/v2/accounts?accountNumber=${encodeURIComponent(acc)}`,
    usage: (acc, sl) => `/api/telemetryagg/v1/data-usage/account/${encodeURIComponent(acc)}/service-line/${encodeURIComponent(sl)}/annotated`,
    outages: '/api/webagg/v1/public/outages',
    payments: (acc) => `/api/webagg/v1/public/payments/account/${encodeURIComponent(acc)}?limit=10&page=0&orderByDesc=true`,
    changeOptions: (sl) => `/api/webagg/v1/public/subscriptions/change-options/${encodeURIComponent(sl)}`,
    contacts: '/api/webagg/v3/accounts/contacts?page=0&limit=100',
    currentUser: '/api/auth/v1/current-user',
    orders: '/api/webagg/v1/public/orders/customer-account',
    roamRestriction: (sl) => `/api/accounts/v1/public/roam-restriction/${encodeURIComponent(sl)}`,
  });

  /**
   * One read's GET door: identical URLs share one request, failures included
   * (a second card does not re-ask what just failed). Fresh per read.
   */
  function createReader(get) {
    const cache = new Map();
    return (url) => {
      if (!cache.has(url)) cache.set(url, Promise.resolve().then(() => get(url)));
      return cache.get(url);
    };
  }

  const content = (payload) => (payload && typeof payload === 'object' && 'content' in payload ? payload.content : undefined);
  const text = (value, max = 255) => {
    if (typeof value !== 'string') return null;
    const trimmed = value.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
    return trimmed === '' || trimmed.length > max ? null : trimmed;
  };
  const number = (value) => (typeof value === 'number' && Number.isFinite(value) ? value : null);
  const currency = (value) => (typeof value === 'string' && /^[A-Z]{3}$/.test(value.trim()) ? value.trim() : null);
  const flag = (value) => (typeof value === 'boolean' ? value : null);
  /** A provider date as written — its day — never moved by a time zone. */
  const day = (value) => {
    if (typeof value !== 'string') return null;
    const match = /^(\d{4}-\d{2}-\d{2})/.exec(value.trim());
    return match ? match[1] : null;
  };
  /** A provider instant as an ISO string, or null. */
  const instant = (value) => {
    if (typeof value !== 'string' || value.trim() === '') return null;
    const ms = Date.parse(/[zZ]|[+-]\d{2}:?\d{2}$/.test(value) ? value : value + 'Z');
    return Number.isNaN(ms) ? null : new Date(ms).toISOString();
  };
  const previousDay = (isoDay) => {
    if (!isoDay) return null;
    const d = new Date(isoDay + 'T00:00:00Z');
    d.setUTCDate(d.getUTCDate() - 1);
    return d.toISOString().slice(0, 10);
  };

  // ---- account-wide, main view ---------------------------------------------

  /**
   * The current billing cycle Starlink publishes: it starts on
   * `previousDueDate` (the payment for it is due that day) and ends the day
   * before `nextDueDate`. Starlink's Billing page says the same: "your billing
   * period is September 13 – October 12, payment due September 13". The
   * document is scoped by the session's selected account; one naming another
   * account says nothing about this one.
   */
  function billingCycle(payload, acc = null) {
    const raw = content(payload);
    const c = Array.isArray(raw) ? raw[0] : raw && Array.isArray(raw.results) ? raw.results[0] : raw;
    if (!c || typeof c !== 'object') return null;
    const owner = text(c.customerAccountId, 64);
    if (acc && owner && owner.toUpperCase() !== String(acc).toUpperCase()) return null;
    const start = day(c.previousDueDate);
    const next = day(c.nextDueDate);
    const billingDay = Number.isInteger(c.billingDayOfMonth) && c.billingDayOfMonth >= 1 && c.billingDayOfMonth <= 31 ? c.billingDayOfMonth : null;
    // A cycle whose end is not after its start is not a cycle — a terminated
    // account was seen publishing a start that kept rolling with no end.
    const valid = start && next && next > start;
    return {
      start: valid ? start : null,
      end: valid ? previousDay(next) : null,
      paymentDue: valid ? start : null,
      billingDay,
    };
  }

  /** What is owed now, per currency. Empty when Starlink lists nothing. */
  function balances(payload) {
    const c = content(payload);
    const list = c && Array.isArray(c.balances) ? c.balances : null;
    if (!list) return null;
    return list
      .map((b) => (b && typeof b === 'object' ? { amount: number(b.dueAmount), currency: currency(b.isoCurrencyCode) } : null))
      .filter((b) => b && b.amount !== null && b.currency);
  }

  /** PRESENT or NOT — nothing about the method itself ever leaves here. */
  function paymentMethodPresent(payload) {
    if (payload === null || payload === undefined) return null;
    const c = content(payload);
    if (c === undefined) return null;
    return Boolean(c && typeof c === 'object' && Object.keys(c).length > 0);
  }

  /**
   * Starlink's suspension categories, by the NUMBERS its own client compares
   * (read from Starlink's code, 2026-10-04): 1 past-due billing, 2 KYC,
   * 3 manual, 4 an unsigned letter of authorisation; 0 is the enum's default
   * (no suspension), and -1 an internal one. Starlink's «Your service has
   * been disabled due to a billing issue» banner is exactly `includes(1)` on
   * this read — so the read answers numbers, and only a number is named. Any
   * other number is shown as its code, never named.
   */
  const SUSPENSION_KINDS = Object.freeze({ 1: 'billing', 2: 'kyc', 3: 'manual', 4: 'loa' });

  /**
   * Why Starlink is holding the account back, as it states it:
   * `[{kind, code, text}]` — `kind` one of billing / kyc / manual / loa from
   * the category's number, `unknown` for a number it does not name, `text`
   * for a string or object Starlink described itself (never classified: a
   * word is not the field the banner reads). The
   * numbers used to be dropped here, which is why a billing suspension read
   * only «Suspended». Nothing is derived from the service status.
   */
  function suspensions(payload) {
    const c = content(payload);
    const list = c && Array.isArray(c.activeSuspensionCategories) ? c.activeSuspensionCategories : null;
    if (!list) return null;
    const out = [];
    for (const item of list) {
      if (Number.isInteger(item)) {
        if (item === 0) continue;
        out.push({ kind: SUSPENSION_KINDS[item] || 'unknown', code: item, text: null });
      } else if (typeof item === 'string') {
        const said = text(item);
        if (said) out.push({ kind: 'text', code: null, text: said });
      } else if (item && typeof item === 'object') {
        const said = text(item.description) || text(item.name) || text(item.displayName) || text(item.category);
        if (said) out.push({ kind: 'text', code: null, text: said });
      }
    }
    return out;
  }

  /** Starlink holds the account for an unpaid bill — its own banner's test. */
  const billingSuspended = (items) => Array.isArray(items) && items.some((i) => i && i.kind === 'billing');

  /**
   * The account's data-sharing setting: `on` (100), `off` (200), or null. The
   * same value the «مشاركة البيانات» action reads before it changes it
   * (100 → 200) — shown so the employee need not press it to find out.
   */
  function dataSharing(payload) {
    const c = content(payload);
    let pref = c && typeof c === 'object' ? c.dataSharingPreference : undefined;
    if (pref == null && c && Array.isArray(c.results)) {
      const hit = c.results.find((r) => r && r.dataSharingPreference != null);
      if (hit) pref = hit.dataSharingPreference;
    }
    const n = Number(pref);
    if (pref == null || !Number.isFinite(n)) return null;
    return n === 200 ? 'off' : n === 100 ? 'on' : null;
  }

  /**
   * What Starlink requires of the account before a deadline — a registration
   * for travel use, for example — kept only while it still needs attention.
   * Read only: submitting one is not something LEVANT does.
   *
   * The requirement's TYPE is a number; Starlink's Settings page printed
   * type 2 as "Travel" beside the very row this was read from, and that is
   * the only type named here. Another number is shown without a name rather
   * than given a guessed one.
   */
  const OBLIGATION_TYPE = Object.freeze({ 2: 'travel' });
  const OBLIGATION_DONE = new Set(['verified', 'approved', 'accepted', 'complete', 'completed', 'satisfied', 'notrequired', 'exempt']);
  function obligations(payload) {
    const c = content(payload);
    const list = Array.isArray(c) ? c : null;
    if (!list) return null;
    return list
      .filter((o) => o && typeof o === 'object')
      .map((o) => {
        const config = o.configuration && typeof o.configuration === 'object' ? o.configuration : null;
        return {
          state: text(o.verificationState, 40),
          type: config && Object.prototype.hasOwnProperty.call(OBLIGATION_TYPE, config.configurationType) ? OBLIGATION_TYPE[config.configurationType] : null,
          deadline: day(o.verificationDeadlineDate),
          restricted: o.isRestricted === true,
        };
      })
      .filter((o) => o.restricted || (o.state !== null && !OBLIGATION_DONE.has(o.state.toLowerCase().replace(/[\s_-]/g, ''))))
      .slice(0, 5);
  }

  /**
   * EVERY registration/verification obligation Starlink reports, kept whole —
   * including the completed ones the attention list above drops. The
   * comprehensive diagnostic needs the completed row too, because a completed
   * registration beside a device the network is disabling is exactly the
   * contradiction a person must see (M1951, 2026-10-28: registration Completed,
   * dish alert `disabled_account_disabled`). The TYPE stays the number Starlink
   * sends (2 is Travel on its own Settings page); `stateChangeReason` is kept
   * when Starlink gives one. `done` is whether the state is a settled one, by
   * the same enum the attention list uses.
   */
  function allObligations(payload) {
    const c = content(payload);
    if (!Array.isArray(c)) return null;
    return c.filter((o) => o && typeof o === 'object').slice(0, 10).map((o) => {
      const config = o.configuration && typeof o.configuration === 'object' ? o.configuration : null;
      const state = text(o.verificationState, 40);
      return {
        state,
        state_change_reason: text(o.stateChangeReason, 120),
        type: config && Number.isInteger(config.configurationType) ? config.configurationType : null,
        region: config ? text(config.regionCode, 20) : null,
        deadline: day(o.verificationDeadlineDate),
        expiry: day(o.verificationExpiryDate),
        restricted: o.isRestricted === true,
        done: state !== null && OBLIGATION_DONE.has(state.toLowerCase().replace(/[\s_-]/g, '')),
      };
    });
  }

  /**
   * The travel/roam restriction Starlink reports for one service line, kept
   * whole for diagnosis — never reduced to a single word. `content` null means
   * Starlink reported NO restriction (M1951), which is not a failure. `result`
   * is Starlink's own enum (`PendingRoamRestriction`, `ViolatingRoamRestriction`,
   * …), `notificationType` its own (`PendingTravelAllowance`, …), and
   * `disablement_reason` the integer it sends when the line is actually held
   * back (1 on a violating line, 2026-10-28). `days_remaining` is derived from
   * what was reported and may be negative (an over-use); never invented when
   * the allowance was not reported.
   */
  function roamRestriction(payload) {
    const c = content(payload);
    if (!c || typeof c !== 'object') return null;
    const used = number(c.travelAllowanceDaysUsed);
    const allowance = number(c.internationalTravelAllowanceDays);
    return {
      result: text(c.result, 60),
      notification_type: text(c.notificationType, 60),
      region: typeof c.currentRegionCode === 'string' && /^[A-Za-z]{2}$/.test(c.currentRegionCode.trim()) ? c.currentRegionCode.trim().toUpperCase() : null,
      days_used: used,
      allowance_days: allowance,
      days_remaining: used !== null && allowance !== null ? allowance - used : null,
      regulatory_limit_days: number(c.regulatoryRestrictionLimitDays),
      check_again_in_days: number(c.checkAgainInDays),
      disablement_reason: Number.isInteger(c.disablementReason) ? c.disablementReason : null,
    };
  }

  /**
   * Data used in the CURRENT billing cycle, as Starlink's "Total Data Usage"
   * card reads it: the cycle that holds `now` in `billingCyclesAnnotated`,
   * its `totalAmountGB`.
   *
   * PRIORITY data — the allowance a capped plan includes — is two provider
   * fields, both in GB, read as Starlink's own card prints them (live,
   * 2026-10-03, a Roam 100 GB line): the plan's `servicePlan.usageLimitGB`
   * (100 → «100 GB Included»; 0 on an unlimited plan, which has no priority
   * allowance and gets none here) and the cycle's summary lines of type 6
   * («Included»: 100 used). Type 1 lines are «Unlimited» — on that line the
   * low-speed data after the allowance ran out, on an unlimited plan the
   * plan's own data — and are never counted as priority. Nothing is
   * subtracted: "remaining" is not a field Starlink sends.
   *
   * `overageProductSummaryLine` is NOT the plan's usage: on an unlimited
   * account it was Ocean Mode (an add-on for international waters) reading
   * 0 GB while the plan had used 696 GB. It is read only for that add-on:
   * its own name, whether it is on, and its price per GB.
   */
  function usage(payload, now = Date.now()) {
    const c = content(payload);
    if (!c || typeof c !== 'object') return null;
    const cycles = Array.isArray(c.billingCyclesAnnotated) ? c.billingCyclesAnnotated.filter((x) => x && typeof x === 'object') : [];
    const inCycle = (x) => {
      const start = Date.parse(x.startDate);
      const end = Date.parse(x.endDate);
      return !Number.isNaN(start) && !Number.isNaN(end) && start <= now && now < end;
    };
    const cycle = cycles.find(inCycle) || null;
    const lines = cycle && Array.isArray(cycle.dataUsageSummaryLines) ? cycle.dataUsageSummaryLines.filter((l) => l && typeof l === 'object') : [];
    const used = cycle ? number(cycle.totalAmountGB) : null;
    const plan = c.servicePlan && typeof c.servicePlan === 'object' ? c.servicePlan : null;
    const allowance = plan ? number(plan.usageLimitGB) : null;
    const included = lines.filter((l) => l.summaryLineType === 6).map((l) => number(l.consumedAmountGB));
    const extra = c.overageProductSummaryLine && typeof c.overageProductSummaryLine === 'object' ? c.overageProductSummaryLine : null;
    return {
      usedGB: used !== null && used >= 0 ? used : null,
      priority: allowance !== null && allowance > 0 ? {
        allowanceGB: allowance,
        usedGB: included.length > 0 && included.every((x) => x !== null && x >= 0) ? included.reduce((a, b) => a + b, 0) : null,
      } : null,
      extra: extra ? {
        name: text(extra.name, 80),
        on: flag(extra.isOptedIntoOverage),
        pricePerGB: number(extra.pricePerGB),
        currency: currency(extra.isoCurrencyCode),
      } : null,
    };
  }

  /**
   * Every billing cycle in the same usage document, for «تحليل الاستهلاك» —
   * the history `usage()` above reads one cycle of.
   *
   * Each `billingCyclesAnnotated` row is one Starlink BILLING CYCLE: `startDate`
   * to `endDate`, the end exclusive (observed `03 Jan 00:00 UTC → 03 Feb 00:00
   * UTC`) — not a calendar month. `totalAmountGB` is already GB, the same field
   * Starlink's "Total Data Usage" card prints, and is taken as it is: a value
   * that is not a finite, non-negative number is null — missing — never zero.
   * `serviceStartedMidCycle` is the plan line becoming active after the cycle
   * began (`activeFrom` later than `startDate`); it says nothing about whether
   * the cycle is over, which only its end against the clock decides.
   *
   * A row with unreadable bounds is dropped. Two rows for the same bounds are
   * one cycle: the same total once, different totals as missing — a figure
   * Starlink stated twice two ways is not one to recommend on.
   *
   * The document names no account and no line; it is the line's because of the
   * URL it was read from (`URLS.usage(acc, sl)`), which is the caller's to keep.
   */
  function usageCycles(payload) {
    const c = content(payload);
    if (!c || typeof c !== 'object' || !Array.isArray(c.billingCyclesAnnotated)) return null;
    const byBounds = new Map();
    for (const row of c.billingCyclesAnnotated) {
      if (!row || typeof row !== 'object') continue;
      const start = instant(row.startDate);
      const end = instant(row.endDate);
      if (!start || !end || Date.parse(end) <= Date.parse(start)) continue;
      const total = number(row.totalAmountGB);
      const startMs = Date.parse(start);
      const startedLate = (Array.isArray(row.dataUsageSummaryLines) ? row.dataUsageSummaryLines : []).some((line) => {
        const from = line && typeof line === 'object' ? instant(line.activeFrom) : null;
        return from !== null && Date.parse(from) > startMs;
      });
      const cycle = {
        start,
        end,
        startMs,
        endMs: Date.parse(end),
        totalGB: total !== null && total >= 0 ? total : null,
        serviceStartedMidCycle: startedLate,
      };
      const key = start + '|' + end;
      const seen = byBounds.get(key);
      if (!seen) {
        byBounds.set(key, cycle);
      } else if (seen.totalGB !== cycle.totalGB) {
        seen.totalGB = null;
      }
    }
    return [...byBounds.values()].sort((a, b) => a.startMs - b.startMs);
  }

  // ---- one line, main view -------------------------------------------------

  /** The list entry of one line — the same document Starlink's Home reads. */
  const lineEntry = (lines, sl) => (Array.isArray(lines) ? lines.find((l) => l && l.serviceLineNumber === sl) || null : null);

  /**
   * Which devices of this line Starlink's telemetry knows them by: the dish
   * as `ut` + its terminal id, each router as `Router-` + its id — the ids
   * Starlink's own device page queries with. Only the line's one selected
   * terminal; two active terminals name no device.
   *
   * The list's own `lastConnected` is NOT read: on the live account it said
   * 2025-08-20 for a dish that was online, 15 hours up, that morning.
   */
  const UT_ID = /^[0-9a-f]{8}-[0-9a-f]{8}-[0-9a-f]{8}$/i;
  const RATE_LIMITED = 'data_overage_rate_limited';
  const ROUTER_ID = /^[0-9A-F]{16,32}$/i;
  function telemetryDevices(entry) {
    if (!entry || typeof entry !== 'object') return null;
    const terminals = Array.isArray(entry.userTerminals) ? entry.userTerminals.filter((t) => t && typeof t === 'object') : [];
    const active = terminals.filter((t) => t.active === true);
    const selected = terminals.length === 1 ? terminals[0] : active.length === 1 ? active[0] : null;
    if (!selected || typeof selected.userTerminalId !== 'string' || !UT_ID.test(selected.userTerminalId)) return null;
    const routers = (Array.isArray(selected.routers) ? selected.routers : [])
      .map((r) => (r && typeof r.routerId === 'string' && ROUTER_ID.test(r.routerId) ? 'Router-' + r.routerId : null))
      .filter(Boolean)
      .slice(0, 4);
    return { dish: 'ut' + selected.userTerminalId, routers };
  }

  /**
   * The devices' latest telemetry, from Starlink's telemetry CACHE — the same
   * query its device page makes (`POST /api/device-data/cache/v1/telemetry/external`
   * with `{filters: [{operator: 'in', field: 'DeviceId', value: [...]}]}`).
   * Observed 2026-10-03: the body is a filter and nothing else, the path is a
   * cache, the answer is telemetry columns, and Starlink's page sends it on its
   * own whenever a device is shown. That is a read. Starlink's device COMMAND
   * channel (its `Device` RPC, which carries reboot and stow too) is never
   * used, so Starlink's alignment reading — which arrives only there — is not
   * shown.
   *
   * Columnar: `columnNamesByDeviceType` names each row's columns by its
   * first cell (`u` dish, `r` router). `reportedAt` is when Starlink last
   * heard from the device — not a verdict that it is online now.
   *
   * `rateLimited` is Starlink's own alert on the dish, named in the answer's
   * enum as `data_overage_rate_limited` — the one behind "Starlink is rate
   * limited as it is out of priority data." on its device page (live,
   * 2026-10-03, code 97; gone within a minute of a change to an unlimited
   * plan). Matched by that NAME from the enum the answer carries, never by
   * number or by wording. True or false only when the dish's alert list was
   * read; otherwise null. It says nothing about the service being active.
   */
  function telemetry(payload, devices) {
    const data = payload && typeof payload === 'object' && payload.data && typeof payload.data === 'object' ? payload.data : null;
    const columns = data && data.columnNamesByDeviceType && typeof data.columnNamesByDeviceType === 'object' ? data.columnNamesByDeviceType : null;
    if (!data || !columns || !Array.isArray(data.values) || !devices) return null;
    const alertNames = payload.metadata && payload.metadata.enums && payload.metadata.enums.AlertsByDeviceType
      ? payload.metadata.enums.AlertsByDeviceType : {};
    const rows = data.values.filter(Array.isArray).map((row) => {
      const names = Array.isArray(columns[row[0]]) ? columns[row[0]] : [];
      const cell = (name) => { const i = names.indexOf(name); return i < 0 ? undefined : row[i]; };
      return { type: row[0], cell };
    });
    const reportedAt = (ns) => (typeof ns === 'number' && Number.isFinite(ns) && ns > 0 ? new Date(Math.floor(ns / 1e6)).toISOString() : null);
    const alertCodes = (type, list) => (Array.isArray(list) ? list : [])
      .map((code) => {
        const names = alertNames[type] && typeof alertNames[type] === 'object' ? alertNames[type] : {};
        return text(names[String(code)], 60);
      })
      .filter(Boolean);
    const alerts = (type, list) => alertCodes(type, list).map((name) => name.replace(/_/g, ' '));
    const dishRow = rows.find((r) => r.type === 'u' && r.cell('DeviceId') === devices.dish) || null;
    return {
      dish: dishRow ? {
        reportedAt: reportedAt(dishRow.cell('UtcTimestampNs')),
        uptimeS: number(dishRow.cell('Uptime')),
        obstructionPct: number(dishRow.cell('ObstructionPercentTime')),
        latencyMs: number(dishRow.cell('PingLatencyMsAvg')),
        dropRate: number(dishRow.cell('PingDropRateAvg')),
        software: text(dishRow.cell('RunningSoftwareVersion'), 60),
        alerts: alerts('u', dishRow.cell('ActiveAlerts')),
        // The raw alert NAMES (`disabled_account_disabled`, …), additional to
        // the spaced `alerts` above, so a consumer can match Starlink's
        // `disabled_*` family that means the network is holding the dish —
        // M1951's alert 95 — rather than re-space and guess. Empty list when
        // read and empty; omitted (null) when the list was not readable.
        alertKeys: Array.isArray(dishRow.cell('ActiveAlerts')) ? alertCodes('u', dishRow.cell('ActiveAlerts')) : null,
        // A list read with no names to read it by says nothing either way.
        rateLimited: Array.isArray(dishRow.cell('ActiveAlerts')) && alertNames.u && typeof alertNames.u === 'object'
          ? alertCodes('u', dishRow.cell('ActiveAlerts')).includes(RATE_LIMITED) : null,
      } : null,
      routers: devices.routers.map((id) => {
        const r = rows.find((x) => x.type === 'r' && x.cell('DeviceId') === id);
        return r ? {
          reportedAt: reportedAt(r.cell('UtcTimestampNs')),
          uptimeS: number(r.cell('WifiUptimeS')),
          clients: number(r.cell('Clients')),
          software: text(r.cell('WifiSoftwareVersion'), 60),
          alerts: alerts('r', r.cell('ActiveAlerts')),
        } : null;
      }).filter(Boolean),
    };
  }

  /**
   * A stop Starlink has scheduled, and what Starlink says can be done next.
   * A line still active with an end date has a stop scheduled; an inactive
   * one has ended. Display only — every action re-checks for itself.
   */
  function schedule(entry, now = Date.now()) {
    if (!entry || typeof entry !== 'object') return null;
    const sub = entry.subscription && typeof entry.subscription === 'object' ? entry.subscription : null;
    const endDate = sub ? day(sub.endDate) : null;
    const endMs = endDate ? Date.parse(endDate + 'T00:00:00Z') : null;
    return {
      endDate,
      stopScheduled: Boolean(endDate && sub.active === true && endMs >= now - 86400000),
      ended: Boolean(endDate && sub.active === false),
      canPause: flag(entry.canPauseService),
      canResume: sub ? flag(sub.canResumeService) : null,
      canChangePlan: sub ? flag(sub.canChangeService) : null,
    };
  }

  /** The address the line is installed at, as Starlink formats it. */
  const serviceAddress = (entry) => (entry && entry.serviceAddress ? text(entry.serviceAddress.formattedAddress, 300) : null);

  // ---- details --------------------------------------------------------------

  /**
   * Payments, newest first: when, how much, and how it went. Never who paid,
   * with what card, or the processor's reference.
   */
  function payments(payload) {
    const c = content(payload);
    const list = c && Array.isArray(c.results) ? c.results : null;
    if (!list) return null;
    return list.slice(0, 50).filter((p) => p && typeof p === 'object').map((p) => ({
      date: day(p.paymentDate) || day(p.paidDate),
      amount: number(p.amount),
      currency: currency(p.isoCurrencyCode),
      status: text(p.status, 40),
      failed: flag(p.failed),
      failureReason: text(p.failureReason, 200) || text(p.granularFailureReason, 200),
      description: text(p.description, 120),
    }));
  }

  /**
   * The plans Starlink offers this line, and the price Starlink shows for
   * each — shown, never chosen here («تغيير الباقة» is its own action).
   * Standby is not a plan to sell and is left out — by the product's own
   * `isStandby`, never its id (0.10.7: the `gr-` catalogue's Standby product
   * is not `cy-standby-mode`).
   *
   * The price is `customerFacingPrice` in the product's own currency — the
   * «€95» Starlink's plan page prints. `price` (79.83 beside it on the live
   * account) excludes tax and is a different number, so it is never a
   * fallback; neither is another product's currency.
   */
  function plans(payload) {
    const c = content(payload);
    if (!c || !Array.isArray(c.changeOptions)) return null;
    const current = c.currentProduct && typeof c.currentProduct === 'object' ? c.currentProduct : null;
    const currentId = current && typeof current.productId === 'string' ? current.productId : null;
    return c.changeOptions
      .filter((o) => o && o.productResponse && typeof o.productResponse.productId === 'string'
        && o.productResponse.isStandby !== true)
      .map((o) => {
        const product = o.productResponse;
        const blocks = dataBlockProductsOf(product);
        // What an IMMEDIATE change leaves behind on a line with priority data
        // (M2049, 2026-10-31: 411.29 GB on every immediate option, none on
        // a next-cycle one). Starlink's help centre: unused priority data is
        // not carried over by an immediate change (article f68a15d0).
        const immediate = Array.isArray(o.variants) ? o.variants.find((x) => x && x.effectiveTimestamp === null) : null;
        const unused = immediate ? number(immediate.unusedDataAmount) : null;
        return {
          productId: product.productId,
          name: text(product.name) || text(product.orderButton) || product.productId,
          description: text(product.description, 300),
          price: number(product.customerFacingPrice),
          currency: currency(product.isoCurrencyCode),
          current: product.productId === currentId,
          blockSizesGB: blocks ? blocks.recurring.map((b) => b.sizeGB).filter((s) => s !== null) : [],
          unusedPriorityGB: unused !== null && unused > 0 ? Math.round(unused / 1e7) / 100 : null,
        };
      });
  }

  /**
   * A Priority product's block catalogue (`dataBlockProducts`): its recurring
   * 50 GB / 500 GB blocks and its one-time top-up — ids and sizes only, never
   * the prices beside them. Null for a product that sells no blocks.
   */
  function dataBlockProductsOf(product) {
    const d = product && product.dataBlockProducts;
    if (!d || typeof d !== 'object') return null;
    const id = (v) => (typeof v === 'string' && /^[a-z]{2}-[a-z0-9][a-z0-9-]{0,124}$/.test(v) ? v : null);
    const size = (bytes) => (Number.isSafeInteger(bytes) && bytes > 0 && bytes % 1e9 === 0 ? bytes / 1e9 : null);
    const entry = (b) => (b && typeof b === 'object' && id(b.productId) ? { productId: b.productId, bytes: Number.isSafeInteger(b.dataAmount) ? b.dataAmount : null, sizeGB: size(b.dataAmount) } : null);
    return {
      baseProductId: id(d.subscriptionProductId),
      recurring: (Array.isArray(d.recurringTopUpProducts) ? d.recurringTopUpProducts : []).slice(0, 8).map(entry).filter(Boolean),
      topUp: entry(d.overageTopUpProduct),
    };
  }

  /**
   * Bounded read-only product facts for LEVANT's admin catalogue: every plan
   * offered, and a Priority plan's blocks beside it with their size and role
   * — evidence for whoever classifies them; LEVANT types only ids it knows.
   */
  function catalogProducts(payload) {
    const offers = plans(payload);
    if (!offers) return null;
    const c = content(payload);
    const products = offers.map((offer) => ({
      productId: offer.productId,
      name: offer.name,
      description: offer.description,
      currency: offer.currency,
    }));
    const seen = new Set(products.map((p) => p.productId));
    const add = (entry, role) => {
      if (entry && !seen.has(entry.productId)) {
        seen.add(entry.productId);
        products.push({ productId: entry.productId, name: null, description: null, currency: null, dataAmountBytes: entry.bytes, dataRole: role });
      }
    };
    const responses = [c.currentProduct].concat(c.changeOptions.map((o) => o && o.productResponse));
    for (const response of responses) {
      const blocks = dataBlockProductsOf(response);
      if (!blocks) continue;
      const base = products.find((p) => p.productId === blocks.baseProductId);
      if (base) base.dataRole = 'base';
      blocks.recurring.forEach((b) => add(b, 'recurring_block'));
      add(blocks.topUp, 'top_up');
    }
    return products.slice(0, 32);
  }

  /**
   * The people on the account and their roles. The account's contacts list —
   * the same read the billing mailboxes come from — gives each user's email
   * and role NUMBERS. Starlink's Settings page printed 1001 as "Admin" and
   * 1004 as "Billing" for the users this was read from; those two are named,
   * any other number is shown as the number.
   */
  const ROLE_NAME = Object.freeze({ 1001: 'Admin', 1004: 'Billing' });
  async function users(read) {
    const c = content(await read(URLS.contacts));
    const list = c && Array.isArray(c.results) ? c.results : null;
    if (!list) return null;
    return list.slice(0, 50).filter((u) => u && typeof u === 'object').map((u) => ({
      email: text(u.email, 254),
      roles: (Array.isArray(u.roles) ? u.roles : [])
        .filter((r) => Number.isInteger(r))
        .map((r) => (Object.prototype.hasOwnProperty.call(ROLE_NAME, r) ? ROLE_NAME[r] : String(r))),
    })).filter((u) => u.email);
  }

  /**
   * The profile Starlink shows in Settings — the signed-in user's name, email
   * and phone — and the address the line is installed at. Personal data,
   * read when the employee opens the tab and never kept beyond it. The
   * shipping address is not read: Starlink fetches it with a POST query
   * nobody has shown to be read-only, and the service address answers the
   * question an employee asks.
   */
  async function contact(read, entry) {
    const c = content(await read(URLS.currentUser));
    const user = c && typeof c === 'object' ? c : null;
    return {
      name: user ? text(user.name, 255) : null,
      email: user ? text(user.email, 254) : null,
      phone: user ? text(user.phoneNumber, 40) : null,
      serviceAddress: serviceAddress(entry),
    };
  }

  /**
   * How many orders the account has. Only the count: the account this was
   * observed on had none, so the fields of an order have never been seen,
   * and a guessed field name shows a confident «—». The orders themselves
   * are one click away on Starlink's own Orders page.
   */
  function orders(payload) {
    const c = content(payload);
    if (!c || typeof c !== 'object' || !Array.isArray(c.results)) return null;
    const total = Number.isInteger(c.totalCount) && c.totalCount >= c.results.length ? c.totalCount : c.results.length;
    return { count: total };
  }

  /**
   * Starlink's own outage notices for this account. Observed only as `null`
   * (none); a notice is never dropped for a shape not yet seen — one with no
   * readable text is still an outage, shown without its words.
   */
  function outages(payload) {
    const c = content(payload);
    if (c === null || c === undefined) return c === null ? [] : null;
    const list = Array.isArray(c) ? c : c && Array.isArray(c.outages) ? c.outages : c && typeof c === 'object' ? [c] : null;
    if (!list) return null;
    return list.slice(0, 5).filter((o) => o && typeof o === 'object').map((o) => ({
      text: text(o.message, 300) || text(o.description, 300) || text(o.title, 200) || text(o.cause, 200),
    }));
  }

  globalThis.OPS_PROVIDER_READS = {
    URLS,
    createReader,
    billingCycle,
    balances,
    paymentMethodPresent,
    suspensions,
    billingSuspended,
    dataSharing,
    obligations,
    allObligations,
    roamRestriction,
    usage,
    usageCycles,
    users,
    contact,
    telemetryDevices,
    telemetry,
    lineEntry,
    schedule,
    serviceAddress,
    payments,
    plans,
    dataBlockProductsOf,
    catalogProducts,
    orders,
    outages,
    day,
    instant,
  };
})();
