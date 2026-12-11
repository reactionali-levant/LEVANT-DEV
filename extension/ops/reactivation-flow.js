/*
 * «إعادة التفعيل» — the order of events around the one provider write.
 *
 * reactivation.js decides; this sequences:
 *
 *     read → decide → confirm → READ AGAIN → decide again → compare
 *          → write once → read back → record → sync
 *
 * The second read is the point of this file. The dialog can stay open for
 * minutes; another operator can bring the line back, Standby can end, a
 * pending change can appear, and the captured Standby proration moved with
 * time. So what the employee confirmed never authorises the write on its own:
 * after Confirm the same documents are read afresh and `preflight()` must say
 * the line is still on the same path, with the same reference and product, at
 * exactly the figures the employee saw. A changed state stops everything. A
 * changed figure opens a NEW dialog on the new figures — a new dialog, so no
 * acknowledgement carries over — and that confirmation is checked the same
 * way. Figures that keep moving stop after three confirmations.
 *
 * Nothing here retries the write. A write whose answer is lost, or that the
 * read-back cannot confirm, is recorded as such, and LEVANT is synced
 * automatically once Starlink shows it landed (`io.followUp`, a durable
 * post-operation sync that re-reads the line and never re-sends the write).
 * A confirmed one is synced at once (`io.sync`), durably too: a sync that
 * cannot run now is retried, and the employee never has to press
 * «مزامنة LEVANT» for it (post-operation-sync.js).
 *
 * Every effect — Starlink reads, the write, the dialog, the guard, the event,
 * the sync — is handed in as `io`, so `tests/Support/ops-reactivation-flow.mjs`
 * drives this real sequence with fakes and counts the writes.
 */
(() => {
  const MAX_CONFIRMATIONS = 3;
  // Refusals about LEVANT's answer — its record or how it names a product —
  // not about the line.
  const LEVANT_REASONS = ['levant_plan_unavailable', 'levant_account_unmatched', 'levant_record_hidden', 'provider_product_not_trusted'];

  const S = () => globalThis.EXT_STRINGS || {};

  /**
   * @param {object} io
   *   serviceLineId            the line the button was pressed on, pinned for the whole run
   *   currentServiceLineId()   the line the page shows now
   *   recentlyReactivated()    the per-line guard
   *   setGuard(on)
   *   readState()              {serviceLine, changeOptions, demandSurcharge, paymentMethod, paymentMethodFailed, billingSuspended}
   *   levantPackages(state)    LEVANT's {stored, offered} for a Standby line's read, or null — asked
   *                            afresh for EVERY read, the one after Confirm included
   *   now()
   *   confirm({state, choices, fromStandby, changed, storedPackage})  the confirmed plan, or null
   *   recordContext(state)     who and which device, for the event
   *   send(request)            {reached, status, json} — the ONE write
   *   verify(reference, productId, fromStandby)
   *   report(event, context)
   *   rememberCorrelation(id)
   *   sync(correlationId)      the durable post-operation sync, now
   *   followUp(correlationId, proof)  the same, once a re-read proves the write landed
   *   newId()
   *   progress(text)
   */
  async function run(io) {
    const X = globalThis.OPS_REACTIVATION;
    const OPS = globalThis.OPS_OPERATION_EVENTS;
    const sl = io.serviceLineId;
    if (!sl) return { state: 'no_service_line' };
    if (await io.recentlyReactivated()) return { state: 'recent' };

    let state;
    try {
      state = await io.readState();
    } catch {
      return { state: 'read_failed' };
    }

    const fromStandby = X.isStandbyLine(state.serviceLine, state.changeOptions);
    let choices;
    let reference;
    let storedPackage = null;
    if (fromStandby) {
      state = { ...state, packages: await io.levantPackages(state) };
      const evaluation = X.evaluateStandby({ ...state, now: io.now() });
      if (!evaluation.ok) return { state: 'refused_by_rules', reasons: evaluation.reasons };
      // One target, LEVANT's recorded package: there is nothing to choose.
      choices = [evaluation.target];
      reference = evaluation.line.subscriptionReferenceId;
      storedPackage = evaluation.storedPackage;
    } else {
      const evaluation = X.evaluate({ ...state, now: io.now() });
      if (!evaluation.ok) {
        // Not offered its plan: the way on is Standby, by hand, then again.
        return { state: evaluation.standbyWouldHelp ? 'use_standby' : 'refused_by_rules', reasons: evaluation.reasons };
      }
      choices = [evaluation.plan];
      reference = evaluation.plan.subscriptionReferenceId;
    }
    const path = fromStandby ? X.PATH_STANDBY : X.PATH_ENDED_LINE;
    const accountReferenceId = X.accountReferenceOf(state.serviceLine);

    let confirmed = await io.confirm({ state, choices, fromStandby, changed: null, storedPackage });
    if (!confirmed) return { state: 'cancelled' };

    // The final pre-write gate. Nothing below it runs on the dialog's read.
    let fresh;
    let request;
    for (let round = 1; ; round++) {
      io.progress(S().ops_reactivate_checking);
      if (io.currentServiceLineId() !== sl) return { state: 'state_changed', reasons: [X.REASONS.SERVICE_LINE_CHANGED] };
      try {
        fresh = await io.readState();
      } catch {
        return { state: 'reread_failed' };
      }
      // The target is LEVANT's package among the products offered NOW.
      if (path === X.PATH_STANDBY) fresh = { ...fresh, packages: await io.levantPackages(fresh) };
      const pre = X.preflight(
        { path, accountReferenceId, subscriptionReferenceId: reference, productId: confirmed.productId, confirmed },
        fresh,
        io.now(),
      );
      if (pre.ok) {
        request = pre.request;
        break;
      }
      if (pre.kind !== 'price_changed') return { state: 'state_changed', reasons: pre.reasons };
      if (round >= MAX_CONFIRMATIONS) return { state: 'price_unstable', reasons: pre.changed };
      confirmed = await io.confirm({ state: fresh, choices: [pre.choice], fromStandby, changed: { previous: confirmed, fields: pre.changed }, storedPackage });
      if (!confirmed) return { state: 'cancelled' };
    }
    // Another tab of the same employee may have sent it while this one asked.
    if (await io.recentlyReactivated()) return { state: 'recent' };

    io.progress(S().ops_reactivate_running);
    const context = await io.recordContext(fresh);
    const correlationId = io.newId();
    const event = {
      operation: OPS.OPERATIONS.SERVICE_REACTIVATE,
      correlationId,
      productId: confirmed.productId,
      previousValue: fromStandby ? S().ops_reactivate_standby_state : 'غير فعال',
      newValue: 'فعال — ' + confirmed.planName,
    };

    // Written BEFORE the request: a lost answer must not become a second POST.
    await io.setGuard(true);
    const sent = await io.send(request);
    // When it happened: as Starlink answered (or the answer was lost) — not
    // when the dialog opened, not after the read-back below (which waits
    // seconds), and not when LEVANT finally receives the event. Every report
    // from here on carries this one time.
    const answered = { ...event, occurredAt: new Date(io.now()).toISOString() };

    if (sent.reached) {
      const answer = X.interpretUpdateResponse(sent.status, sent.json);
      if (!answer.accepted) {
        // Starlink said no. Nothing changed, so a later attempt is legitimate.
        await io.setGuard(false);
        const mfa = answer.errorCodes.includes('MFA_PROTECTED_ENDPOINT');
        await io.report({
          ...answered,
          result: OPS.RESULTS.FAILURE,
          errorCode: mfa ? 'mfa_required' : 'provider_refused',
          details: { http_status: sent.status, schedule: false, reactivation_path: path, provider_error_codes: answer.errorCodes },
        }, context);
        return { state: mfa ? 'mfa' : 'refused' };
      }
    }

    const check = await io.verify(reference, confirmed.productId, fromStandby);
    const details = {
      schedule: false,
      reactivation_path: path,
      verification: check.verified ? 'verified' : check.reason === 'unreadable' ? 'not_read' : 'failed',
      ...(sent.reached ? { http_status: sent.status } : {}),
    };
    // Whatever the read-back said, Starlink may have acted: the next sync on
    // this line — this one, or the employee's «مزامنة LEVANT» — carries the
    // operation, so its change is not logged again as nobody's.
    await io.rememberCorrelation(correlationId);

    if (!check.verified) {
      await io.report({
        ...answered,
        result: OPS.RESULTS.VERIFICATION_UNKNOWN,
        errorCode: sent.reached ? null : 'network',
        details,
      }, context);
      // Starlink may still be applying it — or it never arrived. Either way
      // the answer is a READ, repeated until it proves the write landed; the
      // write itself is never sent again. This used to end here, and the
      // employee was told to press «مزامنة LEVANT» once Starlink caught up.
      const followUp = await io.followUp(correlationId, {
        subscriptionReferenceId: reference,
        productId: confirmed.productId,
        fromStandby,
      });
      return { state: sent.reached ? 'unverified' : 'uncertain', followUp };
    }

    await io.report({ ...answered, result: OPS.RESULTS.SUCCESS, details }, context);

    // A FRESH read, carrying the correlation — never the snapshot from before.
    return { state: 'verified', sync: await io.sync(correlationId) };
  }

  /**
   * The sentence for an outcome that stopped before any write, or null for
   * the outcomes the button renders itself.
   */
  function failureMessage(outcome) {
    const s = S();
    const first = outcome.reasons && outcome.reasons[0];
    switch (outcome.state) {
      case 'no_service_line': return s.ops_service_line_missing;
      case 'recent': return s.ops_reactivate_recent;
      case 'read_failed': return s.ops_reactivate_read_failed;
      case 'use_standby': return s.ops_reactivate_use_standby;
      case 'refused_by_rules': return s['ops_reactivate_refused_' + first] || s.ops_generic_failure;
      case 'reread_failed': return s.ops_reactivate_reread_failed;
      case 'price_unstable': return s.ops_reactivate_price_unstable;
      case 'state_changed': {
        const why = s['ops_reactivate_refused_' + first];
        // LEVANT's answer about the products or the record is not the LINE
        // changing: said alone, never under «تغيّر الخط…».
        if (why && LEVANT_REASONS.includes(first)) return why;
        return why ? `${s.ops_reactivate_state_changed}\n${why}` : s.ops_reactivate_state_changed;
      }
      default: return null;
    }
  }

  globalThis.OPS_REACTIVATION_FLOW = { run, failureMessage, MAX_CONFIRMATIONS };
})();
