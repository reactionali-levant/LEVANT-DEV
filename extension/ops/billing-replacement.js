/*
 * The billing contact, reconciled — ONE flow for «مزامنة LEVANT», «حساب
 * الفوترة» and «تنفيذ الكل» (2026-11-20).
 *
 * ## Why one flow
 *
 * Three surfaces used to hold three partial answers: Sync only repaired roles,
 * Add Billing created or asked, and a gated replacement controller kept a
 * single global journal. A create Starlink refused (HTTP 412,
 * `MFA_PROTECTED_ENDPOINT`) left that journal at `create_refused`, which no
 * path ever cleared — so every later Sync on EVERY account answered
 * `replacement_pending`, worded "a role request was sent but not confirmed"
 * although nothing had been sent (M1864, 2026-11-20). This file replaces it.
 *
 * ## The rule
 *
 * The state is decided by a FRESH read of Starlink every time, never by a
 * stored stage:
 *
 *   1. read the account (number + billing day) and EVERY contact;
 *   2. LEVANT names the mailbox (`allocate`: the exact account, device and
 *      day; an existing assignment or a reservation) — never this browser;
 *   3. the target missing: create it once, then read; a refusal (MFA
 *      included) leaves nothing behind;
 *   4. the target needs Billing (1004) + Technical (1002): the contact's own
 *      roles plus the missing ones, then read;
 *   5. a reservation is committed only once the read shows the target with
 *      both roles;
 *   6. only then is each WRONG-DAY company contact deleted — by its exact
 *      subjectId, after one more read and a LEVANT verification;
 *   7. a final read decides what is reported. Nothing is called done that a
 *      read did not show.
 *
 * Every other contact is never touched. A same-day company contact that is
 * not LEVANT's mailbox is a person's decision (`mismatch_same_day`); a
 * contact holding any role other than Billing/Technical, or custom roles, is
 * never deleted.
 *
 * ## Writes that lose their answer
 *
 * - Role PUT and DELETE are idempotent for one subjectId: an unclear answer
 *   is settled by the next read, and the next press decides again from it.
 * - POST create is NOT idempotent. A per-account guard is saved BEFORE the
 *   POST; while it is younger than `SETTLE_MS` and the read does not show the
 *   target, nothing is created again. A refusal, or a read that shows the
 *   target, clears it.
 *
 * Pure: no request, no storage, no DOM — everything through `io`. Executed
 * under Node by `tests/Support/ops-billing-replacement.mjs`.
 */
(() => {
  const BILLING = 1004;
  const TECHNICAL = 1002;
  const REQUIRED = Object.freeze([BILLING, TECHNICAL]);
  const DELETABLE_ROLES = Object.freeze([BILLING, TECHNICAL]);
  // Only a mailbox BillingAccountKey can produce: day 1–31 without a leading
  // zero, an optional sequence 01–99 (review 2026-11-20: `bg-05`, `bg-0`,
  // `bg-99` are no mailbox of ours and must never be classified, let alone
  // deleted).
  const COMPANY = /^bg-([1-9]|[12]\d|3[01])(?:-(0[1-9]|[1-9]\d))?@shamstar\.site$/;
  const ID = /^[A-Za-z0-9_-]{1,128}$/;
  // A create whose answer was lost is waited for this long before a read that
  // still lacks the target may allow another POST.
  const SETTLE_MS = 5 * 60 * 1000;
  // Starlink's contact list can lag a create it accepted (M1864, 2026-11-20):
  // read again after these pauses (about 17 s in all) before stopping.
  const READBACK_PAUSES_MS = Object.freeze([1500, 3000, 5000, 8000]);

  const norm = (value) => (value == null ? '' : String(value).trim().toLowerCase());
  const isCompany = (email) => COMPANY.test(norm(email));

  /** The day a company mailbox serves: `bg-15-02@…` → 15; anything else null. */
  const mailboxDay = (email) => {
    const m = COMPANY.exec(norm(email));
    return m ? Number(m[1]) : null;
  };

  /** BillingAccountKey::servesBillingDay — days 28–31 all bill on bg-28. */
  const servesDay = (email, billingDay) => {
    const day = Number(billingDay);
    if (!Number.isInteger(day) || day < 1 || day > 31) return false;
    return mailboxDay(email) === (day >= 28 ? 28 : day);
  };

  const subjectOf = (contact) => (contact && ID.test(String(contact.subjectId || '')) ? String(contact.subjectId) : null);
  const rolesOf = (contact) => (contact && Array.isArray(contact.roles) && contact.roles.every(Number.isInteger) ? contact.roles : null);
  const hasBoth = (contact) => {
    const roles = rolesOf(contact);
    return Boolean(roles) && REQUIRED.every((r) => roles.includes(r));
  };
  const noCustomRoles = (contact) => Array.isArray(contact && contact.customRoles) && contact.customRoles.length === 0;

  /** A wrong-day company contact this flow may delete: nothing on it but Billing/Technical. */
  const deletable = (contact) => subjectOf(contact) !== null && isCompany(contact.email)
    && rolesOf(contact) !== null && rolesOf(contact).every((r) => DELETABLE_ROLES.includes(r))
    && noCustomRoles(contact);

  const withEmail = (rows, email) => rows.filter((c) => c && norm(c.email) === norm(email));

  /** The ONE contact with this address, or why there is not one. */
  const single = (rows, email) => {
    const found = withEmail(rows, email);
    if (found.length === 0) return { missing: true };
    if (found.length > 1 || subjectOf(found[0]) === null) return { ambiguous: true };
    return { contact: found[0] };
  };

  /**
   * The company contacts of one read, against the billing day and (once
   * LEVANT has named it) the target mailbox.
   */
  function classify(rows, billingDay, target = null) {
    const company = rows.filter((c) => c && isCompany(c.email));
    const others = company.filter((c) => target === null || norm(c.email) !== norm(target));
    return {
      company,
      wrongDay: others.filter((c) => !servesDay(c.email, billingDay)),
      sameDay: others.filter((c) => servesDay(c.email, billingDay)),
    };
  }

  const fail = (reason, extra = {}) => ({ state: 'blocked', reason, ...extra });

  /** What a POST/PUT/DELETE answer says — never what happened. */
  function answer(status, body) {
    if (status >= 200 && status < 300 && body && body.isValid === true) return 'accepted';
    if ((status >= 400 && status < 500 && ![408, 409, 429].includes(status)) || (body && body.isValid === false)) return 'refused';
    return 'unknown';
  }

  /** Starlink's own reason for a refusal, as a code. */
  function refusalReason(status, body) {
    const text = JSON.stringify(body || {});
    if (text.includes('MFA_PROTECTED_ENDPOINT') || status === 412) return 'mfa_required';
    return 'provider_refused';
  }

  /**
   * Billing + Technical on one contact, settled by a read (owner,
   * 2026-11-16; the rules and their evidence in ops/billing-contact-access.js).
   *
   * @returns {Promise<{state: 'complete'|'added'|'present'|'refused'|'unknown'|'unreadable', reason: (string|null), missing: number[]}>}
   */
  async function ensureRoles(io, email, rows) {
    const ACCESS = io.access;
    const planned = ACCESS.plan(rows, email);
    if (planned.state === 'complete') return { state: 'complete', reason: null, missing: [] };
    if (planned.state !== 'update') return { state: 'unreadable', reason: planned.reason, missing: planned.missing || [] };

    await io.beforeWrite();
    let sent;
    try {
      sent = await io.putRoles(planned.contactId, planned.payload);
    } catch (e) {
      // Stopped before the request left (a lost lease): nothing was sent.
      if (e && e.notSent) throw e;
      sent = { state: 'unknown' };
    }
    const answered = ['accepted', 'refused'].includes(sent && sent.state) ? sent.state : 'unknown';
    const answeredAt = new Date(io.now()).toISOString();

    let verdict;
    try {
      verdict = ACCESS.verify(await io.contacts(), email, planned);
    } catch (e) {
      verdict = { ok: false, reason: (e && e.reason) || 'readback_failed' };
    }
    const state = ACCESS.settle(answered, verdict);
    const reason = sent && sent.reason === 'mfa_required' && state !== 'added' && state !== 'present'
      ? 'mfa_required'
      : verdict.reason || (answered === 'accepted' ? null : answered);
    await io.report({
      kind: 'roles',
      occurredAt: answeredAt,
      state,
      before: planned.before.roles,
      after: planned.payload.roles,
      reason,
    });
    return { state, reason, missing: planned.missing, sent: true };
  }

  /**
   * Reconcile the account's billing contact.
   *
   * @param {object} io        effects (see ops.js `billingIo`)
   * @param {object} options
   * @param {'sync'|'billing'} options.mode   sync never creates from nothing and never asks
   * @param {string[]} [options.replaceSameDay] the same-day mailboxes a person
   *   was shown and chose «تغيير» for — only these, exactly, may be replaced
   */
  async function reconcile(io, { mode, replaceSameDay = null }) {
    const writes = { create: null, roles: null, deletes: [], commit: null };
    const confirmed = Array.isArray(replaceSameDay) ? replaceSameDay.map(norm).sort() : null;
    const replacing = confirmed !== null && confirmed.length > 0;
    let allocation = null;
    let dispatched = false;
    let committed = false;
    // Whether ANY Starlink write left this run: the wording of a stop depends
    // on it (review 2026-11-20 — "no modification was sent" after a POST is
    // the M1864 lie the other way round).
    let sentAny = false;

    const done = (result) => ({
      target: allocation ? allocation.email : null,
      allocationOutcome: allocation ? allocation.outcome : null,
      writes,
      sentAny,
      ...result,
    });

    // Give a reservation back when no Starlink write left this run.
    const giveBack = async () => {
      if (allocation && allocation.outcome === 'reserved' && allocation.reservationId && !dispatched && !committed) {
        try { await io.release(allocation.reservationId, 'provider_write_failed'); } catch { /* lapses by itself */ }
      }
    };

    // A throw (a lost lease, a page that moved) is no write either: the
    // reservation goes back unless Starlink was already asked.
    try {
      return await reconcileSteps();
    } catch (e) {
      await giveBack();
      if (e && typeof e === 'object') e.sentAny = sentAny;
      throw e;
    }

    async function reconcileSteps() {

      // ---- 1. Fresh account + every contact -------------------------------
      io.held();
      const context = await io.account();
      const account = context.accountNumber;
      const billingDay = context.billingDay;
      if (!account || !Number.isInteger(billingDay)) return done(fail('account_unreadable'));

      let rows;
      try {
        rows = await io.contacts();
      } catch (e) {
        return done(fail((e && e.reason) || 'contacts_unreadable'));
      }

      // A journal an older build left for THIS account names no write this run
      // may skip: the read above decides. Never another account's.
      await io.legacy.settle(account, rows);

      const first = classify(rows, billingDay);
      const observed = first.company.map((c) => norm(c.email));
      const base = { account, billingDay, observed };

      // ---- 2. Which mailbox ----------------------------------------------
      // Sync with exactly one company contact on the right day and nothing on a
      // wrong day: that contact IS the billing contact; only its roles matter.
      if (mode === 'sync') {
        if (first.company.length === 0) return done({ ...base, state: 'missing', reason: 'billing_contact_missing' });
        if (first.wrongDay.length === 0 && first.sameDay.length === 1) {
          const only = first.sameDay[0];
          const access = await ensureRoles(io, only.email, rows);
          writes.roles = access.state;
          if (access.sent) sentAny = true;
          if (!accessSettled(access)) return done(fail('roles_not_settled', { ...base, email: norm(only.email), access }));
          // Starlink's billing contact holds both roles. It is "correct" only
          // if LEVANT records that very mailbox for this account and day — a
          // read-only check, no reservation (review 2026-11-20).
          const levant = await io.verify({ email: norm(only.email), outcome: 'already_assigned', reservationId: null, billingDay });
          if (!(levant && levant.ok === true && levant.verified === true)) {
            return done(fail('levant_mailbox_differs', { ...base, email: norm(only.email), access }));
          }
          return done({ ...base, state: 'complete', reason: null, email: norm(only.email), access });
        }
      }

      const allocated = await io.allocate(billingDay);
      if (!allocated || allocated.ok !== true || !['reserved', 'already_assigned'].includes(allocated.outcome)
          || !isCompany(allocated.email)) {
        return done(fail('allocation_failed', { ...base, message: allocated && allocated.message }));
      }
      allocation = {
        outcome: allocated.outcome,
        email: norm(allocated.email),
        reservationId: allocated.reservationId || null,
        expiresAt: allocated.expiresAt || null,
        billingDay,
      };
      if (!servesDay(allocation.email, billingDay)) {
        await giveBack();
        return done(fail('allocation_wrong_day', base));
      }

      let view = classify(rows, billingDay, allocation.email);
      let target = single(rows, allocation.email);
      if (target.ambiguous) {
        await giveBack();
        return done(fail('target_ambiguous', base));
      }
      // A same-day company mailbox that is not LEVANT's, and LEVANT's is not
      // there: the right day, a different mailbox. Never replaced on this
      // code's word — a person chooses (`replaceSameDay`).
      if (view.sameDay.length > 0 && !replacing && target.missing) {
        // Sync never asks; Add Billing asks and gives the slot back with the
        // person's reason (keep / cancel), or reconciles again on «تغيير».
        if (mode === 'sync') await giveBack();
        return done({ ...base, state: 'mismatch_same_day', reason: 'starlink_mailbox_differs', sameDay: view.sameDay.map((c) => norm(c.email)),
          reservationId: mode === 'sync' ? null : allocation.reservationId });
      }
      // «تغيير» replaces exactly what the person was shown — a same-day
      // contact that appeared since is never deleted unseen.
      const sameDayNow = () => view.sameDay.map((c) => norm(c.email)).sort();
      if (replacing && JSON.stringify(sameDayNow()) !== JSON.stringify(confirmed)) {
        await giveBack();
        return done(fail('same_day_changed', { ...base, sameDay: sameDayNow() }));
      }
      const obsolete = [...view.wrongDay, ...(replacing ? view.sameDay : [])];
      const unsafe = obsolete.filter((c) => !deletable(c));
      if (unsafe.length > 0) {
        await giveBack();
        return done(fail('old_contact_unsafe', { ...base, unsafe: unsafe.map((c) => norm(c.email)) }));
      }

      const verifyAllocation = async () => {
        const verified = await io.verify(allocation);
        return Boolean(verified && verified.ok === true && verified.verified === true);
      };

      // ---- 3. The target exists, once ------------------------------------
      // The account's guard: done once the read shows its contact, or once its
      // window has passed with nothing shown. While it stands, NO create is
      // sent on this account — whatever mailbox LEVANT names now (review
      // 2026-11-20: a changed allocation must not open a second POST).
      const guard = await io.guard.read(account);
      const guardLive = Boolean(guard) && withEmail(rows, guard.email).length === 0 && io.now() - Number(guard.at) < SETTLE_MS;
      if (guard && !guardLive) await io.guard.clear(account);
      if (target.missing) {
        if (guardLive) {
          // An earlier POST whose answer was lost: wait for it, never a second.
          return done(fail('create_unconfirmed', { ...base, retryAfterMs: SETTLE_MS - (io.now() - Number(guard.at)) }));
        }

        if (!(await verifyAllocation())) {
          await giveBack();
          return done(fail('allocation_not_verified', base));
        }
        await io.beforeWrite();
        await io.guard.write(account, { email: allocation.email, at: io.now() });
        let sent;
        try {
          sent = await io.create(allocation.email);
        } catch (e) {
          if (e && e.notSent) {
            // Stopped before the POST left: the guard must not claim one did.
            try { await io.guard.clear(account); } catch { /* lease gone: it lapses in SETTLE_MS */ }
            throw e;
          }
          sent = { state: 'unknown' };
        }
        dispatched = true;
        sentAny = true;
        writes.create = (sent && sent.state) || 'unknown';
        const answeredAt = new Date(io.now()).toISOString();

        let after;
        try {
          rows = await io.contacts();
          after = single(rows, allocation.email);
          for (const pause of READBACK_PAUSES_MS) {
            if (!after.missing || writes.create === 'refused') break;
            await io.wait(pause);
            rows = await io.contacts();
            after = single(rows, allocation.email);
          }
        } catch (e) {
          await io.report({ kind: 'create', occurredAt: answeredAt, state: writes.create, email: allocation.email, reason: 'readback_failed' });
          return done(fail('create_unconfirmed', base));
        }
        await io.report({
          kind: 'create', occurredAt: answeredAt, state: writes.create, email: allocation.email,
          verified: Boolean(after.contact), reason: writes.create === 'refused' ? sent.reason : null,
        });
        if (after.ambiguous) return done(fail('target_ambiguous', base));
        if (after.missing) {
          if (writes.create === 'refused') {
            // Nothing was created: the guard goes, and so does the reservation.
            await io.guard.clear(account);
            dispatched = false;
            await giveBack();
            return done(fail(sent.reason === 'mfa_required' ? 'mfa_required' : 'create_refused', { ...base, step: 'create' }));
          }
          // Accepted yet not listed is not the same as an answer that was lost.
          return done(fail(writes.create === 'accepted' ? 'create_accepted_not_listed' : 'create_unconfirmed', { ...base, retryAfterMs: SETTLE_MS }));
        }
        await io.guard.clear(account);
        target = after;
        view = classify(rows, billingDay, allocation.email);
      }

      // ---- 4. Billing + Technical on the target --------------------------
      const access = await ensureRoles(io, allocation.email, rows);
      writes.roles = access.state === 'complete' ? null : access.state;
      if (access.sent) sentAny = true;
      if (!accessSettled(access)) {
        if (access.state === 'added' || access.state === 'refused' || access.state === 'unknown') dispatched = true;
        await giveBack();
        return done(fail(access.reason === 'mfa_required' ? 'mfa_required' : 'roles_not_settled', { ...base, step: 'roles', access }));
      }

      // ---- 5. LEVANT records the mailbox the read proved -----------------
      // A read that fails here is a named stop, never a raw error on a toast.
      try {
        rows = await io.contacts();
      } catch (e) {
        return done(fail((e && e.reason) || 'contacts_unreadable', { ...base, access }));
      }
      target = single(rows, allocation.email);
      if (!target.contact || !hasBoth(target.contact) || !noCustomRoles(target.contact)) {
        return done(fail('target_not_verified', { ...base, access }));
      }
      if (allocation.outcome === 'reserved') {
        if (!(await verifyAllocation())) return done(fail('allocation_not_verified', { ...base, access }));
        const result = await io.commit(allocation.reservationId);
        writes.commit = result && result.ok ? 'committed' : 'failed';
        if (!(result && result.ok)) return done(fail('commit_failed', { ...base, access }));
        committed = true;
      }

      // ---- 6. The exact obsolete contacts, and nothing else --------------
      view = classify(rows, billingDay, allocation.email);
      if (replacing && view.sameDay.some((c) => !confirmed.includes(norm(c.email)))) {
        return done(fail('same_day_changed', { ...base, access, sameDay: sameDayNow() }));
      }
      const toRemove = [...view.wrongDay, ...(replacing ? view.sameDay : [])];
      if (toRemove.some((c) => !deletable(c))) {
        return done(fail('old_contact_unsafe', { ...base, access, unsafe: toRemove.filter((c) => !deletable(c)).map((c) => norm(c.email)) }));
      }
      if (toRemove.length > 0 && !(await verifyAllocation())) return done(fail('allocation_not_verified', { ...base, access }));

      // ---- 7. The final read decides -------------------------------------
      // A DELETE that left is always recorded — even when the loop or the
      // final read stops on a throw (review 2026-11-20).
      let finalRows = null;
      let stopped = null;
      let loopDone = false;
      try {
        for (const old of toRemove) {
          await io.beforeWrite();
          let sent;
          try {
            sent = await io.remove(subjectOf(old));
          } catch (e) {
            if (e && e.notSent) throw e;
            sent = { state: 'unknown' };
          }
          sentAny = true;
          writes.deletes.push({ email: norm(old.email), state: (sent && sent.state) || 'unknown', reason: sent && sent.reason });
        }
        loopDone = true;
        finalRows = await io.contacts();
      } catch (e) {
        stopped = e;
      }
      const finalTarget = finalRows ? single(finalRows, allocation.email) : { missing: true };
      const left = finalRows ? toRemove.filter((old) => finalRows.some((c) => subjectOf(c) === subjectOf(old))) : toRemove;
      const removed = toRemove.filter((old) => !left.includes(old)).map((c) => norm(c.email));
      const verified = Boolean(finalTarget.contact) && hasBoth(finalTarget.contact) && left.length === 0;

      if (writes.deletes.length > 0) {
        await io.report({
          kind: 'replace',
          occurredAt: new Date(io.now()).toISOString(),
          previous: toRemove.map((c) => norm(c.email)).join(', '),
          email: allocation.email,
          createAccepted: writes.create === 'accepted',
          deleteAccepted: writes.deletes.length === toRemove.length && writes.deletes.every((d) => d.state === 'accepted'),
          readbackVerified: verified,
          recovered: writes.create !== 'accepted',
        });
      }
      if (stopped) {
        // Every delete left and only the final read failed: a named stop.
        // Anything that broke the loop itself (a lost lease, a moved page) is
        // thrown as it is, after the event above.
        if (loopDone) return done(fail('final_readback_failed', { ...base, access, removed }));
        throw stopped;
      }

      if (!finalTarget.contact || !hasBoth(finalTarget.contact)) {
        return done(fail('final_readback_failed', { ...base, access, removed }));
      }
      if (left.length > 0) {
        const refusedByMfa = writes.deletes.some((d) => d.state === 'refused' && d.reason === 'mfa_required');
        const refused = writes.deletes.some((d) => d.state === 'refused');
        return done(fail(refusedByMfa ? 'mfa_required' : refused ? 'delete_refused' : 'delete_unconfirmed', {
          ...base, step: 'delete', access, removed, remaining: left.map((c) => norm(c.email)),
        }));
      }
      // LEVANT's mailbox is right and complete, but another same-day company
      // contact stands beside it: left alone, and said.
      const extra = replacing ? [] : classify(finalRows, billingDay, allocation.email).sameDay;
      if (extra.length > 0) {
        return done(fail('extra_same_day', { ...base, access, removed, email: allocation.email, sameDay: extra.map((c) => norm(c.email)) }));
      }
      return done({
        ...base,
        state: 'complete',
        reason: null,
        email: allocation.email,
        created: writes.create === 'accepted' || writes.create === 'unknown',
        replaced: removed,
        committed,
        access,
      });
    }
  }

  function accessSettled(access) {
    return Boolean(access && ['complete', 'added', 'present'].includes(access.state));
  }

  /** Observed HAR contract: DELETE with no body or query. Never retried here. */
  async function deleteContact(fetcher, subjectId) {
    if (!ID.test(String(subjectId || ''))) throw new Error('invalid_subject_id');
    const res = await fetcher('/api/webagg/v3/accounts/contacts/' + encodeURIComponent(subjectId), {
      method: 'DELETE', credentials: 'include', headers: { Accept: 'application/json' },
    });
    const body = await res.json().catch(() => null);
    const state = answer(res.status, body);
    return { state, reason: state === 'refused' ? refusalReason(res.status, body) : null };
  }

  globalThis.OPS_BILLING_REPLACEMENT = {
    REQUIRED,
    SETTLE_MS,
    answer,
    refusalReason,
    servesDay,
    mailboxDay,
    classify,
    deletable,
    ensureRoles,
    reconcile,
    accessSettled,
    deleteContact,
  };
})();
