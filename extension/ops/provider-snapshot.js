/*
 * What this Starlink page says, read and packaged for LEVANT — and nothing
 * LEVANT decides.
 *
 * ## Raw evidence only
 *
 * The snapshot carries what the provider REPORTED: the signed-in logins, the
 * account reference and name, the selected terminal's three identifiers, the
 * subscription's own flags and product, the billing day, the billing
 * contacts. It never carries a LEVANT meaning — not the operational number,
 * not the device type, not a plan value, not a status word. The server derives
 * every one of those and refuses a snapshot that asserts one.
 *
 * ## "Could not read" is not "empty"
 *
 * Every read that FAILED is listed in `read_errors` with a short code. A null
 * field with no error beside it means Starlink genuinely reported nothing; a
 * null behind an error means nobody knows. The server treats the second as a
 * refusal to decide — a failed subscription read is not a stopped device.
 *
 * ## It cannot write
 *
 * `collect()` is handed a GET function and a service-line reader and nothing
 * else. Nothing in this file issues a request of its own or builds a request
 * body: the standalone «مزامنة LEVANT» action is read-only by construction,
 * not by promise.
 * `UnifiedExtensionPackageTest` holds this file to that.
 *
 * `listServiceLines` and `chooseServiceLine` answer which line a page is about
 * from the account's own list, the same read Starlink's Home makes — so the
 * Home page alone is enough, and several lines are a question, never row zero.
 *
 * Published as one global, like its neighbours, and executed under Node by
 * `tests/Support/ops-provider-snapshot.mjs`.
 */
(() => {
  /** Matches `ProviderSnapshot::VERSION` on the server; a mismatch is refused, never reinterpreted. */
  const SNAPSHOT_VERSION = 1;

  /** Both endpoints report the signed-in user, with the email at the top level. */
  const USER_SOURCES = [
    ['auth_rp_user', '/api/auth-rp/auth/user'],
    ['auth_user', '/api/auth/auth/user'],
  ];

  /** Account rows — name, billing day and cycle dates — keyed by `accountNumber`. */
  const ACCOUNT_CONTACT_URL = '/api/accounts/v3/accounts/contact';

  /** The account's contacts; billing mailboxes are the `bg-` ones. */
  const CONTACTS_URL = '/api/webagg/v3/accounts/contacts?page=0&limit=100';

  /*
   * Why Starlink holds the ACCOUNT back: its own category numbers, the read
   * its «disabled due to a billing issue» banner makes (1 is past-due
   * billing; `provider-reads.js` names the rest for the panel). Carried as
   * raw numbers — LEVANT decides what a billing suspension means for its
   * status (0.22.0; M176, 2026-11-06: a billing hold read `isSuspended` on
   * the line and was written «إيقاف مؤقت», a pause nobody made).
   */
  const SUSPENSIONS_URL = (acc) => `/api/accounts/v1/accounts/${encodeURIComponent(acc)}/active-suspension-categories`;
  const MAX_SUSPENSIONS = 20;

  const TERMINAL_SELECTED = 'selected';
  const TERMINAL_NONE = 'none';
  const TERMINAL_AMBIGUOUS = 'ambiguous';

  const MAX_NAME = 255;
  const MAX_EMAIL = 254;
  const MAX_DATE = 40;
  const MAX_MAILBOXES = 20;

  /*
   * A Priority line's data pool: its own GET, the one Starlink's subscription
   * page makes (observed on M2049, 2026-10-31). `reservedDataBlocks` are the
   * blocks that renew each cycle, `dataBlocks` this cycle's (a block bought
   * mid-cycle is prorated: 411 290 322 581 bytes of a 500 GB block). Only a
   * line whose subscription names a pool is read; a pool id that is not one
   * is not "no pool" — the question is then not asked at all.
   */
  const DATA_POOL_URL = (id) => `/api/accounts/v1/accounts/public/data-pool/${encodeURIComponent(id)}`;
  const DATA_POOL_ID = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;
  const PRODUCT_ID = /^[a-z]{2}-[a-z0-9][a-z0-9-]{0,124}$/;
  const MAX_BYTES = 1e15;
  const MAX_RECURRING = 20;
  const MAX_CURRENT = 40;

  const text = (value, max) => {
    if (typeof value !== 'string') return null;
    const trimmed = value.trim();
    if (trimmed === '') return null;
    return max && trimmed.length > max ? undefined : trimmed;
  };

  const flag = (value) => (typeof value === 'boolean' ? value : null);

  const readEmail = (payload) => {
    if (!payload || typeof payload !== 'object') return null;
    return text(payload.email, MAX_EMAIL) || (payload.content && text(payload.content.email, MAX_EMAIL)) || null;
  };

  /**
   * A failure as a short code, never as text.
   *
   * An error's message can carry a URL, and a Starlink URL can carry a token;
   * the server also refuses anything outside `[a-z0-9_:.-]`. So only the HTTP
   * status survives, or a category.
   */
  function readErrorReason(error) {
    if (error && typeof error.reasonCode === 'string') return error.reasonCode;
    const message = String((error && error.message) || '');
    const status = /^HTTP (\d{3})$/.exec(message);
    if (status) return 'http_' + status[1];
    if (error && error.name === 'TypeError') return 'network';
    return 'unreadable';
  }

  const refusal = (reasonCode) => ({ reasonCode });

  /**
   * The signed-in logins, from every endpoint that reports one.
   *
   * `failed` is true only when no endpoint answered at all: one endpoint
   * down while the other names the login is still a login read.
   *
   * @returns {Promise<{evidence: {source: string, email: string}[], failed: boolean, error: *}>}
   */
  async function collectAliasEvidence(get) {
    const evidence = [];
    let failures = 0;
    let lastError = null;

    for (const [source, url] of USER_SOURCES) {
      try {
        const email = readEmail(await get(url));
        if (email) evidence.push({ source, email });
      } catch (error) {
        failures++;
        lastError = error;
      }
    }

    return { evidence, failed: failures === USER_SOURCES.length, error: lastError };
  }

  function serviceLineFrom(payload, serviceLineId) {
    const content = payload && typeof payload === 'object' ? payload.content : null;
    if (!content || typeof content !== 'object') throw refusal('unreadable');

    const selected = OPS_DEVICE_IDENTITY.selectTerminal(payload);
    let status = TERMINAL_SELECTED;
    if (!selected.terminal) {
      if (selected.reason === OPS_DEVICE_IDENTITY.REASON_TERMINALS_MISSING) status = TERMINAL_NONE;
      else if (selected.reason === OPS_DEVICE_IDENTITY.REASON_TERMINALS_AMBIGUOUS) status = TERMINAL_AMBIGUOUS;
      else throw refusal('unreadable');
    }

    const terminal = selected.terminal;
    const subscription = content.subscription && typeof content.subscription === 'object' ? content.subscription : null;

    return {
      service_line_id: serviceLineId,
      account_reference_id: text(content.accountReferenceId, 64) || null,
      terminal_status: status,
      // The provider's names are not ours: `serialNumber` is the KIT.
      terminal: terminal ? {
        dish_serial_number: text(terminal.dishSerialNumber, 64) || null,
        kit_number: text(terminal.serialNumber, 64) || null,
        user_terminal_id: text(terminal.userTerminalId, 64) || null,
      } : null,
      subscription: subscription ? {
        product_id: text(subscription.productId, 128) || null,
        product_description: text(subscription.productDescription, 255) || null,
        subscription_reference_id: text(subscription.subscriptionReferenceId, 64) || null,
        ...optionalId('delayed_product_id', subscription.delayedProductId, PRODUCT_ID),
        ...stopScheduleEvidence(subscription),
        active: flag(subscription.active),
        is_suspended: flag(subscription.isSuspended),
        is_paused: flag(subscription.isPaused),
        // Raw, like the rest: the server decides that a line in Standby keeps
        // LEVANT's status and plan. Unreadable is sent as null, not false.
        is_standby: flag(subscription.isStandby),
        is_standby_pending: flag(subscription.isStandbyPending),
        ...optionalId('data_pool_id', subscription.dataPoolId, DATA_POOL_ID),
        ...optionalId('delayed_data_pool_id', subscription.delayedDataPoolId, DATA_POOL_ID),
        consume_from_pool: flag(subscription.consumeFromPool),
      } : null,
    };
  }

  // A scheduled end is not a pause assertion. Missing/malformed evidence must
  // never become explicit null: that would cancel a previously captured date.
  function stopScheduleEvidence(sub) {
    const out = {};
    if (sub.endDate === null) out.end_date = null;
    else if (typeof sub.endDate === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?(?:Z|[+-]\d{2}:\d{2})$/.test(sub.endDate)) {
      const ms = Date.parse(sub.endDate);
      const day = Date.parse(sub.endDate.slice(0, 10) + 'T00:00:00Z');
      if (Number.isFinite(ms) && Number.isFinite(day) && new Date(day).toISOString().slice(0, 10) === sub.endDate.slice(0, 10)) out.end_date = new Date(ms).toISOString();
    }
    if (typeof sub.canResumeService === 'boolean' || sub.canResumeService === null) out.can_resume_service = sub.canResumeService;
    return out;
  }

  /**
   * Only a provider literal null/empty string proves no current pool or pending
   * change. Missing and malformed IDs stay omitted: treating them as null could
   * authorize a fixed-plan binding on an unread subscription.
   */
  function optionalId(key, value, pattern) {
    if (value === null || value === '') return { [key]: null };
    return typeof value === 'string' && pattern.test(value) ? { [key]: value } : {};
  }

  /**
   * The pool document, bounded and typed — or a refusal. An entry that is not
   * what the capture showed refuses its collection and marks the section unread:
   * a partial list must never compare as a configuration nobody has.
   */
  function dataPoolFrom(payload, poolId) {
    const c = payload && typeof payload === 'object' ? payload.content : null;
    if (!c || typeof c !== 'object') throw refusal('unreadable');
    if (c.dataPoolId !== poolId) throw refusal('data_pool_mismatch');
    const bytes = (v) => (Number.isSafeInteger(v) && v >= 0 && v <= MAX_BYTES ? v : null);
    const count = (v) => (Number.isInteger(v) && v >= 0 && v <= 10000 ? v : null);
    const product = (v) => (typeof v === 'string' && PRODUCT_ID.test(v) ? v : null);
    const word = (v) => (typeof v === 'string' && /^[A-Za-z]{1,40}$/.test(v) ? v : null);

    const object = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
    // Only an explicitly empty list proves absence. Invalid collections are
    // omitted and mark the section unreadable, while unrelated facts survive.
    const reserved = Array.isArray(c.reservedDataBlocks) ? c.reservedDataBlocks : null;
    const rawBlocks = Array.isArray(c.dataBlocks) ? c.dataBlocks : null;
    const blocks = rawBlocks && rawBlocks.every(object) ? rawBlocks.filter((b) => !b.archivedDate) : null;
    if ((reserved && reserved.length > MAX_RECURRING) || (blocks && blocks.length > MAX_CURRENT)) throw refusal('data_pool_too_large');
    // Never label an amount in an unknown unit as bytes. Missing unit metadata
    // is unknown too; product identity and quantity remain useful evidence.
    const blockBytes = (b, key) => b.dataUnitType === 'Bytes' ? bytes(b[key]) : null;
    let recurring = reserved && reserved.every(object) ? reserved.map((b) => ({
      product_id: product(b.topUpProductId),
      units: count(b.reservedUnits),
      unit_bytes: blockBytes(b, 'dataPerTopUp'),
    })) : null;
    let current = blocks ? blocks.map((b) => ({
      product_id: product(b.topUpProductId),
      count: count(b.topUpCount),
      bytes: blockBytes(b, 'totalDataAmount'),
      type: word(b.dataBlockType),
      starts_at: text(b.startDate, MAX_DATE) || null,
      expires_at: text(b.expirationDate, MAX_DATE) || null,
    })) : null;
    if (recurring && recurring.some((b) => b.product_id === null || b.units === null)) recurring = null;
    if (current && current.some((b) => b.product_id === null || b.count === null)) current = null;

    return {
      data_pool_id: poolId,
      base_product_id: product(c.productId),
      data_product_type: typeof c.dataProductType === 'string' && /^[A-Za-z]{1,16}$/.test(c.dataProductType) ? c.dataProductType : null,
      usage_limit_bytes: bytes(c.usageLimit),
      automatic_top_up: flag(c.automaticTopUpEnabled),
      ...(recurring === null || current === null ? { read_error: 'unreadable' } : {}),
      ...(recurring === null ? {} : { recurring }),
      ...(current === null ? {} : { current_cycle: current }),
    };
  }

  // ---- which service line: the account's own list -------------------------
  //
  // Starlink's Home calls this before it draws "Your Subscription", and only
  // after that does the line's id appear anywhere on the page — inside a card
  // link. LEVANT used to wait for that link (or for the employee to open
  // Subscriptions first) and found nothing when it looked too early. It now
  // makes the same read itself. The list is scoped by Starlink's own session
  // to the account it has selected, and every line names its own ACC.
  // Observed on the live site, 2026-10-02: `GET` with `page` and `limit`,
  // `content.{results[], isLastPage, totalCount}`, each result shaped like a
  // service-line document's `content`.
  const LINES_URL = '/api/webagg/v2/accounts/service-lines';
  const LINES_PAGE_LIMIT = 10;
  const LINES_MAX_PAGES = 10;
  const SERVICE_LINE_ID = /^SL-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}$/;

  /** One entry of the list, as raw as the snapshot's own service line. */
  function lineFromListEntry(entry) {
    if (!entry || typeof entry !== 'object') return null;
    const id = text(entry.serviceLineNumber, 64);
    if (!id || !SERVICE_LINE_ID.test(id)) return null;
    const selected = OPS_DEVICE_IDENTITY.selectTerminal({ content: entry });
    const terminal = selected.terminal || null;
    const sub = entry.subscription && typeof entry.subscription === 'object' ? entry.subscription : null;
    return {
      service_line_id: id,
      account_reference_id: text(entry.accountReferenceId, 64) || null,
      product_description: sub ? text(sub.productDescription, 255) || null : null,
      subscription_reference_id: sub ? text(sub.subscriptionReferenceId, 64) || null : null,
      subscription: sub ? {
        ...stopScheduleEvidence(sub),
        active: flag(sub.active),
        is_suspended: flag(sub.isSuspended),
        is_paused: flag(sub.isPaused),
        is_standby: flag(sub.isStandby),
        is_standby_pending: flag(sub.isStandbyPending),
      } : null,
      dish_serial_number: terminal ? text(terminal.dishSerialNumber, 64) || null : null,
    };
  }

  /**
   * Every service line of the account Starlink has selected, page by page.
   *
   * `complete` is false when the provider never said it was done (a paging
   * ceiling), so "exactly one line" is never concluded from a partial list.
   *
   * @returns {Promise<{ok: true, lines: object[], complete: boolean} | {ok: false, reason: string}>}
   */
  async function listServiceLines(get) {
    const lines = [];
    const seen = new Set();
    for (let page = 0; page < LINES_MAX_PAGES; page++) {
      let payload;
      try {
        payload = await get(`${LINES_URL}?page=${page}&limit=${LINES_PAGE_LIMIT}`);
      } catch (error) {
        return { ok: false, reason: readErrorReason(error) };
      }
      const content = payload && typeof payload === 'object' ? payload.content : null;
      if (!content || !Array.isArray(content.results)) return { ok: false, reason: 'unreadable' };
      for (const entry of content.results) {
        const line = lineFromListEntry(entry);
        if (line && !seen.has(line.service_line_id)) {
          seen.add(line.service_line_id);
          lines.push(line);
        }
      }
      if (content.isLastPage === true || content.results.length === 0) return { ok: true, lines, complete: true };
    }
    return { ok: true, lines, complete: false };
  }

  /**
   * Which line LEVANT is about — or why it cannot say.
   *
   *   url        the address bar names a line (the provider's own page for it);
   *   single     the account has exactly one line, and the list is complete;
   *   chosen     several, and the employee picked one of THESE in LEVANT;
   *   choose     several and no pick: nothing is assumed — never row zero;
   *   none       the account has no line;
   *   unreadable the list could not be read;
   *   mismatch   the lines name another account than the address bar.
   *
   * @param {{list: object, urlServiceLine: (string|null), urlAccount: (string|null), chosen: (string|null)}} input
   */
  function chooseServiceLine({ list, urlServiceLine = null, urlAccount = null, chosen = null }) {
    const lines = list && list.ok ? list.lines : [];
    const options = lines.map((line) => line.service_line_id);
    const account = lines.length && lines.every((l) => l.account_reference_id === lines[0].account_reference_id)
      ? lines[0].account_reference_id
      : null;
    const answer = (state, serviceLineId = null) => ({ state, serviceLineId, account, lines });

    if (urlServiceLine) return answer('url', urlServiceLine);
    if (!list || !list.ok) return answer('unreadable');
    if (urlAccount && lines.some((l) => l.account_reference_id && l.account_reference_id.toUpperCase() !== urlAccount.toUpperCase())) {
      return answer('mismatch');
    }
    if (lines.length === 0) return list.complete ? answer('none') : answer('unreadable');
    if (lines.length === 1 && list.complete) return answer('single', lines[0].service_line_id);
    if (chosen && options.includes(chosen)) return answer('chosen', chosen);
    return answer('choose');
  }

  /**
   * The category numbers, 0 (the enum's "none") left out. Anything that is not
   * a number makes the whole read unreadable: a reason Starlink described in
   * words might be the billing one, and dropping it would read as "no billing
   * hold".
   */
  function suspensionCategoriesFrom(payload) {
    const content = payload && typeof payload === 'object' ? payload.content : null;
    const list = content && Array.isArray(content.activeSuspensionCategories) ? content.activeSuspensionCategories : null;
    if (!list || list.length > MAX_SUSPENSIONS || !list.every((item) => Number.isInteger(item))) throw refusal('unreadable');
    return Array.from(new Set(list.filter((item) => item !== 0))).sort((a, b) => a - b);
  }

  /** The account row this snapshot is about — by number, or the only row there is. */
  function accountRowFrom(payload, accountReference) {
    const content = payload && typeof payload === 'object' ? payload.content : null;
    const rows = Array.isArray(content) ? content : content && typeof content === 'object' ? [content] : null;
    if (!rows) throw refusal('unreadable');

    const same = (a, b) => typeof a === 'string' && typeof b === 'string' && a.trim().toUpperCase() === b.trim().toUpperCase();
    if (accountReference) return rows.find((row) => row && same(row.accountNumber, accountReference)) || null;

    // Nothing names the account: only an unambiguous document may answer.
    return rows.length === 1 ? rows[0] : null;
  }

  /**
   * Read everything the snapshot needs, and say what could not be read.
   *
   * @param {{get: function(string): Promise<object>, getServiceLine: function(string): Promise<object>,
   *          href: string, serviceLineId: (string|null), operationId: string,
   *          extensionVersion: (string|null), observedAt: string, correlationId: (string|undefined)}} input
   *
   * `correlationId` names the recorded operation this sync follows (a pause, a
   * reactivation). It is carried, never evidence: LEVANT leaves it out of the
   * snapshot's fingerprint.
   */
  async function collect(input) {
    const { get, getServiceLine, href, serviceLineId, operationId, extensionVersion, observedAt, correlationId } = input;
    const readErrors = [];
    const fail = (source, error) => {
      if (!readErrors.some((e) => e.source === source)) readErrors.push({ source, reason: readErrorReason(error) });
    };

    const logins = await collectAliasEvidence(get);
    if (logins.failed) fail('signed_in_user', logins.error);

    let serviceLine = null;
    if (!serviceLineId) {
      fail('service_line', refusal('service_line_not_found'));
    } else {
      try {
        serviceLine = serviceLineFrom(await getServiceLine(serviceLineId), serviceLineId);
      } catch (error) {
        fail('service_line', error);
      }
    }

    // A Priority line's pool, read only when the line names one. A failed
    // read says so inside the section (`read_error`), never in `read_errors`,
    // whose sources an older LEVANT validates — and would refuse the sync over.
    let dataPool = null;
    const poolId = serviceLine && serviceLine.subscription ? serviceLine.subscription.data_pool_id : null;
    if (poolId) {
      try {
        dataPool = dataPoolFrom(await get(DATA_POOL_URL(poolId)), poolId);
      } catch (error) {
        dataPool = { data_pool_id: poolId, read_error: readErrorReason(error) };
      }
    }

    // Prefer an explicit URL pin; an unpinned page needs independent live
    // account corroboration below. Never infer identity from storage or row zero.
    const pinned = OPS_ACCOUNT_CONTEXT.accountNumberFromUrl(href);
    const accountReference = pinned || (serviceLine && serviceLine.account_reference_id) || null;

    // The account's suspension categories, for the account this snapshot is
    // about. A failed read says so inside the section, never in `read_errors`
    // (an older LEVANT validates those sources and would refuse the sync).
    let suspensions;
    if (!accountReference) {
      suspensions = { categories: null, read_error: 'account_unknown' };
    } else {
      try {
        suspensions = { categories: suspensionCategoriesFrom(await get(SUSPENSIONS_URL(accountReference))), read_error: null };
      } catch (error) {
        suspensions = { categories: null, read_error: readErrorReason(error) };
      }
    }

    const account = { provider_account_reference: pinned, account_name: null, account_name_source: null };
    let billing = null;
    try {
      const contactPayload = await get(ACCOUNT_CONTACT_URL);
      // No URL pin: corroborate the selected line with an independently unique
      // authenticated account document. Do NOT select a matching row using the
      // line itself: a multi-account response cannot prove which account is open.
      const content = contactPayload && contactPayload.content;
      const rows = Array.isArray(content) ? content : content && typeof content === 'object' ? [content] : [];
      const lineAccount = serviceLine && serviceLine.account_reference_id;
      const onlyAccount = rows.length === 1 && rows[0] && text(rows[0].accountNumber, 64);
      if (!pinned && typeof lineAccount === 'string' && /^ACC-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}$/.test(lineAccount)
        && typeof onlyAccount === 'string' && onlyAccount === lineAccount) {
        account.provider_account_reference = onlyAccount;
      }
      const row = accountRowFrom(contactPayload, accountReference);
      if (row) {
        const name = text(row.accountName, MAX_NAME);
        if (name === undefined) fail('account_contact', refusal('account_name_too_long'));
        else if (name) {
          account.account_name = name;
          // The account's own contact row — never the signed-in user's name.
          account.account_name_source = 'provider_account';
        }

        const day = Number(row.billingDayOfMonth);
        const readableDay = Number.isInteger(day) && day >= 1 && day <= 31;
        if (row.billingDayOfMonth != null && !readableDay) fail('billing', refusal('billing_day_unreadable'));

        billing = {
          account_reference: text(row.accountNumber, 64) || null,
          billing_day_of_month: readableDay ? day : null,
          previous_due_date: text(row.previousDueDate, MAX_DATE) || null,
          next_due_date: text(row.nextDueDate, MAX_DATE) || null,
        };
      }
    } catch (error) {
      fail('account_contact', error);
      fail('billing', error);
    }

    let billingContacts = null;
    try {
      const payload = await get(CONTACTS_URL);
      const list = payload && payload.content && Array.isArray(payload.content.results) ? payload.content.results : null;
      if (!list) throw refusal('unreadable');
      // Only the company's billing mailboxes, never a person's address.
      const mailboxes = list
        .map((c) => (c && typeof c.email === 'string' ? c.email.trim().toLowerCase() : ''))
        .filter((e) => e.startsWith('bg-') && e.length <= MAX_EMAIL);
      billingContacts = { mailboxes: Array.from(new Set(mailboxes)).slice(0, MAX_MAILBOXES) };
    } catch (error) {
      fail('billing_contacts', error);
    }

    return {
      snapshot_version: SNAPSHOT_VERSION,
      client_operation_id: operationId,
      ...(typeof correlationId === 'string' && correlationId !== '' ? { correlation_id: correlationId } : {}),
      extension_version: extensionVersion || null,
      observed_at: observedAt,
      account,
      alias_evidence: logins.evidence,
      service_line: serviceLine,
      billing,
      billing_contacts: billingContacts,
      suspensions,
      // Explicit no-pool evidence for fixed subscription matching; older
      // snapshots omitted this section and remain unproven.
      ...(dataPool ? { data_pool: dataPool }
        : (serviceLine?.subscription?.data_pool_id === null ? { data_pool: null } : {})),
      read_errors: readErrors,
    };
  }

  /*
   * A Priority line's CURRENT cycle, told apart by Starlink's own
   * `dataBlockType` — never by product id or size — AT THE READ's own time
   * (observed 2026-11-10: «add to current cycle» 50 → 100 GB left one 50 GB
   * block RecurringPerBillingCycle and another of the SAME id OneTimePurchase,
   * with two reserved for the next cycle). The one rule the panel, the
   * inventory evidence and the Priority writes read, and the server twin of
   * `ProviderDataBlockCycle`:
   *   - a block whose expiry had passed at the read is no part of the cycle;
   *   - with no read time, an unknown type, or a block whose expiry nobody
   *     stated, which blocks are this cycle's cannot be said: `undecidable`
   *     names why, and nothing is decided (no pending verdict, no proof);
   *   - nothing renewing (a paused line) is undecidable too, never "pending".
   */
  const BLOCK_TYPE = Object.freeze({ RECURRING: 'RecurringPerBillingCycle', ONE_TIME: 'OneTimePurchase' });
  const CYCLE = Object.freeze({
    UNREADABLE: 'current_cycle_unreadable',
    TIME_UNKNOWN: 'current_cycle_read_time_unknown',
    TYPE_UNKNOWN: 'current_cycle_block_type_unknown',
    UNDATED: 'current_cycle_block_undated',
    EMPTY: 'current_cycle_empty',
  });

  /**
   * @param {Array<object>|null} current  `data_pool.current_cycle` as parsed above
   * @param {Array<object>|null} recurring  `data_pool.recurring` (the reserved configuration); null when unread
   * @param {(string|null)} at  the read's own time (ISO); never "now"
   * @returns {{readable: boolean, undecidable: (string|null), recurring_units: Object<string, number>,
   *            one_time_units: Object<string, number>, recurring_bytes: (number|null), one_time_bytes: (number|null),
   *            unknown_blocks: number, undated_blocks: number, total_bytes: (number|null), ends_at: (string|null),
   *            recurring_ends_at: (string|null), change_pending: (boolean|null)}}
   */
  function cycleOf(current, recurring, at) {
    const none = { readable: false, undecidable: CYCLE.UNREADABLE, recurring_units: {}, one_time_units: {}, recurring_bytes: null,
      one_time_bytes: null, unknown_blocks: 0, undated_blocks: 0, total_bytes: null, ends_at: null, recurring_ends_at: null, change_pending: null };
    if (!Array.isArray(current)) return none;
    const atMs = typeof at === 'string' && at ? Date.parse(at) : NaN;
    const sorted = (o) => Object.fromEntries(Object.keys(o).sort().map((k) => [k, o[k]]));
    const add = (o, id, n) => { o[id] = (o[id] || 0) + n; };
    const recurringUnits = {};
    const oneTimeUnits = {};
    let recurringBytes = 0; let oneTimeBytes = 0; let recurringComplete = true; let oneTimeComplete = true;
    let unknown = 0; let undated = 0; let total = 0; let totalComplete = true;
    const ends = [];
    const recurringEnds = [];
    for (const b of current) {
      if (!b || typeof b.product_id !== 'string' || !Number.isInteger(b.count) || b.count < 0) return none;
      if (b.count === 0) continue;
      const expires = typeof b.expires_at === 'string' && b.expires_at ? Date.parse(b.expires_at) : NaN;
      if (Number.isNaN(expires)) { undated++; continue; }
      if (!Number.isNaN(atMs) && expires <= atMs) continue;
      const known = Number.isSafeInteger(b.bytes) && b.bytes >= 0;
      if (known) total += b.bytes; else totalComplete = false;
      ends.push(b.expires_at);
      if (b.type === BLOCK_TYPE.RECURRING) {
        add(recurringUnits, b.product_id, b.count);
        recurringEnds.push(b.expires_at);
        if (known) recurringBytes += b.bytes; else recurringComplete = false;
      } else if (b.type === BLOCK_TYPE.ONE_TIME) {
        add(oneTimeUnits, b.product_id, b.count);
        if (known) oneTimeBytes += b.bytes; else oneTimeComplete = false;
      } else {
        unknown++;
      }
    }
    const r = sorted(recurringUnits);
    let undecidable = null;
    if (Number.isNaN(atMs)) undecidable = CYCLE.TIME_UNKNOWN;
    else if (unknown > 0) undecidable = CYCLE.TYPE_UNKNOWN;
    else if (undated > 0) undecidable = CYCLE.UNDATED;
    else if (Object.keys(r).length === 0) undecidable = CYCLE.EMPTY;
    const reserved = {};
    let reservedReadable = Array.isArray(recurring);
    for (const b of reservedReadable ? recurring : []) {
      if (!b || typeof b.product_id !== 'string' || !Number.isInteger(b.units) || b.units < 0) { reservedReadable = false; break; }
      if (b.units > 0) add(reserved, b.product_id, b.units);
    }
    return {
      readable: true,
      undecidable,
      recurring_units: r,
      one_time_units: sorted(oneTimeUnits),
      recurring_bytes: recurringComplete ? recurringBytes : null,
      one_time_bytes: oneTimeComplete ? oneTimeBytes : null,
      unknown_blocks: unknown,
      undated_blocks: undated,
      total_bytes: totalComplete && undated === 0 ? total : null,
      ends_at: ends.length ? [...ends].sort().pop() : null,
      // When what renews now ends — the moment a reserved change starts. One
      // date, or none is claimed.
      recurring_ends_at: new Set(recurringEnds).size === 1 ? recurringEnds[0] : null,
      // Whether the reserved configuration differs from what renews THIS cycle;
      // null whenever the cycle cannot be judged or the reservation was not read.
      change_pending: undecidable !== null || !reservedReadable ? null : JSON.stringify(sorted(reserved)) !== JSON.stringify(r),
    };
  }

  /**
   * `cycleOf` on Starlink's RAW pool document, through the same parser a sync
   * uses — so the Priority writes judge the cycle exactly as the panel and the
   * server do. Null when the document is not this pool's or cannot be parsed.
   */
  function cycleOfPool(payload, poolId, at) {
    let parsed;
    try {
      parsed = dataPoolFrom(payload, poolId);
    } catch {
      return null;
    }
    if (!parsed || parsed.read_error) return null;
    return cycleOf(parsed.current_cycle, parsed.recurring, at);
  }

  globalThis.OPS_PROVIDER_SNAPSHOT = {
    SNAPSHOT_VERSION,
    BLOCK_TYPE,
    CYCLE,
    cycleOf,
    cycleOfPool,
    collect,
    collectAliasEvidence,
    dataPoolFrom,
    DATA_POOL_URL,
    DATA_POOL_ID,
    SUSPENSIONS_URL,
    suspensionCategoriesFrom,
    listServiceLines,
    chooseServiceLine,
    readErrorReason,
    TERMINAL_SELECTED,
    TERMINAL_NONE,
    TERMINAL_AMBIGUOUS,
  };
})();
