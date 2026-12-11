/* Durable provider create: a lost reply is not a refusal, nor a commit receipt.
 * No API access here. Injected effects are exercised by the synthetic harness.
 * Recovery never repeats POST; authoritative readback proves the present state,
 * not who created it. A timed-out reservation is not silently replaced.
 *
 * An EXPIRED record (review 2026-11-19, N2) used to answer `stale` before any
 * read and stay in the one pending slot forever, so one lapsed create blocked
 * billing on every account in the browser profile. Now it is still read (a
 * GET), LEVANT's commit decides the hold (it refuses a lapsed reservation and
 * answers one it already committed as done), and a record that stays
 * unresolved moves, verbatim, into a bounded review list that blocks ITS
 * account alone. Nothing here clears it, re-POSTs or releases it.
 */
(() => {
  // A bound, so review is a list a person can go through, not a growing log.
  const REVIEW_LIMIT = 20;
  const norm = (s) => String(s || '').trim().toLowerCase();
  const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
  const failure = (reason, extra) => { const e = new Error(reason); e.reason = reason; if (extra) Object.assign(e, extra); return e; };
  function answer(status, body) {
    if (status >= 200 && status < 300 && body?.isValid === true) return 'accepted';
    if ((status >= 400 && status < 500 && ![408, 409, 429].includes(status)) || body?.isValid === false) return 'refused';
    return 'unknown';
  }
  /*
   * The ONE validator for the review list, shared by the controller and the
   * roles-only sync gate in ops.js (follow-up review 2026-11-19: that gate
   * had its own looser copy, which let a malformed or over-limit list through
   * to a role PUT). Absent is an empty list; anything else that is not a list
   * of at most REVIEW_LIMIT objects, each holding a record object pinned to a
   * non-empty provider account, is unreadable — and every caller refuses.
   */
  const objectLike = (x) => x !== null && typeof x === 'object' && !Array.isArray(x);
  function reviewEntries(list) {
    if (list === undefined || list === null) return [];
    if (!Array.isArray(list) || list.length > REVIEW_LIMIT || !list.every(e => objectLike(e) && objectLike(e.record)
        && typeof e.record.providerAccountNumber === 'string' && e.record.providerAccountNumber !== '')) {
      throw failure('billing_review_unreadable');
    }
    return list;
  }
  function contact(contacts, email, previousId = null) {
    if (!Array.isArray(contacts)) return null;
    const found = contacts.filter(c => c && norm(c.email) === norm(email));
    if (found.length !== 1 || typeof found[0].subjectId !== 'string' || !/^[A-Za-z0-9_-]{1,128}$/.test(found[0].subjectId)) return null;
    if (previousId && previousId !== found[0].subjectId) return null;
    return found[0];
  }
  function controller(io) {
    const persist = async (record) => {
      await io.write(record);
      const saved = await io.read();
      if (JSON.stringify(saved) !== JSON.stringify(record)) throw failure('billing_intent_not_saved');
    };
    // The client clock only decides whether to ASK; LEVANT's commit decides.
    const lapsed = (record) => Boolean(record.expiresAt) && (!Number.isFinite(Date.parse(record.expiresAt)) || Date.parse(record.expiresAt) <= io.now());
    const identity = async (record) => {
      if (!record.providerAccountNumber || await io.account() !== record.providerAccountNumber) {
        // The account the record is pinned to, so the employee is told where
        // it can be resolved; null for a legacy record that names none.
        throw failure('billing_account_changed', { pendingAccount: record.providerAccountNumber || null });
      }
    };
    const readback = async (record) => {
      await identity(record);
      const contacts = await io.contacts();
      await identity(record);
      return contact(contacts, record.billingEmail, record.contactId);
    };
    const settle = async (record, recovered) => {
      const expired = lapsed(record);
      const found = await readback(record);
      if (!found) {
        if (expired) return { state: 'stale', pending: record };
        return { state: 'pending', pending: record };
      }
      const verified = { ...record, stage: 'provider_verified', contactId: found.subjectId };
      await persist(verified);
      await identity(verified);
      if (verified.reservationId && !(await io.commit(verified.reservationId))?.ok) {
        return expired ? { state: 'stale', pending: verified, observed: 'present' } : { state: 'pending', pending: verified };
      }
      await io.clear();
      return { state: recovered ? 'recovered' : 'created', record: verified };
    };
    const refused = async (record) => {
      await persist(record);
      if (record.reservationId && !(await io.release(record.reservationId))?.ok) return { state: 'pending', pending: record };
      await io.clear();
      return { state: 'refused', reason: record.reason, record };
    };

    // ---- review: unresolved expired creates, one per account ----------------
    const reviewList = async () => {
      if (typeof io.readReview !== 'function' || typeof io.writeReview !== 'function') throw failure('billing_review_unavailable');
      return reviewEntries(await io.readReview());
    };
    const saveReview = async (next) => {
      await io.writeReview(next);
      if (!same(await io.readReview(), next)) throw failure('billing_review_not_saved');
    };
    const sameOperation = (a, b) => typeof a?.operationId === 'string' && a.operationId === b?.operationId && a.reservationId === b?.reservationId;
    // Move, not clear: the review copy is saved and read back first, and only
    // the exact record this decision read then leaves the pending slot.
    const park = async (record, observed) => {
      const list = await reviewList();
      const prior = list.find(e => e.record.providerAccountNumber === record.providerAccountNumber);
      if (prior && !sameOperation(prior.record, record)) throw failure('billing_review_conflict');
      if (!prior && list.length >= REVIEW_LIMIT) throw failure('billing_review_full');
      const entry = { record, observed, parkedAt: new Date(io.now()).toISOString() };
      await saveReview(prior ? list.map(e => (e === prior ? entry : e)) : [...list, entry]);
      if (!same(await io.read(), record)) throw failure('billing_pending_changed');
      await io.clear();
      return entry;
    };
    // Resolved only when BOTH systems say so: Starlink's full contact list
    // shows the contact, and LEVANT's commit accepts the hold. Otherwise it
    // stays in review, and says what Starlink shows now.
    const reconcileReview = async () => {
      // Local storage first: an empty list costs no Starlink read at all.
      const held = await reviewList();
      if (held.length === 0) return { state: 'none' };
      const account = await io.account();
      const entry = held.find(e => e.record.providerAccountNumber === account);
      if (!entry) return { state: 'none' };
      const record = entry.record;
      const found = await readback(record);
      if (!found || !record.reservationId || !(await io.commit(record.reservationId))?.ok) {
        return { state: 'review', pending: record, observed: found ? 'present' : 'absent' };
      }
      const list = await reviewList();
      const next = list.filter(e => !same(e, entry));
      if (next.length !== list.length - 1) throw failure('billing_review_changed');
      await saveReview(next);
      return { state: 'recovered', record: { ...record, stage: 'provider_verified', contactId: found.subjectId } };
    };

    return {
      recover: async () => {
        const record = await io.read();
        if (record) {
          if (typeof record.providerAccountNumber === 'string' && record.providerAccountNumber !== ''
              && record.stage !== 'provider_refused' && lapsed(record) && await io.account() !== record.providerAccountNumber) {
            // Another account's EXPIRED hold. This page cannot read it, and
            // it blocks nothing here: it moves into ITS account's review.
            await park(record, 'not_read');
          } else {
            // Legacy unpinned, or a live hold on another account: blocked, by name.
            await identity(record);
            if (record.stage === 'provider_refused') return refused(record);
            const settled = await settle(record, true);
            if (settled.state !== 'stale') return settled;
            const entry = await park(settled.pending, settled.observed || 'absent');
            return { state: 'review', pending: entry.record, observed: entry.observed };
          }
        }
        return reconcileReview();
      },
      create: async (record) => {
        if (await io.read()) throw failure('billing_pending_exists');
        if ((await reviewList()).some(e => e.record.providerAccountNumber === record.providerAccountNumber)) throw failure('billing_review_pending');
        record = { ...record, stage: 'provider_pending' };
        await persist(record); // before even the first external request
        await identity(record);
        let result;
        try { result = await io.post(record.billingEmail); } catch { result = { state: 'unknown' }; }
        if (result?.state === 'refused') return refused({ ...record, answeredAt: new Date(io.now()).toISOString(), stage: 'provider_refused', reason: result.reason || 'provider_refused' });
        record = { ...record, answeredAt: new Date(io.now()).toISOString(), stage: result?.state === 'accepted' ? 'provider_accepted' : 'provider_unknown' };
        await persist(record);
        const settled = await settle(record, result?.state !== 'accepted');
        return { ...settled, answeredAt: record.answeredAt, accepted: result?.state === 'accepted' };
      },
    };
  }
  // One lock across all account tabs on this provider origin. No unsafe local
  // mutex fallback: an unavailable lock must not permit concurrent POSTs.
  const exclusive = async (locks, fn) => {
    if (!locks?.request) throw failure('billing_lock_unavailable');
    return locks.request('levant-billing-contact-operation', { mode: 'exclusive', ifAvailable: true }, lock => {
      if (!lock) throw failure('billing_operation_busy');
      return fn();
    });
  };
  // The coordinator lives on the extension origin, not either provider host:
  // bare starlink.com and www.starlink.com share the same pending record.
  const exclusivePort = (runtime, fn) => new Promise((resolve, reject) => {
    let port, alive = false, started = false, finished = false, heartbeat;
    const assertHeld = () => { if (!alive) throw failure('billing_lock_lost'); };
    const finish = (error, value) => {
      if (finished) return;
      finished = true; alive = false; clearInterval(heartbeat); clearTimeout(timeout);
      try { port?.disconnect(); } catch {}
      error ? reject(error) : resolve(value);
    };
    const timeout = setTimeout(() => { if (!started) finish(failure('billing_lock_unavailable')); }, 10000);
    try {
      port = runtime.connect({ name: 'levant-billing-operation' });
      port.onDisconnect.addListener(() => {
        alive = false;
        if (!started) finish(failure('billing_lock_unavailable'));
      });
      port.onMessage.addListener(message => {
        if (started || finished) return;
        if (!message?.granted) { finish(failure('billing_operation_busy')); return; }
        started = true; alive = true; clearTimeout(timeout);
        heartbeat = setInterval(() => { try { port.postMessage({ heartbeat: true }); } catch { alive = false; } }, 15000);
        Promise.resolve().then(() => fn(assertHeld)).then(value => finish(null, value), error => finish(error));
      });
    } catch { finish(failure('billing_lock_unavailable')); }
  });
  globalThis.OPS_BILLING_RECOVERY = { answer, contact, controller, exclusive, exclusivePort, reviewEntries, REVIEW_LIMIT };
})();
