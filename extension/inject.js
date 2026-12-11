// inject.js — runs in the PAGE context (NOT the content-script isolated
// world), injected by ops.js as a <script src=...> tag. Two jobs, both
// narrow:
//
// 1. The login accelerator. Detect a successful sign-in (POST
//    /api/auth/v1/sign-in returning 200 OK) and send the tab to
//    /account/home. Starlink sometimes performs its own post-login
//    navigation to the site root, so we also leave a short-lived marker
//    that the content script can use as a fallback after a reload. Failed
//    sign-in attempts are intentionally NOT redirected — the user stays on
//    /auth/login so the form can show its own error.
//
// 2. The operation observer, for «سجل عمليات Starlink». When the employee
//    pauses or reactivates a line with Starlink's OWN buttons, the page's
//    request never passes through the extension — so it is observed here,
//    and only here, for exactly seven routes:
//
//      GET    /api/webagg/v2/accounts/service-line/{SL}            the state BEFORE (kept in memory)
//      GET    /api/webagg/v1/public/subscriptions/change-options/{SL}
//                                                                  which offered products ARE Standby (kept in memory)
//      DELETE /api/webagg/v2/accounts/cancel-service/{SL}          a pause
//      POST   /api/webagg/v1/public/subscriptions/line/{ref}/product/{productId}/update
//
//      PUT    /api/webagg/v1/public/subscriptions/line/{ref}/resume  cancelling a SCHEDULED stop
//
//      PUT    /api/webagg/v1/public/subscriptions/line/{ref}/recurring-data
//                                                                  a Priority line's data blocks, «add to current cycle»
//      POST   /api/accounts/v1/accounts/public/data-pool/{pool}/bulk-reserved-data-blocks
//                                                                  a Priority line's monthly blocks
//
//    Everything else passes through untouched and unread. For these, the
//    observer keeps identifiers, the HTTP status, `isValid`, the provider's
//    error CODES, `isImmediate`, `schedule` and the stop date a pause answers
//    with — never a header, a cookie, a token, a request body or a response
//    body — and hands them to the content script with window.postMessage. It
//    never sends a request of its own and never repeats one: the content
//    script records the event and runs a read-only LEVANT sync.
//
//    Not a classifier. Whether a product update was a reactivation is
//    decided by the content script from the state observed BEFORE it
//    (OPS_OPERATION_EVENTS), never from the URL alone.
//
//    Whether the update's TARGET is a Standby product (0.10.7) is Starlink's
//    own word, from the change-options read the page made for that line:
//    each offered product's `productId` and `isStandby`, nothing else — no
//    price, description or account field — kept in memory for at most
//    MAX_OPTION_LINES lines and MAX_OPTION_PRODUCTS products each, and
//    replaced by every fresh read. An accepted update does NOT forget them:
//    whether a product IS Standby is the product's, not the line's state, and
//    Starlink's page need not read the options again before the employee
//    leaves Standby — forgetting them turned a manual Standby exit into an
//    unclassified update and lost the reactivation it proves. Only the
//    one boolean for the updated product is posted (`targetIsStandby`,
//    null when unknown), looked up under the line the update's own
//    before-state names: one line's products never classify another's. It
//    replaced an id check (`cy-standby-mode`) that M1696's `gr-standby-mode`
//    passed straight through, so a manual move into Standby read as a plan
//    change.
//
//    A data-block change (0.21.0) is the one case where the REQUEST says what
//    the operation was: Starlink's answer carries no blocks, and whether the
//    employee chose «add to current cycle» is only in what the page sent. So
//    for these two routes alone the request body is read — once, as the
//    string the page passed (or a bounded clone of its Request) — and reduced
//    to three facts:
//    `applyToCurrentMonth`, and each block's product id and count. Nothing
//    else from it is kept, a body that does not parse whole gives no blocks at
//    all (never half a target), and the body itself is never posted. Both the
//    method and success of `recurring-data` are proven: Starlink's own route
//    table names PUT, and an employee's real «add to current cycle»
//    (2026-11-10) answered 200 with `isValid: true`. `bulk-reserved-data-blocks`
//    is POST in Starlink's code and its answer has never been captured, so an
//    accepted one is reported as unverified: the fresh read that follows
//    decides what changed, never this answer. The pool's line comes from the
//    line read the page made (its `dataPoolId`), never from a guess.
(() => {
  if (window.__slrcLoginInterceptorLoaded) return;
  window.__slrcLoginInterceptorLoaded = true;

  const SIGNIN_PATH = "/api/auth/v1/sign-in";
  const HOME_PATH = "/account/home";
  const REDIRECT_UNTIL_KEY = "__slrcAccountHomeRedirectUntil";
  const REDIRECT_WINDOW_MS = 15000;
  const originalFetch = window.fetch;

  // Guard so we only redirect once even if multiple sign-in POSTs
  // happen back-to-back.
  let redirected = false;

  const markPendingAccountRedirect = () => {
    try {
      sessionStorage.setItem(
        REDIRECT_UNTIL_KEY,
        String(Date.now() + REDIRECT_WINDOW_MS),
      );
    } catch {
      /* storage can be blocked; redirect still works without fallback */
    }
  };

  const redirectToAccountHome = () => {
    markPendingAccountRedirect();
    const homeUrl = new URL(HOME_PATH, window.location.origin).href;
    if (window.location.href !== homeUrl) {
      window.location.replace(homeUrl);
    }
  };

  // ---------- operation observer ----------

  const OBSERVER_SOURCE = "slrc-observer";
  const SL = "SL-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}";
  const SERVICE_LINE_READ = new RegExp("^/api/webagg/v2/accounts/service-line/(" + SL + ")$");
  const OPTIONS_READ = new RegExp("^/api/webagg/v1/public/subscriptions/change-options/(" + SL + ")$");
  const PRODUCT = /^[a-z0-9][a-z0-9-]{0,127}$/;
  const CANCEL_SERVICE = new RegExp("^/api/webagg/v2/accounts/cancel-service/(" + SL + ")$");
  const PRODUCT_UPDATE = /^\/api\/webagg\/v1\/public\/subscriptions\/line\/([A-Za-z0-9][A-Za-z0-9-]{2,63})\/product\/([a-z0-9][a-z0-9-]{0,127})\/update$/;
  const RESUME = /^\/api\/webagg\/v1\/public\/subscriptions\/line\/([A-Za-z0-9][A-Za-z0-9-]{2,63})\/resume$/;
  const RECURRING_DATA = /^\/api\/webagg\/v1\/public\/subscriptions\/line\/([A-Za-z0-9][A-Za-z0-9-]{2,63})\/recurring-data$/;
  const BULK_RESERVED = /^\/api\/accounts\/v1\/accounts\/public\/data-pool\/([A-Za-z0-9][A-Za-z0-9-]{2,63})\/bulk-reserved-data-blocks$/;
  const POOL = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;
  /** Starlink's own editor never sends more sizes than a base offers, nor more than 40 of one. */
  const MAX_BLOCKS = 8;
  const MAX_UNITS = 40;
  const TIMESTAMP = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,7})?)?(Z|[+-]\d{2}:\d{2})$/;
  const CODE = /^[A-Za-z0-9_.:-]{1,64}$/;
  const MAX_REMEMBERED = 50;
  const MAX_OPTION_LINES = 20;
  const MAX_OPTION_PRODUCTS = 32;
  /** The only routes whose request body is read — each reduced to its named facts. */
  const READS_BODY = new Set(["cancel_service", "recurring_data", "bulk_reserved"]);

  // subscriptionReferenceId -> the line as the page last READ it. Memory
  // only; gone with the tab.
  const lines = new Map();
  // serviceLineId -> (productId -> isStandby), from the line's last
  // change-options read. Memory only, bounded, never posted whole.
  const standbyByLine = new Map();
  // dataPoolId -> serviceLineId, from the same line reads: which line a
  // pool's monthly blocks belong to. Memory only, bounded.
  const lineByPool = new Map();

  /** Which allow-listed route this is, or null for everything else. */
  const route = (method, rawUrl) => {
    let url;
    try {
      url = new URL(String(rawUrl), window.location.origin);
    } catch {
      return null;
    }
    if (url.origin !== window.location.origin) return null;

    let hit = null;
    if (method === "GET" && (hit = SERVICE_LINE_READ.exec(url.pathname))) {
      return { kind: "line_read", serviceLineId: hit[1] };
    }
    if (method === "GET" && (hit = OPTIONS_READ.exec(url.pathname))) {
      return { kind: "options_read", serviceLineId: hit[1] };
    }
    if (method === "DELETE" && (hit = CANCEL_SERVICE.exec(url.pathname))) {
      return { kind: "cancel_service", serviceLineId: hit[1] };
    }
    if (method === "PUT" && (hit = RESUME.exec(url.pathname))) {
      return { kind: "resume", reference: hit[1] };
    }
    if (method === "PUT" && (hit = RECURRING_DATA.exec(url.pathname))) {
      return { kind: "recurring_data", reference: hit[1] };
    }
    if (method === "POST" && (hit = BULK_RESERVED.exec(url.pathname))) {
      return { kind: "bulk_reserved", dataPoolId: hit[1] };
    }
    if (method === "POST" && (hit = PRODUCT_UPDATE.exec(url.pathname))) {
      const schedule = url.searchParams.get("schedule");
      return {
        kind: "product_update",
        reference: hit[1],
        productId: hit[2],
        schedule: schedule === "true" || schedule === "false" ? schedule : null,
      };
    }
    return null;
  };

  const errorCodes = (json) => {
    const errors = json && Array.isArray(json.errors) ? json.errors : [];
    const out = [];
    for (const e of errors.slice(0, 5)) {
      const code = e && (e.errorCode || e.code);
      if (typeof code === "string" && CODE.test(code)) out.push(code);
    }
    return out;
  };

  const remember = (serviceLineId, json) => {
    const sub = json && json.content && json.content.subscription;
    if (!sub || typeof sub.subscriptionReferenceId !== "string") return;
    if (lines.size >= MAX_REMEMBERED) lines.delete(lines.keys().next().value);
    lines.set(sub.subscriptionReferenceId, {
      serviceLineId,
      active: typeof sub.active === "boolean" ? sub.active : null,
      isStandby: typeof sub.isStandby === "boolean" ? sub.isStandby : null,
      productId: typeof sub.productId === "string" ? sub.productId : null,
    });
    if (typeof sub.dataPoolId === "string" && POOL.test(sub.dataPoolId)) {
      lineByPool.delete(sub.dataPoolId);
      if (lineByPool.size >= MAX_REMEMBERED) lineByPool.delete(lineByPool.keys().next().value);
      lineByPool.set(sub.dataPoolId, serviceLineId);
    }
  };

  /**
   * From a change-options answer: which products ARE Standby, by Starlink's
   * own `isStandby` — the current product and every offered one — and
   * nothing else. A product without a readable flag is left out (unknown).
   * The line's previous entry is replaced, never merged.
   */
  const rememberOptions = (serviceLineId, json) => {
    const content = json && json.content;
    if (!content || typeof content !== "object") return;
    const products = new Map();
    const take = (product) => {
      if (products.size >= MAX_OPTION_PRODUCTS || !product || typeof product !== "object") return;
      if (typeof product.productId === "string" && PRODUCT.test(product.productId) && typeof product.isStandby === "boolean") {
        products.set(product.productId, product.isStandby);
      }
    };
    take(content.currentProduct);
    if (Array.isArray(content.changeOptions)) {
      for (const option of content.changeOptions) take(option && option.productResponse);
    }
    standbyByLine.delete(serviceLineId);
    if (standbyByLine.size >= MAX_OPTION_LINES) standbyByLine.delete(standbyByLine.keys().next().value);
    standbyByLine.set(serviceLineId, products);
  };

  /** Starlink's word on the update's target, for the line it updates — true, false or unknown (null). */
  const targetIsStandby = (before, productId) => {
    const products = before && before.serviceLineId ? standbyByLine.get(before.serviceLineId) : null;
    return products && products.has(productId) ? products.get(productId) : null;
  };

  /** `isImmediate` from a cancel-service body, and nothing else from it. */
  const immediacy = (body) => {
    if (typeof body !== "string") return null;
    try {
      const parsed = JSON.parse(body);
      return parsed && typeof parsed.isImmediate === "boolean" ? parsed.isImmediate : null;
    } catch {
      return null;
    }
  };

  /** A block count Starlink's editor could send, or null. */
  const units = (v) => (Number.isInteger(v) && v >= 0 && v <= MAX_UNITS ? v : null);

  /**
   * From a `recurring-data` body: `applyToCurrentMonth` and the target
   * blocks, or null blocks when any entry is not a product id and a count.
   */
  const recurringData = (body) => {
    let parsed = null;
    try {
      parsed = typeof body === "string" ? JSON.parse(body) : null;
    } catch {
      parsed = null;
    }
    const apply = parsed && typeof parsed.applyToCurrentMonth === "boolean" ? parsed.applyToCurrentMonth : null;
    const list = parsed && Array.isArray(parsed.recurringDataBlocks) ? parsed.recurringDataBlocks : null;
    let blocks = list && list.length > 0 && list.length <= MAX_BLOCKS ? [] : null;
    for (const b of blocks ? list : []) {
      if (!b || typeof b.productId !== "string" || !PRODUCT.test(b.productId) || units(b.count) === null) {
        blocks = null;
        break;
      }
      blocks.push({ productId: b.productId, count: b.count });
    }
    return { applyToCurrentMonth: apply, blocks };
  };

  /**
   * From a `bulk-reserved-data-blocks` body (an array, one entry per size):
   * the target blocks, and `applyToCurrentMonth` only when every entry says
   * the same. An entry for another pool spoils the whole target.
   */
  const bulkReserved = (body, dataPoolId) => {
    let list = null;
    try {
      list = typeof body === "string" ? JSON.parse(body) : null;
    } catch {
      list = null;
    }
    if (!Array.isArray(list) || list.length === 0 || list.length > MAX_BLOCKS) return { applyToCurrentMonth: null, blocks: null };
    const blocks = [];
    const applies = new Set();
    for (const b of list) {
      if (!b || b.dataPoolId !== dataPoolId || typeof b.topUpProductId !== "string" || !PRODUCT.test(b.topUpProductId)
        || units(b.reservedUnits) === null) {
        return { applyToCurrentMonth: null, blocks: null };
      }
      blocks.push({ productId: b.topUpProductId, count: b.reservedUnits });
      applies.add(typeof b.applyToCurrentMonth === "boolean" ? b.applyToCurrentMonth : null);
    }
    const apply = applies.size === 1 ? [...applies][0] : null;
    return { applyToCurrentMonth: apply, blocks };
  };

  const post = (fact) => {
    try {
      window.postMessage(Object.assign({ source: OBSERVER_SOURCE, v: 1 }, fact), window.location.origin);
    } catch {
      /* never let the observer break the page */
    }
  };

  const observe = (observed, status, json, requestBody) => {
    if (observed.kind === "line_read") {
      if (status === 200) remember(observed.serviceLineId, json);
      return;
    }
    if (observed.kind === "options_read") {
      if (status === 200) rememberOptions(observed.serviceLineId, json);
      return;
    }

    if (observed.kind === "cancel_service") {
      const accepted = status >= 200 && status < 300 && !(json && json.isValid === false);
      post({
        kind: "cancel_service",
        serviceLineId: observed.serviceLineId,
        isImmediate: immediacy(requestBody),
        // The one value read from the answer: the date the stop takes effect.
        effectiveAt: accepted && json && typeof json.content === "string" && TIMESTAMP.test(json.content) ? json.content : null,
        httpStatus: status,
        accepted,
        errorCodes: errorCodes(json),
      });
      return;
    }

    if (observed.kind === "bulk_reserved") {
      const target = bulkReserved(requestBody, observed.dataPoolId);
      post({
        kind: "bulk_reserved",
        dataPoolId: observed.dataPoolId,
        serviceLineId: lineByPool.get(observed.dataPoolId) || null,
        applyToCurrentMonth: target.applyToCurrentMonth,
        blocks: target.blocks,
        httpStatus: status,
        // Never captured: not refused is all this answer can say.
        accepted: status >= 200 && status < 300 && !(json && json.isValid === false),
        errorCodes: errorCodes(json),
      });
      return;
    }

    const before = lines.get(observed.reference) || null;
    if (observed.kind === "recurring_data") {
      const target = recurringData(requestBody);
      post({
        kind: "recurring_data",
        reference: observed.reference,
        before: before ? { serviceLineId: before.serviceLineId } : null,
        applyToCurrentMonth: target.applyToCurrentMonth,
        blocks: target.blocks,
        httpStatus: status,
        // As captured: 200, `isValid: true`, and no error beside it.
        accepted: status === 200 && !!json && json.isValid === true
          && (json.errors === undefined || json.errors === null || (Array.isArray(json.errors) && json.errors.length === 0)),
        errorCodes: errorCodes(json),
      });
      return;
    }

    const accepted = status === 200 && !!json && json.isValid === true
      && Array.isArray(json.errors) && json.errors.length === 0;

    if (observed.kind === "resume") {
      post({
        kind: "subscription_resume",
        reference: observed.reference,
        before: before ? { serviceLineId: before.serviceLineId } : null,
        httpStatus: status,
        accepted,
        errorCodes: errorCodes(json),
      });
      return;
    }

    const target = targetIsStandby(before, observed.productId);
    // An accepted update makes the LINE's remembered state stale: the next
    // update must be classified from a fresh line read, never from this one.
    // The products' Standby flags stay — they describe the products.
    if (accepted) lines.delete(observed.reference);

    post({
      kind: "product_update",
      reference: observed.reference,
      productId: observed.productId,
      schedule: observed.schedule,
      targetIsStandby: target,
      before: before ? { serviceLineId: before.serviceLineId, active: before.active, isStandby: before.isStandby, productId: before.productId } : null,
      httpStatus: status,
      accepted,
      errorCodes: errorCodes(json),
    });
  };

  /**
   * Starlink's real client calls fetch(Request), not fetch(url, { body })
   * (1030, 2026-11-12). Read only a CLONE on the body-bearing allow-list:
   * never consume the page's request, delay its send, or inspect headers.
   * A slow/large/unreadable body is unknown, not a guessed target.
   */
  const MAX_REQUEST_BYTES = 16384;
  const REQUEST_READ_TIMEOUT_MS = 1000;
  const fetchRequestBody = (observed, input, init) => {
    if (!READS_BODY.has(observed.kind)) return null;
    // Fetch uses a non-null init.body over the Request's body. Never fall
    // back to the old target when the overriding body is unsupported.
    if (init && init.body != null) {
      return typeof init.body === "string" && init.body.length <= MAX_REQUEST_BYTES
        && new TextEncoder().encode(init.body).byteLength <= MAX_REQUEST_BYTES ? init.body : null;
    }
    if (!(input instanceof Request)) return null;
    let reader;
    try {
      const body = input.clone().body;
      if (!body) return null;
      reader = body.getReader();
    } catch {
      return null;
    }
    const cancel = () => { void reader.cancel().catch(() => {}); };
    let timer;
    const read = (async () => {
      try {
        const decoder = new TextDecoder("utf-8", { fatal: true });
        let size = 0;
        let text = "";
        while (true) {
          const part = await reader.read();
          if (part.done) return text + decoder.decode();
          size += part.value.byteLength;
          if (size > MAX_REQUEST_BYTES) { cancel(); return null; }
          text += decoder.decode(part.value, { stream: true });
        }
      } catch {
        cancel();
        return null;
      } finally {
        reader.releaseLock();
      }
    })();
    const timeout = new Promise((resolve) => {
      timer = setTimeout(() => { cancel(); resolve(null); }, REQUEST_READ_TIMEOUT_MS);
    });
    return Promise.race([read, timeout]).finally(() => clearTimeout(timer));
  };

  /** Clone the response immediately, before the page can consume it. */
  const observeFetchResponse = (observed, response, requestBody) => {
    const status = response.status;
    const json = response.clone().json().catch(() => null);
    Promise.all([json, requestBody])
      .then(([answer, body]) => observe(observed, status, answer, body))
      .catch(() => { /* never let observation break the page */ });
  };

  window.fetch = function (input, init) {
    // Determine URL + method safely without throwing on Request objects.
    let url = "";
    let method = "GET";
    try {
      if (typeof input === "string") {
        url = input;
      } else if (input instanceof Request) {
        url = input.url;
        method = input.method || method;
      } else if (input && input.url) {
        url = String(input.url);
      }
      if (init && init.method) method = init.method;
      method = String(method).toUpperCase();
    } catch {
      return originalFetch.apply(this, arguments);
    }

    if (method === "POST" && url.indexOf(SIGNIN_PATH) !== -1) {
      // Sign-in POST: let it run, then peek at the status. Don't read the
      // body — Starlink's own code still needs to consume it.
      const promise = originalFetch.apply(this, arguments);
      promise
        .then((signIn) => {
          try {
            if (!redirected && signIn && signIn.ok && signIn.status === 200) {
              redirected = true;
              redirectToAccountHome();
            }
          } catch {
            /* noop — never let our hook break the page */
          }
        })
        .catch(() => {
          /* Network error: let the page handle it. No redirect. */
        });
      return promise;
    }

    let observed = null;
    try {
      observed = route(method, url);
    } catch {
      observed = null;
    }
    // Anything off the allow-list: pass through untouched (preserve the
    // exact promise shape Starlink's code expects).
    if (!observed) {
      return originalFetch.apply(this, arguments);
    }

    const requestBody = fetchRequestBody(observed, input, init);
    const promise = originalFetch.apply(this, arguments);
    // Registered before the promise is handed back, so the clone is taken
    // before the page reads the body.
    promise
      .then((response) => {
        try {
          observeFetchResponse(observed, response, requestBody);
        } catch {
          /* never let the observer break the page */
        }
      })
      .catch(() => {
        /* A request that never answered changed nothing we can report. */
      });
    return promise;
  };

  // Starlink's client also uses XMLHttpRequest. Same routes, same facts.
  const XHR = window.XMLHttpRequest;
  if (XHR && XHR.prototype) {
    const originalOpen = XHR.prototype.open;
    const originalSend = XHR.prototype.send;

    XHR.prototype.open = function (method, url) {
      try {
        this.__slrcObserved = route(String(method || "GET").toUpperCase(), url);
      } catch {
        this.__slrcObserved = null;
      }
      return originalOpen.apply(this, arguments);
    };

    XHR.prototype.send = function (body) {
      const observed = this.__slrcObserved;
      if (observed) {
        const requestBody = READS_BODY.has(observed.kind) && typeof body === "string" ? body : null;
        this.addEventListener("loadend", () => {
          // Status 0 is a request that never answered: nothing to report.
          if (!this.status) return;
          try {
            let json = null;
            if (this.responseType === "json") {
              json = this.response;
            } else if (this.responseType === "" || this.responseType === "text") {
              try {
                json = JSON.parse(this.responseText);
              } catch {
                json = null;
              }
            }
            observe(observed, this.status, json, requestBody);
          } catch {
            /* never let the observer break the page */
          }
        });
      }
      return originalSend.apply(this, arguments);
    };
  }
})();
