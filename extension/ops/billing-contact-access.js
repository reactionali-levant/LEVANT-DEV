/*
 * The billing contact's Starlink roles: Billing (1004) and Technical (1002).
 *
 * ## The rule (owner, 2026-11-16)
 *
 * «إضافة حساب الفوترة» and «تنفيذ الكل» leave the company billing contact
 * holding BOTH roles — when they create it and when it already exists. Every
 * other role it holds is kept: the write sends the contact's own roles plus
 * what is missing, never a fixed list. Technical is 1002, which is not
 * Technical Configuration and not Technical Read Only.
 *
 * ## What is proven (M1864, owner-authorized, through Starlink's own page)
 *
 * - `GET …/accounts/contacts` lists contacts under `content.results[]`; the
 *   contact's id is `subjectId` — the value the successful write used in
 *   `PUT /api/webagg/v3/accounts/contacts/{subjectId}/access`.
 * - Roles are `roles` (numbers). Custom roles are READ as `customRoles` and
 *   WRITTEN as `customRoleIds`.
 * - The write `{"roles":[1004,1002],"customRoleIds":[]}` answered 200
 *   `isValid: true`, and a later read listed `roles: [1004, 1002]`,
 *   `customRoles: []`.
 *
 * NOT proven: what a non-empty `customRoles` entry looks like, or how its id
 * is taken from it. So a contact whose `customRoles` is anything but an empty
 * array is NEVER written — `custom_roles_unverified` — because the write
 * replaces the custom roles with whatever `customRoleIds` says, and a guessed
 * extraction (or `[]`) would remove roles somebody gave on purpose. That is
 * the one case left to a person until such an entry is captured.
 *
 * ## Settled by a read, never by the answer alone
 *
 * The answer classifies what Starlink said; the fresh read that follows
 * decides what happened. `added` needs Starlink's acceptance AND the read;
 * roles the read shows after a refusal or a lost answer are `present` (right
 * on the contact, never this write's success — another admin may have added
 * them); anything else is `refused` or `unknown`. Nothing here repeats the
 * write.
 *
 * Pure: no request, no DOM. Executed under Node by
 * `tests/Support/ops-billing-contact-access.mjs`.
 */
(() => {
  const BILLING = 1004;
  const TECHNICAL = 1002;
  const REQUIRED = Object.freeze([BILLING, TECHNICAL]);
  const ROLE_NAME = Object.freeze({ 1001: 'Admin', 1002: 'Technical', 1004: 'Billing' });

  /** The contacts list as captured on M1864 (2026-11-17). */
  const CONTACT_SHAPE = Object.freeze({ id: 'subjectId', customRoles: 'customRoles' });

  // The id goes into the URL path: anything outside this is refused, never
  // encoded into some other path.
  const ID = /^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$/;

  const norm = (value) => (value == null ? '' : String(value).trim().toLowerCase());
  const isRoleList = (value) => Array.isArray(value) && value.every((r) => Number.isInteger(r));

  const contactId = (contact) => {
    const raw = contact[CONTACT_SHAPE.id];
    if (Number.isInteger(raw) && raw > 0) return String(raw);
    return typeof raw === 'string' && ID.test(raw) ? raw : null;
  };

  /** A contact's identity across pages: its subjectId, else its address, else itself. */
  const identityKey = (contact) => {
    if (!contact || typeof contact !== 'object') return 'value:' + JSON.stringify(contact);
    const id = contactId(contact);
    if (id !== null) return 'id:' + id;
    const email = norm(contact.email);
    return email ? 'email:' + email : 'json:' + JSON.stringify(contact);
  };

  /**
   * EVERY contact on the account, or why that cannot be established.
   *
   * "Exactly one contact with this address" means nothing over a partial list,
   * and the list is paged (`page`, `limit`). Starlink's paged webagg lists say
   * `content.{results[], isLastPage, totalCount}` (proven for service lines,
   * ops/provider-snapshot.js); for contacts only `results` is captured, so each
   * signal is used when present and never required:
   *
   *   - `isLastPage: true`, or an empty page, ends the list;
   *   - a `totalCount` must equal what was read — fewer is incomplete, more is
   *     unreliable;
   *   - a contact seen twice means the page parameter is not honoured (the
   *     same page again): unreliable, never "complete";
   *   - no end within `maxPages` is incomplete.
   *
   * Any failure is a refusal by name, and nothing is written on it.
   *
   * @param {(page: number, limit: number) => Promise<unknown>} readPage resolves to `content`
   * @returns {Promise<{ok: true, contacts: object[]} | {ok: false, reason: string}>}
   */
  async function readAllContacts(readPage, { pageSize = 100, maxPages = 5 } = {}) {
    const contacts = [];
    const seen = new Set();
    // The first total any page states holds for the whole list; a page that
    // states another one is not the same list.
    let total = null;
    for (let page = 0; page < maxPages; page++) {
      let content;
      try {
        content = await readPage(page, pageSize);
      } catch {
        return { ok: false, reason: 'contacts_unreadable' };
      }
      if (!content || typeof content !== 'object' || !Array.isArray(content.results)) {
        return { ok: false, reason: 'contacts_unreadable' };
      }
      for (const c of content.results) {
        const key = identityKey(c);
        if (seen.has(key)) return { ok: false, reason: 'contacts_pagination_unreliable' };
        seen.add(key);
        contacts.push(c);
      }
      if (Number.isInteger(content.totalCount) && content.totalCount >= 0) {
        if (total !== null && content.totalCount !== total) return { ok: false, reason: 'contacts_pagination_unreliable' };
        total = content.totalCount;
      }
      if (total !== null && contacts.length > total) return { ok: false, reason: 'contacts_pagination_unreliable' };
      const ended = content.isLastPage === true || content.results.length === 0 || (total !== null && contacts.length === total);
      if (ended) {
        return total !== null && contacts.length !== total
          ? { ok: false, reason: 'contacts_incomplete' }
          : { ok: true, contacts };
      }
    }
    return { ok: false, reason: 'contacts_incomplete' };
  }

  /** The ONE contact with this address, or why there is not one. */
  function find(contacts, email) {
    const target = norm(email);
    if (!Array.isArray(contacts) || target === '') return { error: 'contacts_unreadable' };
    const matches = contacts.filter((c) => c && typeof c === 'object' && norm(c.email) === target);
    if (matches.length === 0) return { error: 'contact_missing' };
    // Two contacts with one address: which one is the billing contact is not
    // this code's to choose.
    if (matches.length > 1) return { error: 'contact_ambiguous' };
    return { contact: matches[0] };
  }

  /**
   * Custom roles as far as they are understood: an empty array is the only
   * shape ever observed. Anything else is either unreadable or unverified.
   */
  function customRolesOf(contact) {
    const custom = contact[CONTACT_SHAPE.customRoles];
    if (!Array.isArray(custom)) return { error: 'custom_roles_unreadable' };
    if (custom.length > 0) return { error: 'custom_roles_unverified' };
    return { ok: true };
  }

  /**
   * What the billing contact needs.
   *
   * @returns {{state: 'complete'|'update'|'unreadable', reason?: string, missing?: number[],
   *   contactId?: string, before?: {roles: number[]}, payload?: {roles: number[], customRoleIds: never[]}}}
   */
  function plan(contacts, email) {
    const found = find(contacts, email);
    if (found.error) return { state: 'unreadable', reason: found.error };
    const c = found.contact;
    if (!isRoleList(c.roles)) return { state: 'unreadable', reason: 'roles_unreadable' };

    const missing = REQUIRED.filter((r) => !c.roles.includes(r));
    if (missing.length === 0) return { state: 'complete', missing: [] };

    const id = contactId(c);
    if (id === null) return { state: 'unreadable', reason: 'contact_id_unreadable', missing };
    const custom = customRolesOf(c);
    if (custom.error) return { state: 'unreadable', reason: custom.error, missing };

    const before = { roles: c.roles.slice() };
    return {
      state: 'update',
      missing,
      contactId: id,
      before,
      // `customRoleIds: []` only because the read proved there are none.
      payload: { roles: [...before.roles, ...missing], customRoleIds: [] },
    };
  }

  /** What Starlink's answer to the PUT says — never what happened. */
  function answer(status, body) {
    if (status === 200 && body && typeof body === 'object' && body.isValid === true) return 'accepted';
    if (Number.isInteger(status) && status >= 400 && status < 500) return 'refused';
    // No answer, a 5xx, a 200 that did not say isValid: it may have applied.
    return 'unknown';
  }

  /**
   * The read after the write: is it the contact the write was sent to (its
   * `subjectId`), and does it hold every role it held plus the two required,
   * and still no custom role?
   *
   * @returns {{ok: boolean, reason: (string|null)}}
   */
  function verify(contacts, email, planned) {
    const found = find(contacts, email);
    if (found.error) return { ok: false, reason: found.error };
    const c = found.contact;
    // The SAME contact, not merely the same address: one deleted and created
    // again between the reads carries another subjectId, and its roles prove
    // nothing about the write sent to the old one.
    if (contactId(c) !== planned.contactId) return { ok: false, reason: 'contact_changed' };
    if (!isRoleList(c.roles)) return { ok: false, reason: 'roles_unreadable' };
    if (!planned.payload.roles.every((r) => c.roles.includes(r))) return { ok: false, reason: 'roles_not_applied' };
    const custom = c[CONTACT_SHAPE.customRoles];
    if (!Array.isArray(custom)) return { ok: false, reason: 'custom_roles_unreadable' };
    if (custom.length !== 0) return { ok: false, reason: 'custom_roles_changed' };
    return { ok: true, reason: null };
  }

  /**
   * The outcome, from the answer and the read together.
   *
   * @returns {'added'|'present'|'refused'|'unknown'}
   */
  function settle(answered, verdict) {
    if (verdict.ok) return answered === 'accepted' ? 'added' : 'present';
    // A refusal the read does not contradict changed nothing it was asked to.
    if (answered === 'refused' && verdict.reason === 'roles_not_applied') return 'refused';
    return 'unknown';
  }

  const roleNames = (roles) => (Array.isArray(roles) ? roles : [])
    .map((r) => (Object.prototype.hasOwnProperty.call(ROLE_NAME, r) ? ROLE_NAME[r] : String(r)))
    .join(', ');

  globalThis.OPS_BILLING_CONTACT_ACCESS = {
    BILLING,
    TECHNICAL,
    REQUIRED,
    CONTACT_SHAPE,
    readAllContacts,
    plan,
    answer,
    verify,
    settle,
    roleNames,
  };
})();
