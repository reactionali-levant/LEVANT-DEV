/**
 * The durable automatic-LEVANT-sync queue — owned by the worker alone.
 *
 * Why the worker: the first version (PR #29) kept this queue in each Starlink
 * tab, and each tab did read → modify → write the whole map. Two tabs lost
 * each other's lines (A saves {A}, B saves {B}: A is gone), and a "lease" read
 * as free by both tabs before either write landed let both sync one line. A
 * service worker is ONE instance per extension, so every mutation below runs
 * through one promise chain in one process: a lease is taken, an entry added
 * or removed, strictly one after another. Tabs only ASK (enqueue, claim,
 * report, settle); nothing else writes the key. Same owner and pattern as the
 * operation-event outbox (event-outbox.js), a queue of its own because its
 * entries are per LINE with leases, not per event in order.
 *
 * The Starlink reads and the sync itself stay in the tab: only a Starlink page
 * holds the session they need.
 *
 * ## One entry per service line, two obligations
 *
 *   now     a fresh sync of the line as it is — straight after the operation
 *   effect  a sync once a fresh read SHOWS what the operation will do:
 *             stopped      a pause: from its effective time (Starlink's own
 *                          answer), until the line reads inactive
 *             reactivated  an unconfirmed reactivation: until the read-back
 *                          proves it (reactivation.js verify)
 *             plan_changed an unconfirmed «تغيير الباقة», or one made with
 *                          Starlink's own buttons: until the line shows the
 *                          target product — or, for a change for the next
 *                          cycle (`timing: next_cycle`), the target pending
 *                          or in place (plan-change.js verifyLine)
 *             data_blocks  a Priority line's blocks changed on Starlink's own
 *                          editor: until its pool reserves the target and,
 *                          for «add to current cycle», shows the one-off it
 *                          bought (data-block-change.js observedChangeShown)
 *
 * An entry runs `now` first (when it has one), then waits for the effect's
 * `notBefore` and runs `effect`. A scheduled pause gets both: the line as it is
 * today, and the line when the stop lands weeks later, with nobody pressing a
 * button in between. Nothing here re-sends a Starlink write: an effect is only
 * ever WAITED for, by reading.
 *
 * A newer operation on the line replaces the entry (its fresh read covers
 * both), but a pending effect survives unless the newer operation cancels it:
 * a Resume or a reactivation ends a scheduled stop; a new pause replaces it; a
 * plan change does not touch it. An unproven plan change ends with a newer
 * plan update or reactivation, whose own read covers it.
 *
 * One effect is waited for at a time. A newer operation that brings its own
 * — a plan change made on Starlink's page waiting to be shown — goes first,
 * and a SCHEDULED stop it does not end waits behind it (`later`): it comes
 * back once that effect is synced or given up, never lost to it.
 *
 * ## Pairing
 *
 * An entry belongs to the pairing it was made under — the same
 * `opsPairingEpoch` marker the event outbox binds its events to, rewritten
 * with every token change (pair, legacy key, Unpair, an expired token's
 * endPairing()). A sync runs under whatever token the worker holds, so an
 * entry that outlived its pairing would be synced AS THE NEXT PERSON to pair
 * this browser: their name on the request, the first person's correlation on
 * it, and the first person's scheduled stop inherited weeks later. Every
 * operation below first drops the entries of any other pairing, inside the
 * same chain, so none is ever handed out, reported on or counted again; and
 * `holds()` lets the worker check, right before it sends a sync, that the
 * attempt's lease is live under the pairing whose token it is about to use.
 *
 * ## Leases and bounds
 *
 * `claim` hands one due entry to one tab with a lease token, and `report` must
 * bring that token back. Every change to an entry's obligation — a newer
 * operation replacing it, a manual sync settling it, a retry rescheduling it —
 * clears the lease, so the token names one attempt at one version of one
 * entry: an attempt that finished after the entry was replaced, settled or
 * taken over (its lease lapsed) is `stale` and changes nothing.
 * Retries back off; `now` expires after a day, a proof after two hours, an
 * effect a week after its time; at most MAX_LINES lines.
 *
 * Pure: storage, the clock, the token source and the pairing are handed in. Executed under
 * Node by `tests/Support/ops-auto-sync-queue.mjs`.
 */

export const AUTO_SYNC_KEY = 'opsAutoSyncQueue';

export const NOW_MAX_AGE_MS = 23 * 60 * 60 * 1000;
export const PROOF_WINDOW_MS = 2 * 60 * 60 * 1000;
export const EFFECT_WINDOW_MS = 7 * 24 * 60 * 60 * 1000;
export const EFFECT_MARGIN_MS = 5 * 60 * 1000;
/** An effective time further out than this is not a billing cycle; it is not scheduled. */
export const EFFECT_HORIZON_MS = 62 * 24 * 60 * 60 * 1000;
export const LEASE_MS = 90 * 1000;
export const MAX_LINES = 500;

const NOW_RETRY_MS = [15000, 30000, 60000, 120000, 300000, 600000, 900000];
const EFFECT_RETRY_MS = [900000, 1800000, 3600000, 7200000, 14400000];

const SERVICE_LINE = /^SL-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}$/;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const REFERENCE = /^[A-Za-z0-9][A-Za-z0-9-]{2,63}$/;
const PRODUCT = /^[a-z0-9][a-z0-9-]{0,127}$/;
const INSTANT = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,7})?)?(Z|[+-]\d{2}:\d{2})$/;

/**
 * The operations whose correlation can EXPLAIN a change a sync writes (a
 * status or a plan). A billing contact's cannot: when one arrives while such
 * an operation's sync is still owed, the entry keeps the older correlation,
 * or the reactivation it names would be logged as nobody's.
 */
const EXPLAINS = new Set(['service_pause', 'service_pause_cancelled', 'service_reactivate', 'service_plan_change', 'subscription_update']);

/** The operations that end a pending effect of each kind when they come later. */
const CANCELS = {
  stopped: new Set(['service_pause', 'service_pause_cancelled', 'service_reactivate']),
  reactivated: new Set(['service_pause', 'service_pause_cancelled', 'service_reactivate']),
  plan_changed: new Set(['service_plan_change', 'subscription_update', 'service_reactivate']),
  // A newer block change names its own target; a plan switch moves the pool.
  data_blocks: new Set(['data_block_change', 'service_plan_change', 'subscription_update', 'service_reactivate']),
};

const MAX_BLOCKS = 8;
const MAX_UNITS = 40;

const isObject = (v) => !!v && typeof v === 'object' && !Array.isArray(v);
const uuidOrNull = (v) => (typeof v === 'string' && UUID.test(v) ? v.toLowerCase() : null);

/**
 * The effect a request may carry, rebuilt from its own keys — or null.
 * A `stopped` effect needs Starlink's effective time or `immediate`; a time
 * that is not a timestamp, or further out than any billing cycle, schedules
 * nothing rather than something invented.
 */
function effectFrom(raw, now, correlationId) {
  if (!isObject(raw)) return null;
  if (raw.kind === 'reactivated') {
    const p = isObject(raw.proof) ? raw.proof : null;
    if (!p || typeof p.subscriptionReferenceId !== 'string' || !REFERENCE.test(p.subscriptionReferenceId)) return null;
    if (typeof p.productId !== 'string' || !PRODUCT.test(p.productId)) return null;
    return {
      kind: 'reactivated',
      proof: { subscriptionReferenceId: p.subscriptionReferenceId, productId: p.productId, fromStandby: p.fromStandby === true },
      correlationId,
      notBefore: now,
      until: now + PROOF_WINDOW_MS,
    };
  }
  if (raw.kind === 'plan_changed') {
    const p = isObject(raw.proof) ? raw.proof : null;
    if (!p || typeof p.subscriptionReferenceId !== 'string' || !REFERENCE.test(p.subscriptionReferenceId)) return null;
    if (typeof p.productId !== 'string' || !PRODUCT.test(p.productId)) return null;
    return {
      kind: 'plan_changed',
      // Anything but the one other timing a plan update has is the strict one.
      proof: { subscriptionReferenceId: p.subscriptionReferenceId, productId: p.productId, timing: p.timing === 'next_cycle' ? 'next_cycle' : 'immediate' },
      correlationId,
      notBefore: now,
      until: now + PROOF_WINDOW_MS,
    };
  }
  if (raw.kind === 'data_blocks') {
    const p = isObject(raw.proof) ? raw.proof : null;
    if (!p || !Array.isArray(p.blocks) || p.blocks.length === 0 || p.blocks.length > MAX_BLOCKS) return null;
    if (typeof p.sentAt !== 'string' || !INSTANT.test(p.sentAt) || !Number.isFinite(Date.parse(p.sentAt))) return null;
    const blocks = [];
    for (const b of p.blocks) {
      if (!isObject(b) || typeof b.productId !== 'string' || !PRODUCT.test(b.productId)
        || !Number.isInteger(b.count) || b.count < 0 || b.count > MAX_UNITS) return null;
      blocks.push({ productId: b.productId, count: b.count });
    }
    const reference = typeof p.subscriptionReferenceId === 'string' && REFERENCE.test(p.subscriptionReferenceId) ? p.subscriptionReferenceId : null;
    const pool = typeof p.dataPoolId === 'string' && REFERENCE.test(p.dataPoolId) ? p.dataPoolId : null;
    return {
      kind: 'data_blocks',
      proof: { subscriptionReferenceId: reference, dataPoolId: pool, blocks, currentCycle: typeof p.currentCycle === 'boolean' ? p.currentCycle : null, sentAt: p.sentAt },
      correlationId,
      notBefore: now,
      until: now + PROOF_WINDOW_MS,
    };
  }
  if (raw.kind === 'stopped') {
    if (raw.immediate === true) {
      return { kind: 'stopped', correlationId, notBefore: now, until: now + PROOF_WINDOW_MS };
    }
    if (typeof raw.effectiveAt !== 'string' || !INSTANT.test(raw.effectiveAt)) return null;
    const at = Date.parse(raw.effectiveAt);
    if (!Number.isFinite(at) || at > now + EFFECT_HORIZON_MS) return null;
    const notBefore = Math.max(now, at + EFFECT_MARGIN_MS);
    return { kind: 'stopped', correlationId, effectiveAt: raw.effectiveAt, notBefore, until: notBefore + EFFECT_WINDOW_MS };
  }
  return null;
}

/**
 * A stop scheduled for a calendar date is waited for on the slow table; a
 * sync, a proof and an immediate stop land within minutes and use the fast one.
 */
const retryIn = (entry, stage, attempts) => {
  const table = stage === 'effect' && entry.effect.effectiveAt ? EFFECT_RETRY_MS : NOW_RETRY_MS;
  return table[Math.min(Math.max(attempts - 1, 0), table.length - 1)];
};

const stageOf = (entry) => (entry.syncNow ? 'now' : 'effect');

/**
 * The entry as it stands at `t`: a `now` past its day moves on to its effect
 * (or is gone without one); an effect past its window is gone.
 */
function normalize(entry, t) {
  let e = entry;
  if (e.syncNow && t - e.createdAt > NOW_MAX_AGE_MS) {
    if (!e.effect) return null;
    e = { ...e, syncNow: false, attempts: 0, dueAt: Math.max(t, e.effect.notBefore), lease: null };
  }
  if (!e.syncNow && (!e.effect || t > e.effect.until)) return e.later ? promote(e, t) : null;
  return e;
}

/** The scheduled stop that waited behind an effect, now the one waited for — or nothing, if its window too has passed. */
function promote(entry, t) {
  const later = entry.later;
  if (!isObject(later) || t > later.until) return null;
  return { ...entry, syncNow: false, effect: later, later: null, attempts: 0, dueAt: Math.max(t, later.notBefore), lease: null };
}

/** A scheduled stop — the one effect worth keeping behind another. */
const isScheduledStop = (effect) => isObject(effect) && effect.kind === 'stopped' && typeof effect.effectiveAt === 'string';

/**
 * The map as it stands at `t` under the pairing `marker`: another pairing's
 * entries are gone, and every other entry is normalized.
 */
function sweep(map, t, marker) {
  let changed = false;
  for (const [line, entry] of Object.entries(map)) {
    const current = isObject(entry) && entry.pairing === marker ? normalize(entry, t) : null;
    if (current === entry) continue;
    changed = true;
    if (current === null) delete map[line];
    else map[line] = current;
  }
  return changed;
}

/**
 * @param {object} io
 *   storage  {get(key) -> {[key]: value}, set(object)}
 *   now      () -> ms
 *   token    () -> a fresh unique string (lease tokens)
 *   pairing  () -> the current pairing marker (string)
 */
export function createAutoSyncQueue({ storage, now, token, pairing }) {
  let chain = Promise.resolve();
  /** Every public operation runs here, one after another: the whole point of this file. */
  const serial = (fn) => {
    const run = chain.then(fn, fn);
    chain = run.catch(() => {});
    return run;
  };

  const load = async () => {
    const bag = await storage.get(AUTO_SYNC_KEY);
    const map = bag && bag[AUTO_SYNC_KEY];
    return isObject(map) ? { ...map } : {};
  };
  const save = (map) => storage.set({ [AUTO_SYNC_KEY]: map });

  /**
   * @param {{serviceLineId, operation, correlationId, syncNow, effect}} request
   * @returns {{queued: true, effectPending: boolean}|{error}} `effectPending`
   *   says whether the line now waits on an effect — the only honest basis
   *   for telling an employee a later sync will come
   */
  function enqueue(request) {
    return serial(async () => {
      const r = isObject(request) ? request : {};
      if (typeof r.serviceLineId !== 'string' || !SERVICE_LINE.test(r.serviceLineId)) return { error: 'invalid_line' };
      const t = now();
      const correlationId = uuidOrNull(r.correlationId);
      let effect = effectFrom(r.effect, t, correlationId);
      const syncNow = r.syncNow !== false;
      if (!syncNow && !effect) return { error: 'nothing_to_sync' };

      const marker = await pairing();
      const map = await load();
      sweep(map, t, marker);
      // Only this pairing's entry survived the sweep: nothing of another
      // person's — effect or correlation — is carried into this one.
      const old = map[r.serviceLineId];
      const operation = typeof r.operation === 'string' ? r.operation : null;
      // A pending effect outlives a newer operation that does not end it.
      const ends = (e) => (CANCELS[e.kind] || new Set()).has(operation);
      const standing = old ? [old.effect, old.later].filter((e) => isObject(e) && !ends(e)) : [];
      const waitingProof = standing.find((e) => !isScheduledStop(e)) || null;
      let later = null;
      if (!effect) {
        effect = standing[0] || null;
        later = standing[1] || null;
      } else if (isScheduledStop(effect)) {
        // A new pause replaces the stop that waited — never a proof in front of it.
        later = waitingProof ? effect : null;
        effect = waitingProof || effect;
      } else {
        // Its own proof goes first; a scheduled stop it does not end waits behind it.
        later = standing.find(isScheduledStop) || null;
      }
      // An owed sync keeps the correlation that can explain its change.
      const keepsOlder = !!old && old.syncNow && !!old.correlationId && EXPLAINS.has(old.operation) && !EXPLAINS.has(operation);

      map[r.serviceLineId] = {
        serviceLineId: r.serviceLineId,
        pairing: marker,
        operation: keepsOlder ? old.operation : operation,
        correlationId: keepsOlder ? old.correlationId : correlationId,
        syncNow: syncNow || keepsOlder,
        effect,
        later,
        createdAt: keepsOlder ? old.createdAt : t,
        dueAt: syncNow || keepsOlder ? t : effect.notBefore,
        attempts: 0,
        // A replaced entry is a new obligation: the attempt that held the old one no longer speaks for it.
        lease: null,
      };
      const lines = Object.values(map).sort((a, b) => a.createdAt - b.createdAt);
      while (lines.length > MAX_LINES) delete map[lines.shift().serviceLineId];
      await save(map);
      return { queued: true, effectPending: effect !== null };
    });
  }

  /**
   * Hand ONE due entry to one caller: the given line's, or the most overdue.
   * Nothing is handed while another caller's lease on it is live.
   */
  function claim({ serviceLineId = null } = {}) {
    return serial(async () => {
      const t = now();
      const marker = await pairing();
      const map = await load();
      const changed = sweep(map, t, marker);
      const due = Object.values(map)
        .filter((e) => (serviceLineId === null || e.serviceLineId === serviceLineId) && e.dueAt <= t && !(e.lease && e.lease.until > t))
        .sort((a, b) => a.dueAt - b.dueAt);
      if (due.length === 0) {
        if (changed) await save(map);
        return null;
      }
      const entry = due[0];
      const lease = { token: token(), until: t + LEASE_MS };
      map[entry.serviceLineId] = { ...entry, lease };
      await save(map);
      const stage = stageOf(entry);
      return {
        serviceLineId: entry.serviceLineId,
        token: lease.token,
        stage,
        correlationId: stage === 'now' ? entry.correlationId : entry.effect.correlationId,
        effect: stage === 'effect' ? entry.effect : null,
      };
    });
  }

  /**
   * The outcome of a claimed attempt: `done`, `retry` or `drop`. Refused as
   * `stale` unless the entry still carries the lease this attempt was given.
   */
  function report({ serviceLineId, token: leaseToken, verdict }) {
    return serial(async () => {
      const t = now();
      const marker = await pairing();
      const map = await load();
      const swept = sweep(map, t, marker);
      const entry = map[serviceLineId];
      if (!entry || !entry.lease || entry.lease.token !== leaseToken) {
        if (swept) await save(map);
        return { outcome: 'stale' };
      }
      const stage = stageOf(entry);

      if (verdict === 'done' && stage === 'now' && entry.effect) {
        map[serviceLineId] = { ...entry, syncNow: false, attempts: 0, dueAt: Math.max(t, entry.effect.notBefore), lease: null };
        await save(map);
        return { outcome: 'awaiting_effect' };
      }
      // A synced effect with a scheduled stop behind it: the stop is next.
      const after = verdict === 'done' && stage === 'effect' && entry.later ? promote(entry, t) : null;
      if (after) {
        map[serviceLineId] = after;
        await save(map);
        return { outcome: 'removed' };
      }
      if (verdict === 'done' || verdict === 'drop') {
        delete map[serviceLineId];
        await save(map);
        return { outcome: verdict === 'done' ? 'removed' : 'dropped' };
      }
      const attempts = entry.attempts + 1;
      const dueAt = t + retryIn(entry, stage, attempts);
      const next = normalize({ ...entry, attempts, dueAt, lease: null }, dueAt);
      // Given up — said as such, even when a scheduled stop takes its place.
      if (next === null || (stage === 'effect' && next.effect !== entry.effect)) {
        if (next === null) delete map[serviceLineId];
        else map[serviceLineId] = next;
        await save(map);
        return { outcome: 'expired' };
      }
      map[serviceLineId] = next;
      await save(map);
      return { outcome: 'rescheduled', dueAt: next.dueAt };
    });
  }

  /**
   * A manual sync LEVANT answered covers the line AS IT IS — the `now`
   * obligation. A future effect still needs its own read when it lands.
   */
  function settle({ serviceLineId }) {
    return serial(async () => {
      const marker = await pairing();
      const map = await load();
      const swept = sweep(map, now(), marker);
      const entry = map[serviceLineId];
      if (!entry || !entry.syncNow) {
        if (swept) await save(map);
        return { settled: false };
      }
      if (entry.effect) {
        map[serviceLineId] = { ...entry, syncNow: false, attempts: 0, dueAt: Math.max(now(), entry.effect.notBefore), lease: null };
      } else {
        delete map[serviceLineId];
      }
      await save(map);
      return { settled: true };
    });
  }

  /**
   * The gate a sync passes right before it is sent: does this attempt still
   * hold a LIVE lease on an entry of the CURRENT pairing? Answers the pairing
   * it checked, so the worker can send with the token of exactly that
   * pairing — or null, and nothing is sent.
   */
  function holds({ serviceLineId, token: leaseToken }) {
    return serial(async () => {
      const marker = await pairing();
      const entry = (await load())[serviceLineId];
      if (!isObject(entry) || entry.pairing !== marker) return null;
      if (!entry.lease || entry.lease.token !== leaseToken || !(entry.lease.until > now())) return null;
      return { pairing: marker };
    });
  }

  /** Drop every entry another pairing left — straight away, when the pairing changes. */
  function purge() {
    return serial(async () => {
      const map = await load();
      const before = Object.keys(map).length;
      if (sweep(map, now(), await pairing())) await save(map);
      return { dropped: before - Object.keys(map).length };
    });
  }

  /** When the next entry of this pairing falls due (ms), or null with nothing kept. */
  function nextDue() {
    return serial(async () => nextDueOf(await load(), await pairing()));
  }

  return { enqueue, claim, report, settle, holds, purge, nextDue };
}

/**
 * When the stored queue next has something a tab could claim under the
 * pairing `marker` — what a tab arms its one timer for. An entry another
 * attempt holds is not claimable before that lease lapses, so a tab waits for
 * the lapse instead of asking every second; another pairing's entry is never
 * claimable at all.
 */
export function nextDueOf(map, marker) {
  const dues = isObject(map)
    ? Object.values(map)
      .filter((e) => isObject(e) && e.pairing === marker && Number.isFinite(e.dueAt))
      .map((e) => Math.max(e.dueAt, isObject(e.lease) && Number.isFinite(e.lease.until) ? e.lease.until : 0))
    : [];
  return dues.length ? Math.min(...dues) : null;
}
