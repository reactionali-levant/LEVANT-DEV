/*
 * What state a Starlink line is in — ONE answer, from Starlink's own flags,
 * for every surface that asks: the workspace's badge, the reactivation
 * button's availability, the reactivation itself, its preflight and its
 * read-back.
 *
 *   standby_pending  `isStandbyPending` true — on the way into Standby
 *   standby          `isStandby` true; or the flag not read and the line's
 *                    CURRENT product says `isStandby` (change-options)
 *   suspended        `isSuspended` true
 *   paused           `isPaused` true
 *   active           `active` true
 *   inactive         `active` false — an ended line
 *   unknown          nothing above can be vouched for, or the flags contradict
 *
 * ## Why one
 *
 * M1696 (2026-10-04): the workspace drew «وضع الاستعداد» from the line's
 * `isStandby` flag, while the reactivation refused «الخط ليس في وضع
 * الاستعداد» because it ALSO demanded the product id `cy-standby-mode` — and
 * M1696's account is on Starlink's `gr-` catalogue, whose Standby product is
 * `gr-standby-mode`. Two surfaces, two definitions, one line. Standby is now
 * decided here from structured provider fields only — the line's flags and
 * the product's own `isStandby` — and never from a product id or a name.
 *
 * Contradiction is not a vote: the line's `isStandby` and its own current
 * product's `isStandby` disagreeing — either way round — is `unknown`, and
 * every write refuses it (the badge then says nothing rather than «وضع
 * الاستعداد» beside a button that refuses).
 *
 * Pure: no request, no DOM, no clock. Executed under Node by
 * `tests/Support/ops-line-state.mjs`.
 */
(() => {
  const STATE = Object.freeze({
    ACTIVE: 'active',
    INACTIVE: 'inactive',
    STANDBY: 'standby',
    STANDBY_PENDING: 'standby_pending',
    SUSPENDED: 'suspended',
    PAUSED: 'paused',
    UNKNOWN: 'unknown',
  });

  /**
   * @param {{active?: *, isStandby?: *, isStandbyPending?: *, isSuspended?: *, isPaused?: *, productIsStandby?: *}} flags
   *        each read as the exact boolean or not at all; `productIsStandby` is
   *        the CURRENT product's own `isStandby`, when change-options was read
   */
  function classify(flags) {
    const f = flags && typeof flags === 'object' ? flags : {};
    // The line's flag and its own product's flag disagree, either way round.
    if (typeof f.isStandby === 'boolean' && typeof f.productIsStandby === 'boolean' && f.isStandby !== f.productIsStandby) return STATE.UNKNOWN;
    if (f.isStandbyPending === true) return STATE.STANDBY_PENDING;
    if (f.isStandby === true) return STATE.STANDBY;
    if (f.isStandby !== false && f.productIsStandby === true) return STATE.STANDBY;
    if (f.isSuspended === true) return STATE.SUSPENDED;
    if (f.isPaused === true) return STATE.PAUSED;
    if (f.active === true) return STATE.ACTIVE;
    if (f.active === false) return STATE.INACTIVE;
    return STATE.UNKNOWN;
  }

  /**
   * A raw service-line `subscription` (camelCase, as Starlink sends it), and
   * optionally the raw change-options document: its `currentProduct` speaks
   * only when it is the line's own product.
   */
  function fromProvider(subscription, changeOptions) {
    const sub = subscription && typeof subscription === 'object' ? subscription : {};
    const options = changeOptions && typeof changeOptions === 'object' && changeOptions.content && typeof changeOptions.content === 'object'
      ? changeOptions.content : null;
    const current = options && options.currentProduct && typeof options.currentProduct === 'object' ? options.currentProduct : null;
    const sameProduct = current && typeof current.productId === 'string' && current.productId === sub.productId;
    return classify({
      active: sub.active,
      isStandby: sub.isStandby,
      isStandbyPending: sub.isStandbyPending,
      isSuspended: sub.isSuspended,
      isPaused: sub.isPaused,
      productIsStandby: sameProduct ? current.isStandby : undefined,
    });
  }

  /** The sync snapshot's `subscription` (snake_case), as the workspace holds it. */
  function fromSnapshot(subscription) {
    const sub = subscription && typeof subscription === 'object' ? subscription : {};
    return classify({
      active: sub.active,
      isStandby: sub.is_standby,
      isStandbyPending: sub.is_standby_pending,
      isSuspended: sub.is_suspended,
      isPaused: sub.is_paused,
    });
  }

  const isStandbyState = (state) => state === STATE.STANDBY || state === STATE.STANDBY_PENDING;

  globalThis.OPS_LINE_STATE = { STATE, classify, fromProvider, fromSnapshot, isStandbyState };
})();
