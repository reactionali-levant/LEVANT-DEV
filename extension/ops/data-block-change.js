/*
 * Priority (data-block) writes — pure rules, shared by the real extension and
 * Node tests. No HTTP, DOM or credentials here.
 *
 * ## Built, and not proven
 *
 * Both payloads below were READ from Starlink's own page code on M2049
 * (2026-10-31); neither has ever been sent. LEVANT grants no data-block
 * execution while `PLANS_DATA_BLOCK_WRITES_ENABLED` is off, and only an
 * owner-authorised real-provider test may prove one. Until then this file
 * decides and builds, and the claim is what refuses.
 *
 *   switch to Priority  POST /api/webagg/v1/public/subscriptions/line/{ref}/product/{base}/update?schedule=…
 *                       {"recurringDataBlocks": [{"productId", "count"}]} — counts above zero only,
 *                       as Starlink's own client sends them
 *   monthly blocks      POST /api/accounts/v1/accounts/public/data-pool/{pool}/bulk-reserved-data-blocks
 *                       [{"dataPoolId", "topUpProductId", "dataUnitType": "Bytes", "dataPerTopUp",
 *                         "reservedUnits", "applyToCurrentMonth": false}] — every block of the base,
 *                       zeros included; from the next cycle only (owner, 2026-10-31)
 *   add to this cycle   PUT  /api/webagg/v1/public/subscriptions/line/{ref}/recurring-data
 *                       {"applyToCurrentMonth": true, "recurringDataBlocks": [{"productId", "count"}]}
 *                       — every block of the base, zeros included. DESIGNED, NOT SENDABLE: an
 *                       employee's own «add to current cycle» (2026-11-10) answered 200
 *                       `isValid: true` and bought the difference now as a OneTimePurchase block of
 *                       the same id, reserving the target for the next cycle. Starlink's page first
 *                       POSTs …/data-pool/{pool}/reserved-data-blocks/preview-current-month-blocks,
 *                       whose body nobody has captured, and the method and path prefix are read
 *                       from its code, not a request. So `buildRequest()` builds nothing for it
 *                       (`currentCycleWrite()` holds the design), the flow refuses it before the
 *                       confirmation, and LEVANT grants no such execution.
 *
 * The products and counts are LEVANT's — the approved request's frozen
 * configuration (`open_plan_change.data_blocks`) — and the line must offer
 * exactly those products in the read the confirmation shows and again after
 * it. Sizes are Starlink's own byte counts from that read; the extension
 * holds no product table. Starlink's client refuses more than 40 of one size
 * and an all-zero configuration; so does this.
 *
 * Contract: STARLINK_OPERATIONS_PROVIDER_SYNC.md.
 */
(() => {
  const PRODUCT_ID = /^[a-z]{2}-[a-z0-9][a-z0-9-]{0,124}$/;
  const IDENTIFIER = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;
  const MAX_UNITS = 40;

  const KIND = Object.freeze({ SWITCH: 'switch', RECURRING: 'recurring', CURRENT_CYCLE: 'current_cycle' });

  /**
   * This cycle, by the ONE rule (`OPS_PROVIDER_SNAPSHOT.cycleOfPool`, the
   * server's `ProviderDataBlockCycle`): by type, at the read's own time, an
   * expired block left out, and nothing decided on an unknown type, an undated
   * block or a read with no time. Null when the pool cannot be parsed. Never a
   * second copy of that rule here — an expired recurring block once proved a
   * change this file's own filter counted.
   */
  const cycleOfPool = (doc, poolId, at) => {
    const snapshot = globalThis.OPS_PROVIDER_SNAPSHOT;
    return snapshot && typeof snapshot.cycleOfPool === 'function' ? snapshot.cycleOfPool(doc, poolId, at) : null;
  };
  const ONE_TIME = 'OneTimePurchase';

  const R = Object.freeze({
    NOT_DATA_BLOCK: 'not_data_block_request',
    REQUEST_MALFORMED: 'data_block_request_malformed',
    NO_SUBSCRIPTION: 'no_subscription',
    STATE_UNREADABLE: 'state_unreadable',
    NOT_ACTIVE: 'not_active',
    PAUSED: 'paused',
    SUSPENDED: 'suspended',
    STANDBY: 'standby',
    PENDING_ACTIVATION: 'pending_activation',
    CANNOT_CHANGE: 'cannot_change_service',
    STOP_SCHEDULED: 'stop_scheduled',
    DELAYED_PRODUCT: 'delayed_product',
    NO_REFERENCE: 'no_reference',
    LEVANT_PLAN_UNAVAILABLE: 'levant_plan_unavailable',
    PLAN_CHANGED_SINCE_REQUEST: 'plan_changed_since_request',
    OPTIONS_UNREADABLE: 'options_unreadable',
    PENDING_PRODUCT: 'pending_product',
    LINE_HAS_POOL: 'line_has_data_pool',
    LINE_HAS_NO_POOL: 'line_has_no_data_pool',
    POOL_UNREADABLE: 'data_pool_unreadable',
    POOL_CHANGED: 'data_pool_changed',
    DELAYED_POOL: 'delayed_data_pool',
    CONFIGURATION_CHANGED: 'current_configuration_changed',
    CHANGE_PENDING: 'data_block_change_pending',
    TARGET_NOT_OFFERED: 'target_not_offered',
    TARGET_AMBIGUOUS: 'target_ambiguous',
    BLOCKS_NOT_OFFERED: 'blocks_not_offered',
    TIMING_NOT_OFFERED: 'timing_not_offered',
    CYCLE_END_UNKNOWN: 'cycle_end_unknown',
    NOT_AN_INCREASE: 'not_an_increase',
    CURRENT_CYCLE_UNPROVEN: 'current_cycle_write_unproven',
  });

  const content = (doc) => (doc && typeof doc === 'object' && doc.content && typeof doc.content === 'object' ? doc.content : null);
  const present = (v) => v !== null && v !== undefined && v !== '' && !(Array.isArray(v) && v.length === 0);
  const units = (v) => (Number.isInteger(v) && v >= 0 && v <= MAX_UNITS ? v : null);
  const bytes = (v) => (Number.isSafeInteger(v) && v > 0 ? v : null);
  const cents = (v) => (typeof v === 'number' && Number.isFinite(v) ? Math.round(v * 100) : null);

  /** `{productId: count}` with zeros dropped, keys sorted — the one comparable shape. */
  function countsOf(list, idKey, countKey) {
    const out = {};
    for (const b of list || []) {
      const id = b && b[idKey];
      const n = b && b[countKey];
      if (typeof id === 'string' && Number.isInteger(n) && n > 0) out[id] = (out[id] || 0) + n;
    }
    return Object.fromEntries(Object.keys(out).sort().map((k) => [k, out[k]]));
  }
  const sameCounts = (a, b) => JSON.stringify(a) === JSON.stringify(b);

  /**
   * LEVANT's data-block request, checked for shape — or null. `data_blocks`
   * is the server's: the kind, the blocks the approved configuration sells
   * (`target`) and, for a monthly change, the blocks LEVANT holds the line on
   * now (`current`).
   */
  function requestOf(request) {
    const d = request && request.data_blocks;
    if (!d || typeof d !== 'object') return null;
    const list = (raw) => (Array.isArray(raw) && raw.length > 0 && raw.length <= 8
      && raw.every((b) => b && PRODUCT_ID.test(b.product_id) && units(b.count) !== null)
      ? raw.map((b) => ({ productId: b.product_id, count: b.count })) : null);
    const target = list(d.target);
    const timing = request.commercial_selection ? request.commercial_selection.plan_change_timing : null;
    if (!target || !target.some((b) => b.count > 0) || !['immediate', 'next_cycle'].includes(timing)) return null;
    if (typeof request.reference !== 'string' || request.reference === '' || !Number.isInteger(request.revision)) return null;
    if (!Number.isInteger(request.current_plan_id) || !Number.isInteger(request.target_plan_id)) return null;
    if (d.kind === KIND.SWITCH) {
      if (request.current_plan_id === request.target_plan_id) return null;
      return { kind: KIND.SWITCH, reference: request.reference, revision: request.revision, timing,
        currentPlanId: request.current_plan_id, targetPlanId: request.target_plan_id, target,
        currentLabel: request.current_plan_name || null, targetLabel: request.target_plan_name || null };
    }
    if (d.kind === KIND.RECURRING) {
      const current = list(d.current);
      if (!current || request.current_plan_id !== request.target_plan_id || timing !== 'next_cycle') return null;
      return { kind: KIND.RECURRING, reference: request.reference, revision: request.revision, timing,
        currentPlanId: request.current_plan_id, targetPlanId: request.target_plan_id, target, current,
        currentLabel: request.current_plan_name || null, targetLabel: request.target_plan_name || null };
    }
    if (d.kind === KIND.CURRENT_CYCLE) {
      // Adds blocks to THIS cycle (and reserves the target for the next): an
      // increase only — Starlink applies a decrease from the next cycle.
      const current = list(d.current);
      if (!current || timing !== 'immediate') return null;
      return { kind: KIND.CURRENT_CYCLE, reference: request.reference, revision: request.revision, timing,
        currentPlanId: request.current_plan_id, targetPlanId: request.target_plan_id, target, current,
        currentLabel: request.current_plan_name || null, targetLabel: request.target_plan_name || null };
    }
    return null;
  }

  /** The line's own state, every flag read as the exact boolean it was. */
  function lineRefusals(sub) {
    const reasons = [];
    if (!['active', 'isPaused', 'isSuspended', 'canChangeService'].every((k) => typeof sub[k] === 'boolean')) reasons.push(R.STATE_UNREADABLE);
    if (sub.active === false) reasons.push(R.NOT_ACTIVE);
    if (sub.isPaused === true) reasons.push(R.PAUSED);
    if (sub.isSuspended === true) reasons.push(R.SUSPENDED);
    if (sub.isStandby === true || sub.isStandbyPending === true) reasons.push(R.STANDBY);
    if (sub.pendingActivation === true) reasons.push(R.PENDING_ACTIVATION);
    if (sub.canChangeService === false) reasons.push(R.CANNOT_CHANGE);
    if (present(sub.endDate) || sub.canResumeService === true) reasons.push(R.STOP_SCHEDULED);
    if (present(sub.delayedProductId)) reasons.push(R.DELAYED_PRODUCT);
    if (typeof sub.subscriptionReferenceId !== 'string' || !IDENTIFIER.test(sub.subscriptionReferenceId)) reasons.push(R.NO_REFERENCE);
    return reasons;
  }

  /** The block catalogue a product response offers: id → bytes, or null. */
  function catalogueOf(productResponse) {
    const d = productResponse && productResponse.dataBlockProducts;
    if (!d || typeof d !== 'object' || !Array.isArray(d.recurringTopUpProducts)) return null;
    const out = {};
    for (const b of d.recurringTopUpProducts) {
      if (b && typeof b.productId === 'string' && PRODUCT_ID.test(b.productId) && bytes(b.dataAmount) !== null) out[b.productId] = b.dataAmount;
    }
    return { base: typeof d.subscriptionProductId === 'string' ? d.subscriptionProductId : null, blocks: out };
  }

  /**
   * May LEVANT's request be carried out on this read, and exactly how?
   *
   * @param {{serviceLine: object, changeOptions: object, dataPool: (object|null), request: object,
   *          packages: ({currentProductId: string, currentPlanId: (number|null),
   *                      offered: Object<string, {commercial_plan_id?: number, source: string}>}|null)}} input
   * @returns {{ok: true, plan: object} | {ok: false, reasons: string[]}}
   */
  function evaluate(input) {
    const request = requestOf(input.request);
    if (!request) return { ok: false, reasons: [R.REQUEST_MALFORMED] };
    const line = content(input.serviceLine);
    const sub = line && line.subscription && typeof line.subscription === 'object' ? line.subscription : null;
    if (!sub) return { ok: false, reasons: [R.NO_SUBSCRIPTION] };
    const reasons = lineRefusals(sub);
    const refuse = (r) => { if (!reasons.includes(r)) reasons.push(r); };

    // The line's plan, as LEVANT names THIS product.
    const packages = input.packages;
    if (!packages || packages.currentProductId !== sub.productId || !Number.isInteger(packages.currentPlanId)) refuse(R.LEVANT_PLAN_UNAVAILABLE);
    else if (packages.currentPlanId !== request.currentPlanId) refuse(R.PLAN_CHANGED_SINCE_REQUEST);

    const options = content(input.changeOptions);
    if (!options || !Array.isArray(options.changeOptions) || !options.currentProduct || options.currentProduct.productId !== sub.productId) {
      refuse(R.OPTIONS_UNREADABLE);
      return { ok: false, reasons };
    }
    if (present(options.pendingProduct)) refuse(R.PENDING_PRODUCT);

    if (request.kind === KIND.SWITCH) return evaluateSwitch(request, sub, options, packages, reasons, refuse);
    const recurring = evaluateRecurring(request, sub, options, input.dataPool, input.observedAt, reasons, refuse);
    return request.kind === KIND.CURRENT_CYCLE && recurring.ok ? currentCyclePlan(request, recurring.plan) : recurring;
  }

  /**
   * «Add to current cycle», from the same checks as a monthly change (the
   * line's pool, LEVANT's "now" being Starlink's, nothing pending): what is
   * bought now is the difference, per block, and the target is reserved for
   * the next cycle in the same request.
   */
  function currentCyclePlan(request, recurringPlan) {
    const current = countsOf(request.current, 'productId', 'count');
    const target = countsOf(request.target, 'productId', 'count');
    const additions = {};
    for (const id of new Set([...Object.keys(current), ...Object.keys(target)])) {
      const delta = (target[id] || 0) - (current[id] || 0);
      if (delta < 0) return { ok: false, reasons: [R.NOT_AN_INCREASE] };
      if (delta > 0) additions[id] = delta;
    }
    if (Object.keys(additions).length === 0) return { ok: false, reasons: [R.NOT_AN_INCREASE] };
    return { ok: true, plan: {
      ...recurringPlan,
      kind: KIND.CURRENT_CYCLE,
      timing: 'immediate',
      // The bought blocks last until this cycle ends, when the target renews.
      cycleEndsAt: recurringPlan.effectiveTimestamp,
      effectiveTimestamp: null,
      additions: Object.fromEntries(Object.keys(additions).sort().map((k) => [k, additions[k]])),
    } };
  }

  function evaluateSwitch(request, sub, options, packages, reasons, refuse) {
    // A switch starts from a line WITHOUT a pool: from Priority is not built.
    if (present(sub.dataPoolId) || present(sub.delayedDataPoolId)) refuse(R.LINE_HAS_POOL);

    // Exactly one offered option is LEVANT's target plan, and it is a base
    // that sells every block the configuration names.
    const offered = options.changeOptions.filter((o) => {
      const p = o && o.productResponse;
      const named = p && packages && packages.offered ? packages.offered[p.productId] : null;
      return p && p.isStandby !== true && p.productId !== sub.productId
        && named && named.source === 'commercial_mapping' && named.commercial_plan_id === request.targetPlanId;
    });
    if (offered.length === 0) refuse(R.TARGET_NOT_OFFERED);
    if (offered.length > 1) refuse(R.TARGET_AMBIGUOUS);
    if (reasons.length > 0) return { ok: false, reasons };

    const option = offered[0];
    const catalogue = catalogueOf(option.productResponse);
    if (!catalogue || catalogue.base !== option.productResponse.productId
      || request.target.some((b) => b.count > 0 && !(b.productId in catalogue.blocks))) {
      return { ok: false, reasons: [R.BLOCKS_NOT_OFFERED] };
    }
    const wanted = request.timing === 'immediate' ? (v) => v && v.effectiveTimestamp === null : (v) => v && typeof v.effectiveTimestamp === 'string';
    const variants = (Array.isArray(option.variants) ? option.variants : []).filter(wanted);
    if (variants.length !== 1) return { ok: false, reasons: [R.TIMING_NOT_OFFERED] };
    const variant = variants[0];
    const sells = new Set([option.productResponse.productId, ...request.target.filter((b) => b.count > 0).map((b) => b.productId)]);
    const stated = (charges) => (Array.isArray(charges) ? charges : [])
      .filter((c) => c && sells.has(c.productId))
      .map((c) => ({ productId: c.productId, amount: c.amount, currency: c.isoCurrencyCode, effectiveAt: c.effectiveTimestamp || null }));

    return { ok: true, plan: {
      kind: KIND.SWITCH,
      request,
      subscriptionReferenceId: sub.subscriptionReferenceId,
      currentProductId: sub.productId,
      baseProductId: option.productResponse.productId,
      timing: request.timing,
      effectiveTimestamp: variant.effectiveTimestamp,
      blocks: request.target.filter((b) => b.count > 0).map((b) => ({ productId: b.productId, count: b.count, bytes: catalogue.blocks[b.productId] })),
      // Starlink's own lines, as it states them: one block's price, never a
      // total this extension computed.
      immediateCharges: stated(variant.immediateCharges),
      recurringCharges: stated(variant.recurringCharges),
    } };
  }

  function evaluateRecurring(request, sub, options, dataPoolDoc, observedAt, reasons, refuse) {
    if (!present(sub.dataPoolId)) refuse(R.LINE_HAS_NO_POOL);
    if (present(sub.delayedDataPoolId)) refuse(R.DELAYED_POOL);
    const pool = content(dataPoolDoc);
    if (!pool) refuse(R.POOL_UNREADABLE);
    else if (pool.dataPoolId !== sub.dataPoolId || pool.productId !== sub.productId) refuse(R.POOL_CHANGED);
    if (reasons.length > 0) return { ok: false, reasons };

    // LEVANT's "now" must be Starlink's now, and nothing already scheduled.
    const reserved = countsOf(pool.reservedDataBlocks, 'topUpProductId', 'reservedUnits');
    if (!sameCounts(reserved, countsOf(request.current, 'productId', 'count'))) return { ok: false, reasons: [R.CONFIGURATION_CHANGED] };
    const cycle = cycleOfPool(dataPoolDoc, sub.dataPoolId, observedAt);
    if (!cycle) return { ok: false, reasons: [R.POOL_UNREADABLE] };
    if (cycle.undecidable) return { ok: false, reasons: [cycle.undecidable] };
    if (!sameCounts(reserved, cycle.recurring_units)) return { ok: false, reasons: [R.CHANGE_PENDING] };
    // When the change applies: the moment this cycle's recurring blocks
    // expire, as Starlink states it — the reserved ones renew then. One
    // date, or none is invented.
    const effectiveTimestamp = cycle.recurring_ends_at;
    if (effectiveTimestamp === null) return { ok: false, reasons: [R.CYCLE_END_UNKNOWN] };

    const catalogue = catalogueOf(options.currentProduct);
    if (!catalogue || catalogue.base !== sub.productId || request.target.some((b) => !(b.productId in catalogue.blocks))) {
      return { ok: false, reasons: [R.BLOCKS_NOT_OFFERED] };
    }
    const wanted = Object.fromEntries(request.target.map((b) => [b.productId, b.count]));
    return { ok: true, plan: {
      kind: KIND.RECURRING,
      request,
      subscriptionReferenceId: sub.subscriptionReferenceId,
      currentProductId: sub.productId,
      baseProductId: sub.productId,
      dataPoolId: pool.dataPoolId,
      timing: 'next_cycle',
      effectiveTimestamp,
      // Every block the base sells, zeros included, in Starlink's own order —
      // its editor sends the whole set, and an omitted size is not a zero
      // anybody chose.
      blocks: Object.keys(catalogue.blocks).map((id) => ({ productId: id, count: wanted[id] || 0, bytes: catalogue.blocks[id] })),
    } };
  }

  /** Every fact the confirmation showed. A moved fact is a dialog that would have read differently. */
  function confirmationFacts(plan) {
    const lines = (list) => (list || []).map((c) => `${c.productId}:${cents(c.amount)}:${c.currency}:${c.effectiveAt || ''}`).join(',');
    return {
      kind: plan.kind,
      current_product: plan.currentProductId,
      base_product: plan.baseProductId,
      data_pool: plan.dataPoolId || null,
      blocks: plan.blocks.map((b) => `${b.productId}:${b.count}:${b.bytes}`).join(','),
      additions: plan.additions ? Object.entries(plan.additions).map(([id, n]) => `${id}:${n}`).join(',') : '',
      cycle_ends_at: plan.cycleEndsAt || null,
      timing: plan.timing,
      effective_timestamp: plan.effectiveTimestamp || null,
      immediate_charges: lines(plan.immediateCharges),
      recurring_charges: lines(plan.recurringCharges),
    };
  }

  function changedFacts(confirmed, fresh) {
    const a = confirmationFacts(confirmed);
    const b = confirmationFacts(fresh);
    return Object.keys(a).filter((k) => a[k] !== b[k]);
  }

  /**
   * The one write, from a plan this file decided — the `{path, body}` the
   * Extension's single POST door sends (`sendReactivation`), the body already
   * the JSON Starlink's own page sends. Null for anything else.
   */
  function buildRequest(plan) {
    if (!plan || !IDENTIFIER.test(plan.subscriptionReferenceId || '')) return null;
    if (plan.kind === KIND.SWITCH) {
      if (!PRODUCT_ID.test(plan.baseProductId) || !plan.blocks.some((b) => b.count > 0)) return null;
      return {
        path: `/api/webagg/v1/public/subscriptions/line/${encodeURIComponent(plan.subscriptionReferenceId)}/product/${encodeURIComponent(plan.baseProductId)}/update?schedule=${plan.timing === 'next_cycle'}`,
        body: JSON.stringify({ recurringDataBlocks: plan.blocks.filter((b) => b.count > 0).map((b) => ({ productId: b.productId, count: b.count })) }),
      };
    }
    if (plan.kind === KIND.RECURRING) {
      if (!IDENTIFIER.test(plan.dataPoolId || '') || !plan.blocks.some((b) => b.count > 0)) return null;
      return {
        path: `/api/accounts/v1/accounts/public/data-pool/${encodeURIComponent(plan.dataPoolId)}/bulk-reserved-data-blocks`,
        body: JSON.stringify(plan.blocks.map((b) => ({
          dataPoolId: plan.dataPoolId, topUpProductId: b.productId, dataUnitType: 'Bytes',
          dataPerTopUp: b.bytes, reservedUnits: b.count, applyToCurrentMonth: false,
        }))),
      };
    }
    return null;
  }

  /**
   * «Add to current cycle» as Starlink's page sends it — DESIGN, never a door
   * request: `buildRequest()` returns nothing for this kind, so the one POST
   * door cannot carry it, and no flow calls this. The observed body is every
   * block of the base, zeros included (2026-11-10: 50 GB × 2, 500 GB × 0); the
   * method and path are read from Starlink's code, and its preview request was
   * never captured. Kept so a proven capture changes one function, not a design.
   */
  function currentCycleWrite(plan) {
    if (!plan || plan.kind !== KIND.CURRENT_CYCLE || !IDENTIFIER.test(plan.subscriptionReferenceId || '')) return null;
    if (!plan.blocks.some((b) => b.count > 0) || !plan.additions || Object.keys(plan.additions).length === 0) return null;
    return {
      method: 'PUT',
      path: `/api/webagg/v1/public/subscriptions/line/${encodeURIComponent(plan.subscriptionReferenceId)}/recurring-data`,
      body: JSON.stringify({ applyToCurrentMonth: true, recurringDataBlocks: plan.blocks.map((b) => ({ productId: b.productId, count: b.count })) }),
    };
  }

  /**
   * Whether LEVANT's grant is exactly what the confirmation showed: the
   * kind, the base and every block's count. Anything else is not written.
   */
  function grantMatches(grant, plan) {
    if (!grant || grant.kind !== plan.kind || grant.baseProductId !== plan.baseProductId) return false;
    if ((plan.kind === KIND.RECURRING || plan.kind === KIND.CURRENT_CYCLE) && grant.dataPoolId !== plan.dataPoolId) return false;
    return sameCounts(countsOf(grant.blocks, 'product_id', 'count'), countsOf(plan.blocks, 'productId', 'count'));
  }

  /** The same data-block request, at the same revision, still asking for the same blocks. */
  function sameRequest(a, b) {
    const x = requestOf(a);
    const y = requestOf(b);
    return !!x && !!y && x.reference === y.reference && x.revision === y.revision && x.kind === y.kind && x.timing === y.timing
      && x.currentPlanId === y.currentPlanId && x.targetPlanId === y.targetPlanId
      && JSON.stringify(x.target) === JSON.stringify(y.target) && JSON.stringify(x.current || null) === JSON.stringify(y.current || null);
  }

  /**
   * The gate in front of the one write, on a read taken AFTER Confirm: the
   * same evaluation, the same reference, pool and products; a moved figure is
   * a new confirmation.
   */
  function preflight(pending, fresh) {
    const evaluation = evaluate({ ...fresh, request: pending.request });
    if (!evaluation.ok) return { ok: false, kind: 'state_changed', reasons: evaluation.reasons };
    const plan = evaluation.plan;
    const changed = changedFacts(pending.confirmed, plan);
    const identity = ['kind', 'current_product', 'base_product', 'data_pool'];
    if (plan.subscriptionReferenceId !== pending.confirmed.subscriptionReferenceId || changed.some((f) => identity.includes(f))) {
      return { ok: false, kind: 'state_changed', reasons: ['reference_changed'] };
    }
    if (changed.length > 0) return { ok: false, kind: 'price_changed', plan, changed };
    const request = buildRequest(plan);
    return request ? { ok: true, plan, request } : { ok: false, kind: 'state_changed', reasons: [R.NO_REFERENCE] };
  }

  /**
   * What a read after the write proves. A monthly change renews from the
   * next cycle: the pool's reserved blocks being the target is `scheduled`,
   * and only this cycle's blocks being it too is final. A switch shows on the
   * line (its base, a pool) — immediately, or as the delayed product for the
   * next cycle — and its pool's reserved blocks.
   */
  function verify(plan, { serviceLine, dataPool, sentAt, observedAt }) {
    const sub = content(serviceLine) && content(serviceLine).subscription;
    if (!sub || typeof sub !== 'object') return { verified: false, reason: 'unreadable' };
    if (sub.subscriptionReferenceId !== plan.subscriptionReferenceId) return { verified: false, reason: 'reference_changed' };
    if (sub.active !== true) return { verified: false, reason: 'not_active' };
    const target = countsOf(plan.blocks, 'productId', 'count');
    const pool = content(dataPool);
    const reserved = pool ? countsOf(pool.reservedDataBlocks, 'topUpProductId', 'reservedUnits') : null;
    // This cycle by the one rule, at THIS read's time. A cycle it cannot judge
    // proves nothing, whichever write is being checked.
    const cycle = pool ? cycleOfPool(dataPool, pool.dataPoolId, observedAt) : null;
    const undecided = !cycle ? 'unreadable' : cycle.undecidable;
    const thisCycle = cycle ? cycle.recurring_units : null;

    if (plan.kind === KIND.RECURRING) {
      if (!pool || pool.dataPoolId !== plan.dataPoolId) return { verified: false, reason: 'unreadable' };
      if (undecided) return { verified: false, reason: undecided };
      if (!sameCounts(reserved, target)) return { verified: false, reason: 'not_changed' };
      return sameCounts(thisCycle, target) ? { verified: true, scheduled: false, reason: null } : { verified: true, scheduled: true, reason: null };
    }
    if (plan.kind === KIND.CURRENT_CYCLE) {
      if (!pool || pool.dataPoolId !== plan.dataPoolId) return { verified: false, reason: 'unreadable' };
      // Proof is the write's OWN trace, never equal capacity: the target
      // reserved, what renews now unchanged, and exactly the difference bought
      // as OneTimePurchase blocks that started after the write was sent. A
      // one-off bought earlier, or capacity that merely adds up, proves nothing.
      const since = Date.parse(sentAt || '');
      if (Number.isNaN(since)) return { verified: false, reason: 'unreadable' };
      if (undecided) return { verified: false, reason: undecided };
      if (!sameCounts(reserved, target)) return { verified: false, reason: 'not_changed' };
      if (!sameCounts(thisCycle, countsOf(plan.request.current, 'productId', 'count'))) return { verified: false, reason: 'recurring_changed' };
      // The one-offs THIS write bought: started after the send and still
      // current at the read (an expired one is no part of this cycle).
      const at = Date.parse(observedAt || '');
      const bought = countsOf((pool.dataBlocks || []).filter((b) => b && !b.archivedDate && b.dataBlockType === ONE_TIME
        && Date.parse(b.startDate || '') >= since && Date.parse(b.expirationDate || '') > at), 'topUpProductId', 'topUpCount');
      return sameCounts(bought, plan.additions)
        ? { verified: true, scheduled: false, reason: null }
        : { verified: false, reason: 'current_cycle_addition_unproven' };
    }
    if (plan.timing === 'next_cycle' && sub.productId === plan.currentProductId) {
      return sub.delayedProductId === plan.baseProductId ? { verified: true, scheduled: true, reason: null } : { verified: false, reason: 'not_scheduled' };
    }
    if (sub.productId !== plan.baseProductId || present(sub.delayedProductId)) return { verified: false, reason: 'not_changed' };
    if (!present(sub.dataPoolId) || !pool || pool.dataPoolId !== sub.dataPoolId) return { verified: false, reason: 'unreadable' };
    if (undecided) return { verified: false, reason: undecided };
    // Final only when THIS cycle holds the blocks too — LEVANT's own proof.
    return sameCounts(reserved, target) && sameCounts(thisCycle, target) ? { verified: true, scheduled: false, reason: null } : { verified: false, reason: 'blocks_differ' };
  }

  /** Two clocks — the employee's and Starlink's — may disagree by this much (the server's SKEW_SECONDS). */
  const SKEW_MS = 5 * 60 * 1000;

  /**
   * Whether a fresh read SHOWS a data-block change the employee made with
   * Starlink's OWN editor (the page observer's `data_block_change`) — what
   * the automatic LEVANT sync waits for, so a read Starlink has not caught up
   * with is never synced as the line's state. Read only; nothing is sent.
   *
   *   - the line is the operation's (its reference, when the page named one)
   *     and names a pool (the operation's, when the page named one);
   *   - the pool reserves exactly the operation's target;
   *   - «add to current cycle» (`currentCycle: true`) that raised what this
   *     cycle held just before it: Starlink's trace of the purchase is there
   *     too — one-off blocks started AT the operation (within the skew on
   *     either side: a block's `startDate` is when Starlink made it) equal
   *     to the raise, by the one cycle rule at this read's time. What the
   *     cycle held before it is what renews PLUS the one-offs bought earlier
   *     — an earlier upgrade's, or a top-up — so a second upgrade in one
   *     cycle (100→150 after 50→100) waits for its own 50 GB, not for 100
   *     (second 2026-11-11 review). A one-off bought after it is another
   *     purchase and shows nothing of this one. With nothing left to buy —
   *     a downgrade, no difference, or earlier one-offs already holding the
   *     target — the reservation is all a read can show.
   *
   * Counting an earlier one-off as what the line held is not counting it
   * as an upgrade: whether it was one is LEVANT's to prove, from the chain
   * of recorded operations, and an unattributed one holds the line.
   *
   * Showing is not binding: the sync that follows is judged by LEVANT's own
   * rule, which also asks for the recorded operation
   * (ProviderCurrentCycleUpgradeProof). This only decides when to ask.
   *
   * @param {{subscriptionReferenceId: ?string, dataPoolId: ?string, blocks: Array<{productId: string, count: number}>,
   *          currentCycle: ?boolean, sentAt: string}} proof
   */
  function observedChangeShown(proof, { serviceLine, dataPool, observedAt }) {
    const snapshot = globalThis.OPS_PROVIDER_SNAPSHOT;
    const sub = content(serviceLine) && content(serviceLine).subscription;
    if (!proof || !Array.isArray(proof.blocks) || !snapshot || !sub || typeof sub !== 'object') return false;
    if (proof.subscriptionReferenceId && sub.subscriptionReferenceId !== proof.subscriptionReferenceId) return false;
    if (!IDENTIFIER.test(sub.dataPoolId || '') || (proof.dataPoolId && sub.dataPoolId !== proof.dataPoolId)) return false;
    let pool;
    try {
      pool = snapshot.dataPoolFrom(dataPool, sub.dataPoolId);
    } catch {
      return false;
    }
    if (!pool || pool.read_error) return false;
    const target = countsOf(proof.blocks, 'productId', 'count');
    if (!sameCounts(countsOf(pool.recurring, 'product_id', 'units'), target)) return false;
    if (proof.currentCycle !== true) return true;

    const cycle = snapshot.cycleOf(pool.current_cycle, pool.recurring, observedAt);
    if (!cycle || cycle.undecidable) return false;
    const sent = Date.parse(proof.sentAt || '');
    const at = Date.parse(observedAt || '');
    if (Number.isNaN(sent) || Number.isNaN(at)) return false;
    // This cycle's one-offs by when each started against the operation:
    // before it (what the line already held), at it (its own), or after.
    const earlier = [];
    const own = [];
    for (const b of pool.current_cycle) {
      if (b.type !== ONE_TIME || !(Date.parse(b.expires_at || '') > at)) continue;
      const started = Date.parse(b.starts_at || '');
      if (Number.isNaN(started)) return false;
      if (started < sent - SKEW_MS) earlier.push(b);
      else if (started <= sent + SKEW_MS) own.push(b);
    }
    const held = countsOf(earlier, 'product_id', 'count');
    const raise = [];
    for (const id of new Set([...Object.keys(target), ...Object.keys(cycle.recurring_units), ...Object.keys(held)])) {
      const n = (target[id] || 0) - (cycle.recurring_units[id] || 0) - (held[id] || 0);
      if (n > 0) raise.push({ productId: id, count: n });
    }
    return sameCounts(countsOf(own, 'product_id', 'count'), countsOf(raise, 'productId', 'count'));
  }

  globalThis.OPS_DATA_BLOCK_CHANGE = {
    KIND, REASONS: R, MAX_UNITS,
    requestOf, evaluate, confirmationFacts, changedFacts, buildRequest, currentCycleWrite, grantMatches, sameRequest, preflight, verify,
    observedChangeShown,
  };
})();
