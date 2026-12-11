/*
 * Approved Plan Change, pure rules shared by the real extension and Node tests.
 * Dynamic requests carry commercial plan IDs and frozen labels. The legacy
 * pair is accepted unchanged for old requests; no allowance selects a target.
 * LEVANT names current and offered SKUs for this exact account and request.
 * Descriptions never grant trust: dynamic writes need approved mapped IDs and
 * a server execution claim, legacy writes retain the known-product allowlist.
 * After confirmation, reread the pinned line/options, match SKU, subscription,
 * active state, target and exact timing. Read-back requires both documents to
 * agree. Unknown results retain the server hold and never trigger another write.
 * The captured immediate write uses POST .../product/{id}/update?schedule=false
 * with {}. Real schedule=true remains unverified and separately gated OFF by
 * the server, even when a published plan offers next-cycle request selection.
 * No HTTP, DOM or credentials here. Contract: STARLINK_OPERATIONS_PROVIDER_SYNC.
 */
(() => {
  const X = globalThis.OPS_REACTIVATION;

  const REFERENCE = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;
  const PACKAGES = ['100gb', 'unlimited'];

  const R = {
    NO_REQUEST: 'no_request',
    // LEVANT's master automated-plan-change kill-switch is off: the request is
    // shown and worked BY HAND, never written automatically. Echoed by
    // account-context (`automated_execution_enabled`); the server's claim
    // refuses it too, so an absent/true field keeps the prior behaviour.
    AUTOMATION_OFF: 'automation_off',
    // LEVANT could not name the packages for this read: nothing is decided.
    LEVANT_PLAN_UNAVAILABLE: 'levant_plan_unavailable',
    // LEVANT answered that the page's evidence names no single account — a
    // definite no, said as itself rather than as "try again later".
    LEVANT_ACCOUNT_UNMATCHED: 'levant_account_unmatched',
    // LEVANT recognises the line's product or the target only from Starlink's
    // words (`description`): shown and compared, never written to (0.10.8).
    PROVIDER_PRODUCT_NOT_TRUSTED: 'provider_product_not_trusted',
    NO_SUBSCRIPTION: 'no_subscription',
    STATE_UNREADABLE: 'state_unreadable',
    NOT_ACTIVE: 'not_active',
    PAUSED: 'paused',
    SUSPENDED: 'suspended',
    STANDBY: 'standby',
    PENDING_ACTIVATION: 'pending_activation',
    CANNOT_CHANGE: 'cannot_change_service',
    STOP_SCHEDULED: 'stop_scheduled',
    DATA_POOL: 'data_pool',
    DELAYED_PRODUCT: 'delayed_product',
    NO_REFERENCE: 'no_reference',
    CURRENT_PLAN_UNSUPPORTED: 'current_plan_unsupported',
    PLAN_CHANGED_SINCE_REQUEST: 'plan_changed_since_request',
    OPTIONS_UNREADABLE: 'options_unreadable',
    PENDING_PRODUCT: 'pending_product',
    CURRENT_PRODUCT_MISMATCH: 'current_product_mismatch',
    TARGET_NOT_OFFERED: 'target_not_offered',
    TARGET_AMBIGUOUS: 'target_ambiguous',
    // From OPS_REACTIVATION.selectOption(), for the one target option.
    UNSUPPORTED_OPTION: 'unsupported_option',
    NO_IMMEDIATE_VARIANT: 'no_immediate_variant',
    AMBIGUOUS_IMMEDIATE_VARIANT: 'ambiguous_immediate_variant',
    SCHEDULED_OPTION: 'scheduled_option',
    PRICING_UNREADABLE: 'pricing_unreadable',
    // Only after Confirm, when the fresh read no longer matches the dialog.
    SERVICE_LINE_CHANGED: 'service_line_changed',
    ACCOUNT_CHANGED: 'account_changed',
    REFERENCE_CHANGED: 'reference_changed',
    CURRENT_PRODUCT_CHANGED: 'current_product_changed',
  };

  const content = (doc) => (doc && typeof doc === 'object' && doc.content && typeof doc.content === 'object' ? doc.content : null);
  const present = (v) => v !== null && v !== undefined && v !== '' && !(Array.isArray(v) && v.length === 0);
  const subscriptionOf = (serviceLine) => {
    const line = content(serviceLine);
    return line && line.subscription && typeof line.subscription === 'object' ? line.subscription : null;
  };

  /**
   * LEVANT's naming for this read, checked for shape — or null. It is about
   * the products of THIS read: `currentProductId` is the product LEVANT's
   * answer says it named (account-context echoes it), and it must be the
   * line's own, or the classification is of something else.
   */
  function packagesOf(packages) {
    if (!packages || typeof packages !== 'object' || !packages.offered || typeof packages.offered !== 'object') return null;
    return {
      currentProductId: typeof packages.currentProductId === 'string' ? packages.currentProductId : null,
      current: PACKAGES.includes(packages.current) ? packages.current : null,
      // How LEVANT knows the line's own product (`known_product_id` or `description`).
      currentSource: typeof packages.currentSource === 'string' ? packages.currentSource : null,
      currentPlanId: Number.isInteger(packages.currentPlanId) && packages.currentPlanId > 0 ? packages.currentPlanId : null,
      currentPlanName: typeof packages.currentPlanName === 'string' ? packages.currentPlanName : null,
      offered: packages.offered,
    };
  }

  /**
   * What LEVANT says an offered product IS — its own key only, never one
   * inherited — or undefined. Compared with the request's target, which is
   * always one of the two packages, so nothing else LEVANT could send names
   * a target.
   */
  const offeredPackage = (offered, productId) => (X.offeredPlanOf(offered, productId) || {}).package;

  /**
   * LEVANT's request: a pair of its two packages, different, at a known
   * revision (what LEVANT's claim must be asked for) — or null. A request
   * LEVANT says is already held for Starlink (`execution`) is still a request;
   * whether it may be executed is the display gate's and the claim's answer.
   */
  function requestPair(request) {
    if (!request || typeof request !== 'object') return null;
    const { reference, current_package: current, target_package: target, revision, commercial_selection: selection } = request;
    if (typeof reference !== 'string' || reference === '') return null;
    if (!Number.isInteger(revision) || revision < 0) return null;
    const planId = selection && Number.isInteger(selection.plan_id) ? selection.plan_id : null;
    const timing = selection && ['immediate', 'next_cycle'].includes(selection.plan_change_timing) ? selection.plan_change_timing : null;
    if (selection && (planId === null || timing === null)) return null;
    if (request.current_plan_id !== undefined || request.target_plan_id !== undefined) {
      if (!Number.isInteger(request.current_plan_id) || request.current_plan_id < 1
        || !Number.isInteger(request.target_plan_id) || request.target_plan_id < 1
        || request.current_plan_id === request.target_plan_id || planId !== request.target_plan_id
        || current != null || target != null || typeof request.current_plan_name !== 'string' || !request.current_plan_name.trim()
        || typeof request.target_plan_name !== 'string' || !request.target_plan_name.trim()) return null;
      return { reference, revision, current: null, target: null, planId, timing,
        dynamic: true, currentPlanId: request.current_plan_id, targetPlanId: request.target_plan_id,
        currentLabel: request.current_plan_name, targetLabel: request.target_plan_name };
    }
    if (!PACKAGES.includes(current) || !PACKAGES.includes(target) || current === target) return null;
    return { reference, current, target, revision, planId, timing: timing || 'immediate' };
  }

  /** The same request, at the same revision, still asking for the same move. */
  function sameRequest(a, b) {
    const x = requestPair(a);
    const y = requestPair(b);
    return !!x && !!y && x.reference === y.reference && x.current === y.current && x.target === y.target && x.revision === y.revision && x.planId === y.planId && x.timing === y.timing
      && x.currentPlanId === y.currentPlanId && x.targetPlanId === y.targetPlanId;
  }

  /** How LEVANT says a request is held for Starlink, or null when nothing holds it. */
  const HOLDS = ['in_progress', 'unresolved', 'scheduled', 'verified'];
  const holdOf = (request) => (request && HOLDS.includes(request.execution) ? request.execution : null);

  /**
   * May this line be moved from the request's package to its target now, and
   * at what price?
   *
   * @param {{serviceLine: object, changeOptions: object, request: object,
   *          packages: ({currentProductId: string, current: (string|null), currentSource: (string|null),
   *                      offered: Object<string, {package: (string|null), source: string}>}|null)}} input
   * @returns {{ok: true, plan: object} | {ok: false, reasons: string[], livePackage: (string|null)}}
   */
  function evaluate(input) {
    const reasons = [];
    const refuse = (reason) => { if (!reasons.includes(reason)) reasons.push(reason); };

    const request = requestPair(input.request);
    if (!request) refuse(R.NO_REQUEST);
    // The kill-switch is NOT enforced here: `evaluate` is the line-state rule
    // gate. The switch is a LEVANT policy gate, applied in `displayGate` (so the
    // panel offers "complete by hand", not a write button) and re-checked
    // immediately before the write in the flow's `abortIfSwitchedOff`; the
    // server's claim is the authority behind both.

    const sub = subscriptionOf(input.serviceLine);
    if (!sub) return { ok: false, reasons: reasons.concat(R.NO_SUBSCRIPTION), livePackage: null };

    // The line's package, as LEVANT names THIS product — or nothing.
    const packages = packagesOf(input.packages);
    if (input.packages && input.packages.unmatched === true) refuse(R.LEVANT_ACCOUNT_UNMATCHED);
    else if (!packages || packages.currentProductId !== sub.productId) refuse(R.LEVANT_PLAN_UNAVAILABLE);
    const livePackage = packages && packages.currentProductId === sub.productId ? packages.current : null;
    const liveIdentity = request && request.dynamic ? packages && packages.currentPlanId : livePackage;
    const expectedIdentity = request && request.dynamic ? request.currentPlanId : request && request.current;
    // The package moved since the request was filed: said first, because it
    // is the one refusal that means the request itself needs a person.
    if (request && liveIdentity && liveIdentity !== expectedIdentity) refuse(R.PLAN_CHANGED_SINCE_REQUEST);
    if (packages && !liveIdentity) refuse(R.CURRENT_PLAN_UNSUPPORTED);
    // Recognised is not trusted: a line LEVANT names only from Starlink's
    // words is compared, never written to (owner, 2026-10-04).
    else if (liveIdentity && !(request && request.dynamic && packages.currentSource === 'commercial_mapping')
      && !X.isTrustedForProviderWrite({ source: packages.currentSource })) refuse(R.PROVIDER_PRODUCT_NOT_TRUSTED);

    // Each flag READ as the exact boolean the captured line had. A missing
    // flag is not "false"; it is a state nobody can vouch for.
    if (!['active', 'isPaused', 'isSuspended', 'canChangeService'].every((key) => typeof sub[key] === 'boolean')) refuse(R.STATE_UNREADABLE);
    if (sub.active === false) refuse(R.NOT_ACTIVE);
    if (sub.isPaused === true) refuse(R.PAUSED);
    if (sub.isSuspended === true) refuse(R.SUSPENDED);
    // Standby is the one classifier's answer (`OPS_LINE_STATE`): the line's
    // flags read with its own current product's `isStandby` — never an id.
    // Its `unknown` here is the two contradicting each other (every other
    // flag was read above), and a line nobody can vouch for is not written.
    const L = globalThis.OPS_LINE_STATE;
    const lineState = L.fromProvider(sub, input.changeOptions);
    if (L.isStandbyState(lineState)) refuse(R.STANDBY);
    else if (lineState === L.STATE.UNKNOWN) refuse(R.STATE_UNREADABLE);
    if (sub.pendingActivation === true) refuse(R.PENDING_ACTIVATION);
    if (sub.canChangeService === false) refuse(R.CANNOT_CHANGE);
    // A line with a stop on its way: what the update does to the stop was
    // never seen, so it is not tried.
    if (present(sub.endDate) || sub.canResumeService === true) refuse(R.STOP_SCHEDULED);
    if (present(sub.dataPoolId) || present(sub.delayedDataPoolId)) refuse(R.DATA_POOL);
    if (present(sub.delayedProductId)) refuse(R.DELAYED_PRODUCT);

    const reference = typeof sub.subscriptionReferenceId === 'string' && REFERENCE.test(sub.subscriptionReferenceId)
      ? sub.subscriptionReferenceId : null;
    if (!reference) refuse(R.NO_REFERENCE);

    const options = content(input.changeOptions);
    let target = null;
    let priced = null;
    if (!options || !Array.isArray(options.changeOptions) || !options.currentProduct || typeof options.currentProduct !== 'object') {
      refuse(R.OPTIONS_UNREADABLE);
    } else {
      if (present(options.pendingProduct)) refuse(R.PENDING_PRODUCT);
      if (options.currentProduct.productId !== sub.productId) refuse(R.CURRENT_PRODUCT_MISMATCH);
      if (request && packages && liveIdentity === expectedIdentity) {
        // Exactly one offered option IS the target package, as LEVANT names
        // it. Two (an old and a new catalogue id, say) would make the product
        // sent a guess. Never Standby, never the line's own product, and
        // nothing a page could label: only LEVANT's name for the id counts.
        const offered = options.changeOptions.filter((o) => {
          const response = o && o.productResponse;
          const named = response && X.offeredPlanOf(packages.offered, response.productId);
          return response && response.isStandby !== true && response.productId !== sub.productId
            && (request.dynamic ? named && named.source === 'commercial_mapping' && named.commercial_plan_id === request.targetPlanId
              : offeredPackage(packages.offered, response.productId) === request.target)
            && (request.planId === null || (named && named.commercial_plan_id === request.planId));
        });
        if (offered.length === 0) refuse(R.TARGET_NOT_OFFERED);
        else if (offered.length > 1) refuse(R.TARGET_AMBIGUOUS);
        // The one product of the target package — named by an id the server
        // knows, or nothing is written to it.
        else {
          const targetPlan = X.offeredPlanOf(packages.offered, offered[0].productResponse.productId);
          const mappedForThisRequest = request.planId !== null && targetPlan && targetPlan.source === 'commercial_mapping'
            && targetPlan.commercial_plan_id === request.planId;
          if (!X.isTrustedForProviderWrite(targetPlan) && !mappedForThisRequest) refuse(R.PROVIDER_PRODUCT_NOT_TRUSTED);
        }
        if (reasons.length === 0 && offered.length === 1) {
          target = offered[0].productResponse;
          const selected = X.selectOption(input.changeOptions, target.productId, { singleVariant: false, timing: request.timing });
          if (selected.ok) priced = selected;
          else refuse(selected.reason === X.REASONS.NOT_OFFERED ? R.TARGET_NOT_OFFERED : selected.reason);
        }
      }
    }

    if (reasons.length > 0) return { ok: false, reasons, livePackage };

    const name = (value, fallback) => (typeof value === 'string' && value.trim() !== '' ? value.trim() : fallback);
    return {
      ok: true,
      plan: {
        accountReferenceId: X.accountReferenceOf(input.serviceLine),
        subscriptionReferenceId: reference,
        request,
        currentProductId: sub.productId,
        currentPackage: livePackage,
        ...(request.dynamic ? { currentPlanId: request.currentPlanId, targetPlanId: request.targetPlanId,
          currentCommercialName: request.currentLabel, targetCommercialName: request.targetLabel } : {}),
        currentName: name(sub.productDescription, sub.productId),
        // Starlink's own words for both products, raw — evidence LEVANT's
        // claim classifies them by, never authority (0.10.8).
        currentDescription: typeof sub.productDescription === 'string' ? sub.productDescription : null,
        targetDescription: typeof target.description === 'string' ? target.description : null,
        targetProductId: target.productId,
        targetPackage: request.target,
        timing: request.timing,
        effectiveTimestamp: priced.variant.effectiveTimestamp,
        targetName: name(target.name, name(target.description, target.productId)),
        recurring: priced.recurring,
        dueNow: priced.dueNow,
      },
    };
  }

  /**
   * Every fact the confirmation showed, in whole cents: both products, the
   * monthly price and the amount due now with its lines. A moved fact is a
   * dialog that would have read differently.
   */
  function confirmationFacts(plan) {
    const c = (a) => Math.round(a * 100);
    return {
      current_product: plan.currentProductId,
      target_product: plan.targetProductId,
      recurring_amount: c(plan.recurring.amount),
      recurring_currency: plan.recurring.currency,
      due_now_amount: c(plan.dueNow.amount),
      due_now_currency: plan.dueNow.currency,
      charges: plan.dueNow.charges.map(c).join(','),
      credits: plan.dueNow.credits.map(c).join(','),
      effective_timestamp: plan.effectiveTimestamp || null,
    };
  }

  /** The names of the confirmed facts a fresh plan no longer has. Empty means identical. */
  function changedFacts(confirmed, fresh) {
    const before = confirmationFacts(confirmed);
    const after = confirmationFacts(fresh);
    return Object.keys(before).filter((key) => before[key] !== after[key]);
  }

  /**
   * The gate in front of the one write, on a read taken AFTER Confirm.
   *
   * The same evaluator runs on the fresh read with the same request — and
   * LEVANT's naming asked again for the fresh read's products
   * (`fresh.packages`) — so a line another employee already moved, one that
   * gained a pending change or a scheduled stop, is refused exactly as it
   * would have been before the dialog. The same account, reference and current product are required; a
   * moved figure — the target's product id included — is a new confirmation.
   *
   * @returns {{ok: true, plan: object, request: object}
   *         | {ok: false, kind: 'state_changed', reasons: string[], livePackage: (string|null)}
   *         | {ok: false, kind: 'price_changed', plan: object, changed: string[]}}
   */
  function preflight(pending, fresh) {
    const stateChanged = (reasons, livePackage = null) => ({ ok: false, kind: 'state_changed', reasons, livePackage });

    if (!subscriptionOf(fresh && fresh.serviceLine)) return stateChanged([R.NO_SUBSCRIPTION]);
    if (X.accountReferenceOf(fresh.serviceLine) !== pending.confirmed.accountReferenceId) return stateChanged([R.ACCOUNT_CHANGED]);

    const evaluation = evaluate({ serviceLine: fresh.serviceLine, changeOptions: fresh.changeOptions, packages: fresh.packages, request: pending.request });
    if (!evaluation.ok) return stateChanged(evaluation.reasons, evaluation.livePackage);
    const plan = evaluation.plan;
    if (plan.subscriptionReferenceId !== pending.confirmed.subscriptionReferenceId) return stateChanged([R.REFERENCE_CHANGED]);
    if (plan.currentProductId !== pending.confirmed.currentProductId) return stateChanged([R.CURRENT_PRODUCT_CHANGED]);

    const changed = changedFacts(pending.confirmed, plan);
    if (changed.length > 0) return { ok: false, kind: 'price_changed', plan, changed };

    const request = X.buildPlanChangeUpdateRequest(plan.subscriptionReferenceId, plan.targetProductId, plan.timing);
    if (!request) return stateChanged([R.NO_REFERENCE]);
    return { ok: true, plan, request };
  }

  /**
   * The line alone shows the change landed: the target product, nothing
   * delayed, active, the same reference. What a later read waits for when
   * the first read-back could not confirm it.
   */
  function verifyLine(serviceLine, subscriptionReferenceId, targetProductId, timing = 'immediate', expectedServiceLineId = null) {
    const actualServiceLineId = serviceLine && typeof serviceLine === 'object'
      ? (serviceLine.service_line_id || serviceLine.serviceLineId || null)
      : null;
    if (expectedServiceLineId !== null && actualServiceLineId !== expectedServiceLineId) {
      return { verified: false, reason: 'service_line_changed' };
    }
    const sub = subscriptionOf(serviceLine);
    if (!sub) return { verified: false, reason: 'unreadable' };
    // Scheduled evidence used to bypass these identity/state checks. A target
    // on a different subscription (or an inactive line) is not proof that
    // this request was carried out.
    if (typeof subscriptionReferenceId !== 'string' || subscriptionReferenceId === ''
      || typeof sub.subscriptionReferenceId !== 'string'
      || sub.subscriptionReferenceId !== subscriptionReferenceId) {
      return { verified: false, reason: 'reference_changed' };
    }
    if (sub.active !== true) return { verified: false, reason: 'not_active' };
    if (timing === 'next_cycle') {
      if (sub.productId === targetProductId && !present(sub.delayedProductId)) return { verified: true, reason: null, scheduled: false };
      if (sub.delayedProductId === targetProductId && sub.productId !== targetProductId) return { verified: true, reason: null, scheduled: true };
      return { verified: false, reason: 'not_scheduled' };
    }
    if (sub.productId !== targetProductId) return { verified: false, reason: 'not_changed' };
    if (present(sub.delayedProductId)) return { verified: false, reason: 'still_pending' };
    if (sub.active !== true) return { verified: false, reason: 'not_active' };
    return { verified: true, reason: null };
  }

  /**
   * The read-back after the write: the line as above AND the change options
   * naming the target as current, with nothing pending — both, as the
   * capture showed them. An unreadable half is not a confirmation.
   */
  function verify(serviceLine, changeOptions, subscriptionReferenceId, targetProductId, timing = 'immediate', expectedServiceLineId = null) {
    const line = verifyLine(serviceLine, subscriptionReferenceId, targetProductId, timing, expectedServiceLineId);
    if (!line.verified) return line;
    const options = content(changeOptions);
    if (!options || !options.currentProduct || typeof options.currentProduct !== 'object') return { verified: false, reason: 'unreadable' };
    if (options.currentProduct.productId !== subscriptionOf(serviceLine).productId) return { verified: false, reason: 'current_product_mismatch' };
    if (line.scheduled) {
      if (!options.pendingProduct || options.pendingProduct.productId !== targetProductId) return { verified: false, reason: 'not_scheduled' };
      return { verified: true, scheduled: true, reason: null };
    }
    if (options.currentProduct.productId !== targetProductId) return { verified: false, reason: 'not_changed' };
    if (present(options.pendingProduct)) return { verified: false, reason: 'still_pending' };
    return { verified: true, scheduled: false, reason: null };
  }

  /**
   * What the panel may say before anybody presses: LEVANT's open request, and
   * whether the line Starlink shows is on the package it was filed for. Read
   * from the workspace's own answers; on a press the flow asks both afresh.
   *
   * @returns {{ok: true, request: object} | {ok: false, reason: string, request?: object, livePackage?: string}}
   */
  function displayGate(levantResolution) {
    const res = levantResolution;
    if (!res || res.state !== 'matched' || !res.account) return { ok: false, reason: 'levant_unknown' };
    const details = res.account.details;
    if (!details) return { ok: false, reason: 'outside_scope' };
    const request = requestPair(details.open_plan_change);
    if (!request) return { ok: false, reason: 'no_request' };
    // Already asked of Starlink: in progress, done, or a write nobody could
    // confirm. Never offered again for this request — said BEFORE the
    // kill-switch, so a request with an unresolved write still reads as held
    // (not "complete by hand"), and an in-flight write is never masked.
    const hold = holdOf(details.open_plan_change);
    if (hold) return { ok: false, reason: 'held_' + hold, request };
    // The master automated-plan-change kill-switch, echoed by account-context.
    // FAIL-CLOSED: the automated write is offered ONLY on an explicit `true`.
    // A `false`, or a missing field (an older server that does not send it), is
    // treated as off — the request is shown but completed BY HAND. The server's
    // claim is the real authority and refuses regardless.
    if (details.open_plan_change.automated_execution_enabled !== true) return { ok: false, reason: R.AUTOMATION_OFF, request };
    const live = request.dynamic ? res.providerPlan && res.providerPlan.commercialPlanId
      : res.providerPlan && PACKAGES.includes(res.providerPlan.package) ? res.providerPlan.package : null;
    if (live && live !== (request.dynamic ? request.currentPlanId : request.current)) return { ok: false, reason: R.PLAN_CHANGED_SINCE_REQUEST, request, livePackage: request.dynamic ? res.providerPlan.commercialPlanName : live };
    return { ok: true, request };
  }

  globalThis.OPS_PLAN_CHANGE = {
    REASONS: R,
    PACKAGES,
    HOLDS,
    packagesOf,
    requestPair,
    sameRequest,
    holdOf,
    evaluate,
    confirmationFacts,
    changedFacts,
    preflight,
    verifyLine,
    verify,
    displayGate,
  };
})();
