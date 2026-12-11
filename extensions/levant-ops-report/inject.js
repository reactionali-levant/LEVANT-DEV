// inject.js — runs in the PAGE context (NOT the content-script isolated
// world), injected by content.js as a <script src=...> tag. Its only job
// is to monkey-patch window.fetch so we can detect a successful login
// (POST /api/auth/v1/sign-in returning 200 OK) and send the tab to
// /account/home. Starlink sometimes performs its own post-login
// navigation to the site root, so we also leave a short-lived marker
// that content.js can use as a fallback after a reload.
//
// Non-matching requests pass through untouched. Failed sign-in attempts
// (401 wrong password, network errors, etc.) are intentionally NOT
// redirected — the user stays on /auth/login so the form can show its
// own error.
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

    // Anything other than the sign-in POST: pass through untouched
    // (preserve the exact promise shape Starlink's code expects).
    if (method !== "POST" || url.indexOf(SIGNIN_PATH) === -1) {
      return originalFetch.apply(this, arguments);
    }

    // Sign-in POST: let it run, then peek at the status. Don't read the
    // body — Starlink's own code still needs to consume it.
    const promise = originalFetch.apply(this, arguments);
    promise
      .then((res) => {
        try {
          if (!redirected && res && res.ok && res.status === 200) {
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
  };
})();
