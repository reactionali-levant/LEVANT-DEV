/*
 * What to do when Starlink and LEVANT disagree about a billing mailbox.
 *
 * ## The rule this replaces
 *
 * The ops extension short-circuited on ANY Starlink contact whose address
 * began with `bg-`: "a billing contact exists, we are done". That was correct
 * when the browser owned the decision and nothing else recorded it. It is
 * wrong now, and quietly so — LEVANT is the authority for allocation, and an
 * account whose mailbox exists only on Starlink is an account LEVANT is not
 * counting. Every future capacity calculation under-counts that mailbox, which
 * is precisely the drift the whole workstream exists to remove.
 *
 * ## The rule
 *
 * The server is asked FIRST, every time. Then:
 *
 *   no `bg-` contact on Starlink        -> create the mailbox the server named
 *   LEVANT assigned + same mailbox      -> already done, nothing to do
 *   anything else                       -> MISMATCH, and stop
 *
 * "Anything else" is deliberately wide, and each case is a real hazard:
 *
 *   - LEVANT assigned `bg.18.02`, Starlink holds `bg-18-01`: two different
 *     mailboxes for one account. Not idempotent success — a disagreement
 *     somebody has to look at.
 *   - LEVANT has no assignment and Starlink holds one: the server just
 *     reserved a slot for an account that already has a mailbox nobody
 *     recorded. Creating a second contact would be the worst outcome, and
 *     writing the observed one into LEVANT would be the browser telling the
 *     server what its own authority is.
 *   - LEVANT holds a value the grammar cannot read: nothing here can act on it.
 *
 * A mismatch NEVER creates a contact, never keeps a reservation, and never
 * proposes a mailbox to the server. It reports, and a human reconciles through
 * the audited backfill.
 *
 * ## The billing day (owner, 2026-11-16)
 *
 * A mailbox names a billing day (`bg-10` is the 10th's). The server only ever
 * hands back a mailbox of the line's own day family — it reserves a fresh one
 * when LEVANT's stored value is another day's (`BillingAccountKey::
 * servesBillingDay`, where day 30 is the 28th's) — so when NOT ONE of
 * Starlink's `bg-` contacts is in the family of the mailbox the server named,
 * Starlink's contact is from another day: `starlink_mailbox_wrong_day`. The
 * family is read off the server's answer, never computed here: the 28–31 rule
 * lives on the server alone.
 *
 * Kept as a pure function in its own file so this decision can be tested
 * directly rather than inferred from the shape of the code around it.
 */
(() => {
  const norm = (value) => (value == null ? '' : String(value).trim().toLowerCase());

  const ACTION_CREATE = 'create';
  const ACTION_IDEMPOTENT = 'idempotent';
  const ACTION_MISMATCH = 'mismatch';

  const REASON_UNREADABLE = 'unreadable_assignment';
  const REASON_DIFFERENT_MAILBOX = 'starlink_mailbox_differs';
  const REASON_LEVENT_MISSING = 'levent_missing_assignment';
  const REASON_WRONG_DAY = 'starlink_mailbox_wrong_day';

  /** `bg-15-02@…` and `bg-15@…` are both the 15th's family; anything else is no family. */
  const family = (email) => {
    const m = /^bg-(\d{1,2})(?:-\d{2})?$/.exec(norm(email).split('@')[0]);
    return m ? 'bg-' + Number(m[1]) : null;
  };

  /**
   * @param {{bgContactEmails: string[], outcome: string, assignedEmail: (string|null)}} input
   * @returns {{action: string, reason: (string|null), mailbox: (string|null), observed: string[]}}
   */
  function decideBilling(input) {
    const contacts = (input && Array.isArray(input.bgContactEmails) ? input.bgContactEmails : [])
      .map(norm)
      .filter((e) => e.startsWith('bg-'));
    const assigned = norm(input && input.assignedEmail);
    const outcome = input ? input.outcome : null;

    const result = (action, reason) => ({
      action,
      reason: reason || null,
      mailbox: assigned || null,
      observed: contacts,
    });

    // The server answered `already_assigned` with something it could not
    // canonicalise — a hand-typed value in the column. Nothing here may guess
    // what it meant.
    if (assigned === '') {
      return result(ACTION_MISMATCH, REASON_UNREADABLE);
    }

    if (contacts.length === 0) {
      return result(ACTION_CREATE, null);
    }

    if (outcome === 'already_assigned' && contacts.includes(assigned)) {
      return result(ACTION_IDEMPOTENT, null);
    }

    const day = family(assigned);
    if (day !== null && !contacts.some((c) => family(c) === day)) {
      return result(ACTION_MISMATCH, REASON_WRONG_DAY);
    }

    // A `reserved` outcome means LEVANT holds no assignment. Even when the
    // reserved mailbox happens to equal the one Starlink already has, this is
    // not success: the server chose that name without knowing a contact
    // existed, and treating the coincidence as confirmation would let a client
    // observation become a server fact.
    return result(
      ACTION_MISMATCH,
      outcome === 'already_assigned' ? REASON_DIFFERENT_MAILBOX : REASON_LEVENT_MISSING,
    );
  }

  globalThis.OPS_BILLING_DECISION = {
    decideBilling,
    ACTION_CREATE,
    ACTION_IDEMPOTENT,
    ACTION_MISMATCH,
    REASON_UNREADABLE,
    REASON_DIFFERENT_MAILBOX,
    REASON_LEVENT_MISSING,
    REASON_WRONG_DAY,
  };
})();
