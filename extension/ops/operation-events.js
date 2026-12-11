/*
 * What the page observer saw, turned into one «سجل عمليات Starlink» event —
 * or into nothing.
 *
 * `inject.js` runs in Starlink's page and posts bare facts about its
 * allow-listed routes. This module is the content script's side of that
 * boundary: it validates every field of the message as if the page were
 * hostile (it is another world, and another script on it could post the same
 * shape), and it decides what the operation WAS.
 *
 * ## A reactivation is never read off a URL
 *
 * Starlink's reactivation and a plan change are the same endpoint, so what an
 * update WAS comes from the state observed BEFORE it:
 *
 *   - line in Standby, `schedule=false`, onto a product PROVEN not Standby
 *       -> `service_reactivate` (from Standby)
 *   - line inactive, `schedule=false`, the product it already had
 *       -> `service_reactivate` (ended line)
 *   - line active and NOT in Standby, onto a different product PROVEN not
 *     Standby -> `service_plan_change`
 *   - an update INTO Standby, a target whose Standby-ness is unknown, no
 *     observed before-state, or anything else -> `subscription_update`
 *
 * Whether the TARGET is Standby is Starlink's own `isStandby` for that
 * product, from the change-options read the page made for the same line
 * (`targetIsStandby`, see inject.js) — never a product id. Until 0.10.7 it
 * was a comparison with the id `cy-standby-mode`, so an active `gr-` line moved by
 * hand onto `gr-standby-mode` was logged as a PLAN CHANGE, a financial event
 * nobody made. Unknown is never promoted: a generic update is a smaller
 * error than a plan change that did not happen. Entering Standby has not
 * been captured from a real operation, so a move into it is recorded as the
 * unclassified update it provably is.
 *
 * ## Starlink's own Resume
 *
 * `PUT …/subscriptions/line/{ref}/resume` (proven 2026-09-27) cancels a stop
 * that was SCHEDULED and has not happened. It is
 * `service_pause_cancelled` — «إلغاء الإيقاف المجدول» — and never a
 * reactivation.
 *
 * ## A Priority line's data blocks (0.21.0)
 *
 * Starlink's own editor — «add to current cycle» (`recurring-data`) and the
 * monthly blocks (`bulk-reserved-data-blocks`) — is `data_block_change`, with
 * the path, whether it applied to THIS cycle and the target blocks the
 * request named. Those facts are what lets LEVANT tell an upgrade applied
 * now from a one-off top-up beside a change for the next cycle
 * (`ProviderCurrentCycleUpgradeProof`); the write itself is never repeated.
 * `recurring-data`'s success is proven (200, `isValid: true`); the monthly
 * path's answer has never been captured, so an answer that did not refuse is
 * `verification_unknown` and the fresh read that follows decides.
 *
 * Pure: no request, no DOM. Executed under Node by
 * `tests/Support/ops-operation-events.mjs`.
 */
(() => {
  const SOURCE = 'slrc-observer';
  /** A provider timestamp as Starlink writes it: date, time, optional fraction, an offset. */
  const TIMESTAMP = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,7})?)?(Z|[+-]\d{2}:\d{2})$/;
  const SERVICE_LINE = /^SL-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}$/;
  const REFERENCE = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;
  const PRODUCT = /^[a-z0-9][a-z0-9-]{0,127}$/;
  const CODE = /^[A-Za-z0-9_.:-]{1,64}$/;

  const OP = {
    BILLING_CONTACT_CREATE: 'billing_contact_create',
    BILLING_CONTACT_KEEP: 'billing_contact_keep',
    BILLING_CONTACT_REPLACE: 'billing_contact_replace',
    BILLING_CONTACT_ACCESS: 'billing_contact_access',
    DATA_SHARING_CHANGE: 'data_sharing_change',
    SERVICE_PAUSE: 'service_pause',
    SERVICE_PAUSE_CANCELLED: 'service_pause_cancelled',
    SERVICE_REACTIVATE: 'service_reactivate',
    SERVICE_PLAN_CHANGE: 'service_plan_change',
    SUBSCRIPTION_UPDATE: 'subscription_update',
    DATA_BLOCK_CHANGE: 'data_block_change',
  };

  const CHANGE_PATH = { RECURRING_DATA: 'recurring_data', BULK_RESERVED: 'bulk_reserved' };
  const POOL = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;
  const MAX_BLOCKS = 8;
  const MAX_UNITS = 40;

  const SOURCE_EXTENSION = 'extension_action';
  const SOURCE_STARLINK_UI = 'starlink_ui';

  const RESULT = {
    SUCCESS: 'success',
    FAILURE: 'failure',
    VERIFICATION_UNKNOWN: 'verification_unknown',
  };

  const bool = (v) => (typeof v === 'boolean' ? v : null);
  const status = (v) => (Number.isInteger(v) && v >= 100 && v <= 599 ? v : null);
  const codes = (v) => (Array.isArray(v) ? v.filter((c) => typeof c === 'string' && CODE.test(c)).slice(0, 5) : []);

  const PATH_ENDED_LINE = 'ended_line';
  const PATH_STANDBY = 'standby';

  /**
   * Which operation a product update was, from the state seen before it and
   * Starlink's word on the target (`targetIsStandby`: true, false, or null
   * when unknown) — and, for a reactivation, which path.
   *
   * @returns {{operation: string, path: (string|null)}}
   */
  function classifyObservedUpdate({ schedule, productId, before, targetIsStandby = null }) {
    const unclassified = { operation: OP.SUBSCRIPTION_UPDATE, path: null };
    // A move INTO Standby, proven by Starlink's own flag: never a plan change.
    if (targetIsStandby === true) return unclassified;
    if (!before || typeof before.active !== 'boolean' || typeof before.productId !== 'string') return unclassified;

    if (before.isStandby === true) {
      // Out of Standby onto a product PROVEN normal; anything less is not
      // known to be a reactivation.
      return schedule === 'false' && targetIsStandby === false ? { operation: OP.SERVICE_REACTIVATE, path: PATH_STANDBY } : unclassified;
    }
    if (before.active === false) {
      // The ended line's own product: it is not Standby (the line was not).
      return schedule === 'false' && before.productId === productId
        ? { operation: OP.SERVICE_REACTIVATE, path: PATH_ENDED_LINE }
        : unclassified;
    }
    // A plan change is a financial event: only onto a product PROVEN normal.
    if (before.isStandby === false && before.productId !== productId && targetIsStandby === false) {
      return { operation: OP.SERVICE_PLAN_CHANGE, path: null };
    }
    return unclassified;
  }

  /** A provider timestamp, or null — never a guess at one. */
  function providerTimestamp(v) {
    return typeof v === 'string' && TIMESTAMP.test(v) ? v : null;
  }

  /** A value short and plain enough for the log's display columns. */
  function displayValue(v) {
    if (v === null || v === undefined) return null;
    const text = String(v).replace(/[\u0000-\u001F\u007F<>]/g, ' ').trim();
    if (text === '') return null;
    return text.length > 120 ? text.slice(0, 120) : text;
  }

  /**
   * The event for one observed message, or null when it is not one of ours
   * or does not hold together.
   *
   * @returns {{operation: string, source: string, result: string, serviceLineId: (string|null),
   *            productId: (string|null), errorCode: (string|null), details: object, succeeded: boolean} | null}
   */
  function fromObserved(message) {
    if (!message || typeof message !== 'object' || message.source !== SOURCE || message.v !== 1) return null;
    const httpStatus = status(message.httpStatus);
    if (httpStatus === null || typeof message.accepted !== 'boolean') return null;
    const accepted = message.accepted;
    const providerCodes = codes(message.errorCodes);

    const details = { http_status: httpStatus };
    if (providerCodes.length) details.provider_error_codes = providerCodes;

    if (message.kind === 'cancel_service') {
      if (typeof message.serviceLineId !== 'string' || !SERVICE_LINE.test(message.serviceLineId)) return null;
      const immediate = bool(message.isImmediate);
      if (immediate !== null) details.is_immediate = immediate;
      // When a scheduled stop lands, as Starlink answered it — what lets a
      // later sync attribute the stop to this pause, and only near that date.
      if (accepted && providerTimestamp(message.effectiveAt)) details.effective_at = message.effectiveAt;
      return {
        operation: OP.SERVICE_PAUSE,
        source: SOURCE_STARLINK_UI,
        result: accepted ? RESULT.SUCCESS : RESULT.FAILURE,
        serviceLineId: message.serviceLineId,
        productId: null,
        errorCode: accepted ? null : 'provider_refused',
        details,
        succeeded: accepted,
      };
    }

    if (message.kind === 'product_update') {
      if (typeof message.reference !== 'string' || !REFERENCE.test(message.reference)) return null;
      if (typeof message.productId !== 'string' || !PRODUCT.test(message.productId)) return null;
      const schedule = message.schedule === 'true' || message.schedule === 'false' ? message.schedule : null;

      const before = beforeOf(message);
      // Strictly a boolean from the page, or unknown — a string, a number or
      // an object claims nothing.
      const targetIsStandby = typeof message.targetIsStandby === 'boolean' ? message.targetIsStandby : null;
      const classified = classifyObservedUpdate({ schedule, productId: message.productId, before, targetIsStandby });

      if (schedule !== null) details.schedule = schedule === 'true';
      if (classified.path) details.reactivation_path = classified.path;
      return {
        operation: classified.operation,
        source: SOURCE_STARLINK_UI,
        result: accepted ? RESULT.SUCCESS : RESULT.FAILURE,
        serviceLineId: before ? before.serviceLineId : null,
        productId: message.productId,
        errorCode: accepted ? null : 'provider_refused',
        details,
        succeeded: accepted,
        // What a later read must show: the subscription the page's request
        // named (its target is `productId`, its timing `details.schedule`).
        change: { subscriptionReferenceId: message.reference },
      };
    }

    if (message.kind === 'recurring_data' || message.kind === 'bulk_reserved') {
      const monthly = message.kind === 'bulk_reserved';
      let serviceLineId = null;
      if (monthly) {
        if (typeof message.dataPoolId !== 'string' || !POOL.test(message.dataPoolId)) return null;
        serviceLineId = typeof message.serviceLineId === 'string' && SERVICE_LINE.test(message.serviceLineId) ? message.serviceLineId : null;
      } else {
        if (typeof message.reference !== 'string' || !REFERENCE.test(message.reference)) return null;
        const before = beforeOf(message);
        serviceLineId = before ? before.serviceLineId : null;
      }
      const blocks = dataBlocks(message.blocks);
      const applyToCurrentMonth = bool(message.applyToCurrentMonth);
      details.change_path = monthly ? CHANGE_PATH.BULK_RESERVED : CHANGE_PATH.RECURRING_DATA;
      if (applyToCurrentMonth !== null) details.apply_to_current_month = applyToCurrentMonth;
      if (blocks) details.data_blocks = blocks.map((b) => ({ product_id: b.productId, count: b.count }));
      return {
        operation: OP.DATA_BLOCK_CHANGE,
        source: SOURCE_STARLINK_UI,
        result: !accepted ? RESULT.FAILURE : monthly ? RESULT.VERIFICATION_UNKNOWN : RESULT.SUCCESS,
        serviceLineId,
        productId: null,
        errorCode: accepted ? null : 'provider_refused',
        details,
        // Not refused: the read that follows says what Starlink did.
        succeeded: accepted,
        // What that read must show: the line's reference and pool when the
        // page named them, the target, and whether it was for this cycle.
        change: {
          subscriptionReferenceId: monthly ? null : message.reference,
          dataPoolId: monthly ? message.dataPoolId : null,
          blocks,
          currentCycle: applyToCurrentMonth,
        },
      };
    }

    if (message.kind === 'subscription_resume') {
      if (typeof message.reference !== 'string' || !REFERENCE.test(message.reference)) return null;
      const before = beforeOf(message);
      return {
        operation: OP.SERVICE_PAUSE_CANCELLED,
        source: SOURCE_STARLINK_UI,
        result: accepted ? RESULT.SUCCESS : RESULT.FAILURE,
        serviceLineId: before ? before.serviceLineId : null,
        productId: null,
        errorCode: accepted ? null : 'provider_refused',
        details,
        succeeded: accepted,
      };
    }

    return null;
  }

  /**
   * The target blocks as the page's request named them — every entry a
   * product id and a count Starlink's editor could send — or null. One bad
   * entry voids the whole target: half a configuration proves nothing.
   */
  function dataBlocks(raw) {
    if (!Array.isArray(raw) || raw.length === 0 || raw.length > MAX_BLOCKS) return null;
    const out = [];
    for (const b of raw) {
      if (!b || typeof b !== 'object' || typeof b.productId !== 'string' || !PRODUCT.test(b.productId)
        || !Number.isInteger(b.count) || b.count < 0 || b.count > MAX_UNITS) return null;
      out.push({ productId: b.productId, count: b.count });
    }
    return out;
  }

  /** The line as the page last read it, every field validated as untrusted. */
  function beforeOf(message) {
    const raw = message.before && typeof message.before === 'object' ? message.before : null;
    return raw ? {
      serviceLineId: typeof raw.serviceLineId === 'string' && SERVICE_LINE.test(raw.serviceLineId) ? raw.serviceLineId : null,
      active: bool(raw.active),
      isStandby: bool(raw.isStandby),
      productId: typeof raw.productId === 'string' && PRODUCT.test(raw.productId) ? raw.productId : null,
    } : null;
  }

  // Readback proves state, not authorship. A resumed or unanswered attempt
  // must never be promoted to a successful replacement by this extension.
  function replacementResult({ createAccepted, deleteAccepted, readbackVerified, recovered } = {}) {
    return createAccepted === true && deleteAccepted === true && readbackVerified === true && recovered === false
      ? RESULT.SUCCESS : RESULT.VERIFICATION_UNKNOWN;
  }

  globalThis.OPS_OPERATION_EVENTS = {
    replacementResult,
    OBSERVER_SOURCE: SOURCE,
    OPERATIONS: OP,
    CHANGE_PATH,
    SOURCE_EXTENSION,
    SOURCE_STARLINK_UI,
    RESULTS: RESULT,
    PATH_ENDED_LINE,
    PATH_STANDBY,
    classifyObservedUpdate,
    displayValue,
    providerTimestamp,
    fromObserved,
  };
})();
