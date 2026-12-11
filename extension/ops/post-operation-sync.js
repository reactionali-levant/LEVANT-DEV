/*
 * «مزامنة LEVANT» after an operation — automatic, durable, and never a
 * second write to Starlink.
 *
 * A successful Starlink operation used to get ONE sync attempt, and every
 * way it could miss was handed to the employee. A reactivation whose
 * read-back had not confirmed within ~9.5 s got no sync at all; a sync
 * refused because the operation's event was still queued, or lost to the
 * network, was shown as a toast and dropped; an event Starlink's own page
 * made while LEVANT was away said «نفّذ مزامنة LEVANT». Each told the
 * employee to press the manual button — and LEVANT stayed wrong until they
 * did (2026-09-28, a real reactivation).
 *
 * Now every operation that can change what a sync writes asks for a sync
 * HERE, and the WORKER keeps it (auto-sync-queue.js) until LEVANT has
 * answered. This file is the tab's half: it asks the worker to keep a sync,
 * claims one that is due, does the Starlink reads only a Starlink page can do,
 * and reports how it went. It writes no storage of its own. The first version
 * kept the queue here, in each tab, and two tabs doing read → modify → write
 * on one map lost each other's lines and both took one lease; the worker is
 * one instance and serialises every change, so that cannot happen.
 *
 *   - A sync is pinned to the line the operation touched, never whatever the
 *     page shows later, and it reads that line FRESH on every attempt.
 *   - It carries the operation's correlation id on every attempt, so LEVANT
 *     explains the change by the operation and never logs it as nobody's.
 *   - It is ordered after the operation's event: the worker delivers waiting
 *     events first and refuses a sync whose own event has not arrived
 *     (`operation_event_pending`), which is a reason to wait, not to give up.
 *   - What an operation will STILL do is waited for, by reading: a pause
 *     Starlink scheduled for a date is synced now AND again once a fresh read
 *     shows the stop from that date on; a reactivation or a plan change
 *     Starlink accepted but has not shown is synced once a read proves it; a
 *     Priority line's data-block change made on Starlink's own editor is
 *     synced once a read of its pool shows the target (and, for «add to
 *     current cycle», the one-off it bought) — never on an earlier read that
 *     would look like a change for the next cycle. The write is never sent again.
 *   - "Not now" — no answer, 5xx, 408, 429, the event still queued, a pairing
 *     that cannot be used, Starlink's read failing (the session is on another
 *     account) — is retried with backoff. An answer is final, a finding
 *     included; a refusal that will not change is dropped.
 *
 * WHERE IT RUNS, truthfully: only in a Starlink tab, because only a Starlink
 * page holds the session a fresh read needs. The worker keeps the queue in
 * extension storage, which outlives a tab, the worker going idle and a
 * browser restart — but nothing retries while no Starlink page is open. A
 * page loading resumes whatever is due, and every open Starlink page arms one
 * timer for the next due attempt (re-armed whenever the queue changes, so a
 * second tab takes over when the first closes). No page, no timer, no request.
 *
 * Pure: the worker's queue, the clock, the sync, the line read, the proof and
 * the timer are handed in. Executed under Node by
 * `tests/Support/ops-post-operation-sync.mjs`.
 */
(() => {
  const SERVICE_LINE = /^SL-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}$/;

  /** setTimeout's ceiling. A later due time re-arms when this fires early. */
  const MAX_TIMER_MS = 2147483647;
  /** One resume never runs more than this many attempts; the timer brings the rest. */
  const RUNS_PER_RESUME = 20;

  const DONE = 'done';
  const RETRY = 'retry';
  const DROP = 'drop';
  /**
   * The worker refused to send because this attempt no longer owns the work:
   * its lease lapsed, or the pairing changed since the claim. Nothing was
   * sent and nothing is reported — the entry belongs to whoever holds it now,
   * or to nobody.
   */
  const SUPERSEDED = 'superseded';

  /** "Not now": the event has not reached LEVANT yet, or nobody could answer. */
  const RETRY_ERRORS = new Set([
    'operation_event_pending',
    'network',
    'bridge_unavailable',
    'no_response',
    'provider_sync_in_progress',
    'reconnect_required',
    'not_paired',
  ]);

  /** Answers about the READ, not the account: a later fresh read can succeed. */
  const RETRY_OUTCOMES = new Set(['provider_read_failed', 'concurrent_change']);

  /** The operations whose effect a sync writes: service state, plan, and a Priority line's blocks. */
  const FOLLOWED = new Set([
    'service_pause',
    'service_pause_cancelled',
    'service_reactivate',
    'service_plan_change',
    'subscription_update',
    'data_block_change',
  ]);

  const isServiceLine = (v) => typeof v === 'string' && SERVICE_LINE.test(v);

  /**
   * What one sync attempt means for the request.
   *
   * @param {{answered: boolean, response: object}|null} sync what runProviderSync returned
   */
  function classify(sync) {
    const res = sync && sync.response;
    if (!res) return RETRY;
    if (res.error === 'auto_sync_superseded') return SUPERSEDED;
    if (res.ok) {
      const outcome = res.result && res.result.outcome;
      return RETRY_OUTCOMES.has(outcome) ? RETRY : DONE;
    }
    if (RETRY_ERRORS.has(res.error) || res.retryable === true || res.status === 408 || res.status === 429) return RETRY;
    return DROP;
  }

  /**
   * The line an operation Starlink's own page made should be synced for, or
   * null when there is nothing to follow: a failed operation, one whose
   * effect a sync does not write, or no line anybody can name. The line the
   * page observer read is preferred; the page's own line is the fallback for
   * an update whose before-state was not seen.
   */
  function followTarget(observed, pageServiceLineId) {
    if (!observed || observed.succeeded !== true || !FOLLOWED.has(observed.operation)) return null;
    if (isServiceLine(observed.serviceLineId)) return observed.serviceLineId;
    return isServiceLine(pageServiceLineId) ? pageServiceLineId : null;
  }

  /**
   * What a successful pause will still do, from Starlink's own answer: a stop
   * from `effective_at`, or an immediate one. Neither said, nothing is
   * scheduled — an effective time is never guessed.
   *
   * @param {object} details the event's details (`effective_at`, `is_immediate`)
   */
  function pauseEffect(details) {
    const d = details && typeof details === 'object' ? details : {};
    if (typeof d.effective_at === 'string' && d.effective_at !== '') return { kind: 'stopped', effectiveAt: d.effective_at };
    if (d.is_immediate === true) return { kind: 'stopped', immediate: true };
    return null;
  }

  /**
   * The effect an observed operation leaves pending. A pause carries its
   * stop; a data-block change whose target the page's request named carries
   * that target (`data_blocks`), so its sync waits for a read that SHOWS it —
   * Starlink's pool can trail its 200 by seconds, and a read taken before the
   * one-off appears looks like a change for the next cycle.
   *
   * A plan change or a reactivation made with Starlink's own buttons carries
   * its target too (2026-11-11 review): it used to be synced on the first
   * read, and a read Starlink had not caught up with still showed the OLD
   * plan — LEVANT was synced on it and nobody synced again. Now the sync
   * waits until a fresh read shows the target product (`plan_changed`; for a
   * change scheduled for the next cycle, or one whose timing the page did
   * not say, the target pending OR in place), or the line back on it
   * (`reactivated`), and an effect never shown is said to the employee.
   * Starlink's page gives no effective time for a plan update, so nothing is
   * waited for at the next cycle (see README).
   *
   * @param {string} [at] when the operation's answer was seen — the earliest
   *   a block it bought can have started
   */
  function effectFor(observed, at = null) {
    if (!observed || observed.succeeded !== true) return null;
    if (observed.operation === 'service_pause') return pauseEffect(observed.details);
    if (observed.operation === 'service_plan_change' || observed.operation === 'service_reactivate') {
      const reference = observed.change && typeof observed.change === 'object' ? observed.change.subscriptionReferenceId : null;
      if (typeof reference !== 'string' || reference === '' || typeof observed.productId !== 'string' || observed.productId === '') return null;
      const details = observed.details && typeof observed.details === 'object' ? observed.details : {};
      if (observed.operation === 'service_reactivate') {
        return { kind: 'reactivated', proof: { subscriptionReferenceId: reference, productId: observed.productId, fromStandby: details.reactivation_path === 'standby' } };
      }
      return {
        kind: 'plan_changed',
        proof: { subscriptionReferenceId: reference, productId: observed.productId, timing: details.schedule === false ? 'immediate' : 'next_cycle' },
      };
    }
    if (observed.operation === 'data_block_change') {
      const change = observed.change && typeof observed.change === 'object' ? observed.change : null;
      if (!change || !Array.isArray(change.blocks) || change.blocks.length === 0 || typeof at !== 'string' || at === '') return null;
      return {
        kind: 'data_blocks',
        proof: {
          subscriptionReferenceId: change.subscriptionReferenceId || null,
          dataPoolId: change.dataPoolId || null,
          blocks: change.blocks.map((b) => ({ productId: b.productId, count: b.count })),
          currentCycle: typeof change.currentCycle === 'boolean' ? change.currentCycle : null,
          sentAt: at,
        },
      };
    }
    return null;
  }

  /**
   * The server's own reading of a stopped line (ProviderEvidenceInterpreter):
   * suspended or paused, else not active. Standby is not a stop.
   */
  function isStopped(serviceLine) {
    const content = serviceLine && typeof serviceLine === 'object' ? serviceLine.content : null;
    const sub = content && typeof content === 'object' ? content.subscription : null;
    if (!sub || typeof sub !== 'object') return false;
    return sub.isSuspended === true || sub.isPaused === true || sub.active === false;
  }

  /** Has a fresh read shown what the effect was waiting for? */
  function effectApplied(effect, serviceLine, proves) {
    if (!effect || !serviceLine) return false;
    if (effect.kind === 'stopped') return isStopped(serviceLine);
    if (effect.kind === 'reactivated' || effect.kind === 'plan_changed' || effect.kind === 'data_blocks') {
      return proves(effect.proof, serviceLine, effect.kind) === true;
    }
    return false;
  }

  const reasonOf = (sync) =>
    (sync && sync.response ? sync.response.error || (sync.response.result && sync.response.result.outcome) : null) || 'no_answer';

  /**
   * @param {object} io
   *   queue     the worker's queue — {enqueue, claim, report, settle, nextDue},
   *             each resolving to the worker's answer, or null when the worker
   *             could not be reached
   *   now       () -> ms
   *   sync      ({serviceLineId, correlationId, lease}) -> {answered, view, response}  a FRESH read and a sync
   *   readLine  (serviceLineId, effect) -> the service-line document (with the
 *             line's pool for a `data_blocks` effect)
   *   proves    (proof, document, kind) -> boolean — `kind` names whose read-back decides
   *   schedule  (delayMs | null) -> void   arm (or clear) this page's one timer
   *   settled   (claim, sync, background) -> void
   *   dropped   (claim, reason, sync) -> void
   */
  function create(io) {
    let running = null;

    /** Arm this page's timer for the next claimable attempt, or clear it. */
    async function arm() {
      const answer = await io.queue.nextDue();
      const due = answer && Number.isFinite(answer.nextDue) ? answer.nextDue : null;
      io.schedule(due === null ? null : Math.min(MAX_TIMER_MS, Math.max(1000, due - io.now())));
    }

    /** One claimed attempt: read what the stage needs, sync, report. */
    async function run(claim, background) {
      const report = (verdict) =>
        io.queue.report({ serviceLineId: claim.serviceLineId, token: claim.token, verdict });

      if (claim.stage === 'effect') {
        let line = null;
        try {
          // The effect goes with the read: a data-block change's proof needs
          // the line's pool as well as the line.
          line = await io.readLine(claim.serviceLineId, claim.effect);
        } catch {
          line = null;
        }
        let applied = false;
        try {
          applied = effectApplied(claim.effect, line, io.proves);
        } catch {
          applied = false;
        }
        if (!applied) {
          const answer = await report(RETRY);
          if (answer && answer.outcome === 'expired') {
            if (io.dropped) io.dropped(claim, 'unproven', null);
            return { state: 'dropped', reason: 'unproven' };
          }
          return { state: 'pending', reason: 'awaiting_provider' };
        }
      }

      let sync = null;
      try {
        // The lease goes with the sync: the worker sends it only while this
        // attempt still holds the entry under the current pairing.
        sync = await io.sync({
          serviceLineId: claim.serviceLineId,
          correlationId: claim.correlationId,
          lease: { serviceLineId: claim.serviceLineId, token: claim.token },
        });
      } catch {
        sync = null;
      }

      const verdict = classify(sync);
      if (verdict === SUPERSEDED) return { state: 'superseded', sync };
      const answer = await report(verdict);
      if (verdict === DONE) {
        if (io.settled) io.settled(claim, sync, background);
        return { state: 'synced', sync, awaitingEffect: !!answer && answer.outcome === 'awaiting_effect' };
      }
      if (verdict === DROP || (answer && answer.outcome === 'expired')) {
        const reason = verdict === DROP ? 'refused' : 'expired';
        if (io.dropped) io.dropped(claim, reason, sync);
        return { state: 'dropped', reason, sync };
      }
      return { state: 'pending', reason: reasonOf(sync), sync };
    }

    /**
     * Keep a sync for this line with the worker and try what is due on it now.
     * A newer request for the same line replaces an older one: its fresh read
     * covers both — except a pending effect, which it keeps unless it ends it.
     *
     * @param {{serviceLineId, operation?, correlationId?, syncNow?, effect?}} request
     */
    async function request({ serviceLineId, operation = null, correlationId = null, syncNow = true, effect = null }) {
      if (!isServiceLine(serviceLineId)) return { state: 'no_line' };
      const queued = await io.queue.enqueue({ serviceLineId, operation, correlationId, syncNow, effect });
      if (!queued) return { state: 'unavailable' };
      if (queued.error) return { state: 'nothing', reason: queued.error };

      const claim = await io.queue.claim({ serviceLineId });
      // Nothing to claim: another tab holds this line's attempt, or its next step is not due yet.
      const result = claim ? await run(claim, false) : { state: 'pending', reason: 'not_claimable' };
      await arm();
      return { ...result, effectPending: queued.effectPending === true };
    }

    /** Try whatever is due — on this page's timer, or when a Starlink page loads. */
    function resume() {
      if (running) return running;
      running = (async () => {
        const results = [];
        for (let i = 0; i < RUNS_PER_RESUME; i++) {
          const claim = await io.queue.claim({});
          if (!claim) break;
          results.push({ serviceLineId: claim.serviceLineId, stage: claim.stage, ...(await run(claim, true)) });
        }
        await arm();
        return results;
      })().finally(() => { running = null; });
      return running;
    }

    /**
     * A manual sync LEVANT answered covers the line as it is now. A pending
     * effect still needs its own read when it lands, and is kept.
     */
    async function settle(serviceLineId) {
      if (!isServiceLine(serviceLineId)) return false;
      const answer = await io.queue.settle({ serviceLineId });
      await arm();
      return !!answer && answer.settled === true;
    }

    return { request, resume, settle, arm };
  }

  globalThis.OPS_POST_SYNC = {
    create,
    classify,
    followTarget,
    pauseEffect,
    effectFor,
    isStopped,
    effectApplied,
    MAX_TIMER_MS,
    RUNS_PER_RESUME,
    DONE,
    RETRY,
    DROP,
    SUPERSEDED,
  };
})();
