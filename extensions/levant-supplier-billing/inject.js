/**
 * Page-world observer: which provider account is selected RIGHT NOW.
 *
 * The Starlink account page is a single-page app. Switching accounts in the
 * dropdown changes no URL and fires no event this extension can see — but it
 * does make the page ask its own API for the account it just selected:
 *
 *     GET /api/accounts/v2/accounts?accountNumber=ACC-…
 *
 * That request IS the selection. Reading it is exact: the page has already
 * decided, and we are copying the answer rather than deriving one.
 *
 * This is deliberately not how the older ops extension does it. That one calls
 * `?limit=1` and takes `results[0]`, and falls back to regex-scanning
 * localStorage, sessionStorage and cookies for anything ACC-shaped. Both are
 * guesses, and on a login with seventy-four accounts a guess is wrong
 * seventy-three times out of seventy-four. Recording money against the wrong
 * account is the one mistake this feature must not make, so there is no
 * fallback here at all: no selection observed means the panel says so and the
 * Record button stays disabled.
 *
 * Runs in the MAIN world because `window.fetch` in the isolated world is a
 * different object from the page's. Nothing is read, stored or sent except the
 * account number, and it goes only to this extension's own content script.
 */
(() => {
  'use strict';

  // The one parameter that names a selection, and the paths that carry an ACC
  // in the URL itself. Anchored so a lookalike elsewhere in a query string
  // cannot be mistaken for the selected account.
  const ACC = /(?:^|[?&])accountNumber=(ACC-[A-Z0-9-]{8,40})(?:&|$)/;
  const ACC_IN_PATH = /\/(?:account|payments|prepayments|invoice)\/(?:account\/)?(ACC-[A-Z0-9-]{8,40})(?:\/|$)/;

  let last = null;

  const announce = (url) => {
    let m = ACC.exec(url) || ACC_IN_PATH.exec(url);
    if (!m) return;
    const acc = m[1];
    if (acc === last) return;
    last = acc;
    // Same-window only. A page cannot read this by listening on another origin,
    // and the content script checks `event.source === window` before trusting it.
    window.postMessage({ source: 'levant-supplier-billing', type: 'acc', acc }, window.location.origin);
  };

  const asUrl = (input) => {
    try {
      if (typeof input === 'string') return input;
      if (input instanceof Request) return input.url;
      if (input && typeof input.toString === 'function') return input.toString();
    } catch { /* an exotic input is not a selection */ }
    return '';
  };

  const nativeFetch = window.fetch;
  if (typeof nativeFetch === 'function') {
    window.fetch = function (input, init) {
      try { announce(asUrl(input)); } catch { /* never break the host page */ }
      return nativeFetch.apply(this, arguments);
    };
  }

  const nativeOpen = XMLHttpRequest.prototype.open;
  XMLHttpRequest.prototype.open = function (method, url) {
    try { announce(String(url || '')); } catch { /* as above */ }
    return nativeOpen.apply(this, arguments);
  };
})();
