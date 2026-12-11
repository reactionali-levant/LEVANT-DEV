/**
 * «سجل عمليات Starlink» — the durable outbox between a Starlink operation
 * and LEVANT.
 *
 * An operation event used to be one POST: if LEVANT was down, the network
 * dropped, or the worker was stopped mid-request, a write Starlink had already
 * made vanished from the log, and the next sync could only say that somebody
 * unknown changed the line. Refusing the Starlink operation because LEVANT is
 * away would be worse — so the event is KEPT instead, and delivered later.
 *
 * What makes a retry safe is the server, not this file: an event is its UUID
 * plus the digest of its facts, and the same UUID from the same person with
 * the same facts is answered as a replay (200) and never a second row. So the
 * rules here are about never breaking that:
 *
 *   - The body is stored BEFORE the first attempt and never rebuilt. A retry
 *     sends the stored bytes' worth of facts under the stored UUID — the
 *     same `client_occurred_at` among them, so a delivery hours late is still
 *     filed at the hour the operation was done — even after an extension
 *     update changed `extension_version`, because a rebuilt body is a
 *     different digest and the server would refuse it. Only the delivery's
 *     own clock reading (`client_sent_at`) is added per attempt, by the
 *     worker, and it is never stored here.
 *   - Only EVENT DELIVERY is retried. Nothing here can reach Starlink.
 *   - A retryable failure (no answer, 5xx, 408, 429) keeps the event; so does
 *     a pairing that cannot be used right now. A refusal that is an answer
 *     (422, a 409 reuse, 403, 404) removes it: the same body would be refused
 *     the same way forever.
 *   - An event belongs to the PAIRING it was made under. The server credits
 *     the token's person, so an event still pending when that pairing ends —
 *     the token removed, expired or replaced — is dropped, never sent under
 *     the next person to pair this browser. The flush's own check is not
 *     enough: the browser can be paired again between it and the request, and
 *     a delivery that read the token at request time then sent the first
 *     person's event with the second person's token. So `deliver` is handed
 *     the event's pairing, sends only with the token read together with a
 *     marker equal to it, and otherwise answers `pairing_ended` — and the
 *     event is dropped exactly as the flush's check drops it.
 *   - Per service line, events go in order. The server reads a line's history
 *     by arrival (a later cancellation supersedes a scheduled stop), so a
 *     newer event never overtakes an older one still waiting on the same line.
 *
 * Bounded: at most OUTBOX_MAX_ENTRIES events, none older than
 * OUTBOX_MAX_AGE_MS. No polling: the worker flushes at moments it is already
 * awake — a new event, a LEVANT sync, the menu asking for capabilities, the
 * worker starting.
 *
 * Holds the contract's own keys and nothing else — `keepable()` is the fence
 * at the storage boundary: no cookie, token, header, password, code, or
 * provider request or response body can be persisted, because no key for one
 * survives it.
 *
 * Pure: storage, delivery, the clock and the pairing are handed in.
 * Executed under Node by `tests/Support/ops-event-outbox.mjs`.
 */

export const OUTBOX_KEY = 'opsEventOutbox';

/** An employee makes tens of Starlink operations a day; this is days of outage, in ~150 KB. */
export const OUTBOX_MAX_ENTRIES = 100;

/** A long weekend offline, with margin. Older than this, the pairing needs a person, not a retry. */
export const OUTBOX_MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;

/**
 * After a failed attempt an event waits 30 s, then 1, 2, 4… minutes, up to
 * 30, before an IDLE moment tries it again. A new event and a sync are not
 * idle and try everything at once. This is the only pacing: an idle moment
 * with nothing due reads storage and sends nothing.
 */
const RETRY_BASE_MS = 30 * 1000;
const RETRY_MAX_MS = 30 * 60 * 1000;

const BODY_KEYS = [
  'event_id', 'client_occurred_at', 'correlation_id', 'operation', 'source', 'result', 'extension_version', 'alias_evidence',
  'device', 'service_line_id', 'provider_account_reference', 'product_id', 'previous_value', 'new_value',
  'error_code', 'details',
];
const DETAIL_KEYS = ['http_status', 'schedule', 'is_immediate', 'provider_error_codes', 'verification', 'effective_at', 'reactivation_path',
  'change_path', 'apply_to_current_month'];
const BLOCK_KEYS = ['product_id', 'count'];
const DEVICE_KEYS = ['dish_serial_number', 'kit_number', 'user_terminal_id'];
const ALIAS_KEYS = ['source', 'email'];
const NESTED_KEYS = ['alias_evidence', 'device', 'details'];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

const isObject = (v) => !!v && typeof v === 'object' && !Array.isArray(v);
const scalar = (v) => v === null || typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean';

function pick(source, keys, accept) {
  const out = {};
  for (const key of keys) {
    if (Object.prototype.hasOwnProperty.call(source, key) && accept(source[key])) out[key] = source[key];
  }
  return out;
}

/**
 * The contract's keys, one level at a time; anything else is gone. Scalars at
 * the top, the three nested objects rebuilt from their own key lists. Null
 * when the body is not an event at all.
 */
export function keepable(body) {
  if (!isObject(body) || typeof body.event_id !== 'string' || !UUID.test(body.event_id)) return null;
  const kept = pick(body, BODY_KEYS.filter((key) => !NESTED_KEYS.includes(key)), scalar);

  kept.alias_evidence = Array.isArray(body.alias_evidence)
    ? body.alias_evidence.filter(isObject).map((a) => pick(a, ALIAS_KEYS, (v) => typeof v === 'string'))
    : [];
  kept.device = isObject(body.device) ? pick(body.device, DEVICE_KEYS, (v) => typeof v === 'string') : null;
  if (isObject(body.details)) {
    const details = pick(body.details, DETAIL_KEYS, scalar);
    if (Array.isArray(body.details.provider_error_codes)) {
      details.provider_error_codes = body.details.provider_error_codes.filter((c) => typeof c === 'string');
    }
    // A data-block change's target, rebuilt from its two keys: a product id
    // and a count per block, nothing else of whatever the entry held.
    if (Array.isArray(body.details.data_blocks)) {
      details.data_blocks = body.details.data_blocks.slice(0, 8).filter(isObject)
        .map((b) => pick(b, BLOCK_KEYS, (v) => typeof v === 'string' || Number.isInteger(v)));
    }
    kept.details = details;
  } else {
    kept.details = null;
  }
  return kept;
}

const backoff = (attempts) => Math.min(RETRY_MAX_MS, RETRY_BASE_MS * 2 ** Math.max(0, attempts - 1));

/**
 * @param {object} io
 *   storage   {get(key) -> {[key]: value}, set(object)}
 *   deliver   (body, pairing) -> {kind: 'delivered'|'retry'|'hold'|'permanent'|'pairing_ended', recorded?, code?}
 *             `pairing` is the marker the event was stored under
 *   now       () -> ms
 *   pairing   () -> the current pairing marker (string)
 *   warn      (message, detail) — never given a body
 */
export function createEventOutbox({ storage, deliver, now, pairing, warn = () => {} }) {
  let chain = Promise.resolve();
  let running = null;

  /** One read-modify-write at a time. */
  const serial = (fn) => {
    const run = chain.then(fn, fn);
    chain = run.catch(() => {});
    return run;
  };

  const load = async () => {
    const bag = await storage.get(OUTBOX_KEY);
    const list = bag && Array.isArray(bag[OUTBOX_KEY]) ? bag[OUTBOX_KEY] : [];
    return list.filter((e) => isObject(e) && isObject(e.body) && typeof e.body.event_id === 'string');
  };
  const save = (list) => storage.set({ [OUTBOX_KEY]: list });

  /**
   * Keep one event, then try to deliver everything that is waiting.
   * Answers what happened to THIS event: delivered, queued, or refused.
   */
  async function submit(body) {
    const safe = keepable(body);
    if (!safe) return { outcome: 'invalid' };
    const marker = await pairing();

    const kept = await serial(async () => {
      const list = await load();
      // The same event handed over twice keeps its FIRST body: the stored
      // facts are the ones a retry must repeat.
      if (!list.some((e) => e.body.event_id === safe.event_id)) {
        list.push({ body: safe, pairing: marker, queuedAt: now(), attempts: 0, nextAttemptAt: 0 });
      }
      while (list.length > OUTBOX_MAX_ENTRIES) {
        const dropped = list.shift();
        warn('outbox full, oldest event dropped', dropped.body.operation);
      }
      await save(list);
      return list.some((e) => e.body.event_id === safe.event_id);
    });
    if (!kept) return { outcome: 'invalid' };

    const results = await flush({ eager: true });
    return results[safe.event_id] || { outcome: 'queued' };
  }

  /**
   * Deliver what is waiting. `eager` ignores the backoff — for a new event,
   * and before a sync that must find its event already recorded. Otherwise it
   * is an idle moment and only what is due is tried.
   */
  function flush({ eager = false } = {}) {
    if (running) return eager ? running.then(() => flush({ eager })) : running;
    running = flushOnce(eager).finally(() => { running = null; });
    return running;
  }

  async function flushOnce(eager) {
    const results = {};
    const marker = await pairing();

    const waiting = await serial(async () => {
      const list = await load();
      const live = [];
      for (const entry of list) {
        const id = entry.body.event_id;
        if (now() - entry.queuedAt > OUTBOX_MAX_AGE_MS) {
          warn('event expired undelivered', entry.body.operation);
          results[id] = { outcome: 'expired' };
        } else if (entry.pairing !== marker) {
          warn('event dropped: its pairing ended before delivery', entry.body.operation);
          results[id] = { outcome: 'pairing_ended' };
        } else {
          live.push(entry);
        }
      }
      if (live.length !== list.length) await save(live);
      return live;
    });

    const blocked = new Set();
    for (const entry of waiting) {
      const id = entry.body.event_id;
      const line = entry.body.service_line_id || null;
      if (line && blocked.has(line)) {
        results[id] = { outcome: 'queued' };
        continue;
      }
      if (!eager && entry.nextAttemptAt > now()) {
        if (line) blocked.add(line);
        results[id] = { outcome: 'queued' };
        continue;
      }

      let answer;
      try {
        answer = await deliver(entry.body, entry.pairing);
      } catch {
        answer = { kind: 'retry', code: 'network' };
      }

      await serial(async () => {
        const list = await load();
        const at = list.findIndex((e) => e.body.event_id === id);
        if (at < 0) return;
        if (answer.kind === 'delivered' || answer.kind === 'permanent' || answer.kind === 'pairing_ended') {
          list.splice(at, 1);
        } else {
          const attempts = list[at].attempts + 1;
          list[at] = { ...list[at], attempts, nextAttemptAt: now() + backoff(attempts) };
        }
        await save(list);
      });

      if (answer.kind === 'delivered') {
        results[id] = { outcome: 'delivered', recorded: answer.recorded === true };
      } else if (answer.kind === 'permanent') {
        warn('event refused by LEVANT and dropped', answer.code);
        results[id] = { outcome: 'refused', code: answer.code };
      } else if (answer.kind === 'pairing_ended') {
        warn('event dropped: its pairing ended during delivery', entry.body.operation);
        results[id] = { outcome: 'pairing_ended' };
      } else {
        results[id] = { outcome: 'queued', code: answer.code };
        if (line) blocked.add(line);
        // Nobody to deliver to, or no network: the rest would fail the same way.
        if (answer.kind === 'hold' || answer.code === 'network') {
          for (const rest of waiting.slice(waiting.indexOf(entry) + 1)) {
            if (!results[rest.body.event_id]) results[rest.body.event_id] = { outcome: 'queued' };
          }
          break;
        }
      }
    }
    return results;
  }

  /** Is an event carrying this correlation still waiting? */
  async function pendingFor(correlationId) {
    if (typeof correlationId !== 'string') return false;
    const list = await serial(load);
    return list.some((e) => e.body.correlation_id === correlationId);
  }

  return { submit, flush, pendingFor };
}
