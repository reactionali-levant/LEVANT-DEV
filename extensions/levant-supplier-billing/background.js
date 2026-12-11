/**
 * Deliberately almost empty.
 *
 * The panel talks to LEVANT from the content script with an explicit
 * `Authorization` header and `credentials: 'omit'`, and to starlink.com with
 * `credentials: 'include'`. Neither needs to be proxied, and routing them
 * through here would only add a message channel to secure.
 *
 * The worker exists so the options page has a stable extension context and so
 * a future revision has somewhere to put work that genuinely needs it.
 */
chrome.runtime.onInstalled.addListener(() => {
  // Nothing to migrate yet. The listener keeps the worker registered.
});
