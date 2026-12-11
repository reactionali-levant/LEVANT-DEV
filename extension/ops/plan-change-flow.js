/*
 * «تغيير الباقة» — the order of events around the one provider write.
 *
 * plan-change.js decides; this sequences:
 *
 *     LEVANT's request → read → LEVANT names its products → decide → confirm
 *          → READ AGAIN → LEVANT names them AGAIN → decide again → compare
 *          → LEVANT's request AGAIN → LEVANT'S CLAIM → write once
 *          → read back → result to LEVANT → record → sync
 *
 * The approved request is the authority, so LEVANT is asked before anything
 * is read and again after the confirmation — a request the Operator
 * finished, converted or had refused while the dialog was open authorises
 * nothing, and LEVANT unreachable is not a yes. The second Starlink read is
 * reactivation's rule (reactivation-flow.js): what the employee confirmed
 * never authorises the write on its own; a changed state stops everything, a
 * changed figure opens a NEW confirmation, and figures that keep moving stop
 * after three.
 *
 * ## The claim is the only permission to write (0.10.5)
 *
 * 0.10.4 guarded the write with a key in this browser's storage, read then
 * written: two tabs both read it free and both sent the change, and another
 * browser or Operator never saw it. Now, last, LEVANT is asked for the
 * EXECUTION (`io.claim`): under the request's row lock and a unique slot it
 * grants one write to one browser, binds it to the request, its revision, the
 * pair, the account and the person, and records that a write may follow. No
 * grant — refused, already held, or no answer at all — sends nothing. The
 * grant carries the operation's correlation, which the event, the sync and
 * the follow-up all name. The local key stays only as a quick "you just did
 * this" answer; it decides nothing.
 *
 * Nothing here retries the write. What Starlink answered goes back to LEVANT
 * (`io.result`): a definite refusal releases the request for a deliberate
 * new attempt; verified is final; a lost answer or a read-back that cannot
 * confirm it holds the request for good, and only a later READ may still
 * prove it — the follow-up (`io.followUp`, a durable sync that only reads
 * Starlink), whose sync under the correlation lets LEVANT mark it verified. A
 * confirmed change is synced at once (`io.sync`), which brings LEVANT's
 * 65/130 to the new plan. The Intake request is never touched: its Operator
 * finishes it, as before.
 *
 * Every effect is handed in as `io`, so `tests/Support/ops-plan-change.mjs`
 * drives this real sequence with fakes and counts the writes.
 */
(() => {
  const MAX_CONFIRMATIONS = 3;
  // Refusals about LEVANT's answer, not about the line.
  const LEVANT_REASONS = ['levant_plan_unavailable', 'levant_account_unmatched', 'provider_product_not_trusted'];

  const S = () => globalThis.EXT_STRINGS || {};

  /**
   * @param {object} io
   *   serviceLineId            the line the button was pressed on, pinned for the whole run
   *   currentServiceLineId()   the line the page shows now
   *   recentlyChanged()        this browser's quick "just done" answer — never the authority
   *   setGuard(on)             best effort; a failure decides nothing
   *   levantRequest()          {state: 'ok', request, accountNumber} | {state: 'none'|'outside_scope'|'unmatched'|'unavailable'}
   *                            `request` is LEVANT's `open_plan_change` as it came
   *   claim(request, products) {state: 'granted', execution: {id, correlationId}} — `products` is
   *                            the confirmed {currentProductId, targetProductId, currentDescription,
   *                            targetDescription}; LEVANT grants only ids it knows (0.10.8)
   *                            | {state: 'refused', reason, hold?} | {state: 'unavailable'} — LEVANT's grant
   *   result(execution, outcome, details)   {ok} — what Starlink answered, back to LEVANT
   *   readState()              {serviceLine, changeOptions}
   *   levantPlans(state)       LEVANT's naming of that read's products — {currentProductId, current,
   *                            currentSource, offered: {id: {package, source}}} from account-context's
   *                            `provider_plan` / `offered_plans` — or null; asked afresh for EVERY
   *                            read, the one after Confirm included
   *   now()
   *   confirm({state, plan, accountNumber, changed})   true to go on, false to cancel
   *   recordContext(state)     who and which device, for the event
   *   send(request)            {reached, status, json} — the ONE write
   *   verify(reference, productId)
   *   report(event, context)
   *   rememberCorrelation(id)
   *   sync(correlationId)
   *   followUp(correlationId, proof)
   *   progress(text)
   */
  /**
   * The last line of defence before a direct-to-Starlink write, called as the
   * IMMEDIATE predecessor of the write (nothing awaitable between it and
   * `io.send`, so the stall window is the theoretical minimum — a JS task can
   * still be suspended at any await, which is why already-granted work is
   * finally resolved by the read-based roster, not by this check alone).
   *
   * The claim is LEVANT's permission, but the write does not pass through
   * LEVANT, so the server cannot stop it once this browser decides to send. If
   * the tab stalled between the grant and here and the automated-plan-change
   * kill-switch was turned off meanwhile, a resumed tab must NOT send a grant
   * that is no longer allowed. The gate is FAIL-CLOSED: it proceeds ONLY on an
   * explicit `automated_execution_enabled === true`; a `false`, a missing field
   * (an older server) or an unreadable answer all send nothing.
   *
   * When it sends nothing it releases the grant so the request is free for a
   * deliberate new attempt — but only if the release is CONFIRMED. If the
   * release itself is not confirmed (the result call threw or answered not-ok),
   * the server may still be holding the request, so the outcome is reported as
   * HELD/unresolved and the panel must NOT tell anyone to complete it by hand
   * before it is verified — a manual completion over a still-held execution is
   * two answers to one question.
   *
   * Returns a terminal outcome to return, or null to proceed to the write.
   */
  async function abortIfSwitchedOff(io, execution) {
    let recheck;
    try {
      recheck = await io.levantRequest();
    } catch {
      recheck = null;
    }
    const confirmedOn = !!(recheck && recheck.state === 'ok' && recheck.request
      && recheck.request.automated_execution_enabled === true);
    if (confirmedOn) return null;
    const switchedOff = !!(recheck && recheck.state === 'ok' && recheck.request
      && recheck.request.automated_execution_enabled === false);
    let released = false;
    try {
      const recorded = await io.result(execution, 'refused', {});
      released = !!(recorded && recorded.ok);
    } catch {
      released = false;
    }
    if (!released) {
      // Nothing was sent, but LEVANT did not confirm the grant is released, so
      // the server may still be holding the request. Report it as held/pending
      // (NOT "complete by hand") — a manual completion over a still-held
      // execution is two answers to one question. Its own message, because no
      // write happened: this is an unconfirmed RELEASE, not a landed write.
      return { state: 'claim_refused', reason: 'release_unconfirmed', hold: null, resultRecorded: false };
    }
    return {
      state: 'claim_refused',
      reason: switchedOff ? 'automated_plan_change_disabled' : 'unavailable',
      hold: null,
      resultRecorded: true,
    };
  }

  async function run(io) {
    const P = globalThis.OPS_PLAN_CHANGE;
    const X = globalThis.OPS_REACTIVATION;
    const OPS = globalThis.OPS_OPERATION_EVENTS;
    const sl = io.serviceLineId;
    if (!sl) return { state: 'no_service_line' };
    if (await io.recentlyChanged()) return { state: 'recent' };

    const gate = await io.levantRequest();
    if (!gate || gate.state !== 'ok') return { state: 'no_request', why: gate ? gate.state : 'unavailable' };
    const approved = gate.request;
    // A Priority (data-block) request has its own rules and its own write
    // (0.17.0); LEVANT grants it only while its write flag is on.
    const D = globalThis.OPS_DATA_BLOCK_CHANGE;
    if (D && D.requestOf(approved)) return runDataBlocks(io, gate);
    // For the sentences: the move the request asks for, as one pair.
    const pair = P.requestPair(approved);
    if (!pair) return { state: 'no_request', why: 'none' };
    // Already asked of Starlink — in progress, done, or unconfirmed: never again.
    const held = P.holdOf(approved);
    if (held) return { state: 'claim_refused', reason: 'held', hold: held };

    let state;
    try {
      state = await io.readState();
    } catch {
      return { state: 'read_failed' };
    }
    // Which package each product of THIS read is: LEVANT's word, never a table here.
    state = { ...state, packages: await io.levantPlans(state) };
    const evaluation = P.evaluate({ ...state, request: approved });
    if (!evaluation.ok) {
      return { state: 'refused_by_rules', reasons: evaluation.reasons, request: pair, livePackage: evaluation.livePackage };
    }

    let confirmed = evaluation.plan;
    if (!(await io.confirm({ state, plan: confirmed, accountNumber: gate.accountNumber, changed: null }))) return { state: 'cancelled' };

    // The final pre-write gate. Nothing below it runs on the dialog's read.
    let request;
    for (let round = 1; ; round++) {
      io.progress(S().ops_plan_change_checking);
      if (io.currentServiceLineId() !== sl) return { state: 'state_changed', reasons: [P.REASONS.SERVICE_LINE_CHANGED] };
      let fresh;
      try {
        fresh = await io.readState();
      } catch {
        return { state: 'reread_failed' };
      }
      // The fresh read's products, named by LEVANT again — a product added or
      // renamed since the dialog is classified as it is now.
      fresh = { ...fresh, packages: await io.levantPlans(fresh) };
      const pre = P.preflight({ request: approved, confirmed }, fresh);
      if (pre.ok) {
        request = pre.request;
        state = fresh;
        break;
      }
      if (pre.kind !== 'price_changed') {
        return { state: 'state_changed', reasons: pre.reasons, request: pair, livePackage: pre.livePackage };
      }
      if (round >= MAX_CONFIRMATIONS) return { state: 'price_unstable', reasons: pre.changed };
      const previous = confirmed;
      confirmed = pre.plan;
      if (!(await io.confirm({ state: fresh, plan: confirmed, accountNumber: gate.accountNumber, changed: { previous, fields: pre.changed } }))) {
        return { state: 'cancelled' };
      }
    }

    // The request again: still open, still actionable, still this move.
    const still = await io.levantRequest();
    if (!still || still.state !== 'ok' || !P.sameRequest(still.request, approved)) return { state: 'request_changed' };
    // A quick answer when this browser just did it — not a safety boundary.
    if (await io.recentlyChanged()) return { state: 'recent' };

    // Everything that can fail is done BEFORE the grant: between a granted
    // claim and the one write nothing may throw, or a grant would stand with
    // no write behind it.
    io.progress(S().ops_plan_change_claiming);
    let context;
    try {
      context = await io.recordContext(state);
    } catch {
      return { state: 'read_failed' };
    }

    // LAST, and the only permission: LEVANT grants this ONE write, or nothing is sent.
    let claim;
    try {
      claim = await io.claim(approved, {
        currentProductId: confirmed.currentProductId,
        targetProductId: confirmed.targetProductId,
        currentDescription: confirmed.currentDescription,
        targetDescription: confirmed.targetDescription,
        subscriptionReferenceId: confirmed.subscriptionReferenceId,
        ...(pair.dynamic ? { eligibility: {
          observed_at: state.observedAt || new Date(io.now()).toISOString(), timing: confirmed.timing,
          effective_at: confirmed.effectiveTimestamp || null,
          active: state.serviceLine.content.subscription.active,
          is_paused: state.serviceLine.content.subscription.isPaused,
          is_suspended: state.serviceLine.content.subscription.isSuspended,
          pending_product_id: state.changeOptions.content.pendingProduct ? state.changeOptions.content.pendingProduct.productId : null,
          delayed_product_id: state.serviceLine.content.subscription.delayedProductId || null,
        } } : {}),
      });
    } catch {
      claim = null;
    }
    if (!claim || claim.state !== 'granted' || !claim.execution || typeof claim.execution.correlationId !== 'string') {
      return {
        state: 'claim_refused',
        reason: claim && claim.state === 'refused' ? claim.reason || 'refused' : 'unavailable',
        hold: claim && claim.hold ? claim.hold : null,
      };
    }
    const execution = claim.execution;
    const correlationId = execution.correlationId;

    io.progress(S().ops_plan_change_running);
    const label = (pkg) => S()['overlay_package_' + pkg] || pkg;
    const event = {
      operation: OPS.OPERATIONS.SERVICE_PLAN_CHANGE,
      correlationId,
      productId: confirmed.targetProductId,
      previousValue: confirmed.currentCommercialName || label(confirmed.currentPackage),
      newValue: confirmed.targetCommercialName || label(confirmed.targetPackage),
    };

    // This browser's quick answer, best effort: LEVANT's claim is what holds.
    try {
      await io.setGuard(true);
    } catch {}
    // LAST, immediately before the direct-to-Starlink write (nothing awaitable
    // between here and the send): a grant held across a stall is not sent if the
    // switch went off. On abort, lift the local guard too — nothing is written.
    const aborted = await abortIfSwitchedOff(io, execution);
    if (aborted) {
      try { await io.setGuard(false); } catch {}
      return aborted;
    }
    const sent = await io.send(request);
    // When it happened: as Starlink answered, or the answer was lost.
    const answered = { ...event, occurredAt: new Date(io.now()).toISOString() };

    if (sent.reached) {
      const answer = X.interpretUpdateResponse(sent.status, sent.json);
      if (!answer.accepted) {
        // Starlink said no. Nothing changed: LEVANT releases the request for
        // a deliberate new attempt.
        try {
          await io.setGuard(false);
        } catch {}
        const recorded = await io.result(execution, 'refused', { http_status: sent.status, provider_error_codes: answer.errorCodes });
        const mfa = answer.errorCodes.includes('MFA_PROTECTED_ENDPOINT');
        await io.report({
          ...answered,
          result: OPS.RESULTS.FAILURE,
          errorCode: mfa ? 'mfa_required' : 'provider_refused',
          details: { http_status: sent.status, schedule: false, is_immediate: true, provider_error_codes: answer.errorCodes },
        }, context);
        return { state: mfa ? 'mfa' : 'refused', resultRecorded: !!(recorded && recorded.ok) };
      }
    }

    const check = await io.verify(confirmed.subscriptionReferenceId, confirmed.targetProductId, confirmed.timing);
    // What Starlink answered, to LEVANT, before anything else: verified is
    // final; anything short of it holds the request for good.
    const scheduled = check.verified && check.scheduled === true;
    const final = check.verified && !scheduled;
    const recorded = await io.result(execution, final ? 'verified' : scheduled ? 'scheduled' : 'verification_unknown', sent.reached ? { http_status: sent.status } : {});
    const details = {
      schedule: confirmed.timing === 'next_cycle',
      is_immediate: confirmed.timing === 'immediate',
      verification: final ? 'verified' : scheduled ? 'scheduled' : check.reason === 'unreadable' ? 'not_read' : 'failed',
      ...(confirmed.effectiveTimestamp ? { effective_at: confirmed.effectiveTimestamp } : {}),
      ...(sent.reached ? { http_status: sent.status } : {}),
    };
    // Whatever the read-back said, Starlink may have acted: the next sync on
    // this line carries the operation, so its 65/130 change is not logged as
    // nobody's.
    await io.rememberCorrelation(correlationId);

    if (!final) {
      await io.report({
        ...answered,
        result: scheduled ? OPS.RESULTS.SUCCESS : OPS.RESULTS.VERIFICATION_UNKNOWN,
        errorCode: sent.reached ? null : 'network',
        details,
      }, context);
      if (scheduled) return { state: 'scheduled', plan: confirmed, resultRecorded: !!(recorded && recorded.ok) };
      // A 200 with the old plan still showing is not a success, and a lost
      // answer is not a failure: a later READ decides, and the write is
      // never sent again.
      const followUp = await io.followUp(correlationId, {
        subscriptionReferenceId: confirmed.subscriptionReferenceId,
        productId: confirmed.targetProductId,
      });
      return { state: sent.reached ? 'unverified' : 'uncertain', followUp, resultRecorded: !!(recorded && recorded.ok) };
    }

    await io.report({ ...answered, result: OPS.RESULTS.SUCCESS, details }, context);
    return { state: 'verified', plan: confirmed, sync: await io.sync(correlationId), resultRecorded: !!(recorded && recorded.ok) };
  }

  /**
   * A Priority request (0.17.0): a switch to a data-block configuration, or a
   * change of a Priority line's monthly blocks from the next cycle. The same
   * order as `run()` — LEVANT's request, a read, LEVANT's naming, decide,
   * confirm, read again, decide again, the request again, LEVANT's CLAIM, one
   * write, read back, the result to LEVANT — with the rules and the write of
   * `OPS_DATA_BLOCK_CHANGE`. The write is sent only when LEVANT's grant is
   * exactly the blocks the confirmation showed; a grant that differs is
   * reported as nothing sent. A 2xx in a shape this does not know is not a
   * refusal: the read decides, and nothing is ever sent twice.
   */
  async function runDataBlocks(io, gate) {
    const D = globalThis.OPS_DATA_BLOCK_CHANGE;
    const X = globalThis.OPS_REACTIVATION;
    const P = globalThis.OPS_PLAN_CHANGE;
    const OPS = globalThis.OPS_OPERATION_EVENTS;
    const sl = io.serviceLineId;
    const approved = gate.request;
    const held = P.holdOf(approved);
    if (held) return { state: 'claim_refused', reason: 'held', hold: held };

    let state;
    try {
      state = await io.readState();
    } catch {
      return { state: 'read_failed' };
    }
    state = { ...state, packages: await io.levantPlans(state) };
    const evaluation = D.evaluate({ ...state, request: approved });
    if (!evaluation.ok) return { state: 'refused_by_rules', reasons: evaluation.reasons };
    // «Add to current cycle» is designed and verified on fake reads only: its
    // preview step was never captured, so nothing is confirmed, claimed or
    // sent for it (data-block-change.js). The ONE gate on the client.
    if (evaluation.plan.kind === D.KIND.CURRENT_CYCLE) return { state: 'refused_by_rules', reasons: [D.REASONS.CURRENT_CYCLE_UNPROVEN] };

    let confirmed = evaluation.plan;
    if (!(await io.confirm({ state, plan: confirmed, accountNumber: gate.accountNumber, changed: null }))) return { state: 'cancelled' };

    let request;
    for (let round = 1; ; round++) {
      io.progress(S().ops_plan_change_checking);
      if (io.currentServiceLineId() !== sl) return { state: 'state_changed', reasons: [P.REASONS.SERVICE_LINE_CHANGED] };
      let fresh;
      try {
        fresh = await io.readState();
      } catch {
        return { state: 'reread_failed' };
      }
      fresh = { ...fresh, packages: await io.levantPlans(fresh) };
      const pre = D.preflight({ request: approved, confirmed }, fresh);
      if (pre.ok) {
        request = pre.request;
        state = fresh;
        break;
      }
      if (pre.kind !== 'price_changed') return { state: 'state_changed', reasons: pre.reasons };
      if (round >= MAX_CONFIRMATIONS) return { state: 'price_unstable', reasons: pre.changed };
      const previous = confirmed;
      confirmed = pre.plan;
      if (!(await io.confirm({ state: fresh, plan: confirmed, accountNumber: gate.accountNumber, changed: { previous, fields: pre.changed } }))) {
        return { state: 'cancelled' };
      }
    }

    const still = await io.levantRequest();
    if (!still || still.state !== 'ok' || !D.sameRequest(still.request, approved)) return { state: 'request_changed' };
    if (await io.recentlyChanged()) return { state: 'recent' };

    io.progress(S().ops_plan_change_claiming);
    let context;
    try {
      context = await io.recordContext(state);
    } catch {
      return { state: 'read_failed' };
    }
    const line = state.serviceLine.content.subscription;
    let claim;
    try {
      claim = await io.claim(approved, {
        currentProductId: confirmed.currentProductId,
        targetProductId: confirmed.baseProductId,
        currentDescription: typeof line.productDescription === 'string' ? line.productDescription : null,
        targetDescription: null,
        subscriptionReferenceId: confirmed.subscriptionReferenceId,
        eligibility: {
          observed_at: state.observedAt || new Date(io.now()).toISOString(), timing: confirmed.timing,
          effective_at: confirmed.effectiveTimestamp || null,
          active: line.active, is_paused: line.isPaused, is_suspended: line.isSuspended,
          pending_product_id: state.changeOptions.content.pendingProduct ? state.changeOptions.content.pendingProduct.productId : null,
          delayed_product_id: line.delayedProductId || null,
          data_pool_id: confirmed.kind === D.KIND.RECURRING ? confirmed.dataPoolId : null,
        },
      });
    } catch {
      claim = null;
    }
    if (!claim || claim.state !== 'granted' || !claim.execution || typeof claim.execution.correlationId !== 'string') {
      return {
        state: 'claim_refused',
        reason: claim && claim.state === 'refused' ? claim.reason || 'refused' : 'unavailable',
        hold: claim && claim.hold ? claim.hold : null,
      };
    }
    const execution = claim.execution;
    // Granted, but not what was confirmed: nothing is sent, and LEVANT is
    // told so — the request is free for a deliberate new attempt.
    if (!D.grantMatches(execution.dataBlocks, confirmed)) {
      const recorded = await io.result(execution, 'refused', {});
      return { state: 'request_changed', resultRecorded: !!(recorded && recorded.ok) };
    }
    const correlationId = execution.correlationId;

    io.progress(S().ops_plan_change_running);
    const event = {
      operation: OPS.OPERATIONS.SERVICE_PLAN_CHANGE,
      correlationId,
      productId: confirmed.baseProductId,
      previousValue: approved.current_plan_name,
      newValue: approved.target_plan_name,
    };
    try {
      await io.setGuard(true);
    } catch {}
    // Same last-line guard as the fixed-plan write, immediately before the send:
    // a data-block grant held across a stall is not sent once the switch is off.
    const aborted = await abortIfSwitchedOff(io, execution);
    if (aborted) {
      try { await io.setGuard(false); } catch {}
      return aborted;
    }
    const sent = await io.send(request);
    const answered = { ...event, occurredAt: new Date(io.now()).toISOString() };
    const details = { schedule: confirmed.timing === 'next_cycle', is_immediate: confirmed.timing === 'immediate' };

    if (sent.reached) {
      const answer = X.interpretUpdateResponse(sent.status, sent.json);
      // Only Starlink saying no is a refusal; an answer of another shape is
      // left to the read-back.
      if (!answer.accepted && sent.status >= 400 && sent.status < 500 && sent.json && sent.json.isValid === false) {
        try {
          await io.setGuard(false);
        } catch {}
        const recorded = await io.result(execution, 'refused', { http_status: sent.status, provider_error_codes: answer.errorCodes });
        const mfa = answer.errorCodes.includes('MFA_PROTECTED_ENDPOINT');
        await io.report({
          ...answered, result: OPS.RESULTS.FAILURE, errorCode: mfa ? 'mfa_required' : 'provider_refused',
          details: { ...details, http_status: sent.status, provider_error_codes: answer.errorCodes },
        }, context);
        return { state: mfa ? 'mfa' : 'refused', resultRecorded: !!(recorded && recorded.ok) };
      }
    }

    const check = await io.verifyDataBlocks(confirmed);
    const scheduled = check.verified && check.scheduled === true;
    const final = check.verified && !scheduled;
    // Never `verified` from here: LEVANT verifies a data-block execution only
    // from a sync that reads this cycle's blocks — the one `io.sync` sends
    // next, under the correlation — never on this read's word.
    const recorded = await io.result(execution, scheduled ? 'scheduled' : 'verification_unknown', sent.reached ? { http_status: sent.status } : {});
    await io.rememberCorrelation(correlationId);
    const verification = final ? 'verified' : scheduled ? 'scheduled' : check.reason === 'unreadable' ? 'not_read' : 'failed';
    if (!final) {
      await io.report({ ...answered, result: scheduled ? OPS.RESULTS.SUCCESS : OPS.RESULTS.VERIFICATION_UNKNOWN,
        errorCode: sent.reached ? null : 'network', details: { ...details, verification } }, context);
      if (scheduled) return { state: 'scheduled', plan: confirmed, resultRecorded: !!(recorded && recorded.ok) };
      // The follow-up proves by the line's product, and a monthly change
      // keeps the product it started on: its proof would hold before the
      // write landed. Only a switch moves the product; a monthly change is
      // left held, for LEVANT's sync to prove by the pool's blocks.
      const followUp = confirmed.kind === D.KIND.SWITCH
        ? await io.followUp(correlationId, { subscriptionReferenceId: confirmed.subscriptionReferenceId, productId: confirmed.baseProductId })
        : null;
      return { state: sent.reached ? 'unverified' : 'uncertain', followUp, resultRecorded: !!(recorded && recorded.ok) };
    }
    await io.report({ ...answered, result: OPS.RESULTS.SUCCESS, details: { ...details, verification } }, context);
    return { state: 'verified', plan: confirmed, sync: await io.sync(correlationId), resultRecorded: !!(recorded && recorded.ok) };
  }

  /**
   * The sentence for an outcome that stopped before any write, or null for
   * the outcomes the action renders itself.
   */
  function failureMessage(outcome) {
    const s = S();
    const first = outcome.reasons && outcome.reasons[0];
    const label = (pkg) => s['overlay_package_' + pkg] || pkg || s.overlay_value_missing;
    const moved = () => s.ops_plan_change_plan_moved
      .replace('{request}', s.overlay_plan_from_to.replace('{from}', outcome.request.currentLabel || label(outcome.request.current)).replace('{to}', outcome.request.targetLabel || label(outcome.request.target)))
      .replace('{live}', label(outcome.livePackage));
    const why = (reason) => (reason === 'plan_changed_since_request' && outcome.request ? moved() : s['ops_plan_change_refused_' + reason]);
    switch (outcome.state) {
      case 'no_service_line': return s.ops_service_line_missing;
      case 'recent': return s.ops_plan_change_recent;
      case 'no_request': return {
        none: s.act_refused_no_plan_change_request,
        outside_scope: s.act_refused_plan_change_outside_scope,
        unmatched: s.ops_plan_change_levant_unmatched,
      }[outcome.why] || s.ops_plan_change_levant_unavailable;
      case 'read_failed': return s.ops_plan_change_read_failed;
      case 'refused_by_rules': return why(first) || s.ops_generic_failure;
      case 'reread_failed': return s.ops_plan_change_reread_failed;
      case 'price_unstable': return s.ops_plan_change_price_unstable;
      case 'request_changed': return s.ops_plan_change_request_changed;
      case 'claim_refused': return {
        in_progress: s.ops_plan_change_held_in_progress,
        unresolved: s.ops_plan_change_held_unresolved,
        scheduled: s.ops_plan_change_held_scheduled,
        verified: s.ops_plan_change_held_verified,
      }[outcome.hold] || {
        unavailable: s.ops_plan_change_claim_unavailable,
        // LEVANT's own check of the two product ids refused what the rules let through.
        provider_product_not_trusted: s.ops_plan_change_refused_provider_product_not_trusted,
        // The master kill-switch flipped off between the panel read and the
        // claim: the server withheld the grant. Same wording as the display
        // gate, so the Operator reads one thing — complete it by hand.
        automated_plan_change_disabled: s.ops_plan_change_refused_automation_off,
        // Nothing was sent, but the grant's release was not confirmed: the
        // request is still pending at LEVANT — do NOT complete it by hand until
        // it is verified.
        release_unconfirmed: s.ops_plan_change_release_unconfirmed,
      }[outcome.reason] || s.ops_plan_change_request_changed;
      case 'state_changed': {
        const text = why(first);
        // LEVANT unable to answer, or answering "not this account", is not
        // the LINE changing: said alone, never under «تغيّر الخط…».
        if (text && LEVANT_REASONS.includes(first)) return text;
        return text ? `${s.ops_plan_change_state_changed}\n${text}` : s.ops_plan_change_state_changed;
      }
      default: return null;
    }
  }

  globalThis.OPS_PLAN_CHANGE_FLOW = { run, runDataBlocks, failureMessage, MAX_CONFIRMATIONS };
})();
