/*
 * WHICH PHYSICAL DEVICE this service line is, and what identifies it.
 *
 * ## Why identity moved off the provider's account reference
 *
 * A Starlink device can be TRANSFERRED. When it is, the provider issues a new
 * `accountReferenceId` — `ACC-…` — for the same physical dish. Everything else
 * about the terminal is unchanged: the dish serial, the KIT, the terminal id.
 *
 * So an estate that identifies a device by ACC loses track of it at precisely
 * the moment the record matters, and the failure reaches the operator as
 * "no matching account" — which reads like a permissions problem, sends them
 * looking for a grant, and is not one. ACC is provider CONTEXT. It is not
 * identity, and nothing in this file treats it as identity.
 *
 * ## The provider's names are not ours, and two of them are swapped
 *
 *     dishSerialNumber   -> LEVANT serial_number   4PBA068083778CT
 *     serialNumber       -> LEVANT kit_number      KIT406770602WWC
 *     userTerminalId     -> LEVANT ut_number       2130880c-80616403-d992e656
 *     accountReferenceId -> LEVANT acc_number      metadata only
 *
 * `serialNumber` is the KIT. That is the single most dangerous line in this
 * module: read it as "the serial" and every device is filed under the wrong
 * identifier, consistently enough to look like it works. The translation
 * happens here, once, and `ops-device-identity.mjs` asserts it explicitly.
 *
 * ## Evidence, not a decision
 *
 * This module reports what the provider says. It does not choose a LEVANT
 * account and it does not know the estate — the server resolves the identifiers
 * inside the caller's own scope, in the order serial, KIT, UT, and refuses a
 * contradiction. Deciding here would move the trust boundary into a folder
 * every employee unzips.
 *
 * ## `userTerminals[0]` is not the device on screen
 *
 * The previous reader took row zero. On a line with one terminal that is right
 * by luck; on a line whose terminal has been replaced it names hardware that is
 * no longer installed. Selection is explicit below and refuses rather than
 * guesses.
 */
(() => {
  /** The payload is not a service-line document. */
  const REASON_UNREADABLE = 'starlink_service_line_unreadable';

  /** The document names no terminal at all. */
  const REASON_TERMINALS_MISSING = 'starlink_terminals_missing';

  /** More than one candidate and nothing that says which is installed. */
  const REASON_TERMINALS_AMBIGUOUS = 'starlink_terminals_ambiguous';

  /** A terminal carrying none of the three identifiers. */
  const REASON_IDENTIFIERS_MISSING = 'starlink_device_identifiers_missing';

  /**
   * Which generation of the account matcher this package ships.
   *
   * Printed in the popup beside the manifest version, because an installed
   * extension is the one component the server cannot inspect, and "the fix is
   * deployed" and "the operator is running it" are separate facts.
   *
   *   pinned-account-v1     — billing pinned; the report still took results[0].
   *   pinned-account-v2     — every LEVANT-facing surface read the pinned ACC.
   *   service-line-device-v3 — identity is the DEVICE: serial, then KIT, then UT.
   *   company-login-v4      — billing and sync name the account by the signed-in
   *                           company login (the server parses it); the device
   *                           is validation, and the report still names the device.
   */
  const MATCHER_GENERATION = 'company-login-v4';

  /**
   * The service line named by the address bar.
   *
   * The address bar and nothing else: not storage, not cookies, not a cached
   * value from the last page. A stale service line would identify a device the
   * operator is not looking at, and every caller here goes on to act on it.
   */
  const SL_IN_URL = /SL-[A-Z0-9]{2,}(?:-[A-Z0-9]+){1,5}/;

  function serviceLineFromUrl(href) {
    if (typeof href !== 'string' || href === '') return null;
    const found = href.toUpperCase().match(SL_IN_URL);
    return found ? found[0] : null;
  }

  const text = (value) => {
    if (typeof value !== 'string') return null;
    const trimmed = value.trim();
    return trimmed === '' ? null : trimmed;
  };

  /**
   * The one terminal this service line is about.
   *
   * Deterministic, in this order:
   *
   *   1. exactly one terminal -> that one, whatever its `active` flag says.
   *      A line with a single terminal is unambiguous, and refusing it because
   *      the provider reports `active: false` would break every suspended line.
   *   2. more than one -> the terminals flagged `active`. Exactly one, use it.
   *   3. anything else -> refuse. Two installed terminals, or several with no
   *      flag to separate them, is a question this module cannot answer, and
   *      answering it by position is the defect being removed.
   *
   * @returns {{terminal: object}|{reason: string}}
   */
  function selectTerminal(payload) {
    if (!payload || typeof payload !== 'object') return { reason: REASON_UNREADABLE };
    const content = payload.content;
    if (!content || typeof content !== 'object') return { reason: REASON_UNREADABLE };

    const terminals = Array.isArray(content.userTerminals)
      ? content.userTerminals.filter((t) => t && typeof t === 'object')
      : [];

    if (terminals.length === 0) return { reason: REASON_TERMINALS_MISSING };
    if (terminals.length === 1) return { terminal: terminals[0] };

    const active = terminals.filter((t) => t.active === true);
    return active.length === 1 ? { terminal: active[0] } : { reason: REASON_TERMINALS_AMBIGUOUS };
  }

  /**
   * @returns {{ok: true, dishSerialNumber: string|null, kitNumber: string|null,
   *            userTerminalId: string|null, accountReferenceId: string|null}
   *          |{ok: false, reason: string}}
   */
  function deviceIdentity(payload) {
    const selected = selectTerminal(payload);
    if (selected.reason) return { ok: false, reason: selected.reason };

    const terminal = selected.terminal;
    const dishSerialNumber = text(terminal.dishSerialNumber);
    const kitNumber = text(terminal.serialNumber);
    const userTerminalId = text(terminal.userTerminalId);

    // Nothing to identify with. Sending an empty set would make the server
    // answer "no matching account", which is true and useless — the operator
    // would go looking for the account rather than for the terminal.
    if (dishSerialNumber === null && kitNumber === null && userTerminalId === null) {
      return { ok: false, reason: REASON_IDENTIFIERS_MISSING };
    }

    return {
      ok: true,
      dishSerialNumber,
      kitNumber,
      userTerminalId,
      // Metadata, carried for provider context and diagnostics. Never identity.
      accountReferenceId: text(payload.content.accountReferenceId),
    };
  }

  globalThis.OPS_DEVICE_IDENTITY = {
    deviceIdentity,
    selectTerminal,
    serviceLineFromUrl,
    MATCHER_GENERATION,
    REASON_UNREADABLE,
    REASON_TERMINALS_MISSING,
    REASON_TERMINALS_AMBIGUOUS,
    REASON_IDENTIFIERS_MISSING,
  };
})();
