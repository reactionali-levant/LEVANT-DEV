/*
 * LEVANT's workspace on a Starlink account page: when it reads, what it
 * reads, and when a read is final.
 *
 * ## Why the first read used to stay empty
 *
 * An employee signs in to a customer's Starlink login and the login
 * accelerator (inject.js) sends the tab to /account/home the moment the
 * sign-in POST answers — BEFORE Starlink has finished establishing the
 * session its account API needs. LEVANT mounted and read at once, got an
 * answer from a session that was not ready yet (401, a login page instead of
 * JSON, an empty list), drew that as the account's state, and nothing ever
 * read again: the employee had to press «تحديث».
 *
 * ## Bootstrap, bounded
 *
 * A read whose answer can only mean "not ready yet" is TRANSIENT: the line
 * list refused or unreadable for a reason a session explains, or an empty
 * list while the signed-in login itself could not be read. The first empty
 * list of a bootstrap is confirmed once before it is believed, because a
 * session that is half up can answer "no lines" too. A transient read is
 * never drawn as a failure — the screen says it is loading — and is tried
 * again after 1, 2, 3 and 5 seconds, at most. Starlink's own app shows when
 * its session is ready by reading the same list and login successfully
 * itself; LEVANT watches for that (Resource Timing, never a body) and reads
 * at once instead of waiting out the delay — at most twice, and only within
 * 30 seconds of arriving. There is no polling: when the budget is spent the
 * last answer stands, and only an event (a person's «تحديث», LEVANT
 * restored, an operation finished, another page) starts another bootstrap.
 *
 * Settled answers are final for the page: one line (selected at once), several
 * (offered as cards, none chosen for the employee), none, or lines naming
 * another account. A real refusal (anything a session does not explain)
 * stops at once with no retry.
 *
 * ## One read, shared
 *
 * Each read of the page gets its own reader (`OPS_PROVIDER_READS.createReader`)
 * so the same URL is fetched once however many cards need it, and nothing
 * read for one account survives into the next: an account switch or a
 * refresh starts a new reader, and any answer for an older read is dropped.
 *
 * ## Details, when asked
 *
 * Payment history, plans, users, contact data and orders are read only when
 * the employee opens that tab, through the current read's reader, and are
 * forgotten with it.
 *
 * «تحليل الاستهلاك» reads nothing new: its history is the usage document the
 * main view already asked for, for this account and this line, through this
 * read's reader — so a normal page read means no second request, and a read
 * that has not reached it yet makes the one request the main view then
 * shares. An answer for a read, an account or a line that is no longer the
 * screen's is dropped (`analyzeUsage()`).
 *
 * Everything this does is a GET but one: the device telemetry, a query
 * against Starlink's telemetry CACHE that ops.js sends through its own fixed
 * door (`io.telemetry`, see `OPS_PROVIDER_READS.telemetry`). Every effect is
 * injected (`io`), so `tests/Support/ops-workspace.mjs` runs it under Node
 * with fake timers.
 */
(() => {
  const RETRY_DELAYS_MS = Object.freeze([1000, 2000, 3000, 5000]);
  const READY_WINDOW_MS = 30000;
  const READY_READS = 2;
  /** Refusals a session that is not ready yet explains. Anything else is real. */
  const TRANSIENT_REASON = /^(?:http_401|http_403|http_408|http_425|http_429|http_5\d\d|network|unreadable)$/;

  /**
   * Is this read's answer only "not ready yet"? `confirmed` says an empty
   * list was already seen once in this bootstrap.
   */
  function classify({ list, logins, confirmed = true }) {
    if (!list || !list.ok) return list && TRANSIENT_REASON.test(list.reason) ? 'transient' : 'failed';
    if (list.lines.length === 0 && ((logins && logins.failed) || !confirmed)) return 'transient';
    return 'settled';
  }

  /** The raw list entry of one line, walked through the read's cache — no new request. */
  async function rawLineEntry(read, sl) {
    for (let page = 0; page < 10; page++) {
      const payload = await read(`/api/webagg/v2/accounts/service-lines?page=${page}&limit=10`);
      const results = payload && payload.content && Array.isArray(payload.content.results) ? payload.content.results : [];
      const hit = OPS_PROVIDER_READS.lineEntry(results, sl);
      if (hit) return hit;
      if (!payload || !payload.content || payload.content.isLastPage === true || results.length === 0) return null;
    }
    return null;
  }

  /**
   * @param {object} io
   *   get(url)              the page's GET (same-origin, the employee's Starlink session)
   *   telemetry(deviceIds)  Starlink's telemetry-cache query for these devices (ops.js)
   *   worker(type, payload) the extension worker (LEVANT's answer)
   *   href(), onPage()      the address, and whether it is the account page
   *   panel                 the screen: loading(ctx), show(model, answers), showDetails(tab, model), isMinimized()
   *   availability(ctx)     the registry's answers for the display
   *   reactivationForDisplay(sl, rawLine)
   *   strings, formatInstant, formatMoney, version
   *   setTimer(fn, ms), clearTimer(id), now()
   *   observeReadiness(callback) -> stop    Starlink's own successful reads
   */
  function createController(io) {
    const R = globalThis.OPS_PROVIDER_READS;
    const A = globalThis.OPS_USAGE_ANALYSIS;
    const P = globalThis.OPS_PROVIDER_SNAPSHOT;
    const M = globalThis.OPS_WORKSPACE_MODEL;

    let generation = 0;
    let attempts = 0;             // timer retries spent in this bootstrap
    let readyReads = 0;           // reads Starlink's own readiness started
    let emptySeen = false;        // an empty list was read once already
    let retryTimer = null;
    let stopObserving = null;
    let readyUntil = 0;
    let transientAt = null;       // when the last answer said "not ready yet"; null once settled
    let lineContext = null;
    let reader = null;
    let readerAccount = null;
    let readerLine = null;
    let readerTelemetry = null;   // this read's telemetry answer, shared by the screen and «الجهاز»
    let detailsTab = null;
    let details = {};
    let last = null;              // what the screen last drew from, for re-rendering
    const chosen = new Map();

    const clearRetry = () => {
      if (retryTimer !== null) io.clearTimer(retryTimer);
      retryTimer = null;
    };
    const stopReadiness = () => {
      if (stopObserving) stopObserving();
      stopObserving = null;
    };

    /** A new bootstrap: a fresh budget, and Starlink's readiness watched again. */
    function startBootstrap() {
      clearRetry();
      attempts = 0;
      readyReads = 0;
      emptySeen = false;
      transientAt = null;
      stopReadiness();
      readyUntil = io.now() + READY_WINDOW_MS;
      stopObserving = io.observeReadiness((startedAt) => {
        // Starlink's own app just read the list or the login successfully.
        // If LEVANT's last answer was "not ready yet", read now. A read that
        // started before that answer — LEVANT's own, or one already counted —
        // proves nothing new.
        if (transientAt === null || io.now() > readyUntil || readyReads >= READY_READS) return;
        if (typeof startedAt === 'number' && startedAt < transientAt) return;
        readyReads++;
        void run('ready');
      });
    }

    const urlLine = () => OPS_DEVICE_IDENTITY.serviceLineFromUrl(io.href());
    const urlAccount = () => OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(io.href());

    function contextFrom(href, list, logins, confirmed = true) {
      const verdict = classify({ list, logins, confirmed });
      const account = list.ok && list.lines.length ? list.lines[0].account_reference_id : urlAccount();
      const choice = P.chooseServiceLine({
        list,
        urlServiceLine: urlLine(),
        urlAccount: urlAccount(),
        chosen: account ? chosen.get(account) || null : null,
      });
      return Object.assign({ href, at: io.now(), verdict, settled: verdict === 'settled' }, choice);
    }

    /** One read of the page, drawn as it lands. Reads only. */
    async function run(reason) {
      if (!io.onPage() || io.panel.isMinimized()) return;
      const g = ++generation;
      const href = io.href();
      const current = () => g === generation && io.onPage() && io.href() === href;
      clearRetry();
      const read = R.createReader(io.get);
      reader = read;
      readerAccount = null;
      readerLine = null;
      readerTelemetry = null;
      details = {};
      io.panel.loading(lineContext && lineContext.href === href && lineContext.settled ? lineContext : null);

      const [list, logins] = await Promise.all([P.listServiceLines(read), P.collectAliasEvidence(read)]);
      if (!current()) return;
      const empty = list.ok && list.lines.length === 0;
      const context = contextFrom(href, list, logins, emptySeen);
      if (empty) emptySeen = true;

      if (context.verdict === 'transient') {
        transientAt = io.now();
        if (attempts < RETRY_DELAYS_MS.length) {
          // Not ready yet: say it is loading, and read again soon — or the
          // moment Starlink's own app shows its session is ready.
          const delay = RETRY_DELAYS_MS[attempts++];
          retryTimer = io.setTimer(() => { retryTimer = null; void run('retry'); }, delay);
          return;
        }
        // The budget is spent: this answer stands, as a failure, until an
        // event starts another bootstrap (or Starlink's readiness, once more).
      } else {
        transientAt = null;
        stopReadiness();
      }
      lineContext = context;

      const sl = context.serviceLineId;
      let rawLine = null;
      const snapshot = await P.collect({
        get: read,
        getServiceLine: async (id) => (rawLine = await read(`/api/webagg/v2/accounts/service-line/${encodeURIComponent(id)}`)),
        href,
        serviceLineId: sl,
        operationId: 'workspace',
        extensionVersion: io.version,
        observedAt: new Date(io.now()).toISOString(),
      });
      if (!current()) return;

      const acc = context.account
        || (snapshot.billing && snapshot.billing.account_reference)
        || (snapshot.service_line && snapshot.service_line.account_reference_id)
        || null;
      readerAccount = acc;
      readerLine = sl;
      const entry = sl ? await rawLineEntry(read, sl).catch(() => null) : null;
      if (!current()) return;

      const devices = entry ? R.telemetryDevices(entry) : null;
      // One telemetry question per read; the «الجهاز» tab reads the same answer.
      const telemetry = devices ? Promise.resolve().then(() => io.telemetry([devices.dish].concat(devices.routers))) : null;
      readerTelemetry = telemetry ? { devices, answer: telemetry } : null;
      const main = {
        devices: devices ? undefined : null,
        schedule: entry ? R.schedule(entry, io.now()) : null,
      };
      const draw = (levant, answers) => {
        last = { snapshot, levant, main, context, sl };
        io.panel.show(M.viewModel({
          snapshot, levant, lineContext: context, serviceLineId: sl, main, now: io.now(),
          strings: io.strings, formatInstant: io.formatInstant, formatMoney: io.formatMoney,
        }), answers);
      };
      draw(null, {});

      const settle = async (key, url, parse) => {
        try {
          main[key] = parse(await read(url));
        } catch {
          main[key] = { failed: true };
        }
      };
      await Promise.all([
        settle('billingCycle', R.URLS.billingCycle, (payload) => R.billingCycle(payload, acc)),
        settle('balances', R.URLS.balances, R.balances),
        settle('paymentMethod', R.URLS.paymentMethod, R.paymentMethodPresent),
        settle('obligations', R.URLS.obligations, R.obligations),
        // The SAME obligations GET, kept whole (the reader shares the one
        // request): the attention alert above drops Completed rows, but the
        // contradiction check (a disabled device while registration is
        // Completed, M1951) needs them.
        settle('obligationsFull', R.URLS.obligations, R.allObligations),
        settle('outages', R.URLS.outages, R.outages),
        acc ? settle('suspensions', R.URLS.suspensions(acc), R.suspensions) : Promise.resolve((main.suspensions = null)),
        acc ? settle('dataSharing', R.URLS.account(acc), R.dataSharing) : Promise.resolve((main.dataSharing = null)),
        acc && sl ? settle('usage', R.URLS.usage(acc, sl), (payload) => R.usage(payload, io.now())) : Promise.resolve((main.usage = null)),
        // The line's travel/roam restriction (0.14.0): read so the panel can
        // show an enforced or approaching restriction an active subscription
        // would otherwise hide. null content means no restriction.
        sl ? settle('roam', R.URLS.roamRestriction(sl), R.roamRestriction) : Promise.resolve((main.roam = null)),
        telemetry ? telemetry.then((payload) => { main.devices = R.telemetry(payload, devices) || { failed: true }; }, () => { main.devices = { failed: true }; }) : null,
      ]);
      if (!current()) return;
      draw(null, {});

      let levant;
      if (snapshot.read_errors.some((e) => e.source === 'signed_in_user')) {
        levant = { state: M.STATE.UNAVAILABLE, reason: 'starlink_login_unreadable', account: null };
      } else {
        const line = snapshot.service_line;
        const terminal = line && line.terminal_status === P.TERMINAL_SELECTED ? line.terminal : null;
        const identity = terminal ? {
          dishSerialNumber: terminal.dish_serial_number,
          kitNumber: terminal.kit_number,
          userTerminalId: terminal.user_terminal_id,
          accountReferenceId: line.account_reference_id,
        } : null;
        // The SELECTED line's product, raw: LEVANT names the plan it is with
        // the mapping a sync writes with, and the screen compares it with
        // what LEVANT recorded. No line picked yet, no product, no comparison.
        const subscription = line && line.subscription ? line.subscription : null;
        const plan = subscription ? { productId: subscription.product_id, productDescription: subscription.product_description } : null;
        // The whole read goes too: whether the account is «متزامن» is
        // LEVANT's verdict on it — Provider Sync's own decision, every
        // provider-backed field — never a subset compared here (0.10.10).
        levant = M.resolution(await io.worker('opsAccountContext', { aliasEvidence: snapshot.alias_evidence, identity, plan, snapshot }));
      }
      if (!current()) return;

      const reactivation = sl && rawLine ? await io.reactivationForDisplay(sl, rawLine) : null;
      if (!current()) return;
      const answers = await io.availability({ phase: 'display', levant, reactivation });
      if (!current()) return;
      draw(levant, answers);
      if (detailsTab) void loadDetails(detailsTab);
      return reason;
    }

    // ---- details, read when opened -------------------------------------------

    /**
     * This read's usage history, analysed — or why there is none. One GET at
     * most, through this read's reader (the same URL the main view reads, so
     * usually none at all), and `stale` when the read, the account or the line
     * moved while it was in flight: an analysis of another line must never be
     * shown, or copied, as this one's.
     */
    async function usageAnalysisOf(read, g, acc, sl) {
      if (!sl) return { needsLine: true };
      if (!acc) return { failed: true };
      let cycles;
      try {
        cycles = R.usageCycles(await read(R.URLS.usage(acc, sl)));
      } catch {
        cycles = null;
      }
      if (g !== generation || read !== reader || readerAccount !== acc || readerLine !== sl) return { stale: true };
      if (cycles === null) return { failed: true };
      return { account: acc, serviceLine: sl, analysis: A.analyze(cycles, { now: io.now() }) };
    }

    async function loadDetails(tab) {
      const read = reader;
      const g = generation;
      if (!read) return;
      const acc = readerAccount;
      const sl = readerLine;
      const device = readerTelemetry;
      details[tab] = undefined;
      io.panel.showDetails(tab, M.detailsModel(tab, undefined, { strings: io.strings }));
      let data;
      try {
        if (tab === 'usage') {
          const result = await usageAnalysisOf(read, g, acc, sl);
          if (result.stale) return;
          data = result.analysis || result;
        } else if (tab === 'payments') data = acc ? R.payments(await read(R.URLS.payments(acc))) : [];
        else if (tab === 'plans') data = sl ? R.plans(await read(R.URLS.changeOptions(sl))) : { needsLine: true };
        else if (tab === 'device') data = !sl ? { needsLine: true } : device ? R.telemetry(await device.answer, device.devices) : { dish: null, routers: [] };
        else if (tab === 'users') data = await R.users(read);
        else if (tab === 'contact') data = await R.contact(read, sl ? await rawLineEntry(read, sl) : null);
        else if (tab === 'orders') data = R.orders(await read(R.URLS.orders));
        else data = null;
        if (data === null) data = { failed: true };
      } catch {
        data = { failed: true };
      }
      // A newer read, or a switch to another account, owns the screen now.
      if (g !== generation || read !== reader) return;
      details[tab] = data;
      if (detailsTab === tab) io.panel.showDetails(tab, M.detailsModel(tab, data, { strings: io.strings, formatMoney: io.formatMoney, formatInstant: io.formatInstant }));
    }

    return {
      RETRY_DELAYS_MS,
      /** The employee arrived on the page, or the account or line in the address changed. */
      arrive() {
        detailsTab = null;
        startBootstrap();
        return run('arrive');
      },
      /** The employee left the account page: nothing in flight may draw. */
      leave() {
        clearRetry();
        stopReadiness();
        generation++;
        transientAt = null;
        reader = null;
      },
      /** «تحديث», or LEVANT restored by a person: a new bootstrap. */
      refresh() {
        startBootstrap();
        return run('manual');
      },
      /** Read again after something changed (an operation finished): a new bootstrap too. */
      reread(reason) {
        startBootstrap();
        return run(reason || 'reread');
      },
      chooseLine(id) {
        const context = lineContext && lineContext.href === io.href() ? lineContext : null;
        if (!context || !context.account || !context.lines.some((line) => line.service_line_id === id)) return null;
        chosen.set(context.account, id);
        return run('choose');
      },
      openDetails(tab) {
        if (!M.DETAIL_TABS.includes(tab)) return;
        detailsTab = tab;
        if (details[tab] !== undefined) {
          io.panel.showDetails(tab, M.detailsModel(tab, details[tab], { strings: io.strings, formatMoney: io.formatMoney, formatInstant: io.formatInstant }));
          return;
        }
        void loadDetails(tab);
      },
      closeDetails() {
        detailsTab = null;
      },
      /**
       * «تحليل الاستهلاك» for the line on screen: `{ok, account, serviceLine,
       * analysis}`, or `{ok: false, reason}` — `no_line` (none chosen, or
       * several and none picked), `not_ready` (no read yet), `read_failed`,
       * or `stale` (the read, account or line changed while it ran). The
       * details tab is filled from the same answer.
       */
      async analyzeUsage() {
        const read = reader;
        const g = generation;
        if (!read) return { ok: false, reason: 'not_ready' };
        const acc = readerAccount;
        const sl = readerLine;
        // The read has not named its account yet: not ready, never "no line".
        if (!acc && !sl) return { ok: false, reason: 'not_ready' };
        const result = await usageAnalysisOf(read, g, acc, sl);
        if (result.stale) return { ok: false, reason: 'stale' };
        if (result.needsLine) return { ok: false, reason: 'no_line' };
        if (result.failed) return { ok: false, reason: 'read_failed' };
        details.usage = result.analysis;
        return { ok: true, account: result.account, serviceLine: result.serviceLine, analysis: result.analysis };
      },
      /** This page's line context, if this page has one. */
      currentLineContext() {
        return lineContext && lineContext.href === io.href() ? lineContext : null;
      },
      /**
       * The line an action is about — read now if this page has no settled
       * answer yet. One read, no retries: an action waits for nobody.
       */
      async ensureServiceLine() {
        const known = this.currentLineContext();
        if (known && known.settled) return known.serviceLineId;
        const href = io.href();
        const read = R.createReader(io.get);
        const [list, logins] = await Promise.all([P.listServiceLines(read), P.collectAliasEvidence(read)]);
        if (io.href() !== href) return null;
        const context = contextFrom(href, list, logins);
        // The page's own read may have settled while this one was in flight:
        // a "not ready" answer never replaces a settled one.
        const latest = this.currentLineContext();
        if (latest && latest.settled && !context.settled) return latest.serviceLineId;
        lineContext = context;
        return context.settled ? context.serviceLineId : null;
      },
      /** For tests and diagnosis: how many retries are left, and whether one waits. */
      bootstrapState: () => ({ attempts, readyReads, waiting: retryTimer !== null, transient: transientAt !== null, generation }),
      lastDrawn: () => last,
    };
  }

  globalThis.OPS_WORKSPACE = { RETRY_DELAYS_MS, READY_WINDOW_MS, READY_READS, classify, createController };
})();
